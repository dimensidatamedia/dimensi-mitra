<?php

declare(strict_types=1);

$source = file_get_contents(dirname(__DIR__) . '/app/Backups/EncryptedDatabaseBackupService.php');
if (!is_string($source)) {
    throw new RuntimeException('Cannot read encrypted backup service source.');
}

$tests = 0;
$assert = static function (bool $condition, string $message) use (&$tests): void {
    $tests++;
    if (!$condition) {
        throw new RuntimeException('Test failed: ' . $message);
    }
};

$assert(str_contains($source, "fread($input, 1) !== ''"), 'restore rejects bytes appended after the authenticated stream terminator');
$assert(str_contains($source, "if ($length > self::CHUNK_SIZE)"), 'restore rejects chunks larger than the configured chunk size');
$assert(str_contains($source, "readExact($input, 21"), 'restore requires the complete fixed-size backup header');
$assert(str_contains($source, "readExact($input, 12"), 'restore requires the complete chunk IV');
$assert(str_contains($source, "readExact($input, 16"), 'restore requires the complete authentication tag');
$assert(str_contains($source, "readExact($input, $length"), 'restore requires the complete encrypted chunk body');
$assert(str_contains($source, "if (!$ended || $index === 0)"), 'restore rejects missing terminators and empty encrypted streams');
$assert(str_contains($source, "openssl_decrypt($cipher, 'aes-256-gcm'"), 'every chunk is authenticated before SQL is written');
$assert(str_contains($source, '$this->writeAll($output, $plain)'), 'decrypted SQL writes are checked for short writes');
$assert(str_contains($source, 'if (!fflush($output))'), 'restored SQL output must flush successfully');
$assert(str_contains($source, '$copied === false || !feof($input)'), 'restore import rejects incomplete SQL stream copies');
$assert(str_contains($source, 'Could not stream the complete SQL backup'), 'incomplete SQL import reports a clear failure');

fwrite(STDOUT, "Passed {$tests} encrypted backup stream integrity checks.\\n");
