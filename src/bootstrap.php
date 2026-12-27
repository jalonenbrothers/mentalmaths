<?php
declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    $prefix = 'App\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = __DIR__ . '/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

// Deployment config can be a local, ignored file outside the public document root.
$config = [];
$configPath = getenv('APP_CONFIG_FILE') ?: dirname(__DIR__) . '/config.local.php';
if (is_file($configPath)) {
    $loaded = require $configPath;
    if (!is_array($loaded)) {
        throw new RuntimeException('Local configuration file must return an array.');
    }
    $config = $loaded;
}
return $config;
