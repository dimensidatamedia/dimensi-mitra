<?php

declare(strict_types=1);

namespace App\Security;

final class SessionManager
{
    private const IDLE_TIMEOUT_SECONDS = 1800;
    private const ABSOLUTE_TIMEOUT_SECONDS = 43200;
    private const CREATED_AT_KEY = '_session_created_at';
    private const LAST_ACTIVITY_KEY = '_session_last_activity';

    public static function start(bool $secureCookie): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        self::configureIni('session.use_strict_mode', '1');
        self::configureIni('session.use_only_cookies', '1');
        self::configureIni('session.use_trans_sid', '0');
        self::configureIni('session.use_cookies', '1');
        self::configureIni('session.cookie_httponly', '1');

        if (session_name('DIMENSIMITRASESSID') === false) {
            throw new \\RuntimeException('Session cookie name could not be configured.');
        }

        if (!session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'domain' => '',
            'secure' => $secureCookie,
            'httponly' => true,
            'samesite' => 'Lax',
        ])) {
            throw new \\RuntimeException('Session cookie parameters could not be configured.');
        }

        if (!session_start()) {
            throw new \\RuntimeException('Session could not be started securely.');
        }
    }

    private static function configureIni(string $name, string $value): void
    {
        if (ini_set($name, $value) === false || ini_get($name) !== $value) {
            throw new \\RuntimeException('Required session security setting could not be applied: ' . $name);
        }
    }

    /**
     * Enforce both inactivity and absolute session lifetimes.
     *
     * Returns false when the previous session was expired and replaced.
     */
    public static function enforceLifetime(bool $secureCookie): bool
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            throw new \LogicException('An active session is required.');
        }

        $now = time();
        $createdAt = $_SESSION[self::CREATED_AT_KEY] ?? null;
        $lastActivity = $_SESSION[self::LAST_ACTIVITY_KEY] ?? null;

        // New anonymous sessions have no lifetime metadata yet; initialize them
        // without discarding their CSRF token. Legacy authenticated sessions expire.
        if ($createdAt === null && $lastActivity === null && !isset($_SESSION['auth_user'])) {
            $_SESSION[self::CREATED_AT_KEY] = $now;
            $_SESSION[self::LAST_ACTIVITY_KEY] = $now;

            return true;
        }

        if (self::isExpired($now, $createdAt, $lastActivity)) {
            self::destroy();
            session_id('');
            self::start($secureCookie);
            $_SESSION[self::CREATED_AT_KEY] = $now;
            $_SESSION[self::LAST_ACTIVITY_KEY] = $now;

            return false;
        }

        $_SESSION[self::LAST_ACTIVITY_KEY] = $now;

        return true;
    }

    public static function regenerateAfterAuthentication(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            throw new \LogicException('An active session is required.');
        }

        if (!session_regenerate_id(true)) {
            throw new \RuntimeException('Session ID regeneration failed.');
        }

        $now = time();
        $_SESSION[self::CREATED_AT_KEY] = $now;
        $_SESSION[self::LAST_ACTIVITY_KEY] = $now;
        CsrfToken::rotate();
    }

    public static function destroy(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }

        $_SESSION = [];
        $params = session_get_cookie_params();

        if (ini_get('session.use_cookies')) {
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $params['path'],
                'domain' => $params['domain'],
                'secure' => $params['secure'],
                'httponly' => $params['httponly'],
                'samesite' => $params['samesite'] ?? 'Lax',
            ]);
        }

        session_destroy();
    }

    private static function isExpired(int $now, mixed $createdAt, mixed $lastActivity): bool
    {
        if (!is_int($createdAt) || !is_int($lastActivity)) {
            return true;
        }

        if ($createdAt > $now || $lastActivity > $now || $lastActivity < $createdAt) {
            return true;
        }

        return ($now - $createdAt) >= self::ABSOLUTE_TIMEOUT_SECONDS
            || ($now - $lastActivity) >= self::IDLE_TIMEOUT_SECONDS;
    }
}
