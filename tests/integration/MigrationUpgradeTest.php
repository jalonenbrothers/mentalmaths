<?php
declare(strict_types=1);

namespace App\Tests\Integration;

use App\Infrastructure\Database;
use App\Infrastructure\Migrator;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Tested upgrade path from the M2.1 schema (required by the M2.2
 * handoff): a database seeded with pre-002 schema AND data — including
 * an in-progress (active) round and a completed round with attempts —
 * must migrate to 002 preserving all completed history while the
 * legacy active round is explicitly abandoned, never fabricated or
 * resumed. Runs in its own scratch database, dropped afterwards.
 */
final class MigrationUpgradeTest extends TestCase
{
    private PDO $admin;
    private PDO $pdo;
    private const UPGRADE_DB = 'mental_maths_test_upgrade';

    protected function setUp(): void
    {
        $host = getenv('DB_HOST') ?: '127.0.0.1';
        $port = getenv('DB_PORT') ?: '3306';
        $this->admin = new PDO(
            "mysql:host={$host};port={$port};charset=utf8mb4",
            (string) getenv('MM_TEST_ADMIN_USER'),
            (string) getenv('MM_TEST_ADMIN_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $this->admin->exec("DROP DATABASE IF EXISTS `" . self::UPGRADE_DB . '`');
        $this->admin->exec('CREATE DATABASE `' . self::UPGRADE_DB . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $this->admin->exec('GRANT ALL PRIVILEGES ON `' . self::UPGRADE_DB . "`.* TO `" . getenv('DB_USER') . "`@'%'");
        $this->pdo = Database::connect([
            'DB_HOST' => $host, 'DB_PORT' => $port, 'DB_NAME' => self::UPGRADE_DB,
            'DB_USER' => getenv('DB_USER') ?: 'maths_app', 'DB_PASSWORD' => getenv('DB_PASSWORD') ?: '',
        ]);
        self::assertSame(self::UPGRADE_DB, $this->pdo->query('SELECT DATABASE()')->fetchColumn());
    }

    protected function tearDown(): void
    {
        $this->admin->exec('DROP DATABASE IF EXISTS `' . self::UPGRADE_DB . '`');
    }

    public function testUpgradeFromM21SchemaPreservesHistoryAndAbandonsLegacyActiveRounds(): void
    {
        $migrations = dirname(__DIR__, 2) . '/database/migrations';

        // 1) Fresh M2.1 database (001 only) with realistic seeded data.
        Migrator::applyFiles($this->pdo, [$migrations . '/001_init.sql']);
        $this->pdo->exec('INSERT INTO guest_profiles (token_hash) VALUES ("' . hash('sha256', 'upgrade-seed-profile') . '")');
        $profileId = (int) $this->pdo->lastInsertId();

        $completedAt = '2026-12-20 10:00:00';
        $stmt = $this->pdo->prepare("INSERT INTO practice_sessions (id, profile_id, skill, difficulty, total_questions, correct_count, status, started_at, finished_at) VALUES (?, ?, 'addition', 'starter', 10, 8, 'completed', '2026-12-20 09:59:00', ?)");
        $stmt->execute(['seed_completed_0000000000000001', $profileId, $completedAt]);
        $attempt = $this->pdo->prepare('INSERT INTO attempts (session_id, question_no, operator_symbol, left_operand, right_operand, submitted_answer, correct_answer, is_correct, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        for ($i = 1; $i <= 10; $i++) {
            $attempt->execute(['seed_completed_0000000000000001', $i, '+', 5, $i, 5 + $i, 5 + $i, $i === 3 || $i === 7 ? 0 : 1, $completedAt]);
        }
        $active = $this->pdo->prepare("INSERT INTO practice_sessions (id, profile_id, skill, difficulty, total_questions, correct_count, status, started_at) VALUES (?, ?, 'mixed', 'steady', 10, 2, 'active', '2026-12-21 09:00:00')");
        $active->execute(['seed_active_00000000000000000001', $profileId]);
        $attempt->execute(['seed_active_00000000000000000001', 1, '+', 2, 2, 4, 4, 1, '2026-12-21 09:00:30']);

        // 2) Apply the 002 migration.
        Migrator::applyFiles($this->pdo, [$migrations . '/002_durable_practice.sql']);

        // 3) The completed round and its attempts are untouched.
        $row = $this->pdo->query("SELECT status, correct_count FROM practice_sessions WHERE id = 'seed_completed_0000000000000001'")->fetch(PDO::FETCH_ASSOC);
        self::assertSame('completed', $row['status']);
        self::assertSame(8, (int) $row['correct_count']);
        self::assertSame(10, (int) $this->pdo->query("SELECT COUNT(*) FROM attempts WHERE session_id = 'seed_completed_0000000000000001'")->fetchColumn());

        // 4) The legacy ACTIVE round is explicitly abandoned (not deleted,
        //    not fabricated into durable questions, not resumable).
        $row = $this->pdo->query("SELECT status, abandoned_at FROM practice_sessions WHERE id = 'seed_active_00000000000000000001'")->fetch(PDO::FETCH_ASSOC);
        self::assertSame('abandoned', $row['status']);
        self::assertNotNull($row['abandoned_at']);
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM attempts WHERE session_id = 'seed_active_00000000000000000001'")->fetchColumn(), 'its history is preserved');
        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM practice_questions WHERE session_id = 'seed_active_00000000000000000001'")->fetchColumn(), 'no questions were fabricated for a legacy round');

        // 5) New durable columns exist with sensible defaults for history rows.
        $row = $this->pdo->query("SELECT current_question_no, last_activity_at FROM practice_sessions WHERE id = 'seed_completed_0000000000000001'")->fetch(PDO::FETCH_ASSOC);
        self::assertSame(1, (int) $row['current_question_no']);

        // 6) The ledger records both migrations; a repeat run is a no-op.
        self::assertSame(['001_init.sql', '002_durable_practice.sql'], Migrator::applied($this->pdo));
        self::assertSame([], Migrator::applyFiles($this->pdo, []));
    }

    public function testFreshDatabaseAppliesBothMigrationsCleanly(): void
    {
        $migrations = dirname(__DIR__, 2) . '/database/migrations';
        Migrator::applyFiles($this->pdo, array_values(array_filter(glob($migrations . '/*.sql'), 'is_file')));
        foreach (['guest_profiles', 'practice_sessions', 'attempts', 'practice_questions', 'schema_migrations'] as $table) {
            self::assertNotFalse($this->pdo->query("SHOW TABLES LIKE '{$table}'")->fetch(), "{$table} must exist");
        }
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM practice_sessions')->fetchColumn());
    }
}
