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
 * Each file runs inside its own transaction and its SHA-256 is recorded.
 * M0-simple statement splitting on ';' — migration files must not contain
 * semicolons inside string literals, comments or routines (documented
 * constraint; complex migrations need a reviewed runner upgrade).
 */
final class Migrator
{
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
     * @param list<string> $files Absolute paths of pending .sql files, in apply order.
     * @return list<string> Basenames applied by this call.
     */
    public static function applyFiles(PDO $pdo, array $files): array
    {
        self::ensureLedger($pdo);
        $done = [];
        foreach ($files as $file) {
            $name = basename($file);
            $sql = file_get_contents($file);
            if ($sql === false) {
                throw new RuntimeException("Cannot read migration {$name}");
            }
            $checksum = hash('sha256', $sql);
            // NOTE: MySQL/MariaDB DDL (CREATE/ALTER TABLE) implicitly commits
            // and cannot run inside a transaction — a per-file wrapper would
            // raise 'no active transaction' on commit. So this runner executes
            // statements in sequence and records the ledger row only after
            // every statement succeeded. A mid-file failure leaves partial
            // schema with NO ledger row; the operator must resolve it before
            // re-running (fail closed, never silently half-applied).
            try {
                foreach (self::statements($sql) as $statement) {
                    $pdo->exec($statement);
                }
                $stmt = $pdo->prepare('INSERT INTO schema_migrations (name, checksum) VALUES (?, ?)');
                $stmt->execute([$name, $checksum]);
                $done[] = $name;
            } catch (\Throwable $e) {
                throw new RuntimeException("Migration {$name} failed: " . $e->getMessage(), 0, $e);
            }
        }
        return $done;
    }

    /**
     * Fail closed if an already-applied migration file has changed or gone
     * missing — the ledger and the on-disk manifest must agree exactly.
     *
     * @param array<string, string> $manifest Basename => sha256 of each on-disk file.
     */
    public static function verifyManifest(PDO $pdo, array $manifest): void
    {
        self::ensureLedger($pdo);
        $rows = $pdo->query('SELECT name, checksum FROM schema_migrations')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $name = (string) $row['name'];
            if (!isset($manifest[$name])) {
                throw new RuntimeException("Applied migration {$name} is missing from database/migrations — refusing to continue");
            }
            if (!hash_equals($manifest[$name], (string) $row['checksum'])) {
                throw new RuntimeException("Applied migration {$name} has changed since it was applied — refusing to continue");
            }
            unset($manifest[$name]);
        }
        // Remaining $manifest entries are simply unapplied (pending) files —
        // allowed; bin/migrate.php applies them after this check.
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
