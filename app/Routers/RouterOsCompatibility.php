<?php

declare(strict_types=1);

namespace App\Routers;

use RuntimeException;

final class RouterOsCompatibility
{
    /**
     * RouterOS version strings commonly look like "7.16.2 (stable)" or "6.49.18".
     *
     * @return array{major:int,minor:int,patch:int,family:string}|null
     */
    public static function parseVersion(string $version): ?array
    {
        if (!preg_match('/(?:^|[^0-9])(6|7)\.(\d+)(?:\.(\d+))?/', trim($version), $match)) {
            return null;
        }

        $major = (int) $match[1];
        return [
            'major' => $major,
            'minor' => (int) $match[2],
            'patch' => isset($match[3]) ? (int) $match[3] : 0,
            'family' => 'v' . $major,
        ];
    }

    /**
     * RouterOS API legacy login response used by RouterOS versions before 6.43.
     */
    public static function legacyLoginResponse(string $password, string $challengeHex): string
    {
        if ($challengeHex === '' || (strlen($challengeHex) % 2) !== 0 || !ctype_xdigit($challengeHex)) {
            throw new RuntimeException('Challenge autentikasi router tidak valid.');
        }
        $challenge = hex2bin($challengeHex);
        if ($challenge === false) {
            throw new RuntimeException('Challenge autentikasi router tidak valid.');
        }
        return '00' . md5("\x00" . $password . $challenge);
    }

    public static function family(?string $version): string
    {
        if ($version === null || $version === '') return 'unknown';
        $parsed = self::parseVersion($version);
        return $parsed['family'] ?? 'unsupported';
    }

    /**
     * RouterOS uptime can be tokenized (1w2d3h4m5s) or clock-like (1d02:03:04).
     */
    public static function uptimeSeconds(string $uptime): ?int
    {
        $value = strtolower(trim($uptime));
        if ($value === '') return null;

        if (preg_match('/^(?:(\d+)w)?(?:(\d+)d)?(?:(\d+)h)?(?:(\d+)m)?(?:(\d+)s)?$/', $value, $m)
            && preg_match('/\d+[wdhms]/', $value)) {
            return ((int) ($m[1] ?? 0) * 604800)
                + ((int) ($m[2] ?? 0) * 86400)
                + ((int) ($m[3] ?? 0) * 3600)
                + ((int) ($m[4] ?? 0) * 60)
                + (int) ($m[5] ?? 0);
        }

        if (preg_match('/^(?:(\d+)d)?(\d{1,2}):(\d{2}):(\d{2})$/', $value, $m)) {
            return ((int) ($m[1] ?? 0) * 86400)
                + ((int) $m[2] * 3600)
                + ((int) $m[3] * 60)
                + (int) $m[4];
        }

        if (preg_match('/^(\d+):(\d{2})$/', $value, $m)) {
            return ((int) $m[1] * 60) + (int) $m[2];
        }

        return null;
    }

    public static function hasUsage(string $uptime, int|string $bytesIn, int|string $bytesOut): bool
    {
        $seconds = self::uptimeSeconds($uptime);
        return ($seconds !== null && $seconds > 0)
            || self::counter($bytesIn) > 0
            || self::counter($bytesOut) > 0;
    }

    private static function counter(int|string $value): int
    {
        if (is_int($value)) return max(0, $value);
        if (!preg_match('/^\d+$/', trim($value))) return 0;
        return (int) $value;
    }
}
