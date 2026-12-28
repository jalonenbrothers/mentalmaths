<?php
declare(strict_types=1);

namespace App\Tests\Integration;

use RuntimeException;

/**
 * Fail-closed guard for the DESTRUCTIVE parts of the integration
 * bootstrap (DROP/CREATE DATABASE). The rule set is deliberately
 * paranoid: every check must pass before a single SQL statement runs,
 * and validation happens with zero database side effects.
 *
 * Required environment (set by scripts/test.sh and CI only):
 *   MM_ALLOW_TEST_DB_RESET=1  deliberate destructive-test marker
 *   APP_ENV=testing           positive environment label
 *   MM_TEST_ADMIN_USER / MM_TEST_ADMIN_PASSWORD
 *                            dedicated local/CI admin account (NOT the
 *                            app credentials, NOT read from any
 *                            config.local.php)
 *   DB_TEST_NAME              must live inside the test-only namespace
 *   DB_HOST                   must be on the destructive-reset allowlist
 */
final class TestDatabaseGuard
{
    /** Names the destructive reset may target: fixed prefix + safe suffix. */
    private const NAME_PATTERN = '/^mental_maths_test[A-Za-z0-9_]*$/D';

    /** Hosts a destructive reset may ever touch (local dev / CI only). */
    private const ALLOWED_HOSTS = ['127.0.0.1', '::1', 'localhost', 'db', 'mariadb'];

    /** @var array<string> rejection reasons, empty when safe */
    private array $problems = [];

    public function __construct(
        private readonly string $testName,
        private readonly string $appName,
        private readonly string $host,
        private readonly string $allowReset,
        private readonly string $appEnv,
        private readonly string $adminUser,
        private readonly string $adminPassword,
    ) {
    }

    /** @param array<string,string> $env */
    public static function fromEnvironment(array $env): self
    {
        return new self(
            $env['DB_TEST_NAME'] ?? '',
            $env['DB_NAME'] ?? '',
            $env['DB_HOST'] ?? '',
            $env['MM_ALLOW_TEST_DB_RESET'] ?? '',
            $env['APP_ENV'] ?? '',
            $env['MM_TEST_ADMIN_USER'] ?? '',
            $env['MM_TEST_ADMIN_PASSWORD'] ?? '',
        );
    }

    /** Pure validation — no I/O, no SQL, safe to unit test. */
    public function problems(): array
    {
        $p = [];
        if ($this->allowReset !== '1') {
            $p[] = 'MM_ALLOW_TEST_DB_RESET=1 is not set; the destructive integration bootstrap refuses to run without it.';
        }
        if ($this->appEnv !== 'testing') {
            $p[] = 'APP_ENV must be "testing" for destructive test-database resets.';
        }
        if ($this->testName === '') {
            $p[] = 'DB_TEST_NAME is empty.';
        } elseif ($this->testName === $this->appName) {
            $p[] = "DB_TEST_NAME ({$this->testName}) equals DB_NAME — refusing to touch the application database.";
        } elseif (preg_match(self::NAME_PATTERN, $this->testName) !== 1) {
            $p[] = "DB_TEST_NAME ({$this->testName}) is outside the test-only namespace mental_maths_test* (letters/digits/underscore suffix only).";
        }
        if (!in_array(strtolower($this->host), self::ALLOWED_HOSTS, true)) {
            $p[] = "DB_HOST ({$this->host}) is not on the destructive-reset allowlist (" . implode(', ', self::ALLOWED_HOSTS) . ').';
        }
        if ($this->adminUser === '' || $this->adminPassword === '') {
            $p[] = 'MM_TEST_ADMIN_USER / MM_TEST_ADMIN_PASSWORD (dedicated local/CI admin account) are required.';
        }
        return $p;
    }

    /** Throw unless every rule passes. Zero SQL runs on failure. */
    public function assertSafe(): void
    {
        $p = $this->problems();
        if ($p !== []) {
            throw new RuntimeException(
                "Destructive test bootstrap refused (no SQL was executed):\n- " . implode("\n- ", $p)
            );
        }
    }
}
