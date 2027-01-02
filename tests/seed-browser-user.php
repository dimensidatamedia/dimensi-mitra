<?php

declare(strict_types=1);

use App\Core\Database;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This test seed can only run in CLI.\n");
    exit(1);
}

$bootstrap = require dirname(__DIR__) . '/bootstrap/app.php';
$db = Database::connection($bootstrap['config']['database']);

$email = 'ui-test@dimensi.test';
$password = 'Browser-Test-Only-2026!';
$insert = $db->prepare(
    "INSERT INTO users (name, email, password_hash, status)
     VALUES (:name, :email, :password_hash, 'active')
     ON DUPLICATE KEY UPDATE
        name = VALUES(name),
        password_hash = VALUES(password_hash),
        status = 'active',
        deleted_at = NULL"
);
$insert->execute([
    'name' => 'UI Browser Test',
    'email' => $email,
    'password_hash' => password_hash($password, PASSWORD_DEFAULT),
]);

$userId = (int) $db->query(
    "SELECT id FROM users WHERE email = " . $db->quote($email) . " LIMIT 1"
)->fetchColumn();
$roleId = (int) $db->query(
    "SELECT id FROM roles WHERE slug = 'superadmin' LIMIT 1"
)->fetchColumn();

if ($userId < 1 || $roleId < 1) {
    throw new RuntimeException('Browser test user or Superadmin role could not be created.');
}

$assignRole = $db->prepare(
    'INSERT IGNORE INTO user_roles (user_id, role_id) VALUES (:user_id, :role_id)'
);
$assignRole->execute(['user_id' => $userId, 'role_id' => $roleId]);

$grant = $db->prepare(
    'INSERT IGNORE INTO role_permissions (role_id, permission_id)
     SELECT :role_id, id FROM permissions'
);
$grant->execute(['role_id' => $roleId]);

fwrite(STDOUT, "Browser-only Superadmin test account seeded.\n");
