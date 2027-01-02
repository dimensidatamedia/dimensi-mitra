<?php

declare(strict_types=1);

namespace App\Security;

use PDO;

final class AuthService
{
    // Argon2id dummy hash uses the same cost parameters as PasswordHasher.
    // It prevents missing or inactive accounts from skipping password verification.
    private const DUMMY_PASSWORD_HASH = '$argon2id$v=19$m=65536,t=4,p=1$TXdlZGFnWGQ0aHpZcTZ4ag$bcUfFKSBU8v3i5lkYGX8F1RoZmuBm8BIiW/aNq6MzBA';

    public function __construct(
        private readonly PDO $db,
        private readonly ?LoginThrottle $throttle = null,
        private readonly ?AuditLogger $audit = null
    ) {
    }

    public function attempt(string $email, string $password, bool $secureCookie): bool
    {
        $email = mb_strtolower(trim($email));
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');

        if ($email === '' || $password === '' || mb_strlen($email) > 190) {
            return false;
        }

        if ($this->throttle !== null && $this->throttle->isBlocked($email, $ip)) {
            $this->audit?->record(null, 'auth.login_throttled', 'user', hash('sha256', $email));
            return false;
        }

        if (strlen($password) > 200) {
            $this->throttle?->record($email, $ip, false);
            $this->audit?->record(null, 'auth.login_failed', 'user', hash('sha256', $email));
            return false;
        }

        $statement = $this->db->prepare(
            "SELECT id, name, email, password_hash, status
             FROM users
             WHERE email = :email AND deleted_at IS NULL
             LIMIT 1"
        );
        $statement->execute(['email' => $email]);
        $user = $statement->fetch(PDO::FETCH_ASSOC);

        $activeUser = is_array($user) && ($user['status'] ?? null) === 'active';
        $hashToVerify = $activeUser
            ? (string) $user['password_hash']
            : self::DUMMY_PASSWORD_HASH;
        // Always perform one password hash verification, including for unknown,
        // deleted, and inactive accounts, to reduce account-enumeration timing leaks.
        $passwordValid = PasswordHasher::verify($password, $hashToVerify);
        $valid = $activeUser && $passwordValid;

        $this->throttle?->record($email, $ip, $valid);

        if (!$valid) {
            $this->audit?->record(null, 'auth.login_failed', 'user', hash('sha256', $email));
            return false;
        }

        if (PasswordHasher::needsRehash((string) $user['password_hash'])) {
            $newHash = PasswordHasher::hash($password);
            $updateHash = $this->db->prepare(
                'UPDATE users SET password_hash = :hash, password_changed_at = UTC_TIMESTAMP() WHERE id = :id'
            );
            $updateHash->execute([
                'hash' => $newHash,
                'id' => $user['id'],
            ]);
            $user['password_hash'] = $newHash;
        }

        $updateLogin = $this->db->prepare(
            'UPDATE users SET last_login_at = CURRENT_TIMESTAMP WHERE id = :id'
        );
        $updateLogin->execute(['id' => $user['id']]);

        SessionManager::start($secureCookie);
        SessionManager::regenerateAfterAuthentication();

        $_SESSION['auth_user'] = [
            'id' => (int) $user['id'],
            'name' => (string) $user['name'],
            'email' => (string) $user['email'],
            'password_fingerprint' => hash('sha256', (string) $user['password_hash']),
        ];

        $this->audit?->record((int) $user['id'], 'auth.login_succeeded', 'user', (string) $user['id']);

        return true;
    }

    public function logout(): void
    {
        $user = AuthGuard::user();
        $this->audit?->record(
            isset($user['id']) ? (int) $user['id'] : null,
            'auth.logout',
            'user',
            isset($user['id']) ? (string) $user['id'] : null
        );

        SessionManager::destroy();
    }
}
