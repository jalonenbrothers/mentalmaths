<?php
declare(strict_types=1);

namespace App\Infrastructure;

use PDO;

final class GuestIdentity
{
    private const COOKIE = 'mm_guest';

    /** @param array<string,mixed> $config */
    public static function ensure(PDO $pdo, array $config = []): int
    {
        $raw = $_COOKIE[self::COOKIE] ?? null;
        if (!is_string($raw) || !preg_match('/^[a-f0-9]{64}$/D', $raw)) {
            $raw = bin2hex(random_bytes(32));
            $secureConfig = $config['APP_COOKIE_SECURE'] ?? getenv('APP_COOKIE_SECURE');
            $secure = $secureConfig === '1' || $secureConfig === 1 || ($secureConfig === false && !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
            setcookie(self::COOKIE, $raw, [
                'expires' => time() + 90 * 86400,
                'path' => '/', 'secure' => $secure,
                'httponly' => true, 'samesite' => 'Lax',
            ]);
            $_COOKIE[self::COOKIE] = $raw;
        }
        $stmt = $pdo->prepare('INSERT INTO guest_profiles (token_hash) VALUES (:hash) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id), last_seen_at = CURRENT_TIMESTAMP');
        $stmt->execute(['hash' => hash('sha256', $raw)]);
        return (int) $pdo->lastInsertId();
    }

    /**
     * PR D: expire the mm_guest cookie (after its profile row was
     * deleted), using the SAME attributes it was set with so the browser
     * reliably replaces it. Also clears the request-local copy so a later
     * ensure() in the same request cannot resurrect the old value.
     * @param array<string,mixed> $config
     */
    public static function forget(array $config = []): void
    {
        $secureConfig = $config['APP_COOKIE_SECURE'] ?? getenv('APP_COOKIE_SECURE');
        $secure = $secureConfig === '1' || $secureConfig === 1 || ($secureConfig === false && !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
        setcookie(self::COOKIE, '', [
            'expires' => 1,
            'path' => '/', 'secure' => $secure,
            'httponly' => true, 'samesite' => 'Lax',
        ]);
        unset($_COOKIE[self::COOKIE]);
    }
}
