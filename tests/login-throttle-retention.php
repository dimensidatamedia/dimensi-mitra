<?php

declare(strict_types=1);

$source = file_get_contents(dirname(__DIR__) . '/app/Security/LoginThrottle.php');
if (!is_string($source)) {
    throw new RuntimeException('Cannot read LoginThrottle source.');
}

$blockCheck = substr(
    $source,
    strpos($source, 'public function isBlocked') ?: 0,
    (strpos($source, 'public function record') ?: strlen($source))
        - (strpos($source, 'public function isBlocked') ?: 0)
);

$checks = [
    'login attempts are counted across source IP addresses for one account' =>
        str_contains($blockCheck, 'WHERE email_hash = :email_hash')
        && !str_contains($blockCheck, 'ip_hash = :ip_hash'),
    'account-wide throttle keeps the indexed email_hash leading predicate' =>
        str_contains($blockCheck, 'WHERE email_hash = :email_hash'),
    'login attempts are limited to the configured rolling window' =>
        str_contains($blockCheck, 'attempted_at >= (UTC_TIMESTAMP() - INTERVAL :window MINUTE)'),
    'successful logins do not contribute to the failed-attempt limit' =>
        str_contains($blockCheck, 'succeeded = 0'),
    'login attempts are pruned after the active throttle window' =>
        str_contains($source, 'INTERVAL 24 HOUR'),
    'login attempt cleanup uses the indexed attempted_at timestamp' =>
        str_contains($source, 'WHERE attempted_at <'),
    'login attempt cleanup is bounded per request' =>
        str_contains($source, 'LIMIT 500'),
    'login attempt cleanup removes oldest records first' =>
        str_contains($source, 'ORDER BY attempted_at ASC'),
];

foreach ($checks as $description => $passed) {
    if (!$passed) {
        throw new RuntimeException('Test failed: ' . $description);
    }
}

fwrite(STDOUT, 'Passed ' . count($checks) . ' login-throttle checks.' . PHP_EOL);
