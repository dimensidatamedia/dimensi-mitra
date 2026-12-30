<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Security\SecretCipher;
use App\Vouchers\VoucherSecretCipher;

$tests = 0;
$assert = static function (bool $condition, string $message) use (&$tests): void {
    $tests++;
    if (!$condition) {
        throw new RuntimeException('Test failed: ' . $message);
    }
};

$_ENV['APP_KEY'] = str_repeat('test-key-', 8);
$secret = 'router-api-password-for-test';
$encrypted = SecretCipher::encrypt($secret);

$assert($encrypted !== $secret, 'ciphertext must differ from plaintext');
$assert(str_starts_with($encrypted, 'v1:'), 'ciphertext must include version marker');
$assert(SecretCipher::decrypt($encrypted) === $secret, 'AES-GCM round trip');

$tampered = substr($encrypted, 0, -2) . 'AA';
$rejected = false;
try {
    SecretCipher::decrypt($tampered);
} catch (RuntimeException) {
    $rejected = true;
}
$assert($rejected, 'tampered ciphertext must be rejected');

$voucherPassword = 'VOUCHER-SECRET-1234';
$voucherCiphertext = VoucherSecretCipher::encrypt($voucherPassword);
$assert($voucherCiphertext !== $voucherPassword, 'voucher password must be encrypted at rest');
$assert(VoucherSecretCipher::decrypt($voucherCiphertext) === $voucherPassword, 'voucher AES-GCM round trip');
$voucherTampered = substr($voucherCiphertext, 0, -2) . 'AA';
$voucherRejected = false;
try {
    VoucherSecretCipher::decrypt($voucherTampered);
} catch (RuntimeException) {
    $voucherRejected = true;
}
$assert($voucherRejected, 'tampered voucher ciphertext must be rejected');

$_ENV['APP_KEY'] = 'short';
$missingKeyRejected = false;
try {
    SecretCipher::encrypt('secret');
} catch (RuntimeException) {
    $missingKeyRejected = true;
}
$assert($missingKeyRejected, 'short APP_KEY must be rejected');

fwrite(STDOUT, "Passed {$tests} security checks.\n");
