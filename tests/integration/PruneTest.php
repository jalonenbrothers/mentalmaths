<?php
declare(strict_types=1);

namespace App\Tests\Integration;

use App\Infrastructure\Pruner;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * M2.3 PR D — inactivity-based retention (issue #7 acceptance list):
 * dry run never deletes; 89/90/91-day boundaries; fresh profiles
 * protected; oldest stale data purged with FK cascades; --force guard
 * (enforced at the CLI level — Pruner::prune() is the explicit "do it");
 * repeated runs idempotent.
 */
final class PruneTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = TestConnection::pdo();
        // The test database is disposable; guest deletion cascades to all
        // dependent tables, so this leaves a clean slate between tests.
        $this->pdo->exec('DELETE FROM guest_profiles');
    }

    /** Create a guest last seen N days ago, optionally with a full round of data. */
    private function seed(int $daysAgo, bool $withRound = false): int
    {
        // 1 hour beyond the exact boundary keeps the boundary tests
        // deterministic against TIMESTAMP second truncation.
        $stmt = $this->pdo->prepare('INSERT INTO guest_profiles (token_hash, last_seen_at) VALUES (?, UTC_TIMESTAMP() - INTERVAL ? DAY - INTERVAL 1 HOUR)');
        $stmt->execute([bin2hex(random_bytes(16)), $daysAgo]);
        $id = (int) $this->pdo->lastInsertId();
        if ($withRound) {
            $this->pdo->prepare("INSERT INTO practice_sessions (id, profile_id, skill, difficulty, total_questions, status) VALUES (?, ?, 'addition', 'starter', 10, 'completed')")->execute(['r' . $id, $id]);
            $this->pdo->prepare('INSERT INTO practice_questions (question_id, session_id, question_no, left_operand, operator_symbol, right_operand) VALUES (?, ?, 1, 1, ?, 0)')->execute([bin2hex(random_bytes(16)), 'r' . $id, '+']);
            $this->pdo->prepare('INSERT INTO attempts (session_id, question_no, operator_symbol, left_operand, right_operand, submitted_answer, correct_answer, is_correct) VALUES (?, 1, ?, 1, 0, 1, 1, 1)')->execute(['r' . $id, '+']);
        }
        return $id;
    }

    private function counts(): array
    {
        return [
            'profiles' => (int) $this->pdo->query('SELECT COUNT(*) FROM guest_profiles')->fetchColumn(),
            'rounds' => (int) $this->pdo->query('SELECT COUNT(*) FROM practice_sessions')->fetchColumn(),
            'questions' => (int) $this->pdo->query('SELECT COUNT(*) FROM practice_questions')->fetchColumn(),
            'attempts' => (int) $this->pdo->query('SELECT COUNT(*) FROM attempts')->fetchColumn(),
        ];
    }

    public function testDryRunReportsButNeverDeletes(): void
    {
        $before = $this->counts();
        $this->seed(120, true);
        $this->seed(0, true);
        $pruner = Pruner::fromConfig($this->pdo, ['RETENTION_DAYS' => 90]);
        $candidates = $pruner->candidateCounts();
        self::assertSame(1, $candidates['profiles'], 'only the 120-day-old guest is a candidate');
        self::assertSame(1, $candidates['rounds']);
        self::assertSame(1, $candidates['attempts']);
        // Candidate counting is read-only:
        $after = $this->counts();
        self::assertSame($before['profiles'] + 2, $after['profiles']);
        self::assertSame($before['attempts'] + 2, $after['attempts']);
    }

    public function testRetentionBoundaries89Kept90And91Purged(): void
    {
        $kept = $this->seed(89, true);   // 89 full days unseen: still inside the window
        $boundary = $this->seed(90, true); // exactly the retention period: purge
        $old = $this->seed(91, true);    // older than the window: purge
        $pruner = Pruner::fromConfig($this->pdo, ['RETENTION_DAYS' => 90]);
        $result = $pruner->prune();
        self::assertSame(2, $result['profiles']);
        foreach ([$boundary, $old] as $gone) {
            $row = $this->pdo->prepare('SELECT COUNT(*) FROM guest_profiles WHERE id = ?');
            $row->execute([$gone]);
            self::assertSame(0, (int) $row->fetchColumn());
        }
        $row = $this->pdo->prepare('SELECT COUNT(*) FROM guest_profiles WHERE id = ?');
        $row->execute([$kept]);
        self::assertSame(1, (int) $row->fetchColumn(), '89-day guest must survive');
    }

    public function testFreshAndActiveProfilesAreNeverCandidates(): void
    {
        $today = $this->seed(0, true);
        $yesterday = $this->seed(1, true);
        $pruner = Pruner::fromConfig($this->pdo, ['RETENTION_DAYS' => 90]);
        $candidates = $pruner->candidateCounts();
        self::assertSame(0, $candidates['profiles'], 'recently seen guests are never candidates');
        $result = $pruner->prune();
        self::assertSame(0, $result['profiles']);
        foreach ([$today, $yesterday] as $id) {
            $row = $this->pdo->prepare('SELECT COUNT(*) FROM guest_profiles WHERE id = ?');
            $row->execute([$id]);
            self::assertSame(1, (int) $row->fetchColumn());
        }
    }

    public function testCascadeRemovesRoundsQuestionsAndAttempts(): void
    {
        $id = $this->seed(200, true);
        $pruner = Pruner::fromConfig($this->pdo, ['RETENTION_DAYS' => 90]);
        $pruner->prune();
        foreach (['guest_profiles' => "id = $id", 'practice_sessions' => "profile_id = $id", 'practice_questions' => "session_id = 'r{$id}'", 'attempts' => "session_id = 'r{$id}'"] as $table => $where) {
            $n = (int) $this->pdo->query("SELECT COUNT(*) FROM {$table} WHERE {$where}")->fetchColumn();
            self::assertSame(0, $n, "{$table} rows must cascade away");
        }
    }

    public function testPruneIsIdempotentAndRestartable(): void
    {
        $this->seed(150, true);
        $this->seed(160, true);
        $pruner = Pruner::fromConfig($this->pdo, ['RETENTION_DAYS' => 90]);
        $first = $pruner->prune();
        self::assertSame(2, $first['profiles']);
        $second = $pruner->prune();
        self::assertSame(0, $second['profiles'], 'a re-run must find nothing to do');
    }

    public function testConfiguredRetentionPeriodIsUsedAndValidated(): void
    {
        self::assertSame(30, Pruner::fromConfig($this->pdo, ['RETENTION_DAYS' => 30])->retentionDays());
        $this->seed(35, true);
        $pruner = Pruner::fromConfig($this->pdo, ['RETENTION_DAYS' => 30]);
        self::assertSame(1, $pruner->candidateCounts()['profiles'], 'a 35-day-old guest is stale under a 30-day policy');
        $this->expectException(\RuntimeException::class);
        new Pruner($this->pdo, 0);
    }
}
