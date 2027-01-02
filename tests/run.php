<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Security\SecretCipher;
use App\Billing\BillingService;
use App\Sync\RouterInventoryReconciliationService;
use App\Routers\RouterOsCompatibility;
use App\Routers\RouterOsApiClient;

$tests = 0;
$assert = static function (bool $condition, string $message) use (&$tests): void {
    $tests++;
    if (!$condition) {
        throw new RuntimeException('Test failed: ' . $message);
    }
};

$userServiceReflection = new ReflectionClass(\App\Users\UserManagementService::class);
$userCreateMethod = $userServiceReflection->getMethod('createAccount');
$userCreateMethod->setAccessible(true);
$userService = $userServiceReflection->newInstanceWithoutConstructor();
$shortPasswordRejected = false;
try {
    $userCreateMethod->invoke($userService, 'Test User', 'test@example.com', 'ShortPass1!', 'mitra', null, 1);
} catch (ReflectionException|RuntimeException) {
    $shortPasswordRejected = true;
}
$assert($shortPasswordRejected, 'account creation rejects passwords shorter than 12 characters before database access');

$redactedMetadata = \App\Security\AuditMetadataRedactor::redact([
    'apiKey' => 'api-secret',
    'privateKey' => 'private-secret',
    'accessToken' => 'access-token',
    'ordinary_label' => 'visible',
    'nested' => ['client-secret' => 'nested-secret', 'description' => 'safe'],
]);
$assert(
    $redactedMetadata['apiKey'] === '[REDACTED]'
        && $redactedMetadata['privateKey'] === '[REDACTED]'
        && $redactedMetadata['accessToken'] === '[REDACTED]'
        && $redactedMetadata['nested']['client-secret'] === '[REDACTED]',
    'audit metadata redaction covers camelCase, separator variants, and nested secret fields'
);
$assert(
    $redactedMetadata['ordinary_label'] === 'visible'
        && $redactedMetadata['nested']['description'] === 'safe',
    'audit metadata redaction preserves non-sensitive fields'
);
$auditLoggerSource = file_get_contents(dirname(__DIR__) . '/app/Security/AuditLogger.php');
$assert(
    is_string($auditLoggerSource)
        && str_contains($auditLoggerSource, 'AuditMetadataRedactor::redact($metadata)'),
    'audit metadata is redacted before it is serialized and persisted'
);


$frontControllerSource = file_get_contents(dirname(__DIR__) . '/public/index.php');
$assert(
    is_string($frontControllerSource)
        && !str_contains($frontControllerSource, "['resolution_note' => $note]")
        && str_contains($frontControllerSource, "'sync.anomaly_resolved'"),
    'free-form anomaly resolution notes are not duplicated into audit metadata'
);


$saleMoneyClass = new ReflectionClass(\App\Sales\FirstLoginSaleService::class);
$toSaleCents = $saleMoneyClass->getMethod('toCents');
$toSaleCents->setAccessible(true);
$formatSaleCents = $saleMoneyClass->getMethod('formatCents');
$formatSaleCents->setAccessible(true);
$assert($toSaleCents->invoke(null, '999999999999.99') === 99999999999999, 'sale money converts maximum DECIMAL amount to exact integer cents');
$assert($formatSaleCents->invoke(null, 1) === '0.01', 'sale margin preserves one cent exactly');
$assert($formatSaleCents->invoke(null, $toSaleCents->invoke(null, '999999999999.99') - $toSaleCents->invoke(null, '999999999999.98')) === '0.01', 'large sale values produce an exact one-cent margin');


$packageClass = new ReflectionClass(\App\Packages\PackageManagementService::class);
$packageValidator = $packageClass->getMethod('validate');
$packageValidator->setAccessible(true);
$packageService = $packageClass->newInstanceWithoutConstructor();
$packageInput = [
    'code' => 'PKG001',
    'name' => 'Paket Test',
    'validity_seconds' => 3600,
    'data_limit_bytes' => 1000000,
    'hpp_price' => '999999999999.99',
    'sell_price' => '999999999999.99',
];
$packageOutput = $packageValidator->invoke($packageService, $packageInput);
$assert($packageOutput['hpp_price'] === '999999999999.99', 'package price normalization preserves maximum DECIMAL cents');
$underpricedPackageRejected = false;
try {
    $packageValidator->invoke($packageService, array_merge($packageInput, ['sell_price' => '999999999999.98']));
} catch (RuntimeException) {
    $underpricedPackageRejected = true;
}
$assert($underpricedPackageRejected, 'package validation rejects a one-cent underpriced value at DECIMAL maximum');
$assert($packageValidator->invoke($packageService, array_merge($packageInput, ['hpp_price' => '0.99', 'sell_price' => '1.00']))['sell_price'] === '1.00', 'package price validation preserves ordinary cent values');

$legacyChallenge = '0123456789abcdef0123456789abcdef';
$expectedLegacyResponse = '00' . md5("\x00" . 'router-password' . hex2bin($legacyChallenge));
$assert(
    RouterOsCompatibility::legacyLoginResponse('router-password', $legacyChallenge) === $expectedLegacyResponse,
    'RouterOS legacy challenge response uses the v6 pre-6.43 algorithm'
);
$invalidChallengeRejected = false;
try {
    RouterOsCompatibility::legacyLoginResponse('router-password', 'not-hex');
} catch (RuntimeException) {
    $invalidChallengeRejected = true;
}
$assert($invalidChallengeRejected, 'invalid RouterOS legacy challenge is rejected');

$routerV6 = RouterOsCompatibility::parseVersion('6.49.18 (stable)');
$assert($routerV6 === ['major' => 6, 'minor' => 49, 'patch' => 18, 'family' => 'v6'], 'RouterOS 6 version parsing');
$routerV7 = RouterOsCompatibility::parseVersion('7.16.2 (stable)');
$assert($routerV7 === ['major' => 7, 'minor' => 16, 'patch' => 2, 'family' => 'v7'], 'RouterOS 7 version parsing');
$assert(RouterOsCompatibility::family('7.17.0 (long-term)') === 'v7', 'RouterOS v7 long-term channel classification');
$assert(RouterOsCompatibility::family('6.49.18') === 'v6', 'RouterOS v6 classification');
$assert(RouterOsCompatibility::family('5.26') === 'unsupported', 'unsupported RouterOS major version classification');
$assert(RouterOsCompatibility::family(null) === 'unknown', 'missing RouterOS version classification');
$assert(RouterOsCompatibility::uptimeSeconds('0s') === 0, 'zero tokenized uptime');
$assert(RouterOsCompatibility::uptimeSeconds('1w2d3h4m5s') === 788645, 'compound RouterOS uptime');
$assert(RouterOsCompatibility::uptimeSeconds('00:00:00') === 0, 'zero clock uptime');
$assert(RouterOsCompatibility::uptimeSeconds('1d02:03:04') === 93784, 'day and clock uptime');
$assert(RouterOsCompatibility::uptimeSeconds('2:05') === 125, 'minute and second uptime');
$assert(RouterOsCompatibility::uptimeSeconds('not-an-uptime') === null, 'invalid uptime is not treated as usage');
$assert(!RouterOsCompatibility::hasUsage('0s', 0, 0), 'zero uptime and counters do not trigger a first sale');
$assert(RouterOsCompatibility::hasUsage('0s', 1, 0), 'traffic counter triggers usage with zero uptime');
$assert(RouterOsCompatibility::hasUsage('1s', 0, 0), 'positive uptime triggers usage');
$assert(!RouterOsCompatibility::hasUsage('invalid', -1, 'not-a-counter'), 'invalid usage data does not create a false positive');

$routerManagement = new ReflectionClass(\App\Routers\RouterManagementService::class);
$addressValidator = $routerManagement->getMethod('isValidRouterAddress');
$addressValidator->setAccessible(true);
$routerManagementInstance = $routerManagement->newInstanceWithoutConstructor();
$assert($addressValidator->invoke($routerManagementInstance, 'remote.dimensi.net') === false, 'public router hostname is rejected to protect API credentials');
$assert($addressValidator->invoke($routerManagementInstance, '203.0.113.10') === false, 'public IPv4 endpoint is rejected');
$assert($addressValidator->invoke($routerManagementInstance, 'fd12:3456:789a::2') === true, 'private VPN IPv6 ULA address is accepted');
$assert($addressValidator->invoke($routerManagementInstance, '10.10.0.2') === true, 'private VPN IPv4 address remains accepted');
$assert($addressValidator->invoke($routerManagementInstance, '192.168.88.1') === true, 'private LAN IPv4 address remains accepted');

$socketUriMethod = new ReflectionMethod(RouterOsApiClient::class, 'socketUri');
$ipv4SocketClient = new RouterOsApiClient('10.10.0.2', 8728, false);
$ipv6SocketClient = new RouterOsApiClient('fd12:3456:789a::2', 8729, true);
$assert(
    $socketUriMethod->invoke($ipv4SocketClient) === 'tcp://10.10.0.2:8728',
    'RouterOS IPv4 socket URI preserves the standard host:port format'
);
$assert(
    $socketUriMethod->invoke($ipv6SocketClient) === 'tls://[fd12:3456:789a::2]:8729',
    'RouterOS IPv6 socket URI brackets the literal address before the port'
);
$assert($addressValidator->invoke($routerManagementInstance, '127.0.0.1') === false, 'loopback router address is rejected');
$assert($addressValidator->invoke($routerManagementInstance, 'localhost') === false, 'localhost router address is rejected');
$assert($addressValidator->invoke($routerManagementInstance, 'bad host name') === false, 'malformed router hostname is rejected');
$assert($addressValidator->invoke($routerManagementInstance, 'attacker.example') === false, 'unapproved public hostname is rejected');

$routerInputValidator = $routerManagement->getMethod('validate');
$routerInputValidator->setAccessible(true);
$validRouterInput = [
    'code' => 'RTR001',
    'name' => 'Router Test',
    'version' => 'v6',
    'address' => '10.10.0.2',
    'tls' => '0',
    'username' => 'api-user',
    'password' => 'test-password',
];
$acceptedPort = static function (array $input) use ($routerInputValidator, $routerManagementInstance): bool {
    try {
        $routerInputValidator->invoke($routerManagementInstance, $input);
        return true;
    } catch (Throwable) {
        return false;
    }
};
$assert(!$acceptedPort($validRouterInput + ['port' => '2101']), 'forwarded public NAT port 2101 is rejected');
$assert($acceptedPort($validRouterInput + ['port' => '8728']), 'standard API port 8728 is accepted');
$assert($acceptedPort(array_merge($validRouterInput, ['tls' => '1', 'port' => '8729'])), 'TLS API port 8729 is accepted');
$assert(!$acceptedPort(array_merge($validRouterInput, ['port' => '8728junk'])), 'malformed API port is rejected');
$assert(!$acceptedPort(array_merge($validRouterInput, ['port' => '9999'])), 'unsupported API port is rejected');
$assert(!$acceptedPort(array_merge($validRouterInput, ['tls' => '1', 'port' => '8728'])), 'plain API port cannot be used with TLS');
$assert(!$acceptedPort(array_merge($validRouterInput, ['tls' => '0', 'port' => '8729'])), 'TLS API port cannot be used without TLS');
$assert(!$acceptedPort(array_merge($validRouterInput, ['address' => 'remote.dimensi.net'])), 'public endpoint cannot be used for router credentials');
$routerServiceSource = file_get_contents(dirname(__DIR__) . '/app/Routers/RouterManagementService.php');
$assert(
    is_string($routerServiceSource)
        && str_contains($routerServiceSource, 'Endpoint router tersimpan tidak aman.')
        && preg_match('/public function connectionCredentials\\([\\s\\S]*?isValidRouterAddress\\(\\$address\\)/', $routerServiceSource) === 1,
    'legacy stored public router endpoints are rejected before credentials are decrypted'
);

$monitoringMethod = new ReflectionMethod(RouterOsApiClient::class, 'readMonitoringSnapshot');
$assert($monitoringMethod->isPublic(), 'read-only RouterOS monitoring snapshot is exposed');
$profileInventoryMethod = new ReflectionMethod(RouterOsApiClient::class, 'listHotspotProfiles');
$assert($profileInventoryMethod->isPublic(), 'RouterOS profile inventory is exposed as a read-only client operation');
$assert((new ReflectionMethod(RouterOsApiClient::class, 'listDimensiVoucherInventory'))->isPublic(), 'RouterOS voucher inventory read operation remains available');

$apiClient = (new ReflectionClass(RouterOsApiClient::class))->newInstanceWithoutConstructor();
$encodeLength = new ReflectionMethod(RouterOsApiClient::class, 'encodeLength');
$lengthCases = [
    0 => '00',
    127 => '7f',
    128 => '8080',
    16383 => 'bfff',
    16384 => 'c04000',
    2097151 => 'dfffff',
    2097152 => 'e0200000',
    268435455 => 'efffffff',
    268435456 => 'f010000000',
];
foreach ($lengthCases as $length => $expectedHex) {
    $assert(bin2hex($encodeLength->invoke($apiClient, $length)) === $expectedHex, 'RouterOS API length encoding boundary ' . $length);
}
$tooLargeLengthRejected = false;
try {
    $encodeLength->invoke($apiClient, 0x100000000);
} catch (ReflectionException|RuntimeException) {
    $tooLargeLengthRejected = true;
}
$assert($tooLargeLengthRejected, 'RouterOS API word length above uint32 is rejected');

$parseSentence = new ReflectionMethod(RouterOsApiClient::class, 'parseSentence');
$parsedApiRecord = $parseSentence->invoke($apiClient, [
    '!re', '=name=VOUCHER01', '=profile=PAKET-A', '=comment=dimensi-mitra|package=A', '=disabled=true',
]);
$assert(
    $parsedApiRecord === [
        '!type' => '!re',
        'name' => 'VOUCHER01',
        'profile' => 'PAKET-A',
        'comment' => 'dimensi-mitra|package=A',
        'disabled' => 'true',
    ],
    'RouterOS API sentence attributes are parsed without losing comment separators'
);
$trapMessage = new ReflectionMethod(RouterOsApiClient::class, 'trapMessage');
$assert(
    $trapMessage->invoke($apiClient, [['!type' => '!trap', 'message' => 'not enough permissions']]) === 'not enough permissions',
    'RouterOS API trap message is preserved for diagnostics'
);

$invalidLengthRejected = false;
try {
    $encodeLength->invoke($apiClient, -1);
} catch (ReflectionException|RuntimeException) {
    $invalidLengthRejected = true;
}
$assert($invalidLengthRejected, 'negative RouterOS API word length is rejected');

$clientConstants = new ReflectionClass(RouterOsApiClient::class);
$maxWordBytes = $clientConstants->getConstant('MAX_WORD_BYTES');
$maxSentenceBytes = $clientConstants->getConstant('MAX_SENTENCE_BYTES');
$maxSentenceWords = $clientConstants->getConstant('MAX_SENTENCE_WORDS');
$streamProperty = new ReflectionProperty(RouterOsApiClient::class, 'stream');
$readSentence = new ReflectionMethod(RouterOsApiClient::class, 'readSentence');
[$routerReadSocket, $routerWriteSocket] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
$streamProperty->setValue($apiClient, $routerReadSocket);
fwrite($routerWriteSocket, $encodeLength->invoke($apiClient, $maxWordBytes + 1));
$oversizedWordRejected = false;
try {
    $readSentence->invoke($apiClient);
} catch (ReflectionException|RuntimeException) {
    $oversizedWordRejected = true;
}
$assert($oversizedWordRejected, 'RouterOS response rejects an oversized word before allocating its payload');
fclose($routerReadSocket);
fclose($routerWriteSocket);
$streamProperty->setValue($apiClient, null);

// An empty RouterOS sentence carries no words, so the previous response byte
// and sentence counters did not advance. Reject it rather than looping forever.
[$emptyReadSocket, $emptyWriteSocket] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
$streamProperty->setValue($apiClient, $emptyReadSocket);
fwrite($emptyWriteSocket, "\x00");
$talkMethod = new ReflectionMethod(RouterOsApiClient::class, 'talk');
$emptySentenceRejected = false;
try {
    $talkMethod->invoke($apiClient, ['/system/resource/print']);
} catch (ReflectionException|RuntimeException) {
    $emptySentenceRejected = true;
}
$assert($emptySentenceRejected, 'RouterOS empty response sentences are rejected instead of bypassing reply limits');
fclose($emptyReadSocket);
fclose($emptyWriteSocket);
$streamProperty->setValue($apiClient, null);

$writeSentence = new ReflectionMethod(RouterOsApiClient::class, 'writeSentence');
$writeSentenceRejected = false;
try {
    $writeSentence->invoke($apiClient, [str_repeat('A', $maxWordBytes + 1)]);
} catch (ReflectionException|RuntimeException) {
    $writeSentenceRejected = true;
}
$assert($writeSentenceRejected, 'RouterOS request rejects an oversized word before writing it');
$tooManyWordsRejected = false;
try {
    $writeSentence->invoke($apiClient, array_fill(0, $maxSentenceWords + 1, 'x'));
} catch (ReflectionException|RuntimeException) {
    $tooManyWordsRejected = true;
}
$assert($tooManyWordsRejected, 'RouterOS request rejects sentences with too many words');
$assert($maxSentenceBytes >= $maxWordBytes, 'RouterOS sentence byte limit accommodates a maximum-sized word');



$_ENV['APP_KEY'] = str_repeat('test-key-', 8);
$_ENV['ROUTER_CREDENTIAL_ENCRYPTION_KEY'] = str_repeat('router-key-', 4);
$secret = 'router-api-password-for-test';

$legacyKey = hash_hmac('sha256', 'router-credential-encryption-v1', $_ENV['APP_KEY'], true);
$legacyIv = random_bytes(12);
$legacyTag = '';
$legacyCiphertext = openssl_encrypt(
    $secret,
    'aes-256-gcm',
    $legacyKey,
    OPENSSL_RAW_DATA,
    $legacyIv,
    $legacyTag,
    'DIMENSI-MITRA-ROUTER-CREDENTIALS',
    16
);
$legacyPayload = 'v1:' . base64_encode($legacyIv . $legacyTag . $legacyCiphertext);
$assert(SecretCipher::decrypt($legacyPayload) === $secret, 'legacy v1 ciphertext remains readable with the original APP_KEY');

$encrypted = SecretCipher::encrypt($secret);
$assert($encrypted !== $secret, 'ciphertext must differ from plaintext');
$assert(str_starts_with($encrypted, 'v2:'), 'new router ciphertext uses the dedicated v2 key version');
$assert(SecretCipher::decrypt($encrypted) === $secret, 'dedicated-key AES-GCM round trip');

$tampered = substr($encrypted, 0, -2) . 'AA';
$rejected = false;
try {
    SecretCipher::decrypt($tampered);
} catch (RuntimeException) {
    $rejected = true;
}
$assert($rejected, 'tampered router ciphertext must be rejected');

$originalAppKey = $_ENV['APP_KEY'];
$_ENV['APP_KEY'] = str_repeat('rotated-app-key-', 4);
$assert(SecretCipher::decrypt($encrypted) === $secret, 'v2 router credentials remain readable after APP_KEY rotation');
$legacyRejectedAfterRotation = false;
try {
    SecretCipher::decrypt($legacyPayload);
} catch (RuntimeException) {
    $legacyRejectedAfterRotation = true;
}
$assert($legacyRejectedAfterRotation, 'legacy v1 credentials require the original APP_KEY until re-encrypted');
$_ENV['APP_KEY'] = $originalAppKey;

$originalRouterKey = $_ENV['ROUTER_CREDENTIAL_ENCRYPTION_KEY'];
$_ENV['ROUTER_CREDENTIAL_ENCRYPTION_KEY_PREVIOUS'] = $originalRouterKey;
$_ENV['ROUTER_CREDENTIAL_ENCRYPTION_KEY'] = str_repeat('new-router-key-', 4);
$assert(SecretCipher::decrypt($encrypted) === $secret, 'previous dedicated key can decrypt v2 credentials during rotation');
$rotatedCiphertext = SecretCipher::encrypt($secret);
$assert(SecretCipher::decrypt($rotatedCiphertext) === $secret, 'new credentials use the replacement dedicated key');
unset($_ENV['ROUTER_CREDENTIAL_ENCRYPTION_KEY_PREVIOUS']);
$oldKeyRejectedAfterRotation = false;
try {
    SecretCipher::decrypt($encrypted);
} catch (RuntimeException) {
    $oldKeyRejectedAfterRotation = true;
}
$assert($oldKeyRejectedAfterRotation, 'old v2 ciphertext requires the previous key until migration completes');
$assert(SecretCipher::decrypt($rotatedCiphertext) === $secret, 're-keyed v2 credentials work after previous key removal');
$_ENV['ROUTER_CREDENTIAL_ENCRYPTION_KEY'] = $originalRouterKey;


$_ENV['ROUTER_CREDENTIAL_ENCRYPTION_KEY'] = '';
$missingRouterKeyRejected = false;
try {
    SecretCipher::encrypt('secret');
} catch (RuntimeException) {
    $missingRouterKeyRejected = true;
}
$assert($missingRouterKeyRejected, 'missing dedicated RouterOS key fails closed for new encryption');
$_ENV['ROUTER_CREDENTIAL_ENCRYPTION_KEY'] = $originalRouterKey;

$voucherServiceSource = file_get_contents(dirname(__DIR__) . '/app/Vouchers/VoucherManagementService.php');
$assert(
    is_string($voucherServiceSource)
        && !str_contains($voucherServiceSource, 'password_ciphertext')
        && !str_contains($voucherServiceSource, 'VoucherSecretCipher')
        && !str_contains($voucherServiceSource, ':password'),
    'voucher generation never persists generated passwords'
);


$_ENV['APP_KEY'] = 'short';
$missingKeyRejected = false;
try {
    SecretCipher::decrypt($legacyPayload);
} catch (RuntimeException) {
    $missingKeyRejected = true;
}
$assert($missingKeyRejected, 'short APP_KEY must be rejected for legacy v1 decryption');
$rotationCommand = file_get_contents(dirname(__DIR__) . '/bin/rotate-router-credential-key.php');
$assert(
    is_string($rotationCommand)
        && str_contains($rotationCommand, "PHP_SAPI !== 'cli'")
        && str_contains($rotationCommand, "'--apply'")
        && str_contains($rotationCommand, 'GET_LOCK')
        && str_contains($rotationCommand, 'FOR UPDATE')
        && str_contains($rotationCommand, 'SecretCipher::decrypt($payload)')
        && str_contains($rotationCommand, 'SecretCipher::encrypt($plaintext)')
        && str_contains($rotationCommand, 'ROUTER_CREDENTIAL_ENCRYPTION_KEY_PREVIOUS')
        && str_contains($rotationCommand, '$rekeyCount++')
        && str_contains($rotationCommand, '$db->beginTransaction()')
        && str_contains($rotationCommand, '$db->rollBack()')
        && str_contains($rotationCommand, '$db->commit()'),
    'RouterOS key rotation command is CLI-only, validates credentials, and applies updates transactionally'
);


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


$frontController = file_get_contents(dirname(__DIR__) . '/public/index.php');
$assert(is_string($frontController), 'front controller source is readable for route regression checks');
$assert(
    substr_count($frontController, "if (\$method === 'GET' && \$path === '/vouchers')") === 1,
    'only one voucher GET route is registered'
);
$assert(
    substr_count($frontController, "if (\$method === 'POST' && \$path === '/vouchers')") === 1,
    'only one voucher POST route is registered'
);
$voucherStart = strpos($frontController, "if (\$method === 'GET' && \$path === '/vouchers')");
$salesStart = strpos($frontController, "if (\$method === 'GET' && \$path === '/sales')", $voucherStart ?: 0);
$voucherRoutes = $voucherStart !== false && $salesStart !== false
    ? substr($frontController, $voucherStart, $salesStart - $voucherStart)
    : '';
$assert(
    str_contains($voucherRoutes, 'listMappingsForUser((int) $actor[\'id\'])')
        && str_contains($voucherRoutes, 'listRecent(100, (int) $actor[\'id\'])'),
    'voucher listing and mappings are scoped to the authenticated user'
);
$assert(
    str_contains($frontController, 'Revalidate account state on every request')
        && str_contains($frontController, 'SessionManager::destroy();'),
    'inactive or deleted accounts have existing sessions invalidated'
);

$authSource = file_get_contents(dirname(__DIR__) . '/app/Security/AuthService.php');
$assert(is_string($authSource), 'authentication service source is readable for timing regression checks');
$assert(
    str_contains($authSource, 'private const DUMMY_PASSWORD_HASH =')
        && str_contains($authSource, 'PasswordHasher::verify($password, $hashToVerify)')
        && str_contains($authSource, '$valid = $activeUser && $passwordValid;'),
    'login performs password verification with a dummy Argon2id hash for missing or inactive accounts'
);
$authClass = new ReflectionClass(\App\Security\AuthService::class);
$dummyHash = $authClass->getReflectionConstant('DUMMY_PASSWORD_HASH')->getValue();
$assert(
    password_get_info($dummyHash)['algoName'] === 'argon2id',
    'login timing fallback uses an Argon2id dummy hash'
);
$assert(
    str_contains($authSource, 'strlen($password) > 200')
        && str_contains($authSource, '$this->throttle?->record($email, $ip, false)'),
    'oversized login passwords are rejected and counted without running Argon2id verification'
);


$sessionManagerClass = new ReflectionClass(\App\Security\SessionManager::class);
$sessionExpiry = $sessionManagerClass->getMethod('isExpired');
$sessionExpiry->setAccessible(true);
$now = 1_800_000_000;
$assert($sessionExpiry->invoke(null, $now, $now - 3600, $now - 1799) === false, 'session remains valid just before the 30-minute idle limit');
$assert($sessionExpiry->invoke(null, $now, $now - 3600, $now - 1800) === true, 'session expires at the 30-minute idle limit');
$assert($sessionExpiry->invoke(null, $now, $now - 43200, $now - 10) === true, 'session expires at the 12-hour absolute limit despite recent activity');
$assert($sessionExpiry->invoke(null, $now, null, null) === true, 'sessions without lifetime metadata are rejected');
$assert($sessionExpiry->invoke(null, $now, $now + 1, $now + 1) === true, 'future-dated session lifetime metadata is rejected');
$assert($sessionExpiry->invoke(null, $now, $now - 100, $now - 101) === true, 'inconsistent session activity timestamps are rejected');
$sessionSource = file_get_contents(dirname(__DIR__) . '/app/Security/SessionManager.php');
$assert(
    is_string($sessionSource)
        && str_contains($sessionSource, "self::configureIni('session.use_strict_mode', '1')")
        && str_contains($sessionSource, "self::configureIni('session.use_trans_sid', '0')")
        && str_contains($sessionSource, "'httponly' => true")
        && str_contains($sessionSource, "'samesite' => 'Lax'")
        && str_contains($sessionSource, 'auth_user')
        && str_contains($sessionSource, 'self::configureIni(')
        && str_contains($sessionSource, 'ini_get($name) !== $value')
        && str_contains($sessionSource, 'session_set_cookie_params([')
        && str_contains($sessionSource, 'if (!session_start())'),
    'session security settings and cookie parameters are verified, and session startup fails closed if configuration fails'
);
$assert(
    substr_count($frontController, 'SessionManager::enforceLifetime($secureCookie);') === 2,
    'session lifetime is enforced on initial and replacement sessions'
);
$assert(
    str_contains($sessionSource, 'session_regenerate_id(true)')
        && str_contains($sessionSource, 'CREATED_AT_KEY')
        && str_contains($sessionSource, 'LAST_ACTIVITY_KEY'),
    'authentication regenerates the session ID and resets lifetime metadata'
);



// Route-to-permission catalog regression: every permission referenced by the
// front controller must be declared by an ordered database migration.
$migrationFiles = glob(dirname(__DIR__) . '/database/migrations/*.sql') ?: [];
$permissionCatalog = [];
$mitraPermissionGrants = [];
foreach ($migrationFiles as $migrationFile) {
    $migrationSql = file_get_contents($migrationFile);
    if (!is_string($migrationSql)) {
        throw new RuntimeException('Cannot read permission migration: ' . basename($migrationFile));
    }
    if (preg_match_all("/\\(\\s*'[^']*'\\s*,\\s*'([a-z][a-z0-9_.]+)'\\s*,\\s*'[^']*'\\s*,/i", $migrationSql, $permissionMatches)) {
        foreach ($permissionMatches[1] as $permissionSlug) {
            $permissionCatalog[$permissionSlug] = true;
        }
    }
    if (preg_match_all("/p\\.slug\\s*=\\s*'([^']+)'\\s*\\n?\\s*WHERE\\s+r\\.slug\\s*=\\s*'mitra'/i", $migrationSql, $singleGrantMatches)) {
        foreach ($singleGrantMatches[1] as $permissionSlug) {
            $mitraPermissionGrants[$permissionSlug] = true;
        }
    }
    if (preg_match_all("/p\\.slug\\s+IN\\s*\\(([^)]*)\\)[\\s\\S]*?WHERE\\s+r\\.slug\\s*=\\s*'mitra'/i", $migrationSql, $groupGrantMatches)) {
        foreach ($groupGrantMatches[1] as $grantList) {
            if (preg_match_all("/'([^']+)'/", $grantList, $grantMatches)) {
                foreach ($grantMatches[1] as $permissionSlug) {
                    $mitraPermissionGrants[$permissionSlug] = true;
                }
            }
        }
    }
}
preg_match_all('/requirePermission\(\$gate,\s*\'([^\']+)\'/', $frontController, $routePermissionMatches);
$routePermissions = array_values(array_unique($routePermissionMatches[1] ?? []));
$missingRoutePermissions = array_values(array_filter(
    $routePermissions,
    static fn (string $permission): bool => !isset($permissionCatalog[$permission])
));
$assert($routePermissions !== [] && $missingRoutePermissions === [], 'every route permission is declared in a database migration');
$allowedMitraPermissions = ['dashboard.view', 'sales.view', 'routers.view', 'vouchers.manage', 'invoices.view', 'reports.view'];
$unexpectedMitraPermissions = array_values(array_diff(array_keys($mitraPermissionGrants), $allowedMitraPermissions));
$assert($unexpectedMitraPermissions === [], 'Mitra role migrations grant only the explicitly approved tenant-facing permissions');

// Route authorization must remain usable by the Superadmin role after later
// migrations introduce permissions beyond the initial seed catalog.
sort($migrationFiles, SORT_STRING);
$superadminPermissionGrants = [];
$knownPermissions = [];
foreach ($migrationFiles as $migrationFile) {
    $migrationSql = file_get_contents($migrationFile);
    if (!is_string($migrationSql)) {
        throw new RuntimeException('Cannot read permission migration: ' . basename($migrationFile));
    }

    if (preg_match_all("/\\(\\s*'[^']*'\\s*,\\s*'([a-z][a-z0-9_.]+)'\\s*,\\s*'[^']*'\\s*,/i", $migrationSql, $knownPermissionMatches)) {
        foreach ($knownPermissionMatches[1] as $permissionSlug) {
            $knownPermissions[$permissionSlug] = true;
        }
    }

    $statements = preg_split('/;\\s*(?:\\R|$)/', $migrationSql) ?: [];
    foreach ($statements as $statement) {
        if (stripos($statement, 'INSERT IGNORE INTO role_permissions') === false
            || !preg_match("/r\\.slug\\s*=\\s*'superadmin'/i", $statement)) {
            continue;
        }

        if (preg_match('/CROSS JOIN\\s+permissions\\s+p/i', $statement)) {
            foreach (array_keys($knownPermissions) as $permissionSlug) {
                $superadminPermissionGrants[$permissionSlug] = true;
            }
            continue;
        }

        if (preg_match_all("/p\\.slug\\s*=\\s*'([^']+)'/i", $statement, $singleMatches)) {
            foreach ($singleMatches[1] as $permissionSlug) {
                $superadminPermissionGrants[$permissionSlug] = true;
            }
        }
        if (preg_match_all('/p\\.slug\\s+IN\\s*\\(([^)]*)\\)/i', $statement, $listMatches)) {
            foreach ($listMatches[1] as $grantList) {
                if (preg_match_all("/'([^']+)'/", $grantList, $grantMatches)) {
                    foreach ($grantMatches[1] as $permissionSlug) {
                        $superadminPermissionGrants[$permissionSlug] = true;
                    }
                }
            }
        }
    }
}
$missingSuperadminRoutePermissions = array_values(array_filter(
    $routePermissions,
    static fn (string $permission): bool => !isset($superadminPermissionGrants[$permission])
));
$assert(
    $missingSuperadminRoutePermissions === [],
    'every permission required by a route is granted to the Superadmin role'
);


$passwordChangeSource = file_get_contents(dirname(__DIR__) . '/app/Security/PasswordChangeService.php');
$assert(
    is_string($passwordChangeSource)
        && str_contains($passwordChangeSource, 'PasswordHasher::verify($currentPassword, $currentHash)')
        && str_contains($passwordChangeSource, 'strlen($newPassword) < 12')
        && str_contains($passwordChangeSource, "WHERE id = :id AND password_hash = :current_hash")
        && str_contains($passwordChangeSource, 'SessionManager::regenerateAfterAuthentication()')
        && str_contains($passwordChangeSource, "auth.password_changed"),
    'password change verifies the current password, enforces length, uses compare-and-swap, rotates the session, and audits the event'
);
$assert(
    str_contains($frontController, 'password_fingerprint')
        && str_contains($frontController, "path === '/account/security'"),
    'password hash changes invalidate other authenticated sessions and expose a protected self-service route'
);

$monitoringSource = file_get_contents(dirname(__DIR__) . '/app/Monitoring/MonitoringService.php');
$assert(
    is_string($monitoringSource)
        && str_contains($monitoringSource, 'INTERVAL 30 DAY')
        && str_contains($monitoringSource, 'ORDER BY checked_at ASC')
        && str_contains($monitoringSource, 'LIMIT 500'),
    'monitoring history is retained for 30 days and pruned in bounded batches'
);

fwrite(STDOUT, "Passed {$tests} security, billing, and access-control checks.\n");
