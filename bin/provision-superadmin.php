<?php

declare(strict_types=1);

use App\Core\Database;
use App\Users\UserManagementService;

require dirname(__DIR__) . '/bootstrap/app.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

if ($argc !== 4) {
    fwrite(STDERR, "Usage: php bin/provision-superadmin.php <name> <email> <password>\n");
    exit(2);
}

$name = $argv[1];
$email = $argv[2];
$password = $argv[3];

$config = require dirname(__DIR__) . '/config/database.php';
$db = Database::connection($config);

$count = (int) $db->query(
    "SELECT COUNT(*) FROM user_roles ur
     INNER JOIN roles r ON r.id = ur.role_id
     INNER JOIN users u ON u.id = ur.user_id
     WHERE r.slug = 'superadmin' AND u.deleted_at IS NULL"
)->fetchColumn();

if ($count > 0) {
    fwrite(STDERR, "Superadmin already exists. Use the authenticated account-management workflow.\n");
    exit(3);
}

$id = (new UserManagementService($db))->createSuperadmin($name, $email, $password, null);
fwrite(STDOUT, "Initial Superadmin created. User ID: {$id}\n");
