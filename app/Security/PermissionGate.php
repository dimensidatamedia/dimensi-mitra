<?php

declare(strict_types=1);

namespace App\Security;

use PDO;

final class PermissionGate
{
    public function __construct(private readonly PDO $db)
    {
    }

    public function allows(int $userId, string $permission): bool
    {
        $statement = $this->db->prepare(
            "SELECT 1
             FROM user_roles ur
             INNER JOIN roles r ON r.id = ur.role_id
             INNER JOIN role_permissions rp ON rp.role_id = r.id
             INNER JOIN permissions p ON p.id = rp.permission_id
             INNER JOIN users u ON u.id = ur.user_id
             WHERE ur.user_id = :user_id
               AND p.slug = :permission
               AND u.status = 'active'
               AND u.deleted_at IS NULL
             LIMIT 1"
        );
        $statement->execute(['user_id' => $userId, 'permission' => $permission]);

        return $statement->fetchColumn() !== false;
    }

    public function hasRole(int $userId, string $role): bool
    {
        $statement = $this->db->prepare(
            "SELECT 1
             FROM user_roles ur
             INNER JOIN roles r ON r.id = ur.role_id
             INNER JOIN users u ON u.id = ur.user_id
             WHERE ur.user_id = :user_id
               AND r.slug = :role
               AND u.status = 'active'
               AND u.deleted_at IS NULL
             LIMIT 1"
        );
        $statement->execute(['user_id' => $userId, 'role' => $role]);

        return $statement->fetchColumn() !== false;
    }
}
