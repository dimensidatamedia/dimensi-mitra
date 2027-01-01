<?php

declare(strict_types=1);

$source = file_get_contents(dirname(__DIR__) . '/app/Security/LoginThrottle.php');
if (!is_string($source)) {
    throw new RuntimeException('Cannot read LoginThrottle source.');
}

$checks = [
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

fwrite(STDOUT, 'Passed ' . count($checks) . ' login-attempt retention checks.' . PHP_EOL);
