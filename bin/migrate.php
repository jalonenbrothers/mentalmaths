<?php
declare(strict_types=1);

/**
 * Versioned SQL migrations (CLI only).
 *
 * Usage:
 *   php bin/migrate.php                 Apply pending migrations.
 *   php bin/migrate.php --status         Show ledger vs manifest, failures.
 *   php bin/migrate.php --repair        Clear FAILED:: markers after manual
 *                                       reconciliation, then apply pending.
 *   php bin/migrate.php --record-baseline=NNN_name.sql
 *                                       Record a pre-existing schema as the
 *                                       baseline for that file WITHOUT
 *                                       executing it (needs
 *                                       MM_ALLOW_BASELINE_RECORD=1; owner
 *                                       action after backing up).
 *
 * Configuration: DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASSWORD via the
 * environment or config.local.php. Optionally DB_ROOT_PASSWORD to
 * CREATE DATABASE IF NOT EXISTS first (development convenience only —
 * the web application never needs root credentials).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

$flags = array_slice($argv, 1);
$wantsRepair = in_array('--repair', $flags, true);
$baseline = null;
foreach ($flags as $flag) {
    if (str_starts_with($flag, '--record-baseline=')) {
        $baseline = substr($flag, strlen('--record-baseline='));
    }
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

if ($baseline !== null) {
    $path = $dir . '/' . basename($baseline);
    if (!is_file($path)) {
        fwrite(STDERR, "Unknown migration file: {$baseline}\n");
        exit(1);
    }
    // Expected tables for the known baseline files; extend when adding
    // baselines for later migrations.
    $expected = match (basename($baseline)) {
        '001_init.sql' => ['guest_profiles', 'practice_sessions', 'attempts'],
        '002_durable_practice.sql' => ['practice_questions', 'practice_sessions'],
        default => [],
    };
    if ($expected === []) {
        fwrite(STDERR, 'No baseline table list known for ' . basename($baseline) . " — refusing.\n");
        exit(1);
    }
    App\Infrastructure\Migrator::recordBaseline($pdo, $path, $expected);
    echo 'Recorded ' . basename($baseline) . " as the baseline (pre-existing schema; presence check only — back up first!).\n";
    exit(0);
}

if ($wantsRepair) {
    $failed = App\Infrastructure\Migrator::failures($pdo);
    $inProgress = App\Infrastructure\Migrator::inProgress($pdo);
    if ($failed === [] && $inProgress === []) {
        echo "No failure or in-progress markers to repair.\n";
    } else {
        App\Infrastructure\Migrator::clearFailures($pdo);
        $names = array_merge($failed, $inProgress);
        echo 'Cleared barrier marker(s): ' . implode(', ', $names) . "\n";
        echo "Operator confirmation assumed: the partial schema was reconciled manually.\n";
    }
}

App\Infrastructure\Migrator::verifyManifest($pdo, $manifest);

$applied = App\Infrastructure\Migrator::applied($pdo);
$failed = App\Infrastructure\Migrator::failures($pdo);
$pending = array_values(array_filter($files, static fn (string $f): bool => !in_array(basename($f), $applied, true)));

if (in_array('--status', $flags, true)) {
    printf("Applied: %d, pending: %d, failed: %d\n", count($applied) - count($failed), count($pending), count($failed));
    foreach ($failed as $f) {
        echo "  FAILED marker: {$f} (run --repair after manual reconciliation)\n";
    }
    foreach ($pending as $f) {
        echo '  pending: ' . basename($f) . "\n";
    }
    exit(0);
}

foreach (App\Infrastructure\Migrator::applyFiles($pdo, $pending) as $name) {
    echo "applied: {$name}\n";
}
echo count($pending) === 0 ? "Nothing to migrate; schema is up to date.\n" : "Migrations complete.\n";
