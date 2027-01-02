<?php

declare(strict_types=1);

namespace App\\Security;

final class AuditMetadataRedactor
{
    private const SENSITIVE_KEYS = [
        'password', 'secret', 'token', 'credential', 'apikey',
        'privatekey', 'authorization', 'bearer', 'accesskey',
        'clientkey', 'cookie', 'sessionid',
    ];

    public static function redact(array $data): array
    {
        foreach ($data as $key => $value) {
            // Normalize separators and casing so apiKey, api_key, and API-KEY match.
            $normalized = strtolower((string) preg_replace('/[^a-zA-Z0-9]/', '', (string) $key));
            foreach (self::SENSITIVE_KEYS as $needle) {
                if (str_contains($normalized, $needle)) {
                    $data[$key] = '[REDACTED]';
                    continue 2;
                }
            }
            if (is_array($value)) {
                $data[$key] = self::redact($value);
            }
        }

        return $data;
    }
}
