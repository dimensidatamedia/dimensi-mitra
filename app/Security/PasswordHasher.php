<?php

declare(strict_types=1);

namespace App\Security;

final class PasswordHasher
{
    /** @return array{algo: string, options: array<string, int>} */
    private static function options(): array
    {
        return [
            'algo' => PASSWORD_ARGON2ID,
            'options' => [
                'memory_cost' => 65536,
                'time_cost' => 4,
                'threads' => 2,
            ],
        ];
    }

    public static function hash(string $password): string
    {
        $hash = password_hash($password, PASSWORD_ARGON2ID, self::options()['options']);

        if (!is_string($hash)) {
            throw new \RuntimeException('Password hashing failed.');
        }

        return $hash;
    }

    public static function verify(string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }

    public static function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, PASSWORD_ARGON2ID, self::options()['options']);
    }
}
