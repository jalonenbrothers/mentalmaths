<?php
declare(strict_types=1);

namespace App\Tests\Integration;

use App\Infrastructure\MysqlDurablePracticeRepository;
use App\Tests\Integration\TestSchema; // helper defined in this directory
use App\Math\Problem;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Durable (M2.2) repository behaviour: the database is authoritative
 * for the current question and progress; PHP session state plays no
 * part. These tests exercise the repository directly — the service and
 * API wiring is PR C.
 */
final class DurableRoundIntegrationTest extends TestCase
{
    private PDO $pdo;
    private MysqlDurablePracticeRepository $repo;
    /** @var array<int, Problem> question number => generated problem */
    private array $questions = [];
    private int $profileId;
    private string $sessionId;

    protected function setUp(): void
    {
        $this->pdo = TestConnection::pdo();
        $this->repo = new MysqlDurablePracticeRepository($this->pdo);
        $this->profileId = TestSchema::newProfile($this->pdo);
        $this->sessionId = bin2hex(random_bytes(16));
        $this->questions = [];
        for ($i = 1; $i <= 10; $i++) {
            $this->questions[$i] = new Problem(20 + $i, '+', $i); // deterministic, distinct
        }
    }

    protected function tearDown(): void
    {
        TestSchema::cleanupProfile($this->pdo, $this->profileId);
    }

    public function testRoundStartPersistsSessionAndFirstQuestionAtomically(): void
    {
        $this->repo->startRound($this->sessionId, $this->profileId, 'addition', 'starter', 10, $this->questions[1]);
        $round = $this->repo->findActiveRound($this->profileId);
        self::assertNotNull($round);
        self::assertSame($this->sessionId, $round['id']);
        self::assertSame(1, (int) $round['current_question_no']);
        self::assertSame(0, (int) $round['correct_count']);
        $q = $this->repo->question($this->sessionId, 1);
        self::assertNotNull($q);
        self::assertSame($this->questions[1]->answer(), $q->answer());
        // Exactly one question exists — nothing pre-created for later turns.
        $count = $this->countQuestions();
        self::assertSame(1, $count);
    }

    public function testNewRoundExplicitlyAbandonsTheOldOne(): void
    {
        $this->repo->startRound($this->sessionId, $this->profileId, 'addition', 'starter', 10, $this->questions[1]);
        $second = bin2hex(random_bytes(16));
        $this->repo->startRound($second, $this->profileId, 'mixed', 'steady', 10, $this->questions[2]);
        $first = $this->fetchSession($this->sessionId);
        self::assertSame('abandoned', $first['status']);
        self::assertNotNull($first['abandoned_at']);
        $round = $this->repo->findActiveRound($this->profileId);
        self::assertSame($second, $round['id']);
    }

    public function testAnswerExactlyOnceWithDuplicateDetection(): void
    {
        $this->repo->startRound($this->sessionId, $this->profileId, 'addition', 'starter', 10, $this->questions[1]);
        $problem = $this->questions[1];
        $r = $this->repo->answerQuestion($this->sessionId, $this->profileId, 1, $problem->answer());
        self::assertSame('scored', $r['outcome']);
        self::assertTrue($r['correct']);
        // Retry with the SAME answer: identical feedback, zero new writes.
        $r2 = $this->repo->answerQuestion($this->sessionId, $this->profileId, 1, $problem->answer());
        self::assertSame('duplicate', $r2['outcome']);
        self::assertTrue($r2['correct']);
        // A DIFFERENT answer for an answered question is a CONFLICT —
        // distinct from the identical-retry recovery — and the original
        // attempt and score stay authoritative (zero writes).
        $r3 = $this->repo->answerQuestion($this->sessionId, $this->profileId, 1, $problem->answer() + 5);
        self::assertSame('conflict', $r3['outcome']);
        self::assertTrue($r3['correct']);
        self::assertSame(1, $this->countAttempts());
        self::assertSame(1, (int) $this->fetchSession($this->sessionId)['correct_count']);
    }

    public function testWrongFirstAnswerPersistsAndIsRecoverable(): void
    {
        $this->repo->startRound($this->sessionId, $this->profileId, 'addition', 'starter', 10, $this->questions[1]);
        $problem = $this->questions[1];
        $r = $this->repo->answerQuestion($this->sessionId, $this->profileId, 1, $problem->answer() + 1);
        self::assertSame('scored', $r['outcome']);
        self::assertFalse($r['correct']);
        // FOUND_ROWS regression, durable edition: correct_count unchanged
        // (0+0), status stays 'active', session row still matched.
        self::assertSame(0, (int) $this->fetchSession($this->sessionId)['correct_count']);
        self::assertSame('active', $this->fetchSession($this->sessionId)['status']);
        self::assertSame(1, $this->countAttempts());
    }

    public function testStaleRequestsAreRejected(): void
    {
        $this->repo->startRound($this->sessionId, $this->profileId, 'addition', 'starter', 10, $this->questions[1]);
        // Answering a question that is not the current one:
        $r = $this->repo->answerQuestion($this->sessionId, $this->profileId, 3, 99);
        self::assertSame('stale', $r['outcome']);
        // A different guest cannot touch this round:
        $other = TestSchema::newProfile($this->pdo);
        try {
            $r2 = $this->repo->answerQuestion($this->sessionId, $other, 1, 99);
            self::assertSame('stale', $r2['outcome']);
        } finally {
            TestSchema::cleanupProfile($this->pdo, $other);
        }
        // `next` for a position that does not immediately follow the
        // current question:
        $q = $this->repo->ensureQuestion($this->sessionId, $this->profileId, 4, $this->questions[4]);
        self::assertNull($q);
    }

    public function testNextIsIdempotentAndCannotSkipQuestions(): void
    {
        $this->repo->startRound($this->sessionId, $this->profileId, 'addition', 'starter', 10, $this->questions[1]);
        $p = $this->questions[1];
        $this->repo->answerQuestion($this->sessionId, $this->profileId, 1, $p->answer());
        $q2 = $this->repo->ensureQuestion($this->sessionId, $this->profileId, 2, $this->questions[2]);
        self::assertNotNull($q2);
        // Lost-response retry: same call, same persisted question, no new row.
        $q2again = $this->repo->ensureQuestion($this->sessionId, $this->profileId, 2, new Problem(999, '+', 999));
        self::assertNotNull($q2again);
        self::assertSame($this->questions[2]->answer(), $q2again->answer());
        self::assertSame(2, $this->countQuestions());
        // `next` before answering Q2 cannot create Q3:
        $q3 = $this->repo->ensureQuestion($this->sessionId, $this->profileId, 3, $this->questions[3]);
        self::assertNull($q3);
        self::assertSame(2, $this->countQuestions());
        self::assertSame(2, (int) $this->fetchSession($this->sessionId)['current_question_no']);
    }

    public function testFullRoundCompletesAndIsRecoverableAfterSessionLoss(): void
    {
        $this->repo->startRound($this->sessionId, $this->profileId, 'addition', 'starter', 10, $this->questions[1]);
        $correct = 0;
        for ($i = 1; $i <= 10; $i++) {
            $problem = $this->questions[$i];
            $answer = $i === 1 ? $problem->answer() + 1 : $problem->answer();
            $r = $this->repo->answerQuestion($this->sessionId, $this->profileId, $i, $answer);
            self::assertSame('scored', $r['outcome']);
            $correct += (int) $r['correct'];
            if ($i < 10) {
                $next = $this->repo->ensureQuestion($this->sessionId, $this->profileId, $i + 1, $this->questions[$i + 1]);
                self::assertNotNull($next);
            }
        }
        self::assertNull($this->repo->findActiveRound($this->profileId));
        $round = $this->repo->findCompletedRound($this->profileId);
        self::assertNotNull($round);
        self::assertSame($correct, (int) $round['correct_count']);
        self::assertCount(10, $round['attempts']);
        // A CHANGED answer on the completed final question is rejected;
        // the identical replay is covered by testFinalAnswerReplayAfterCompletion.
        $r = $this->repo->answerQuestion($this->sessionId, $this->profileId, 10, 12345);
        self::assertSame('conflict', $r['outcome']);
        $stats = $this->repo->stats($this->profileId);
        self::assertSame(1, $stats['sessions']);
        self::assertSame($correct, $stats['correct']);
        self::assertSame(10, $stats['questions']);
        // Abandoned rounds never count toward stats.
        $this->repo->startRound(bin2hex(random_bytes(16)), $this->profileId, 'addition', 'starter', 10, $this->questions[1]);
        self::assertSame(1, $this->repo->stats($this->profileId)['sessions']);
    }

    public function testQuestionIdentityIsExposedAndEnforced(): void
    {
        $this->repo->startRound($this->sessionId, $this->profileId, 'addition', 'starter', 10, $this->questions[1]);
        $stored = $this->repo->questionWithIdentity($this->sessionId, 1);
        self::assertNotNull($stored);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/D', $stored['question_id']);
        self::assertSame($this->questions[1]->answer(), $stored['problem']->answer());

        // Correct identity: the mutation proceeds.
        $r = $this->repo->answerQuestion($this->sessionId, $this->profileId, 1, $this->questions[1]->answer(), $stored['question_id']);
        self::assertSame('scored', $r['outcome']);

        // Wrong/foreign identity: rejected as stale even for the right
        // position — this is what lets PR C require exact identity.
        $this->repo->ensureQuestion($this->sessionId, $this->profileId, 2, $this->questions[2], $stored['question_id']);
        $foreign = $this->repo->questionWithIdentity($this->sessionId, 1)['question_id'];
        $r2 = $this->repo->answerQuestion($this->sessionId, $this->profileId, 1, 1, $foreign . 'ff');
        self::assertSame('stale', $r2['outcome']);
    }

    public function testFinalAnswerReplayAfterCompletion(): void
    {
        $this->playFullRound();
        // The completed round is closed for NEW answers...
        $fresh = $this->repo->answerQuestion($this->sessionId, $this->profileId, 10, 999);
        self::assertSame('conflict', $fresh['outcome'], 'a changed final answer is rejected');
        // ...but a replay of the IDENTICAL final answer recovers the
        // committed feedback with zero writes (lost-response recovery).
        $identity = $this->repo->questionWithIdentity($this->sessionId, 10);
        $replay = $this->repo->answerQuestion($this->sessionId, $this->profileId, 10, $this->questions[10]->answer(), $identity['question_id']);
        self::assertSame('duplicate', $replay['outcome']);
        self::assertTrue($replay['correct']);
        // Still exactly ten attempts — replays wrote nothing.
        self::assertSame(10, $this->countAttempts());
        // The recovered completed result is stable across repeats.
        $replay2 = $this->repo->answerQuestion($this->sessionId, $this->profileId, 10, $this->questions[10]->answer());
        self::assertSame('duplicate', $replay2['outcome']);
    }

    public function testUnansweredQuestionNeverExposesItsAnswer(): void
    {
        $this->repo->startRound($this->sessionId, $this->profileId, 'addition', 'starter', 10, $this->questions[1]);
        // The repository only exposes the Problem to the caller after an
        // answer was scored/duplicated; an unanswered question yields no
        // grading outcome with a problem attached.
        $r = $this->repo->answerQuestion($this->sessionId, $this->profileId, 2, 0); // wrong position
        self::assertSame('stale', $r['outcome']);
        self::assertNull($r['problem']);
    }

    private function playFullRound(): void
    {
        $this->repo->startRound($this->sessionId, $this->profileId, 'addition', 'starter', 10, $this->questions[1]);
        for ($i = 1; $i <= 10; $i++) {
            $this->repo->answerQuestion($this->sessionId, $this->profileId, $i, $this->questions[$i]->answer());
            if ($i < 10) {
                $this->repo->ensureQuestion($this->sessionId, $this->profileId, $i + 1, $this->questions[$i + 1]);
            }
        }
    }

    private function fetchSession(string $id): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM practice_sessions WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        return $row;
    }

    private function countQuestions(): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM practice_questions WHERE session_id = ?');
        $stmt->execute([$this->sessionId]);
        return (int) $stmt->fetchColumn();
    }

    private function countAttempts(): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM attempts WHERE session_id = ?');
        $stmt->execute([$this->sessionId]);
        return (int) $stmt->fetchColumn();
    }
}
