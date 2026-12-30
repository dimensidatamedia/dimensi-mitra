<?php

declare(strict_types=1);

namespace App\Security;

final class CsrfToken
{
    private const SESSION_KEY = '_csrf_token';

    public static function get(): string
    {
        self::ensureSession();

        if (!isset($_SESSION[self::SESSION_KEY]) || !is_string($_SESSION[self::SESSION_KEY])) {
            $_SESSION[self::SESSION_KEY] = bin2hex(random_bytes(32));
        }

        return $_SESSION[self::SESSION_KEY];
    }

    public static function validate(?string $submitted): bool
    {
        self::ensureSession();

        $stored = $_SESSION[self::SESSION_KEY] ?? null;

        return is_string($submitted)
            && is_string($stored)
            && $submitted !== ''
            && hash_equals($stored, $submitted);
    }

    public static function rotate(): string
    {
        self::ensureSession();
        $_SESSION[self::SESSION_KEY] = bin2hex(random_bytes(32));

        return $_SESSION[self::SESSION_KEY];
    }

    private static function ensureSession(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            throw new \LogicException('An active session is required for CSRF protection.');
        }
    }
}
