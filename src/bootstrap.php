<?php
declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '1');

$configPath = __DIR__ . '/../config/config.php';

if (!file_exists($configPath)) {
    throw new RuntimeException('Missing config/config.php. Copy config/config.sample.php first.');
}

$config = require $configPath;
$GLOBALS['config'] = $config;

date_default_timezone_set($config['app']['timezone'] ?? 'UTC');

spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'App\\')) {
        return;
    }

    $relativePath = str_replace('\\', '/', $class) . '.php';
    $fullPath = __DIR__ . '/' . $relativePath;

    if (file_exists($fullPath)) {
        require $fullPath;
    }
});

require __DIR__ . '/helpers.php';
