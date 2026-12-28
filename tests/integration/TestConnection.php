<?php
declare(strict_types=1);

namespace App\Tests\Integration;

use App\Infrastructure\Database;
use PDO;
use RuntimeException;

/**
 * The ONE explicit, verified, test-only connection provider for every
 * database integration test. It deliberately does NOT load
 * src/bootstrap.php: a local config.local.php must never be able to
 * redirect these tests to another database. The connection always uses
 * DB_TEST_NAME from the environment and asserts, before any caller can
 * write, that it really landed on that database.
 */
final class TestConnection
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }
        $testDb = getenv('DB_TEST_NAME');
        if ($testDb === false || $testDb === '') {
            throw new RuntimeException('DB_TEST_NAME is not set; the guard should have caught this.');
        }
        $pdo = Database::connect([
            // EXPLICIT test-only settings — never merged with, and never
            // overridable by, config.local.php or a stray DB_NAME.
            'DB_HOST' => getenv('DB_HOST') ?: '127.0.0.1',
            'DB_PORT' => getenv('DB_PORT') ?: '3306',
            'DB_NAME' => $testDb,
            'DB_USER' => getenv('DB_USER') ?: 'maths_app',
            'DB_PASSWORD' => getenv('DB_PASSWORD') ?: '',
        ]);
        $actual = $pdo->query('SELECT DATABASE()')->fetchColumn();
        if ($actual !== $testDb) {
            throw new RuntimeException(
                "Test connection landed on '" . ($actual ?: 'NULL') . "' instead of '{$testDb}' — refusing to run any test."
            );
        }
        return self::$pdo = $pdo;
    }
}
