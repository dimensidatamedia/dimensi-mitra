<?php

declare(strict_types=1);

use App\Core\Database;

try {
    $app = require dirname(__DIR__) . '/bootstrap/app.php';
} catch (Throwable $exception) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'Application configuration error.']);
    exit;
}

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
header('Content-Type: application/json; charset=utf-8');

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

if ($method === 'GET' && $path === '/health') {
    echo json_encode([
        'application' => $app['config']['app']['name'],
        'status' => 'ok',
        'environment' => $app['config']['app']['env'],
    ], JSON_UNESCAPED_SLASHES);
    exit;
}

if ($method === 'GET' && $path === '/') {
    echo json_encode([
        'application' => $app['config']['app']['name'],
        'status' => 'initialized',
        'message' => 'DIMENSI MITRA application foundation',
    ], JSON_UNESCAPED_SLASHES);
    exit;
}

http_response_code(404);
echo json_encode(['error' => 'Not found.'], JSON_UNESCAPED_SLASHES);
