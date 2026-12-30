<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Security\SecretCipher;
use App\Vouchers\VoucherSecretCipher;
use App\Billing\BillingService;
use App\Sync\RouterInventoryReconciliationService;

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

$sqlInventory = [
    ['id' => 1, 'username' => 'GOOD1', 'router_profile_name' => 'PAKET-A', 'router_comment' => 'dimensi-mitra|pkg=A|voucher=GOOD1', 'status' => 'active'],
    ['id' => 2, 'username' => 'MISSING1', 'router_profile_name' => 'PAKET-B', 'router_comment' => 'dimensi-mitra|pkg=B|voucher=MISSING1', 'status' => 'active'],
    ['id' => 3, 'username' => 'DISABLED1', 'router_profile_name' => 'PAKET-C', 'router_comment' => 'dimensi-mitra|pkg=C|voucher=DISABLED1', 'status' => 'disabled'],
];
$routerInventory = [
    ['username' => 'GOOD1', 'profile' => 'PAKET-A', 'comment' => 'dimensi-mitra|pkg=A|voucher=GOOD1', 'disabled' => 'false'],
    ['username' => 'UNKNOWN1', 'profile' => 'default', 'comment' => 'dimensi-mitra|external=1', 'disabled' => 'false'],
    ['username' => 'DUP1', 'profile' => 'PAKET-A', 'comment' => 'dimensi-mitra|pkg=A', 'disabled' => 'false'],
    ['username' => 'DUP1', 'profile' => 'PAKET-A', 'comment' => 'dimensi-mitra|pkg=A', 'disabled' => 'false'],
];
$inventoryAnomalies = RouterInventoryReconciliationService::compare($sqlInventory, $routerInventory);
$anomalyTypes = array_column($inventoryAnomalies, 'type');
$assert(in_array('sql_missing_on_router', $anomalyTypes, true), 'inventory detects SQL vouchers missing on router');
$assert(in_array('router_unknown_user', $anomalyTypes, true), 'inventory detects router-only DIMENSI MITRA users');
$assert(in_array('duplicate_router_username', $anomalyTypes, true), 'inventory detects duplicate router usernames');
$assert(!in_array('sql_missing_on_router', array_column(
    RouterInventoryReconciliationService::compare([$sqlInventory[2]], []), 'type'
), true), 'disabled SQL vouchers are not reported as missing active router users');
$assert(RouterInventoryReconciliationService::compare([$sqlInventory[0]], [$routerInventory[0]]) === [], 'matching SQL and RouterOS inventory produces no anomaly');

$billing = (new ReflectionClass(BillingService::class))->newInstanceWithoutConstructor();
$period = $billing->period('2026-12-05', 'ten_day');
$assert($period['start'] === '2026-12-01' && $period['end'] === '2026-12-10', 'first ten-day billing period');
$period = $billing->period('2026-12-20', 'ten_day');
$assert($period['start'] === '2026-12-11' && $period['end'] === '2026-12-20', 'second ten-day billing period');
$period = $billing->period('2026-12-31', 'ten_day');
$assert($period['start'] === '2026-12-21' && $period['end'] === '2026-12-31', 'last ten-day billing period');
$period = $billing->period('2026-02-14', 'monthly');
$assert($period['start'] === '2026-02-01' && $period['end'] === '2026-02-28', 'monthly period respects calendar month');

$invalidPeriodRejected = false;
try {
    $billing->period('2026-02-30', 'monthly');
} catch (RuntimeException) {
    $invalidPeriodRejected = true;
}
$assert($invalidPeriodRejected, 'invalid billing date must be rejected');

$moneyMethod = new ReflectionMethod(BillingService::class, 'money');
$assert($moneyMethod->invoke($billing, '000123456789.09') === '123456789.09', 'billing amount normalization is exact');
$assert($moneyMethod->invoke($billing, '0.09') === '0.09', 'single-digit cents retain their leading zero');
$assert($moneyMethod->invoke($billing, '1.5') === '1.50', 'single decimal digit is normalized as tenths');
$assert($moneyMethod->invoke($billing, '12.05') === '12.05', 'zero in the tens-of-cents position is preserved');
$assert($moneyMethod->invoke($billing, '999999999999.99') === '999999999999.99', 'maximum DECIMAL billing amount remains exact');
$invalidMoneyRejected = false;
try {
    $moneyMethod->invoke($billing, '12.345');
} catch (ReflectionException|RuntimeException) {
    $invalidMoneyRejected = true;
}
$assert($invalidMoneyRejected, 'billing amount with more than two decimals must be rejected');

fwrite(STDOUT, "Passed {$tests} security and billing checks.\n");
