<?php

declare(strict_types=1);

$source = file_get_contents(dirname(__DIR__) . '/app/Sync/SyncCenterService.php');
if (!is_string($source)) {
    throw new RuntimeException('Cannot read SyncCenterService source.');
}

$recoveryStart = strpos($source, 'public function recoverStaleItems');
$recoveryEnd = strpos($source, 'public function listRecent', $recoveryStart ?: 0);
$recovery = $recoveryStart !== false && $recoveryEnd !== false
    ? substr($source, $recoveryStart, $recoveryEnd - $recoveryStart)
    : '';

$processStart = strpos($source, 'public function processNext');
$processEnd = strpos($source, 'private function acquireRouterLock', $processStart ?: 0);
$process = $processStart !== false && $processEnd !== false
    ? substr($source, $processStart, $processEnd - $processStart)
    : '';

$checks = [
    'stale recovery selects a bounded candidate batch' =>
        str_contains($recovery, 'ORDER BY started_at, id LIMIT 500'),
    'recovery obtains the router lock before changing a stale item' =>
        strpos($recovery, '$this->acquireRouterLock($routerId)')
            < strpos($recovery, 'UPDATE sync_job_items'),
    'recovery only resets the exact still-running stale item' =>
        str_contains($recovery, 'WHERE id = :id AND router_id = :router')
        && str_contains($recovery, "AND status = 'running'"),
    'recovery releases each acquired router lock even on errors' =>
        str_contains($recovery, 'finally')
        && str_contains($recovery, '$this->releaseRouterLock($routerId)'),
    'workers acquire a router lock before external router operations' =>
        strpos($process, '$this->acquireRouterLock($routerId)')
            < strpos($process, '$this->connections->test($routerId)'),
    'workers return an item to the queue if another worker owns its router lock' =>
        str_contains($process, "SET status = 'queued', started_at = NULL")
        && str_contains($process, 'Router sedang diproses worker lain'),
    'workers release router locks in a finally block' =>
        str_contains($process, 'finally')
        && str_contains($process, '$this->releaseRouterLock($routerId)'),
    'router locks use non-blocking MariaDB advisory lock acquisition' =>
        str_contains($source, 'SELECT GET_LOCK(:lock_name, 0)'),
    'router locks are explicitly released on the same database connection' =>
        str_contains($source, 'SELECT RELEASE_LOCK(:lock_name)'),
    'lock identity is stable per router across workers and recovery' =>
        substr_count($source, "'dm_sync_router_' . " . '$routerId') === 2,
];

foreach ($checks as $description => $passed) {
    if (!$passed) {
        throw new RuntimeException('Test failed: ' . $description);
    }
}

fwrite(STDOUT, 'Passed ' . count($checks) . ' Sync Center worker-lock checks.' . PHP_EOL);
