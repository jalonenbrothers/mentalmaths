<?php
declare(strict_types=1);

namespace App\Tests\Integration;

use App\Infrastructure\Database;
use App\Infrastructure\MysqlDurablePracticeRepository;
use App\Math\Problem;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Real concurrency: independent PDO connections (separate PHP processes
 * are simulated by separate connections) racing on the same guest and
 * round, with a short innodb_lock_wait_timeout so blocked paths fail
 * fast and testably.
 */
final class ConcurrencyIntegrationTest extends TestCase
{
    private PDO $pdo;
    private int $profileId;

    protected function setUp(): void
    {
        $this->pdo = TestConnection::pdo();
        $this->profileId = TestSchema::newProfile($this->pdo);
    }

    protected function tearDown(): void
    {
        TestSchema::cleanupProfile($this->pdo, $this->profileId);
    }

    /** A second, independent connection with the same credentials. */
    private function secondConnection(): PDO
    {
        $testDb = getenv('DB_TEST_NAME');
        $pdo = Database::connect([
            'DB_HOST' => getenv('DB_HOST') ?: '127.0.0.1',
            'DB_PORT' => getenv('DB_PORT') ?: '3306',
            'DB_NAME' => $testDb,
            'DB_USER' => getenv('DB_USER') ?: 'maths_app',
            'DB_PASSWORD' => getenv('DB_PASSWORD') ?: '',
        ]);
        self::assertSame($testDb, $pdo->query('SELECT DATABASE()')->fetchColumn());
        // Fail fast instead of hanging for the default 50s.
        $pdo->exec("SET SESSION innodb_lock_wait_timeout = 2");
        return $pdo;
    }

    public function testConcurrentStartsCannotCreateTwoActiveRounds(): void
    {
        $other = $this->secondConnection();
        // Connection B holds the guest-row lock, simulating a start that
        // is mid-transaction in another tab/process.
        $other->beginTransaction();
        $lock = $other->prepare('SELECT id FROM guest_profiles WHERE id = ? FOR UPDATE');
        $lock->execute([$this->profileId]);
        self::assertNotFalse($lock->fetchColumn());

        $repo = new MysqlDurablePracticeRepository($this->pdo);
        try {
            $repo->startRound(bin2hex(random_bytes(16)), $this->profileId, 'addition', 'starter', 10, new Problem(2, '+', 3));
            self::fail('a concurrent start under a held guest lock must not succeed silently');
        } catch (\PDOException $e) {
            self::assertStringContainsStringIgnoringCase('lock', $e->getMessage());
        } finally {
            $other->commit();
        }
        // After the lock is released the same start works, and there is
        // exactly one active round afterwards.
        $sessionId = bin2hex(random_bytes(16));
        $repo->startRound($sessionId, $this->profileId, 'addition', 'starter', 10, new Problem(2, '+', 3));
        $count = $this->pdo->prepare("SELECT COUNT(*) FROM practice_sessions WHERE profile_id = ? AND status = 'active'");
        $count->execute([$this->profileId]);
        self::assertSame(1, (int) $count->fetchColumn());
    }

    public function testTwoConnectionsCannotDoubleScoreTheSameQuestion(): void
    {
        $repo = new MysqlDurablePracticeRepository($this->pdo);
        $sessionId = bin2hex(random_bytes(16));
        $problem = new Problem(6, '×', 7);
        $repo->startRound($sessionId, $this->profileId, 'multiplication', 'starter', 10, $problem);

        $repoB = new MysqlDurablePracticeRepository($this->secondConnection());
        // Both connections submit a (different) answer for Q1.
        $fromA = $repo->answerQuestion($sessionId, $this->profileId, 1, 42);
        $fromB = $repoB->answerQuestion($sessionId, $this->profileId, 1, 999);
        $outcomes = [$fromA['outcome'], $fromB['outcome']];
        sort($outcomes);
        self::assertSame(['duplicate', 'scored'], $outcomes, 'exactly one connection scores; the other gets the duplicate outcome');
        $scored = $fromA['outcome'] === 'scored' ? $fromA : $fromB;
        self::assertTrue($scored['correct'], 'the correct answer (42) must be the authoritative one');
        $stmt = $this->pdo->prepare('SELECT COUNT(*), COALESCE(SUM(is_correct),0) FROM attempts WHERE session_id = ?');
        $stmt->execute([$sessionId]);
        [$count, $correctSum] = $stmt->fetch(PDO::FETCH_NUM);
        self::assertSame(1, (int) $count);
        self::assertSame(1, (int) $correctSum);
    }

    public function testStaleTabAnswerIsRejectedWithoutTouchingTheNewPosition(): void
    {
        $repo = new MysqlDurablePracticeRepository($this->pdo);
        $sessionId = bin2hex(random_bytes(16));
        $q1 = new Problem(10, '+', 5);
        $repo->startRound($sessionId, $this->profileId, 'addition', 'starter', 10, $q1);
        $repo->answerQuestion($sessionId, $this->profileId, 1, 15);
        $repo->ensureQuestion($sessionId, $this->profileId, 2, new Problem(7, '+', 8));
        // A stale tab still showing Q1 sends a late answer after the
        // position already advanced to Q2 — per the handoff this is a
        // stale rejection (HTTP 409 in PR C), never a redirect: the stale
        // answer must not be re-graded against Q2 or resurrect Q1.
        $late = $repo->answerQuestion($sessionId, $this->profileId, 1, 15);
        self::assertSame('stale', $late['outcome']);
        // The round stays at Q2 with one attempt recorded.
        $stmt = $this->pdo->prepare('SELECT current_question_no, correct_count FROM practice_sessions WHERE id = ?');
        $stmt->execute([$sessionId]);
        [$currentNo, $correct] = $stmt->fetch(PDO::FETCH_NUM);
        self::assertSame(2, (int) $currentNo);
        self::assertSame(1, (int) $correct);
    }

    public function testGuestIsolationHoldsAcrossConnections(): void
    {
        $repo = new MysqlDurablePracticeRepository($this->pdo);
        $sessionId = bin2hex(random_bytes(16));
        $repo->startRound($sessionId, $this->profileId, 'addition', 'starter', 10, new Problem(1, '+', 1));
        $stranger = TestSchema::newProfile($this->pdo);
        try {
            // A different guest cannot even see the round...
            self::assertNull($repo->findActiveRound($stranger));
            // ...nor mutate it: the session row exists but is not owned.
            $r = $repo->answerQuestion($sessionId, $stranger, 1, 2);
            self::assertSame('stale', $r['outcome']);
            $q = $repo->ensureQuestion($sessionId, $stranger, 2, new Problem(3, '+', 3));
            self::assertNull($q);
            self::assertSame(0, $this->countAttempts($sessionId));
        } finally {
            TestSchema::cleanupProfile($this->pdo, $stranger);
        }
    }

    private function countAttempts(string $sessionId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM attempts WHERE session_id = ?');
        $stmt->execute([$sessionId]);
        return (int) $stmt->fetchColumn();
    }
}
