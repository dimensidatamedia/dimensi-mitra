<?php

declare(strict_types=1);

use App\Core\Database;
use App\Routers\RouterConnectionService;
use App\Routers\RouterManagementService;
use App\Sales\FirstLoginSaleSyncService;
use App\Sync\SyncCenterService;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

$options = getopt('', ['enqueue', 'max::']);
$maxItems = isset($options['max']) ? max(1, min(5000, (int) $options['max'])) : 1000;

try {
    $app = require dirname(__DIR__) . '/bootstrap/app.php';
    $db = Database::connection($app['config']['database']);
    $routerManagement = new RouterManagementService($db);
    $center = new SyncCenterService(
        $db,
        new RouterConnectionService($db, $routerManagement),
        new FirstLoginSaleSyncService($db, $routerManagement)
    );

    $recovered = $center->recoverStaleItems(15);
    if ($recovered > 0) fwrite(STDOUT, 'Recovered stale router items: ' . $recovered . PHP_EOL);

    if (isset($options['enqueue'])) {
        $jobId = $center->enqueueRouterSync(null);
        fwrite(STDOUT, 'Queued Sync Center job #' . $jobId . PHP_EOL);
    }

    $processed = 0;
    while ($processed < $maxItems && $center->processNext()) {
        $processed++;
    }

    fwrite(STDOUT, 'Processed router items: ' . $processed . PHP_EOL);
    exit(0);
} catch (Throwable $exception) {
    fwrite(STDERR, 'Sync Center worker failed: ' . mb_substr($exception->getMessage(), 0, 300) . PHP_EOL);
    exit(1);
}
