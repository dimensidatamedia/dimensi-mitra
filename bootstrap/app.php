<?php

declare(strict_types=1);

use Dotenv\Dotenv;

require_once dirname(__DIR__) . '/vendor/autoload.php';

$root = dirname(__DIR__);

if (is_file($root . '/.env')) {
    Dotenv::createImmutable($root)->safeLoad();
}

$appConfig = require $root . '/config/app.php';
date_default_timezone_set($appConfig['timezone']);

if ($appConfig['key'] === '') {
    throw new RuntimeException('APP_KEY is not configured.');
}

return [
    'root' => $root,
    'config' => [
        'app' => $appConfig,
        'database' => require $root . '/config/database.php',
    ],
];
