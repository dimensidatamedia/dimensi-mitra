<?php

declare(strict_types=1);

/**
 * PHP-FPM direct-execution guard for the public_html deployment layout.
 * CLI tools are intentionally unaffected.
 */
if (PHP_SAPI !== 'cli') {
    $entry = realpath(__DIR__ . '/index.php');
    $requested = realpath($_SERVER['SCRIPT_FILENAME'] ?? '');

    if ($entry === false || $requested !== $entry) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        exit('Not Found');
    }
}
