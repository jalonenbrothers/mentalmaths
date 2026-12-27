<?php
declare(strict_types=1);

namespace App\Http;

use RuntimeException;

final class SessionSecurity
{
    /** @param array<string,mixed> $config */
    public static function start(array $config): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $secureConfig = $config['APP_COOKIE_SECURE'] ?? getenv('APP_COOKIE_SECURE');
        $secure = $secureConfig === '1' || $secureConfig === 1 || ($secureConfig === false && !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
        session_name('mm_sid');
        session_set_cookie_params([
            'lifetime' => 0, 'path' => '/', 'secure' => $secure,
            'httponly' => true, 'samesite' => 'Lax',
        ]);
        if (!session_start()) {
            throw new RuntimeException('Could not start a session.');
        }
        if (!isset($_SESSION['csrf'])) {
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
        }
    }

    public static function verifyCsrf(): void
    {
        $provided = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        $expected = $_SESSION['csrf'] ?? '';
        if (!is_string($provided) || !is_string($expected) || !hash_equals($expected, $provided)) {
            throw new InvalidCsrfToken('Your page has expired. Refresh and try again.');
        }
    }
}
