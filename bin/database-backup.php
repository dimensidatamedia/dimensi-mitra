<?php

declare(strict_types=1);

use App\Backups\EncryptedDatabaseBackupService;
use App\Core\Database;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

$options = getopt('', ['create', 'restore:', 'database:', 'confirm']);
try {
    $app = require dirname(__DIR__) . '/bootstrap/app.php';
    $backupDirectory = (string) ($_ENV['BACKUP_DIR'] ?? '');
    $backupKey = (string) ($_ENV['BACKUP_ENCRYPTION_KEY'] ?? '');
    if ($backupDirectory === '' || $backupKey === '') {
        throw new RuntimeException('Set BACKUP_DIR and BACKUP_ENCRYPTION_KEY in the protected environment.');
    }
    $service = new EncryptedDatabaseBackupService(
        Database::connection($app['config']['database']),
        $app['config']['database'],
        $backupDirectory,
        $backupKey
    );

    if (isset($options['create'])) {
        $result = $service->create(null);
        fwrite(STDOUT, json_encode($result, JSON_UNESCAPED_SLASHES) . PHP_EOL);
        exit(0);
    }

    if (isset($options['restore'])) {
        $database = (string) ($options['database'] ?? '');
        $service->restore((string) $options['restore'], $database, isset($options['confirm']));
        fwrite(STDOUT, 'Restore completed for database ' . $database . PHP_EOL);
        exit(0);
    }

    fwrite(STDERR, "Usage: php bin/database-backup.php --create\n");
    fwrite(STDERR, "   or: php bin/database-backup.php --restore=FILE --database=EXACT_DB_NAME --confirm\n");
    exit(2);
} catch (Throwable $exception) {
    fwrite(STDERR, 'Database backup operation failed: ' . mb_substr($exception->getMessage(), 0, 350) . PHP_EOL);
    exit(1);
}
