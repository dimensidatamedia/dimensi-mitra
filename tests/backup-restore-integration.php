<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use App\\Backups\\EncryptedDatabaseBackupService;

$dsn = (string) (getenv('TEST_DB_DSN') ?: '');
$user = (string) (getenv('TEST_DB_USER') ?: '');
$password = (string) (getenv('TEST_DB_PASSWORD') ?: '');
if (!preg_match('/^mysql:host=([^;]+);dbname=([^;]+)(?:;port=([0-9]+))?(?:;|$)/', $dsn, $matches)) {
    throw new RuntimeException('TEST_DB_DSN must identify a MySQL host and database.');
}
$database = [
    'host' => $matches[1],
    'database' => $matches[2],
    'port' => isset($matches[3]) ? (int) $matches[3] : 3306,
    'username' => $user,
    'password' => $password,
];
$db = new PDO($dsn, $user, $password, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

$tests = 0;
$assert = static function (bool $condition, string $message) use (&$tests): void {
    $tests++;
    if (!$condition) {
        throw new RuntimeException('Test failed: ' . $message);
    }
};

$directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dm-restore-drill-' . bin2hex(random_bytes(8));
if (!mkdir($directory, 0700)) {
    throw new RuntimeException('Cannot create isolated backup directory.');
}
$backupFile = null;
$jobId = null;
$table = 'backup_restore_drill';

try {
    $db->exec('DROP TABLE IF EXISTS ' . $table);
    $db->exec(
        'CREATE TABLE ' . $table . ' (
            id INT UNSIGNED NOT NULL PRIMARY KEY,
            marker VARCHAR(100) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );
    $insert = $db->prepare('INSERT INTO ' . $table . ' (id, marker) VALUES (1, :marker)');
    $insert->execute(['marker' => 'before-backup']);

    $service = new EncryptedDatabaseBackupService(
        $db,
        $database,
        $directory,
        str_repeat('ci-backup-restore-secret-', 2)
    );
    $backup = $service->create(null);
    $backupFile = $backup['file'];
    $jobId = (int) $backup['id'];

    $assert(is_file($directory . DIRECTORY_SEPARATOR . $backupFile), 'backup command creates an encrypted backup file');
    clearstatcache(true, $directory . DIRECTORY_SEPARATOR . $backupFile);
    $assert(
        (fileperms($directory . DIRECTORY_SEPARATOR . $backupFile) & 0777) === 0600,
        'created backup file is private'
    );

    $db->exec("UPDATE {$table} SET marker = 'after-backup' WHERE id = 1");
    $assert(
        $db->query('SELECT marker FROM ' . $table . ' WHERE id = 1')->fetchColumn() === 'after-backup',
        'test database is changed after backup creation'
    );

    $service->restore($backupFile, $database['database'], true);
    $restoredMarker = $db->query('SELECT marker FROM ' . $table . ' WHERE id = 1')->fetchColumn();
    $assert($restoredMarker === 'before-backup', 'real MariaDB restore returns the database to its backed-up state');

    $status = $db->prepare('SELECT status FROM backup_jobs WHERE id = :id');
    $status->execute(['id' => $jobId]);
    $assert($status->fetchColumn() === 'restored', 'restore catalog records successful completion');
} finally {
    $db->exec('DROP TABLE IF EXISTS ' . $table);
    if ($jobId !== null) {
        $delete = $db->prepare('DELETE FROM backup_jobs WHERE id = :id');
        $delete->execute(['id' => $jobId]);
    }
    if ($backupFile !== null) {
        @unlink($directory . DIRECTORY_SEPARATOR . $backupFile);
    }
    @rmdir($directory);
}

fwrite(STDOUT, "Passed {$tests} isolated MariaDB backup/restore integration checks." . PHP_EOL);
