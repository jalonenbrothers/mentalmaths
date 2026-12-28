<?php
declare(strict_types=1);

namespace App\Tests\Integration;

use App\Infrastructure\Database;
use PHPUnit\Framework\TestCase;

/**
 * Regression for the PR #2 review finding: a deliberately conflicting
 * local config.local.php (pointing at the application database) must
 * NEVER be able to redirect the database integration tests away from
 * the isolated test database.
 */
final class DatabaseIsolationRegressionTest extends TestCase
{
    private const CONFIG_FILE = __DIR__ . '/../../config.local.php';

    protected function tearDown(): void
    {
        if (is_file(self::CONFIG_FILE)) {
            @unlink(self::CONFIG_FILE);
        }
    }

    public function testConflictingLocalConfigCannotRedirectTestConnection(): void
    {
        $testDb = getenv('DB_TEST_NAME');
        if (!is_string($testDb) || $testDb === '') {
            self::fail('DB_TEST_NAME not set — the guard should have refused earlier.');
        }
        // Simulate a developer's (or production import's) config.local.php
        // that points at the APPLICATION database, not the test database.
        file_put_contents(self::CONFIG_FILE, '<?php return ["DB_HOST" => getenv("DB_HOST") ?: "db", "DB_PORT" => getenv("DB_PORT") ?: "3306", "DB_NAME" => "mental_maths", "DB_USER" => getenv("DB_USER") ?: "maths_app", "DB_PASSWORD" => getenv("DB_PASSWORD") ?: ""];');

        // 1) Prove the conflict is real: loading src/bootstrap.php really
        //    yields the application database name.
        $config = require dirname(__DIR__, 2) . '/src/bootstrap.php';
        self::assertSame('mental_maths', (string) ($config['DB_NAME'] ?? getenv('DB_NAME')), 'precondition: conflicting config is in effect');

        // 2) The test-only provider must ignore it entirely and still
        //    land on the isolated test database (its own assertSafe
        //    inside pdo() would throw otherwise).
        $pdo = TestConnection::pdo();
        self::assertSame($testDb, $pdo->query('SELECT DATABASE()')->fetchColumn());

        // 3) And a connection built the old, vulnerable way would have
        //    gone to the wrong place — documenting why the provider is
        //    the only allowed path for tests.
        $vulnerable = Database::connect($config);
        self::assertNotSame($testDb, $vulnerable->query('SELECT DATABASE()')->fetchColumn());
    }
}
