<?php

declare(strict_types=1);

use App\\Security\\CsrfToken;

require dirname(__DIR__) . '/vendor/autoload.php';

if (session_status() !== PHP_SESSION_ACTIVE && !session_start()) {
    throw new RuntimeException('Cannot start session for CSRF tests.');
}

$_SESSION = [];

$token = CsrfToken::get();
if (strlen($token) !== 64 || !ctype_xdigit($token)) {
    throw new RuntimeException('CSRF token must be 32 bytes of cryptographically random hex.');
}
if (!CsrfToken::validate($token)) {
    throw new RuntimeException('Current CSRF token must validate.');
}
if (CsrfToken::validate(null) || CsrfToken::validate('') || CsrfToken::validate([]) || CsrfToken::validate(['token'])) {
    throw new RuntimeException('Missing, empty, and non-string CSRF input must fail closed.');
}
if (CsrfToken::validate(str_repeat('0', 64))) {
    throw new RuntimeException('Incorrect CSRF token must be rejected.');
}

$rotated = CsrfToken::rotate();
if ($rotated === $token || !CsrfToken::validate($rotated) || CsrfToken::validate($token)) {
    throw new RuntimeException('CSRF rotation must invalidate the previous token.');
}

$frontController = file_get_contents(dirname(__DIR__) . '/public/index.php');
if (!is_string($frontController)) {
    throw new RuntimeException('Cannot read front controller for CSRF route audit.');
}
$postBranches = preg_match_all("/if\\s*\\(\\$method\\s*===\\s*'POST'/", $frontController);
$csrfChecks = substr_count($frontController, 'CsrfToken::validate(');
if ($postBranches !== 19 || $csrfChecks !== $postBranches) {
    throw new RuntimeException('Every POST route branch must include an explicit CSRF validation.');
}

session_write_close();

fwrite(STDOUT, 'Passed CSRF token behavior and ' . $postBranches . ' POST-route coverage checks.' . PHP_EOL);
