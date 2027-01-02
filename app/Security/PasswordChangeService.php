<?php

declare(strict_types=1);

namespace App\\Security;

use PDO;
use RuntimeException;

final class PasswordChangeService
{
    public function __construct(
        private readonly PDO $db,
        private readonly AuditLogger $audit,
        private readonly ?LoginThrottle $throttle = null
    ) {
    }

    public function change(int $userId, string $currentPassword, string $newPassword): void
    {
        if ($userId <= 0 || $currentPassword === '' || strlen($currentPassword) > 200) {
            throw new RuntimeException('Password saat ini tidak valid.');
        }
        if (strlen($newPassword) < 12 || strlen($newPassword) > 200) {
            throw new RuntimeException('Password baru harus 12–200 karakter.');
        }
        if (hash_equals($currentPassword, $newPassword)) {
            throw new RuntimeException('Password baru harus berbeda dari password saat ini.');
        }

        $query = $this->db->prepare(
            "SELECT password_hash, email
             FROM users
             WHERE id = :id AND status = 'active' AND deleted_at IS NULL
             LIMIT 1"
        );
        $query->execute(['id' => $userId]);
        $account = $query->fetch(PDO::FETCH_ASSOC);
        $currentHash = is_array($account) ? ($account['password_hash'] ?? null) : null;

        if (!is_string($currentHash)) {
            throw new RuntimeException('Akun tidak tersedia.');
        }
        $email = (string) ($account['email'] ?? '');
        if ($this->throttle !== null && $this->throttle->isBlocked($email, (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'))) {
            throw new RuntimeException('Terlalu banyak percobaan. Coba lagi beberapa saat.');
        }
        $validCurrentPassword = PasswordHasher::verify($currentPassword, $currentHash);
        $this->throttle?->record($email, (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), $validCurrentPassword);
        if (!$validCurrentPassword) {
            throw new RuntimeException('Password saat ini salah.');
        }

        $newHash = PasswordHasher::hash($newPassword);
        $update = $this->db->prepare(
            "UPDATE users
             SET password_hash = :new_hash, password_changed_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP()
             WHERE id = :id AND password_hash = :current_hash
               AND status = 'active' AND deleted_at IS NULL"
        );
        $update->execute([
            'new_hash' => $newHash,
            'id' => $userId,
            'current_hash' => $currentHash,
        ]);

        if ($update->rowCount() !== 1) {
            throw new RuntimeException('Password berubah pada sesi lain. Silakan masuk kembali.');
        }

        SessionManager::regenerateAfterAuthentication();
        $_SESSION['auth_user']['password_fingerprint'] = hash('sha256', $newHash);

        $this->audit->record($userId, 'auth.password_changed', 'user', (string) $userId);
    }
}
