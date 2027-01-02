<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Backups\EncryptedDatabaseBackupService;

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

// Existing directories must already be private; the service must never chmod a pre-existing path.
$temporaryRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dm-backup-permissions-' . bin2hex(random_bytes(6));
if (!mkdir($temporaryRoot, 0700)) {
    throw new RuntimeException('Cannot create backup permission test root.');
}
$sharedDirectory = $temporaryRoot . DIRECTORY_SEPARATOR . 'shared';
$privateDirectory = $temporaryRoot . DIRECTORY_SEPARATOR . 'private';
mkdir($sharedDirectory, 0755);
mkdir($privateDirectory, 0700);
$pdo = new class extends PDO {
    public function __construct() {}
};
$permissionService = static fn (string $directory): EncryptedDatabaseBackupService => new EncryptedDatabaseBackupService(
    $pdo,
    ['database' => 'dimensi_test'],
    $directory,
    str_repeat('backup-test-secret-', 3)
);
$ensureDirectory = (new ReflectionClass(EncryptedDatabaseBackupService::class))->getMethod('ensureDirectory');
$expectFailure(
    static fn () => $ensureDirectory->invoke($permissionService($sharedDirectory)),
    'existing backup directory with group/other permissions is rejected'
);
$assert((fileperms($sharedDirectory) & 0777) === 0755, 'existing directory permissions are never changed');
$ensureDirectory->invoke($permissionService($privateDirectory));
$assert((fileperms($privateDirectory) & 0777) === 0700, 'existing private backup directory remains unchanged');
$assertPrivateDirectory = (new ReflectionClass(EncryptedDatabaseBackupService::class))->getMethod('assertPrivateDirectory');
$expectFailure(
    static fn () => $assertPrivateDirectory->invoke($permissionService($sharedDirectory)),
    'restore directory validation rejects group/other access'
);
$assertPrivateDirectory->invoke($permissionService($privateDirectory));
$symlinkDirectory = $temporaryRoot . DIRECTORY_SEPARATOR . 'linked';
if (function_exists('symlink') && @symlink($privateDirectory, $symlinkDirectory)) {
    $expectFailure(
        static fn () => $assertPrivateDirectory->invoke($permissionService($symlinkDirectory)),
        'restore directory validation rejects symbolic links'
    );
    unlink($symlinkDirectory);
}
$restoreSource = file_get_contents(dirname(__DIR__) . '/app/Backups/EncryptedDatabaseBackupService.php');
$assert(
    is_string($restoreSource) && preg_match('/public function restore\\([\\s\\S]*?\\$this->assertPrivateDirectory\\(\\);/', $restoreSource) === 1,
    'restore validates backup directory privacy before accessing backup records'
);
$restoreStart = strpos((string) $restoreSource, 'public function restore(');
$lookupStart = $restoreStart === false ? false : strpos((string) $restoreSource, '$lookup =', $restoreStart);
$restoreGuard = $restoreStart === false || $lookupStart === false
    ? ''
    : substr((string) $restoreSource, $restoreStart, $lookupStart - $restoreStart);
$assert(
    str_contains($restoreGuard, '$this->assertPrivateDirectory();'),
    'restore invokes backup directory privacy validation before querying the backup catalog'
);
$restoreRejectedUnsafeDirectory = false;
try {
    $permissionService($sharedDirectory)->restore(
        'dimensi-mitra-1-20270102-000000.dmbak',
        'dimensi_test',
        true
    );
} catch (RuntimeException $exception) {
    $restoreRejectedUnsafeDirectory = str_contains($exception->getMessage(), 'private permissions');
}
$assert(
    $restoreRejectedUnsafeDirectory,
    'restore rejects an existing backup directory accessible by group or other users'
);
// Backup artifacts must be mode 0600 before the operation can report success.
// Use an independent temp file so this check does not depend on the directory-test fixture.
$permissionFile = tempnam(sys_get_temp_dir(), 'dm-backup-artifact-');
if ($permissionFile === false) {
    throw new RuntimeException('Cannot create backup artifact permission test file.');
}
file_put_contents($permissionFile, 'encrypted-test-data');
chmod($permissionFile, 0644);
$source = file_get_contents(dirname(__DIR__) . '/app/Backups/EncryptedDatabaseBackupService.php');
$assert(
    is_string($source) && preg_match('/\\$this->securePrivateFile\\(\\$sqlPath\\);/', $source) === 1,
    'restore secures the decrypted SQL temporary file before writing'
);
$securePrivateFile = (new ReflectionClass(EncryptedDatabaseBackupService::class))->getMethod('securePrivateFile');
$securePrivateFile->invoke($permissionService($privateDirectory), $permissionFile);
clearstatcache(true, $permissionFile);
$assert((fileperms($permissionFile) & 0777) === 0600, 'backup artifact permissions are enforced as 0600');
@unlink($permissionFile);
@rmdir($sharedDirectory);
@rmdir($privateDirectory);
@rmdir($temporaryRoot);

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
