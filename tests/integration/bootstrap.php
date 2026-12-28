<?php
declare(strict_types=1);

/**
 * PHPUnit bootstrap for the DESTRUCTIVE integration suite.
 *
 * Creates an ISOLATED MariaDB test database (dropped and recreated per
 * run — every safety rule in TestDatabaseGuard must pass first, with
 * zero SQL executed on failure), applies versioned migrations, and
 * spawns a throwaway `php -S` bound to that test database for the HTTP
 * tests.
 *
 * The spawned HTTP processes get an explicit, isolated configuration:
 * APP_CONFIG_FILE points at a nonexistent file so a real
 * config.local.php can never override the test database settings.
 *
 * Deliberately NO MM_BASE_URL escape hatch: this suite never runs
 * against an externally started server. Non-destructive smoke checks
 * for dev/staging Apache live in scripts/smoke.sh instead.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/TestDatabaseGuard.php'; // test helper, not autoloaded
require __DIR__ . '/TestConnection.php'; // test helper, not autoloaded
require __DIR__ . '/TestSchema.php'; // test helper, not autoloaded
require __DIR__ . '/HttpClient.php'; // test helper, not autoloaded

$guard = App\Tests\Integration\TestDatabaseGuard::fromEnvironment(array_merge($_ENV, getenv() ?: []));
$guard->assertSafe();

$testDb = getenv('DB_TEST_NAME');
$host = getenv('DB_HOST') ?: '127.0.0.1';
$port = getenv('DB_PORT') ?: '3306';
$adminUser = getenv('MM_TEST_ADMIN_USER');
$adminPass = getenv('MM_TEST_ADMIN_PASSWORD');
$appUser = getenv('DB_USER') ?: 'maths_app';
$appPass = getenv('DB_PASSWORD') ?: '';

// 1) Create the isolated test database with EXPLICIT credentials that
//    bypass any config.local.php, then grant the app user access.
$admin = new PDO(
    "mysql:host={$host};port={$port};charset=utf8mb4",
    $adminUser,
    $adminPass,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$admin->exec("DROP DATABASE IF EXISTS `{$testDb}`");
$admin->exec("CREATE DATABASE `{$testDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$admin->exec("GRANT ALL PRIVILEGES ON `{$testDb}`.* TO `{$appUser}`@'%'");
$admin->exec('FLUSH PRIVILEGES');

// 2) Migrate the test database using an EXPLICIT connection array (never
//    merged with config.local.php), then VERIFY the connection really is
//    inside the test database before any test runs.
$testConfig = [
    'DB_HOST' => $host,
    'DB_PORT' => $port,
    'DB_NAME' => $testDb,
    'DB_USER' => $appUser,
    'DB_PASSWORD' => $appPass,
];
$pdo = App\Infrastructure\Database::connect($testConfig);
$actual = $pdo->query('SELECT DATABASE()')->fetchColumn();
if ($actual !== $testDb) {
    fwrite(STDERR, "Test connection landed on '" . ($actual ?: 'NULL') . "' instead of '{$testDb}' — aborting.\n");
    exit(1);
}
$files = glob(dirname(__DIR__, 2) . '/database/migrations/*.sql') ?: [];
sort($files);
App\Infrastructure\Migrator::applyFiles($pdo, $files);

// 3) Spawn the throwaway HTTP server, bound to the same explicit,
//    config.local.php-proof environment.
$socket = '127.0.0.1:' . (string) random_int(18100, 18999);
$cmd = sprintf(
    '%s -S %s -t %s 2>/dev/null',
    escapeshellarg(PHP_BINARY),
    $socket,
    escapeshellarg(dirname(__DIR__, 2) . '/public')
);
$proc = proc_open($cmd, [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, [
    'DB_HOST' => $host,
    'DB_PORT' => $port,
    'DB_NAME' => $testDb,
    'DB_USER' => $appUser,
    'DB_PASSWORD' => $appPass,
    'APP_ENV' => 'testing',
    // Point APP_CONFIG_FILE at a nonexistent path so a real
    // config.local.php can never override the explicit test settings.
    'APP_CONFIG_FILE' => dirname(__DIR__, 2) . '/config.local.DOES-NOT-EXIST.php',
]);
if (!is_resource($proc)) {
    fwrite(STDERR, "Could not spawn the HTTP test server.\n");
    exit(1);
}
$deadline = microtime(true) + 10;
do {
    usleep(100_000);
    $ch = curl_init("http://{$socket}/health.php");
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_NOBODY, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 5);
    curl_exec($ch);
    $up = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 200;
    curl_close($ch);
} while (!$up && microtime(true) < $deadline);
if (!$up) {
    fwrite(STDERR, "The HTTP test server did not come up.\n");
    exit(1);
}
register_shutdown_function(static function () use ($proc): void {
    proc_terminate($proc);
    proc_close($proc);
});
define('MM_HTTP_BASE', "http://{$socket}");
