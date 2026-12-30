<?php

declare(strict_types=1);

return [
    'name' => $_ENV['APP_NAME'] ?? 'DIMENSI MITRA',
    'env' => $_ENV['APP_ENV'] ?? 'production',
    'debug' => filter_var($_ENV['APP_DEBUG'] ?? false, FILTER_VALIDATE_BOOL),
    'url' => rtrim((string) ($_ENV['APP_URL'] ?? ''), '/'),
    'timezone' => $_ENV['APP_TIMEZONE'] ?? 'Asia/Jakarta',
    'key' => $_ENV['APP_KEY'] ?? '',
];
