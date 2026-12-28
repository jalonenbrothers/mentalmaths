<?php
declare(strict_types=1);

/**
 * PHPUnit bootstrap for the integration suite.
 *
 * Creates an ISOLATED MariaDB test database (never the dev database),
 * applies versioned migrations to it, and exposes it to tests via env
 * vars. Also spawns a throwaway `php -S` server for the HTTP tests
 * (unless MM_BASE_URL is set, in which case that URL is used instead).
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/HttpClient.php'; // test helper, not autoloaded

$env = static fn (string $n, string $f = ''): string => (string) (getenv($n) ?: $f);

$testDb = $env('DB_TEST_NAME', 'mental_maths_test');
$host = $env('DB_HOST', '127.0.0.1');
$port = $env('DB_PORT', '3306');
$adminUser = $env('DB_ROOT_USER', 'root');
$adminPass = $env('DB_ROOT_PASSWORD', '');
$appUser = $env('DB_USER', 'maths_app');
$appPass = $env('DB_PASSWORD', '');

if ($adminPass === '') {
    fwrite(STDERR, "Integration suite needs DB_ROOT_PASSWORD (test-database creation).\n");
    exit(1);
}

// 1) Create the isolated test database and grant the app user access.
$root = new PDO(
    "mysql:host={$host};port={$port};charset=utf8mb4",
    $adminUser,
    $adminPass,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$root->exec("DROP DATABASE IF EXISTS `{$testDb}`");
$root->exec("CREATE DATABASE `{$testDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$root->exec("GRANT ALL PRIVILEGES ON `{$testDb}`.* TO `{$appUser}`@'%' IDENTIFIED BY '" . addslashes($appPass) . "'");
$root->exec('FLUSH PRIVILEGES');

// 2) Point the application at the test database and apply migrations.
putenv("DB_NAME={$testDb}");
$config = require dirname(__DIR__, 2) . '/src/bootstrap.php';
$pdo = App\Infrastructure\Database::connect($config);
$files = glob(dirname(__DIR__, 2) . '/database/migrations/*.sql') ?: [];
sort($files);
App\Infrastructure\Migrator::applyFiles($pdo, $files);

// 3) HTTP endpoint for the API tests: either an explicitly provided
//    MM_BASE_URL (e.g. the dev Apache container) or a throwaway php -S
//    bound to this test database.
if (($base = $env('MM_BASE_URL')) !== '') {
    define('MM_HTTP_BASE', rtrim($base, '/'));
    define('MM_HTTP_OWNED', false);
} else {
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
        'MM_APP_ROOT' => dirname(__DIR__, 2),
    ]);
    if (!is_resource($proc)) {
        fwrite(STDERR, "Could not spawn the HTTP test server.\n");
        exit(1);
    }
    // Wait for the server to answer.
    $deadline = microtime(true) + 10;
    do {
        $status = @curl_http_code("http://{$socket}/health.php");
        usleep(100_000);
    } while ($status === 0 && microtime(true) < $deadline);
    register_shutdown_function(static function () use ($proc): void {
        proc_terminate($proc);
        proc_close($proc);
    });
    define('MM_HTTP_BASE', "http://{$socket}");
    define('MM_HTTP_OWNED', true);
}

function curl_http_code(string $url): int
{
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    curl_setopt($ch, CURLOPT_NOBODY, true);
    curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return $code;
}
