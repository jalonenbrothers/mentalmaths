<?php
declare(strict_types=1);

namespace App\Infrastructure;

use PDO;
use RuntimeException;

/**
 * Minimal versioned SQL migrations with a ledger table.
 *
 * Ledger: schema_migrations(name PK, checksum CHAR(64), applied_at).
 * Files: database/migrations/NNN_name.sql, applied in sorted name order.
 * M0-simple statement splitting on ';' — migration files must not contain
 * semicolons inside string literals, comments or routines (documented
 * constraint; complex migrations need a reviewed runner upgrade).
 *
 * MySQL/MariaDB DDL (CREATE/ALTER TABLE) implicitly commits and CANNOT
 * run inside a transaction — so this runner deliberately does NOT wrap
 * files in one. Instead it uses an explicit fail-closed failure marker:
 * if any statement fails, a `FAILED::<name>` ledger row records the
 * failure, and every subsequent invocation refuses to run until the
 * operator repairs (bin/migrate.php --repair) after reconciling the
 * partial schema by hand. DDL is not rollback-safe and this runner
 * never pretends otherwise.
 */
final class Migrator
{
    public const FAILED_PREFIX = 'FAILED::';
    public const IN_PROGRESS_PREFIX = 'IN_PROGRESS::';

    public static function ensureLedger(PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (
            name VARCHAR(255) NOT NULL PRIMARY KEY,
            checksum CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    }

    /** @return list<string> names of applied migrations, in order */
    public static function applied(PDO $pdo): array
    {
        self::ensureLedger($pdo);
        $rows = $pdo->query('SELECT name FROM schema_migrations ORDER BY name')->fetchAll(PDO::FETCH_COLUMN);
        return is_array($rows) ? array_map('strval', $rows) : [];
    }

    /**
     * Fail closed if an already-applied migration file has since been
     * edited or removed — the ledger and the on-disk manifest must agree
     * exactly. Pending (unapplied) files are fine; they are applied next.
     *
     * @param array<string, string> $manifest Basename => sha256 of each on-disk file.
     */
    public static function verifyManifest(PDO $pdo, array $manifest): void
    {
        self::ensureLedger($pdo);
        $rows = $pdo->query('SELECT name, checksum FROM schema_migrations')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $name = (string) $row['name'];
            if (str_starts_with($name, self::FAILED_PREFIX) || str_starts_with($name, self::IN_PROGRESS_PREFIX)) {
                continue; // reported separately by assertNoFailures()
            }
            if (!isset($manifest[$name])) {
                throw new RuntimeException("Applied migration {$name} is missing from database/migrations — refusing to continue");
            }
            if (!hash_equals($manifest[$name], (string) $row['checksum'])) {
                throw new RuntimeException("Applied migration {$name} has changed since it was applied — refusing to continue");
            }
            unset($manifest[$name]);
        }
    }

    /** @return list<string> failed migration names (marker rows present) */
    public static function failures(PDO $pdo): array
    {
        self::ensureLedger($pdo);
        $stmt = $pdo->prepare('SELECT name FROM schema_migrations WHERE name LIKE ?');
        $stmt->execute([self::FAILED_PREFIX . '%']);
        $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);
        return array_map(static fn (string $n): string => substr($n, strlen(self::FAILED_PREFIX)), $rows);
    }

    /**
     * Interrupted migrations that still need reconciliation: IN_PROGRESS
     * barriers WITHOUT an applied ledger row. A barrier next to an
     * applied row is provably complete (the applied row is inserted
     * BEFORE the barrier is removed) and is auto-reconciled: callers
     * treat it as applied, silently, with no operator action needed.
     *
     * @return list<string> names of ambiguous barriers
     */
    public static function inProgress(PDO $pdo): array
    {
        self::ensureLedger($pdo);
        $stmt = $pdo->prepare('SELECT name FROM schema_migrations WHERE name LIKE ?');
        $stmt->execute([self::IN_PROGRESS_PREFIX . '%']);
        $applied = array_fill_keys(self::applied($pdo), true);
        $ambiguous = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $row) {
            $base = substr((string) $row, strlen(self::IN_PROGRESS_PREFIX));
            if (!isset($applied[$base])) {
                $ambiguous[] = $base;
            }
        }
        return $ambiguous;
    }

    /** Refuse to continue while failure or in-progress markers exist. */
    public static function assertNoFailures(PDO $pdo): void
    {
        $failed = self::failures($pdo);
        $inProgress = self::inProgress($pdo);
        if ($failed !== [] || $inProgress !== []) {
            $parts = [];
            if ($inProgress !== []) {
                $parts[] = 'interrupted mid-run (hard kill / connection loss): ' . implode(', ', $inProgress);
            }
            if ($failed !== []) {
                $parts[] = 'failed and left partially applied: ' . implode(', ', $failed);
            }
            throw new RuntimeException(
                'A previous migration was ' . implode('; ', $parts) . '. '
                . 'Reconcile the schema manually (a partial DDL migration is NOT rolled back), '
                . 'then run bin/migrate.php --repair to clear the marker.'
            );
        }
    }

    /**
     * --repair: after the OPERATOR has manually reconciled the partial
     * schema, clear every barrier and failure marker. (Provably-complete
     * barriers were already auto-reconciled by inProgress() filtering;
     * ambiguous ones require exactly this operator action.)
     */
    public static function clearFailures(PDO $pdo): void
    {
        self::ensureLedger($pdo);
        $stmt = $pdo->prepare('DELETE FROM schema_migrations WHERE name LIKE ? OR name LIKE ?');
        $stmt->execute([self::FAILED_PREFIX . '%', self::IN_PROGRESS_PREFIX . '%']);
    }

    

    /**
     * Apply pending migration files in order. On failure, records a
     * FAILED:: marker and throws — nothing else runs until --repair.
     *
     * @param list<string> $files Absolute paths of pending .sql files, in apply order.
     * @return list<string> Basenames applied by this call.
     */
    public static function applyFiles(PDO $pdo, array $files): array
    {
        self::assertNoFailures($pdo);
        $done = [];
        foreach ($files as $file) {
            $name = basename($file);
            $sql = file_get_contents($file);
            if ($sql === false) {
                throw new RuntimeException("Cannot read migration {$name}");
            }
            $checksum = hash('sha256', $sql);
            // Pre-execution barrier: written BEFORE any statement runs.
            // Ordering on success matters: the APPLIED row is inserted
            // FIRST and the barrier deleted AFTER — so a hard kill between
            // the two leaves a barrier for a provably-complete migration,
            // which --repair auto-reconciles (see clearFailures()).
            $barrier = $pdo->prepare('REPLACE INTO schema_migrations (name, checksum) VALUES (?, ?)');
            $barrier->execute([self::IN_PROGRESS_PREFIX . $name, $checksum]);
            // No transaction wrapper: MySQL DDL auto-commits and this
            // runner does not pretend otherwise (see class docblock).
            try {
                foreach (self::statements($sql) as $statement) {
                    $pdo->exec($statement);
                }
                $stmt = $pdo->prepare('INSERT INTO schema_migrations (name, checksum) VALUES (?, ?)');
                $stmt->execute([$name, $checksum]);
                $clear = $pdo->prepare('DELETE FROM schema_migrations WHERE name = ?');
                $clear->execute([self::IN_PROGRESS_PREFIX . $name]);
                $done[] = $name;
            } catch (\Throwable $e) {
                $marker = $pdo->prepare('REPLACE INTO schema_migrations (name, checksum) VALUES (?, ?)');
                $marker->execute([self::FAILED_PREFIX . $name, hash('sha256', 'failed: ' . $e->getMessage())]);
                throw new RuntimeException(
                    "Migration {$name} failed and is left PARTIALLY APPLIED: " . $e->getMessage()
                    . '. Reconcile the schema manually, then run bin/migrate.php --repair.',
                    0,
                    $e
                );
            }
        }
        return $done;
    }

    /**
     * Record a PRE-EXISTING schema as the baseline for a given migration
     * file WITHOUT executing it (for environments whose schema predates
     * the ledger). This is a PRESENCE check of expected tables, not a
     * structural equivalence check: the owner must back up and compare
     * the schema first. Requires the deliberate marker
     * MM_ALLOW_BASELINE_RECORD=1.
     *
     * @param list<string> $expectedTables table names the file is expected to have created.
     */
    public static function recordBaseline(PDO $pdo, string $file, array $expectedTables): void
    {
        if ((string) (getenv('MM_ALLOW_BASELINE_RECORD') ?: '') !== '1') {
            throw new RuntimeException('Baseline recording requires MM_ALLOW_BASELINE_RECORD=1 (owner action, after backing up and verifying the existing schema)');
        }
        $name = basename($file);
        if (in_array($name, self::applied($pdo), true)) {
            throw new RuntimeException("Migration {$name} is already recorded as applied");
        }
        $existing = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) ?: [];
        $missing = array_diff($expectedTables, $existing);
        if ($missing !== []) {
            throw new RuntimeException('Baseline check failed: expected tables missing: ' . implode(', ', $missing));
        }
        $stmt = $pdo->prepare('INSERT INTO schema_migrations (name, checksum) VALUES (?, ?)');
        $stmt->execute([$name, hash('sha256', (string) file_get_contents($file))]);
    }

    /** @return list<string> */
    private static function statements(string $sql): array
    {
        // Simple migration dialect: whole-line comments are stripped first
        // (a '-- comment' above a statement would otherwise swallow it when
        // splitting on ';'), then statements split on bare semicolons.
        $lines = preg_split('/\R/u', $sql) ?: [];
        $code = implode("\n", array_filter($lines, static fn (string $l): bool => !str_starts_with(ltrim($l), '--')));
        $parts = array_filter(array_map('trim', explode(';', $code)), static fn (string $s): bool => $s !== '');
        return array_values($parts);
    }
}
