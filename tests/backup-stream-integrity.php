<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use App\\Backups\\EncryptedDatabaseBackupService;

$tests = 0;
$assert = static function (bool $condition, string $message) use (&$tests): void {
    $tests++;
    if (!$condition) {
        throw new RuntimeException('Test failed: ' . $message);
    }
};
$expectFailure = static function (callable $operation, string $message) use ($assert): void {
    try {
        $operation();
    } catch (RuntimeException) {
        $assert(true, $message);
        return;
    }
    $assert(false, $message);
};

$serviceClass = new ReflectionClass(EncryptedDatabaseBackupService::class);
$service = $serviceClass->newInstanceWithoutConstructor();
$secret = str_repeat('backup-test-secret-', 3);
$secretProperty = $serviceClass->getProperty('encryptionSecret');
$secretProperty->setValue($service, $secret);
$decrypt = $serviceClass->getMethod('decryptToSql');
$decrypt->setAccessible(true);

$salt = random_bytes(16);
$key = hash_hkdf('sha256', $secret, 32, 'DIMENSI-MITRA-BACKUP-v1', $salt);
$plain = "-- authenticated backup test\\n";
$iv = random_bytes(12);
$tag = '';
$cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, pack('N', 0), 16);
if ($cipher === false) {
    throw new RuntimeException('Cannot construct encrypted backup test fixture.');
}
$chunk = pack('N', strlen($cipher)) . $iv . $tag . $cipher;
$terminator = pack('N', 0);
$validBackup = 'DMBK1' . $salt . $chunk . $terminator;

$directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dm-backup-test-' . bin2hex(random_bytes(6));
if (!mkdir($directory, 0700)) {
    throw new RuntimeException('Cannot create backup test directory.');
}
$backupPath = $directory . '/input.dmbak';
$sqlPath = $directory . '/output.sql';

$runDecrypt = static function (string $backup) use ($backupPath, $sqlPath, $decrypt, $service): void {
    file_put_contents($backupPath, $backup);
    file_put_contents($sqlPath, '');
    $decrypt->invoke($service, $backupPath, $sqlPath);
};

try {
    $runDecrypt($validBackup);
    $assert(file_get_contents($sqlPath) === $plain, 'valid authenticated backup decrypts exactly');

    $expectFailure(
        static fn() => $runDecrypt($validBackup . 'X'),
        'restore rejects bytes appended after the terminator'
    );
    $expectFailure(
        static fn() => $runDecrypt(substr($validBackup, 0, -5) . $terminator),
        'restore rejects a truncated encrypted chunk'
    );
    $expectFailure(
        static fn() => $runDecrypt(substr($validBackup, 0, -4)),
        'restore rejects a missing terminator'
    );
    $expectFailure(
        static fn() => $runDecrypt('DMBK1' . $salt . pack('N', 65537)),
        'restore rejects an oversized chunk before reading its body'
    );
    $tampered = $validBackup;
    $tampered[strlen('DMBK1') + 16 + 4 + 12 + 16] = chr(ord($tampered[strlen('DMBK1') + 16 + 4 + 12 + 16]) ^ 1);
    $expectFailure(
        static fn() => $runDecrypt($tampered),
        'restore rejects a chunk with a failed authentication tag'
    );
    $expectFailure(
        static fn() => $runDecrypt('DMBK1' . $salt . $terminator),
        'restore rejects a backup containing no encrypted chunks'
    );
} finally {
    @unlink($backupPath);
    @unlink($sqlPath);
    @rmdir($directory);
}

fwrite(STDOUT, "Passed {$tests} encrypted backup stream integrity checks." . PHP_EOL);
