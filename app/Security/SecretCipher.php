<?php

declare(strict_types=1);

namespace App\Security;

use RuntimeException;

final class SecretCipher
{
    private const CIPHER = 'aes-256-gcm';
    private const LEGACY_AAD = 'DIMENSI-MITRA-ROUTER-CREDENTIALS';
    private const CURRENT_AAD = 'DIMENSI-MITRA-ROUTER-CREDENTIALS-v2';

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
            self::currentKey(),
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            self::CURRENT_AAD,
            16
        );

        if ($ciphertext === false || strlen($tag) !== 16) {
            throw new RuntimeException('Enkripsi kredensial router gagal.');
        }

        return 'v2:' . base64_encode($iv . $tag . $ciphertext);
    }

    public static function decrypt(string $payload): string
    {
        if (str_starts_with($payload, 'v1:')) {
            $keys = [self::legacyKey()];
            $aad = self::LEGACY_AAD;
        } elseif (str_starts_with($payload, 'v2:')) {
            $aad = self::CURRENT_AAD;
            $keys = [self::currentKey()];
            $previousKey = self::previousKey();
            if ($previousKey !== null) {
                $keys[] = $previousKey;
            }
        } else {
            throw new RuntimeException('Format kredensial terenkripsi tidak dikenal.');
        }

        $raw = base64_decode(substr($payload, 3), true);
        if ($raw === false || strlen($raw) < 29) {
            throw new RuntimeException('Data kredensial terenkripsi rusak.');
        }

        foreach ($keys as $key) {
            $plaintext = openssl_decrypt(
                substr($raw, 28),
                self::CIPHER,
                $key,
                OPENSSL_RAW_DATA,
                substr($raw, 0, 12),
                substr($raw, 12, 16),
                $aad
            );
            if ($plaintext !== false) {
                return $plaintext;
            }
        }

        throw new RuntimeException('Kredensial router tidak dapat diverifikasi.');
    }

    private static function currentKey(): string
    {
        $configuredKey = (string) ($_ENV['ROUTER_CREDENTIAL_ENCRYPTION_KEY'] ?? '');
        if (strlen($configuredKey) < 32) {
            throw new RuntimeException(
                'ROUTER_CREDENTIAL_ENCRYPTION_KEY minimal 32 karakter diperlukan untuk enkripsi kredensial router.'
            );
        }

        return hash_hmac('sha256', 'router-credential-encryption-v2', $configuredKey, true);
    }

    private static function previousKey(): ?string
    {
        $configuredKey = (string) ($_ENV['ROUTER_CREDENTIAL_ENCRYPTION_KEY_PREVIOUS'] ?? '');
        if ($configuredKey === '') {
            return null;
        }
        if (strlen($configuredKey) < 32) {
            throw new RuntimeException('ROUTER_CREDENTIAL_ENCRYPTION_KEY_PREVIOUS minimal 32 karakter diperlukan.');
        }

        return hash_hmac('sha256', 'router-credential-encryption-v2', $configuredKey, true);
    }

    private static function legacyKey(): string
    {
        $appKey = (string) ($_ENV['APP_KEY'] ?? '');
        if (strlen($appKey) < 32) {
            throw new RuntimeException('APP_KEY minimal 32 karakter diperlukan untuk membaca kredensial router v1.');
        }

        return hash_hmac('sha256', 'router-credential-encryption-v1', $appKey, true);
    }
}
