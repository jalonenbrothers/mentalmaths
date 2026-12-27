<?php
declare(strict_types=1);

namespace App\Infrastructure;

use PDO;

final class Database
{
    /** @param array<string,mixed> $config */
    public static function connect(array $config = []): PDO
    {
        $get = static fn (string $name, string $fallback = ''): string => (string) ($config[$name] ?? getenv($name) ?: $fallback);
        $host = $get('DB_HOST', 'db');
        $port = $get('DB_PORT', '3306');
        $name = $get('DB_NAME', 'mental_maths');
        return new PDO(
            "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",
            $get('DB_USER', 'maths_app'),
            $get('DB_PASSWORD'),
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                // rowCount() must report MATCHED rows, not CHANGED rows:
                // an UPDATE that sets identical values (e.g. a wrong answer:
                // correct_count + 0, status already 'active') affects 0 rows
                // by default, which the repository would misread as a lost
                // session and roll back a perfectly valid answer.
                PDO::MYSQL_ATTR_FOUND_ROWS => true,
            ]
        );
    }
}
