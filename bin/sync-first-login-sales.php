<?php

declare(strict_types=1);

use App\\Core\\Database;
use App\\Routers\\RouterManagementService;
use App\\Sales\\FirstLoginSaleSyncService;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

try {
    $app = require dirname(__DIR__) . '/bootstrap/app.php';
    $db = Database::connection($app['config']['database']);
    $routers = $db->query(
        "SELECT id FROM routers WHERE status = 'active' AND deleted_at IS NULL ORDER BY id"
    )->fetchAll(PDO::FETCH_COLUMN);
    $sync = new FirstLoginSaleSyncService($db, new RouterManagementService($db));

    $summary = ['routers' => 0, 'observed' => 0, 'created' => 0, 'already_recorded' => 0, 'failed' => 0];
    foreach ($routers as $routerId) {
        $routerId = (int) $routerId;
        $lock = $db->prepare("SELECT GET_LOCK(:lock_name, 0)");
        $lock->execute(['lock_name' => 'dimensi-first-login-sale-' . $routerId]);
        if ((int) $lock->fetchColumn() !== 1) continue;

        try {
            $result = $sync->syncRouter($routerId);
            $summary['routers']++;
            $summary['observed'] += $result['observed'];
            $summary['created'] += $result['created'];
            $summary['already_recorded'] += $result['already_recorded'];
            $summary['failed'] += count($result['errors']);
            foreach ($result['errors'] as $error) {
                fwrite(STDERR, 'Router ' . $routerId . ', voucher ' . $error['username'] . ': reconciliation failed.' . PHP_EOL);
            }
        } catch (Throwable) {
            $summary['failed']++;
            fwrite(STDERR, 'Router ' . $routerId . ': synchronization failed.' . PHP_EOL);
        } finally {
            $release = $db->prepare("SELECT RELEASE_LOCK(:lock_name)");
            $release->execute(['lock_name' => 'dimensi-first-login-sale-' . $routerId]);
        }
    }

    fwrite(STDOUT, json_encode($summary, JSON_UNESCAPED_SLASHES) . PHP_EOL);
    exit($summary['failed'] > 0 ? 2 : 0);
} catch (Throwable) {
    fwrite(STDERR, "First-login sales worker failed. Check application logs." . PHP_EOL);
    exit(1);
}
