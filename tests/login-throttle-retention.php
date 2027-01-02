<?php

declare(strict_types=1);

$authSource = file_get_contents(dirname(__DIR__) . '/app/Security/AuthService.php');
if (!is_string($authSource)
    || !str_contains($authSource, 'strlen($password) > 200')
    || !str_contains($authSource, '$this->throttle?->record($email, $ip, false)')) {
    throw new RuntimeException('Oversized login passwords must be rejected and counted without expensive password verification.');
}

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
        && str_contains($blockCheck, 'WHERE ip_hash = :ip_hash'),
    'account-wide throttle keeps the indexed email_hash leading predicate' =>
        str_contains($blockCheck, 'WHERE email_hash = :email_hash'),
    'source IP throttle caps failures across many account names' =>
        str_contains($blockCheck, 'WHERE ip_hash = :ip_hash')
        && str_contains($source, 'maxIpAttempts = 40'),
    'IP throttle uses a dedicated leading database index' =>
        str_contains((string) file_get_contents(dirname(__DIR__) . '/database/migrations/202701020001_add_login_attempt_ip_index.sql'), 'idx_login_attempts_ip_window'),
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
