<?php

declare(strict_types=1);

namespace App\\Vouchers;

use RuntimeException;

final class VoucherSecretCipher
{
    public static function encrypt(string $plaintext): string
    {
        if ($plaintext === '') throw new RuntimeException('Password voucher kosong.');
        $key = self::key();
        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, 'DIMENSI-MITRA-VOUCHER-v1', 16);
        if ($ciphertext === false || strlen($tag) !== 16) throw new RuntimeException('Enkripsi password voucher gagal.');
        return 'v1:' . base64_encode($iv . $tag . $ciphertext);
    }

    public static function decrypt(string $payload): string
    {
        if (!str_starts_with($payload, 'v1:')) throw new RuntimeException('Format password voucher tidak dikenal.');
        $raw = base64_decode(substr($payload, 3), true);
        if ($raw === false || strlen($raw) < 29) throw new RuntimeException('Data password voucher rusak.');
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), 'DIMENSI-MITRA-VOUCHER-v1');
        if ($plain === false) throw new RuntimeException('Password voucher gagal diverifikasi.');
        return $plain;
    }

    private static function key(): string
    {
        $appKey = (string) ($_ENV['APP_KEY'] ?? '');
        if (strlen($appKey) < 32) throw new RuntimeException('APP_KEY minimal 32 karakter diperlukan.');
        return hash_hmac('sha256', 'voucher-secret-encryption-v1', $appKey, true);
    }
}
