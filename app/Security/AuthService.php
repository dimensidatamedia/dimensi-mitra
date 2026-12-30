<?php

declare(strict_types=1);

namespace App\Security;

use PDO;

final class AuthService
{
    public function __construct(private readonly PDO $db)
    {
    }

    public function attempt(string $email, string $password, bool $secureCookie): bool
    {
        $email = mb_strtolower(trim($email));

        if ($email === '' || $password === '' || mb_strlen($email) > 190) {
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

        if (!is_array($user)
            || $user['status'] !== 'active'
            || !PasswordHasher::verify($password, (string) $user['password_hash'])) {
            return false;
        }

        if (PasswordHasher::needsRehash((string) $user['password_hash'])) {
            $updateHash = $this->db->prepare(
                'UPDATE users SET password_hash = :hash, password_changed_at = CURRENT_TIMESTAMP WHERE id = :id'
            );
            $updateHash->execute([
                'hash' => PasswordHasher::hash($password),
                'id' => $user['id'],
            ]);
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
        ];

        return true;
    }

    public function logout(): void
    {
        SessionManager::destroy();
    }
}
