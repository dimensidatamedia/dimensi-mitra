<?php

declare(strict_types=1);

namespace App\Security;

use RuntimeException;

final class SecretCipher
{
    private const CIPHER = 'aes-256-gcm';

    public static function encrypt(string $plaintext): string
    {
        if ($plaintext === '') {
            throw new RuntimeException('Secret tidak boleh kosong.');
        }

        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt(
            $plaintext,
            self::CIPHER,
            self::key(),
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            'DIMENSI-MITRA-ROUTER-CREDENTIALS',
            16
        );

        if ($ciphertext === false || strlen($tag) !== 16) {
            throw new RuntimeException('Enkripsi kredensial router gagal.');
        }

        return 'v1:' . base64_encode($iv . $tag . $ciphertext);
    }

    public static function decrypt(string $payload): string
    {
        if (!str_starts_with($payload, 'v1:')) {
            throw new RuntimeException('Format kredensial terenkripsi tidak dikenal.');
        }

        $raw = base64_decode(substr($payload, 3), true);
        if ($raw === false || strlen($raw) < 29) {
            throw new RuntimeException('Data kredensial terenkripsi rusak.');
        }

        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $ciphertext = substr($raw, 28);
        $plaintext = openssl_decrypt(
            $ciphertext,
            self::CIPHER,
            self::key(),
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            'DIMENSI-MITRA-ROUTER-CREDENTIALS'
        );

        if ($plaintext === false) {
            throw new RuntimeException('Kredensial router tidak dapat diverifikasi.');
        }

        return $plaintext;
    }

    private static function key(): string
    {
        $appKey = (string) ($_ENV['APP_KEY'] ?? '');
        if (strlen($appKey) < 32) {
            throw new RuntimeException('APP_KEY minimal 32 karakter diperlukan untuk enkripsi kredensial.');
        }

        return hash_hmac('sha256', 'router-credential-encryption-v1', $appKey, true);
    }
}
