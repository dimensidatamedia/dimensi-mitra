<?php

declare(strict_types=1);

use App\Core\Database;
use App\Routers\RouterManagementService;
use App\Sync\RouterInventoryReconciliationService;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

try {
    $app = require dirname(__DIR__) . '/bootstrap/app.php';
    $db = Database::connection($app['config']['database']);
    $service = new RouterInventoryReconciliationService($db, new RouterManagementService($db));
    $failed = 0;

    foreach ($service->listActiveRouterIds() as $routerId) {
        try {
            $summary = $service->reconcileRouter($routerId);
            fwrite(STDOUT, json_encode($summary, JSON_UNESCAPED_SLASHES) . PHP_EOL);
        } catch (Throwable $exception) {
            $failed++;
            fwrite(STDERR, 'Router #' . $routerId . ': ' . mb_substr($exception->getMessage(), 0, 300) . PHP_EOL);
        }
    }

    exit($failed > 0 ? 1 : 0);
} catch (Throwable $exception) {
    fwrite(STDERR, 'Inventory reconciliation failed: ' . mb_substr($exception->getMessage(), 0, 350) . PHP_EOL);
    exit(1);
}
