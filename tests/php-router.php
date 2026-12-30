<?php

declare(strict_types=1);

$publicRoot = realpath(dirname(__DIR__) . '/public');
$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$requestedFile = $publicRoot === false ? false : realpath($publicRoot . $requestPath);

if (
    $publicRoot !== false
    && $requestedFile !== false
    && str_starts_with($requestedFile, $publicRoot . DIRECTORY_SEPARATOR)
    && is_file($requestedFile)
) {
    return false;
}

require dirname(__DIR__) . '/public/index.php';
