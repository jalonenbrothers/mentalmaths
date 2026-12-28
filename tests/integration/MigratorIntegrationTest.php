<?php
declare(strict_types=1);

namespace App\Tests\Integration;

use App\Infrastructure\Migrator;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Migration runner behaviour against the isolated test database:
 * repeated runs, edited/missing applied files, failure markers and the
 * --repair barrier, and baseline recording. Scratch migrations use a
 * dedicated table that is removed again in tearDown.
 */
final class MigratorIntegrationTest extends TestCase
{
    private PDO $pdo;
    private string $scratchDir;

    protected function setUp(): void
    {
        $this->pdo = TestConnection::pdo();
        $this->scratchDir = sys_get_temp_dir() . '/mm-migrator-' . getmypid();
        @mkdir($this->scratchDir);
        $this->pdo->exec('DROP TABLE IF EXISTS mm_migrator_scratch');
    }

    protected function tearDown(): void
    {
        $this->pdo->exec('DROP TABLE IF EXISTS mm_migrator_scratch');
        foreach (glob($this->scratchDir . '/*.sql') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->scratchDir);
        // Remove any ledger rows our scratch files left behind.
        foreach (['900_%', 'FAILED::900_%', 'IN_PROGRESS::900_%'] as $pattern) {
            $stmt = $this->pdo->prepare('DELETE FROM schema_migrations WHERE name LIKE ?');
            $stmt->execute([$pattern]);
        }
    }

    private function scratchFile(string $name, string $sql): string
    {
        $path = $this->scratchDir . '/' . $name;
        file_put_contents($path, $sql);
        return $path;
    }

    public function testRepeatedInvocationIsANoOp(): void
    {
        $before = count(Migrator::applied($this->pdo));
        self::assertSame([], Migrator::applyFiles($this->pdo, []));
        self::assertSame($before, count(Migrator::applied($this->pdo)));
    }

    public function testAppliedFileEditIsRejected(): void
    {
        $manifest = ['001_init.sql' => str_repeat('0', 64)];
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('has changed since it was applied');
        Migrator::verifyManifest($this->pdo, $manifest);
    }

    public function testAppliedFileMissingFromManifestIsRejected(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('is missing from database/migrations');
        Migrator::verifyManifest($this->pdo, []);
    }

    public function testBadSqlRecordsFailureMarkerAndBlocksUntilRepair(): void
    {
        $bad = $this->scratchFile('900_bad.sql', 'CREATE TABLE mm_migrator_scratch (id INT);
THIS IS NOT VALID SQL;');
        try {
            Migrator::applyFiles($this->pdo, [$bad]);
            self::fail('bad SQL must throw');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('PARTIALLY APPLIED', $e->getMessage());
        }
        // The marker exists...
        self::assertSame(['900_bad.sql'], Migrator::failures($this->pdo));
        // ...and so does the IN_PROGRESS pre-execution barrier that would
        // survive a hard kill between DDL and the applied-row insert.
        self::assertSame(['900_bad.sql'], Migrator::inProgress($this->pdo));
        // ...the partial DDL really is there (no rollback)...
        self::assertNotFalse($this->pdo->query("SHOW TABLES LIKE 'mm_migrator_scratch'")->fetch());
        // ...and any further apply is refused.
        try {
            Migrator::applyFiles($this->pdo, [$bad]);
            self::fail('must refuse to run while a failure marker exists');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('--repair', $e->getMessage());
        }
        // Operator reconciles (drop the partial table), repairs, re-applies.
        $this->pdo->exec('DROP TABLE mm_migrator_scratch');
        Migrator::clearFailures($this->pdo);
        $good = $this->scratchFile('900_bad.sql', 'CREATE TABLE mm_migrator_scratch (id INT)');
        self::assertSame(['900_bad.sql'], Migrator::applyFiles($this->pdo, [$good]));
        self::assertSame([], Migrator::failures($this->pdo));
        self::assertSame([], Migrator::inProgress($this->pdo));
    }

    public function testBaselineRecordingRequiresDeliberateMarker(): void
    {
        $file = $this->scratchDir . '/001_init.sql';
        if (!is_file($file)) {
            $file = $this->scratchFile('001_init.sql', (string) file_get_contents(dirname(__DIR__, 2) . '/database/migrations/001_init.sql'));
        }
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('MM_ALLOW_BASELINE_RECORD');
        Migrator::recordBaseline($this->pdo, $file, ['guest_profiles']);
    }

    public function testBaselineRecordingFailsWhenExpectedTableIsMissing(): void
    {
        putenv('MM_ALLOW_BASELINE_RECORD=1');
        try {
            $file = $this->scratchFile('900_baseline.sql', 'SELECT 1');
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('expected tables missing');
            Migrator::recordBaseline($this->pdo, $file, ['table_that_does_not_exist_xyz']);
        } finally {
            putenv('MM_ALLOW_BASELINE_RECORD');
        }
    }
}
