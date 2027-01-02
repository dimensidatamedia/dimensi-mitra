<?php

declare(strict_types=1);

namespace App\Security;

final class AuthGuard
{
    public static function user(): ?array
    {
        $user = $_SESSION['auth_user'] ?? null;

        return is_array($user) && isset($user['id']) ? $user : null;
    }

    public static function requireAuthenticated(): array
    {
        $user = self::user();

        if ($user === null) {
            http_response_code(401);
            throw new \RuntimeException('Authentication required.');
        }

        return $user;
    }

    public static function requirePermission(PermissionGate $gate, string $permission): array
    {
        $user = self::requireAuthenticated();

        if (!$gate->allows((int) $user['id'], $permission)) {
            http_response_code(403);
            throw new \RuntimeException('Permission denied.');
        }

        return $user;
    }

    public static function requireRole(PermissionGate $gate, string $role): array
    {
        $user = self::requireAuthenticated();

        if (!$gate->hasRole((int) $user['id'], $role)) {
            http_response_code(403);
            throw new \RuntimeException('Role access denied.');
        }

        return $user;
    }
}
