<?php

declare(strict_types=1);

use App\Core\Database;

$bootstrap = require dirname(__DIR__) . '/bootstrap/app.php';

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This command can only run in CLI.\n");
    exit(1);
}

$config = $bootstrap['config']['database'];
$db = Database::connection($config);

function splitMigrationSql(string $sql): array
{
    $statements = [];
    $buffer = '';
    $quote = null;
    $lineComment = false;
    $blockComment = false;
    $length = strlen($sql);

    for ($i = 0; $i < $length; $i++) {
        $char = $sql[$i];
        $next = $sql[$i + 1] ?? '';

        if ($lineComment) {
            if ($char === "\n") {
                $lineComment = false;
                $buffer .= "\n";
            }
            continue;
        }

        if ($blockComment) {
            if ($char === '*' && $next === '/') {
                $blockComment = false;
                $i++;
            }
            continue;
        }

        if ($quote !== null) {
            $buffer .= $char;
            if ($char === '\\' && $quote !== '`' && $i + 1 < $length) {
                $buffer .= $sql[++$i];
                continue;
            }
            if ($char === $quote) {
                if (($sql[$i + 1] ?? '') === $quote) {
                    $buffer .= $sql[++$i];
                } else {
                    $quote = null;
                }
            }
            continue;
        }

        if ($char === '-' && $next === '-' && (($sql[$i + 2] ?? ' ') <= ' ')) {
            $lineComment = true;
            $i++;
            continue;
        }
        if ($char === '#') {
            $lineComment = true;
            continue;
        }
        if ($char === '/' && $next === '*') {
            $blockComment = true;
            $i++;
            continue;
        }
        if ($char === "'" || $char === '"' || $char === '`') {
            $quote = $char;
            $buffer .= $char;
            continue;
        }
        if ($char === ';') {
            $statement = trim($buffer);
            if ($statement !== '') {
                $statements[] = $statement;
            }
            $buffer = '';
            continue;
        }
        $buffer .= $char;
    }

    $statement = trim($buffer);
    if ($statement !== '') {
        $statements[] = $statement;
    }

    if ($quote !== null || $blockComment) {
        throw new RuntimeException('Unterminated SQL quote or block comment in migration.');
    }

    return $statements;
}

$lockName = 'dimensi_mitra_schema_migrations';
$lock = (int) $db->query("SELECT GET_LOCK(" . $db->quote($lockName) . ", 10)")->fetchColumn();

if ($lock !== 1) {
    fwrite(STDERR, "Could not acquire migration lock. Another migration may be running.\n");
    exit(1);
}

try {
    $db->exec(
        "CREATE TABLE IF NOT EXISTS schema_migrations (
            migration VARCHAR(190) NOT NULL,
            checksum CHAR(64) NOT NULL,
            applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (migration)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $directory = dirname(__DIR__) . '/database/migrations';
    $files = glob($directory . '/*.sql') ?: [];
    sort($files, SORT_STRING);

    if ($files === []) {
        throw new RuntimeException('No migration SQL files were found.');
    }

    $applied = $db->prepare('SELECT checksum FROM schema_migrations WHERE migration = :migration');
    $record = $db->prepare('INSERT INTO schema_migrations (migration, checksum) VALUES (:migration, :checksum)');

    foreach ($files as $file) {
        $name = basename($file);
        $sql = file_get_contents($file);
        if ($sql === false) {
            throw new RuntimeException("Cannot read migration: {$name}");
        }

        $checksum = hash('sha256', $sql);
        $applied->execute(['migration' => $name]);
        $existing = $applied->fetchColumn();

        if ($existing !== false) {
            if (!hash_equals((string) $existing, $checksum)) {
                throw new RuntimeException("Checksum mismatch for already-applied migration: {$name}");
            }
            fwrite(STDOUT, "SKIP  {$name}\n");
            continue;
        }

        fwrite(STDOUT, "APPLY {$name}\n");
        foreach (splitMigrationSql($sql) as $statement) {
            $db->exec($statement);
        }

        $record->execute(['migration' => $name, 'checksum' => $checksum]);
        fwrite(STDOUT, "DONE  {$name}\n");
    }

    fwrite(STDOUT, "Migration process completed successfully.\n");
} finally {
    $db->query("SELECT RELEASE_LOCK(" . $db->quote($lockName) . ")");
}
