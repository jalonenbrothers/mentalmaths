<?php
declare(strict_types=1);

/**
 * Versioned SQL migrations (CLI only).
 *
 * Usage:  php bin/migrate.php            Apply pending migrations.
 *         php bin/migrate.php --status  Show ledger vs manifest.
 *
 * Configuration comes from the environment / config.local.php:
 * DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASSWORD (same as the app).
 * Optionally DB_ROOT_PASSWORD to CREATE DATABASE IF NOT EXISTS first
 * (development convenience only).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

$appRoot = dirname(__DIR__);
$config = require $appRoot . '/src/bootstrap.php';

// Optional: ensure the database exists before migrating (dev convenience).
if (!empty($config['DB_ROOT_PASSWORD'] ?? getenv('DB_ROOT_PASSWORD'))) {
    $get = static fn (string $n, string $f = ''): string => (string) ($config[$n] ?? getenv($n) ?: $f);
    $name = $get('DB_NAME', 'mental_maths');
    $root = new PDO(
        sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $get('DB_HOST', 'db'), $get('DB_PORT', '3306')),
        $get('DB_ROOT_USER', 'root'),
        $get('DB_ROOT_PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $root->exec("CREATE DATABASE IF NOT EXISTS `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
}

$pdo = App\Infrastructure\Database::connect($config);
$dir = $appRoot . '/database/migrations';
$files = glob($dir . '/*.sql') ?: [];
sort($files);
$manifest = [];
foreach ($files as $f) {
    $manifest[basename($f)] = hash('sha256', (string) file_get_contents($f));
}

App\Infrastructure\Migrator::verifyManifest($pdo, $manifest);

$applied = App\Infrastructure\Migrator::applied($pdo);
$pending = array_values(array_filter($files, static fn (string $f): bool => !in_array(basename($f), $applied, true)));

if ($argc > 1 && $argv[1] === '--status') {
    printf("Applied: %d, pending: %d\n", count($applied), count($pending));
    foreach ($pending as $f) {
        echo '  pending: ' . basename($f) . "\n";
    }
    exit(0);
}

foreach (App\Infrastructure\Migrator::applyFiles($pdo, $pending) as $name) {
    echo "applied: {$name}\n";
}
echo count($pending) === 0 ? "Nothing to migrate; schema is up to date.\n" : "Migrations complete.\n";
