<?php
declare(strict_types=1);

namespace App\Infrastructure;

use PDO;
use RuntimeException;

/**
 * Inactivity-based retention for anonymous guest data (M2.3 PR D).
 *
 * A guest profile is a deletion candidate when it has been unseen for at
 * least the configured retention period: `last_seen_at <= NOW - N days`
 * (UTC database time). Deleting the profile cascades to its rounds,
 * questions and attempts via the schema's foreign keys.
 *
 * The cookie's own 90-day expiry does NOT delete database rows; this
 * pruner does, on whatever schedule the host runs it (Hostinger cron).
 * Pruning is therefore "at least N days" — never instant.
 *
 * Safe by default: report-only (dry run) unless explicitly forced.
 */
final class Pruner
{
    private const BATCH = 500;

    public function __construct(
        private PDO $pdo,
        private int $retentionDays,
    ) {
        if ($retentionDays < 1 || $retentionDays > 3650) {
            throw new RuntimeException('Retention period must be between 1 and 3650 days.');
        }
    }

    public function retentionDays(): int
    {
        return $this->retentionDays;
    }

    /** @param array<string,mixed> $config */
    public static function fromConfig(PDO $pdo, array $config = [], ?int $overrideDays = null): self
    {
        $raw = $overrideDays ?? $config['RETENTION_DAYS'] ?? getenv('RETENTION_DAYS') ?: 90;
        return new self($pdo, (int) $raw);
    }

    /** SQL for the inactivity cutoff shared by counting and deleting. */
    private function cutoffSql(): string
    {
        return 'last_seen_at <= UTC_TIMESTAMP() - INTERVAL ' . $this->retentionDays . ' DAY';
    }

    /**
     * @return array{profiles:int, rounds:int, questions:int, attempts:int}
     *         Candidate counts only — nothing is read that could identify
     *         a person; no tokens, no PII, aggregate numbers only.
     */
    public function candidateCounts(): array
    {
        $sql = 'SELECT COUNT(*) FROM guest_profiles WHERE ' . $this->cutoffSql();
        $profiles = (int) $this->pdo->query($sql)->fetchColumn();
        $rounds = $this->roundsQuery('SELECT COUNT(*)');
        $questions = (int) $this->pdo->query(
            'SELECT COUNT(*) FROM practice_questions q JOIN practice_sessions s ON s.id = q.session_id WHERE s.profile_id IN (SELECT id FROM guest_profiles WHERE ' . $this->cutoffSql() . ')'
        )->fetchColumn();
        $attempts = (int) $this->pdo->query(
            'SELECT COUNT(*) FROM attempts a JOIN practice_sessions s ON s.id = a.session_id WHERE s.profile_id IN (SELECT id FROM guest_profiles WHERE ' . $this->cutoffSql() . ')'
        )->fetchColumn();
        return ['profiles' => $profiles, 'rounds' => $rounds, 'questions' => $questions, 'attempts' => $attempts];
    }

    private function roundsQuery(string $prefix): int
    {
        return (int) $this->pdo->query(
            $prefix . ' FROM practice_sessions WHERE profile_id IN (SELECT id FROM guest_profiles WHERE ' . $this->cutoffSql() . ')'
        )->fetchColumn();
    }

    /**
     * Delete stale guest profiles (and, by FK cascade, everything they
     * own) in bounded batches, each in its own transaction, until none
     * remain. Idempotent and restartable: an interrupted run can simply
     * be re-run. Batching avoids long locks on shared hosting.
     *
     * @return array<string,int> what was actually deleted
     */
    public function prune(): array
    {
        $profiles = 0;
        while (true) {
            $this->pdo->beginTransaction();
            try {
                // Collect a batch first (deterministic order), then delete
                // by primary key — keeps each transaction short.
                $ids = $this->pdo->query(
                    'SELECT id FROM guest_profiles WHERE ' . $this->cutoffSql() . ' ORDER BY last_seen_at LIMIT ' . self::BATCH
                )->fetchAll(PDO::FETCH_COLUMN);
                if ($ids === []) {
                    $this->pdo->commit();
                    break;
                }
                $marks = implode(',', array_fill(0, count($ids), '?'));
                $del = $this->pdo->prepare("DELETE FROM guest_profiles WHERE id IN ({$marks})");
                $del->execute($ids);
                $profiles += count($ids);
                $this->pdo->commit();
            } catch (\Throwable $e) {
                $this->pdo->rollBack();
                throw $e;
            }
        }
        return ['profiles' => $profiles, 'retention_days' => $this->retentionDays];
    }
}
