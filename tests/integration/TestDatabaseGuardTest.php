<?php
declare(strict_types=1);

namespace App\Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * Pure, non-destructive validation tests for the destructive-bootstrap
 * guard: hostile or misconfigured values must be rejected with ZERO SQL
 * executed. These tests never touch a database.
 */
final class TestDatabaseGuardTest extends TestCase
{
    private const SAFE = [
        'MM_ALLOW_TEST_DB_RESET' => '1',
        'APP_ENV' => 'testing',
        'MM_TEST_ADMIN_USER' => 'local_admin',
        'MM_TEST_ADMIN_PASSWORD' => 'local_admin_pw',
    ];

    private static function guard(array $overrides): TestDatabaseGuard
    {
        $env = array_merge(self::SAFE, $overrides);
        return TestDatabaseGuard::fromEnvironment(array_merge([
            'DB_TEST_NAME' => 'mental_maths_test',
            'DB_NAME' => 'mental_maths',
            'DB_HOST' => '127.0.0.1',
        ], $env));
    }

    public function testSafeConfigurationPasses(): void
    {
        self::assertSame([], self::guard([])->problems());
    }

    public function testRefusesWithoutDeliberateResetMarker(): void
    {
        self::assertStringContainsString('MM_ALLOW_TEST_DB_RESET', implode(' ', self::guard(['MM_ALLOW_TEST_DB_RESET' => ''])->problems()));
    }

    public function testRefusesWithoutTestingEnvironment(): void
    {
        self::assertStringContainsString('APP_ENV', implode(' ', self::guard(['APP_ENV' => 'production'])->problems()));
    }

    public function testRefusesTestNameEqualToAppName(): void
    {
        $p = implode(' ', self::guard(['DB_TEST_NAME' => 'mental_maths'])->problems());
        self::assertStringContainsString('equals DB_NAME', $p);
    }

    public function testRefusesEmptyTestName(): void
    {
        self::assertStringContainsString('DB_TEST_NAME is empty', implode(' ', self::guard(['DB_TEST_NAME' => ''])->problems()));
    }

    /** @dataProvider hostileNames */
    public function testRefusesHostileOrMisplacedTestNames(string $name): void
    {
        $p = implode(' ', self::guard(['DB_TEST_NAME' => $name])->problems());
        self::assertStringContainsString('test-only namespace', $p, "name '{$name}' must be rejected");
    }

    /** @return list<array{string}> */
    public static function hostileNames(): array
    {
        return [
            ['mental_maths_test `; DROP DATABASE mental_maths'],
            ['mental_maths_test-1'],
            ['mental_maths_test;--'],
            ['prod_copy'],
            ['mental_maths_testing`'],
            ['../etc'],
            ['mental_maths_test$HOME'],
        ];
    }

    /** @dataProvider remoteHosts */
    public function testRefusesNonLocalHosts(string $host): void
    {
        $p = implode(' ', self::guard(['DB_HOST' => $host])->problems());
        self::assertStringContainsString('not on the destructive-reset allowlist', $p);
    }

    /** @return list<array{string}> */
    public static function remoteHosts(): array
    {
        return [
            ['staging.example.com'],
            ['db.prod.internal'],
            ['192.168.1.10'],
            ['8.8.8.8'],
        ];
    }

    public function testRefusesMissingDedicatedAdminCredentials(): void
    {
        $p = implode(' ', self::guard(['MM_TEST_ADMIN_USER' => '', 'MM_TEST_ADMIN_PASSWORD' => ''])->problems());
        self::assertStringContainsString('dedicated local/CI admin account', $p);
    }

    public function testAssertSafeThrowsOnProblematicConfiguration(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('no SQL was executed');
        self::guard(['DB_TEST_NAME' => 'mental_maths'])->assertSafe();
    }
}
