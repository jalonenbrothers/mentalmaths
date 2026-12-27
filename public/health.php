<?php
declare(strict_types=1);

use App\Infrastructure\Database;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$appRoot = getenv('MM_APP_ROOT') ?: dirname(__DIR__);
try {
    $config = require $appRoot . '/src/bootstrap.php';
    $pdo = Database::connect($config);
    $pdo->query('SELECT 1')->fetchColumn();
    http_response_code(200);
    echo '{"status":"ok"}';
} catch (Throwable $e) {
    error_log('Mental Maths health error: ' . $e->getMessage());
    http_response_code(503);
    echo '{"status":"unavailable"}';
}
