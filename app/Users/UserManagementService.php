<?php

declare(strict_types=1);

namespace App\Users;

use App\Security\PasswordHasher;
use PDO;
use RuntimeException;
use Throwable;

final class UserManagementService
{
    public function __construct(private readonly PDO $db)
    {
    }

    public function createSuperadmin(string $name, string $email, string $password, ?int $actorId): int
    {
        return $this->createAccount($name, $email, $password, 'superadmin', null, $actorId);
    }

    public function createMitra(
        string $name,
        string $email,
        string $password,
        string $agentCode,
        ?string $phone,
        ?int $actorId
    ): int {
        $agentCode = strtoupper(trim($agentCode));
        if (!preg_match('/^[A-Z0-9_-]{3,40}$/', $agentCode)) {
            throw new RuntimeException('Kode Mitra tidak valid.');
        }

        return $this->createAccount($name, $email, $password, 'mitra', [
            'code' => $agentCode,
            'phone' => $phone,
        ], $actorId);
    }

    private function createAccount(
        string $name,
        string $email,
        string $password,
        string $roleSlug,
        ?array $agent,
        ?int $actorId
    ): int {
        $name = trim($name);
        $email = mb_strtolower(trim($email));

        if ($name === '' || mb_strlen($name) > 150 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Nama atau email tidak valid.');
        }
        if (strlen($password) < 12 || strlen($password) > 200) {
            throw new RuntimeException('Password harus 12–200 karakter.');
        }

        $this->db->beginTransaction();

        try {
            $roleQuery = $this->db->prepare('SELECT id FROM roles WHERE slug = :slug LIMIT 1');
            $roleQuery->execute(['slug' => $roleSlug]);
            $roleId = $roleQuery->fetchColumn();
            if ($roleId === false) {
                throw new RuntimeException('Role belum tersedia. Jalankan migration terlebih dahulu.');
            }

            $insert = $this->db->prepare(
                "INSERT INTO users (name, email, password_hash, status, password_changed_at)
                 VALUES (:name, :email, :password_hash, 'active', UTC_TIMESTAMP())"
            );
            $insert->execute([
                'name' => $name,
                'email' => $email,
                'password_hash' => PasswordHasher::hash($password),
            ]);
            $userId = (int) $this->db->lastInsertId();

            $assign = $this->db->prepare(
                'INSERT INTO user_roles (user_id, role_id, assigned_by) VALUES (:user_id, :role_id, :actor_id)'
            );
            $assign->execute(['user_id' => $userId, 'role_id' => $roleId, 'actor_id' => $actorId]);

            if ($agent !== null) {
                $profile = $this->db->prepare(
                    "INSERT INTO agents (user_id, code, display_name, phone, status)
                     VALUES (:user_id, :code, :display_name, :phone, 'active')"
                );
                $profile->execute([
                    'user_id' => $userId,
                    'code' => $agent['code'],
                    'display_name' => $name,
                    'phone' => $agent['phone'],
                ]);
            }

            $this->db->commit();
            return $userId;
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }

    public function setStatus(int $userId, string $status): void
    {
        if (!in_array($status, ['active', 'inactive', 'suspended'], true)) {
            throw new RuntimeException('Status akun tidak valid.');
        }

        $statement = $this->db->prepare(
            'UPDATE users SET status = :status, updated_at = UTC_TIMESTAMP() WHERE id = :id AND deleted_at IS NULL'
        );
        $statement->execute(['status' => $status, 'id' => $userId]);

        if ($statement->rowCount() !== 1) {
            throw new RuntimeException('Akun tidak ditemukan atau tidak berubah.');
        }
    }

    public function listAccounts(int $limit = 50, int $offset = 0): array
    {
        $limit = max(1, min($limit, 100));
        $offset = max(0, $offset);

        $statement = $this->db->prepare(
            "SELECT u.id, u.name, u.email, u.status, u.created_at,
                    GROUP_CONCAT(DISTINCT r.slug ORDER BY r.slug SEPARATOR ',') AS roles,
                    a.id AS agent_id, a.code AS agent_code
             FROM users u
             LEFT JOIN user_roles ur ON ur.user_id = u.id
             LEFT JOIN roles r ON r.id = ur.role_id
             LEFT JOIN agents a ON a.user_id = u.id AND a.deleted_at IS NULL
             WHERE u.deleted_at IS NULL
             GROUP BY u.id, u.name, u.email, u.status, u.created_at, a.id, a.code
             ORDER BY u.id DESC
             LIMIT :limit OFFSET :offset"
        );
        $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
        $statement->bindValue(':offset', $offset, PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }
}
