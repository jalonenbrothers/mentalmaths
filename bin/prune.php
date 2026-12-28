<?php
declare(strict_types=1);

/**
 * M2.3 PR D — CLI retention pruner for anonymous guest data.
 *
 *   php bin/prune.php             Dry run (default): report candidates only.
 *   php bin/prune.php --force     Actually delete stale guests (cascades).
 *   php bin/prune.php --days=30   Override the configured retention period.
 *   php bin/prune.php --quiet     Cron-friendly: only the summary line.
 *
 * Exits 0 on success (including "nothing to do"), 1 on misuse or failure.
 * No web access (bin/ is 403 via .htaccess); uses the site's own database
 * credentials from the private config — never root, never shell arguments.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require __DIR__ . '/../src/bootstrap.php';

use App\Infrastructure\Database;
use App\Infrastructure\Pruner;

$force = false;
$quiet = false;
$days = null;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--force') { $force = true; }
    elseif ($arg === '--quiet') { $quiet = true; }
    elseif (str_starts_with($arg, '--days=')) { $days = (int) substr($arg, 7); }
    else { fwrite(STDERR, "Unknown option: {$arg}\n"); exit(1); }
}

try {
    $pruner = Pruner::fromConfig(Database::connect($config), $config, $days);
    $retention = $pruner->retentionDays();
    $counts = $pruner->candidateCounts();
    $mode = $force ? 'PRUNE' : 'DRY RUN (nothing deleted; pass --force to delete)';
    $stamp = gmdate('Y-m-d\TH:i:s\Z');
    if (!$quiet) {
        echo "[{$stamp}] Retention period: {$retention} days of inactivity (guest last_seen_at, UTC)\n";
        echo "[{$stamp}] Candidates: {$counts['profiles']} guests, {$counts['rounds']} rounds, "
            . "{$counts['questions']} questions, {$counts['attempts']} attempts\n";
    }
    if (!$force) {
        echo "[{$stamp}] DRY RUN — no data was deleted. Re-run with --force to delete the candidates above.\n";
        exit(0);
    }
    $result = $pruner->prune();
    echo "[{$stamp}] PRUNED {$result['profiles']} guest profiles (retention {$result['retention_days']} days).\n";
    $remaining = $pruner->candidateCounts();
    if ($remaining['profiles'] > 0) {
        fwrite(STDERR, "[{$stamp}] WARNING: {$remaining['profiles']} candidates remain — re-run to continue.\n");
    }
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'Prune failed: ' . $e->getMessage() . "\n");
    exit(1);
}
