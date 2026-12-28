<?php
declare(strict_types=1);

namespace App\Tests\Integration;

use PDO;

/** Small schema helpers for integration tests (seed rows, cleanup). */
final class TestSchema
{
    /** Create an isolated guest profile and return its id. */
    public static function newProfile(PDO $pdo): int
    {
        $stmt = $pdo->prepare('INSERT INTO guest_profiles (token_hash) VALUES (?)');
        $stmt->execute([hash('sha256', bin2hex(random_bytes(32)) . microtime(true))]);
        return (int) $pdo->lastInsertId();
    }

    /** Remove a profile and (via cascade) all of its rounds and attempts. */
    public static function cleanupProfile(PDO $pdo, int $profileId): void
    {
        $stmt = $pdo->prepare('DELETE FROM guest_profiles WHERE id = ?');
        $stmt->execute([$profileId]);
    }
}
