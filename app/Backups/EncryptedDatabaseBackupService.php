<?php

declare(strict_types=1);

namespace App\Backups;

use PDO;
use RuntimeException;
use Throwable;

final class EncryptedDatabaseBackupService
{
    private const MAGIC = "DMBK1";
    private const CHUNK_SIZE = 65536;

    public function __construct(
        private readonly PDO $db,
        private readonly array $database,
        private readonly string $directory,
        private readonly string $encryptionSecret
    ) {
        if (strlen($this->encryptionSecret) < 32) {
            throw new RuntimeException('BACKUP_ENCRYPTION_KEY must contain at least 32 characters.');
        }
        if (!preg_match('/^[A-Za-z0-9_-]+$/D', (string) ($this->database['database'] ?? ''))) {
            throw new RuntimeException('Invalid database name.');
        }
        $root = realpath(dirname(__DIR__, 2));
        $target = $this->directory;
        if ($target === '' || !str_starts_with($target, DIRECTORY_SEPARATOR) || rtrim($target, DIRECTORY_SEPARATOR) === '') {
            throw new RuntimeException('BACKUP_DIR must be a dedicated absolute directory outside the web root.');
        }
        $public = $root === false ? false : realpath($root . '/public');
        $candidate = $target;
        while (!is_dir($candidate) && dirname($candidate) !== $candidate) $candidate = dirname($candidate);
        $resolvedParent = realpath($candidate);
        if ($resolvedParent === false || ($public !== false && ($resolvedParent === $public || str_starts_with($resolvedParent . DIRECTORY_SEPARATOR, $public . DIRECTORY_SEPARATOR)))) {
            throw new RuntimeException('Backup directory must be outside the public web root.');
        }
    }

    public function create(?int $actorId = null): array
    {
        $this->ensureDirectory();
        $insert = $this->db->prepare(
            "INSERT INTO backup_jobs (status, database_name, created_by, started_at)
             VALUES ('running', :database, :actor, UTC_TIMESTAMP())"
        );
        $insert->execute(['database' => $this->database['database'], 'actor' => $actorId]);
        $id = (int) $this->db->lastInsertId();
        $name = sprintf('dimensi-mitra-%d-%s.dmbak', $id, gmdate('Ymd-His'));
        $finalPath = $this->directory . DIRECTORY_SEPARATOR . $name;
        $temporaryPath = $finalPath . '.partial';
        $stderrPath = $this->directory . DIRECTORY_SEPARATOR . '.backup-' . $id . '.stderr';

        try {
            $this->encryptDump($temporaryPath, $stderrPath);
            if (!rename($temporaryPath, $finalPath)) throw new RuntimeException('Cannot finalize encrypted backup file.');
            $this->securePrivateFile($finalPath);
            $size = filesize($finalPath);
            $hash = hash_file('sha256', $finalPath);
            if ($size === false || $hash === false) {
                throw new RuntimeException('Cannot verify the completed backup file.');
            }
            $update = $this->db->prepare(
                "UPDATE backup_jobs SET status = 'completed', backup_file = :file,
                    file_size_bytes = :size, sha256 = :hash, finished_at = UTC_TIMESTAMP()
                 WHERE id = :id"
            );
            $update->execute(['file' => $name, 'size' => $size, 'hash' => $hash, 'id' => $id]);
            return ['id' => $id, 'file' => $name, 'size' => $size, 'sha256' => $hash];
        } catch (Throwable $exception) {
            @unlink($temporaryPath);
            @unlink($finalPath);
            $message = mb_substr($exception->getMessage(), 0, 450);
            $update = $this->db->prepare(
                "UPDATE backup_jobs SET status = 'failed', error_message = :error,
                    finished_at = UTC_TIMESTAMP() WHERE id = :id"
            );
            $update->execute(['error' => $message, 'id' => $id]);
            throw $exception;
        } finally {
            @unlink($stderrPath);
        }
    }

    public function restore(string $fileName, string $expectedDatabase, bool $confirmed): void
    {
        $this->assertPrivateDirectory();
        if (!$confirmed) throw new RuntimeException('Restore requires explicit --confirm.');
        if ($expectedDatabase !== $this->database['database']) {
            throw new RuntimeException('Typed database name does not match the configured database.');
        }
        if ($fileName === '' || basename($fileName) !== $fileName || !preg_match('/^dimensi-mitra-[0-9]+-[0-9]{8}-[0-9]{6}\.dmbak$/', $fileName)) {
            throw new RuntimeException('Invalid backup file name.');
        }
        $lookup = $this->db->prepare(
            "SELECT id, backup_file, sha256, database_name FROM backup_jobs
             WHERE backup_file = :file AND status IN ('completed', 'restored') LIMIT 1"
        );
        $lookup->execute(['file' => $fileName]);
        $record = $lookup->fetch(PDO::FETCH_ASSOC);
        if (!$record || $record['database_name'] !== $expectedDatabase) {
            throw new RuntimeException('Backup record does not match the target database.');
        }
        $path = $this->directory . DIRECTORY_SEPARATOR . $fileName;
        $real = realpath($path);
        $base = realpath($this->directory);
        if ($real === false || $base === false || dirname($real) !== $base ||
            !hash_equals((string) $record['sha256'], (string) hash_file('sha256', $real))) {
            throw new RuntimeException('Backup file is missing or its integrity check failed.');
        }

        $sqlPath = tempnam(sys_get_temp_dir(), 'dm-restore-');
        if ($sqlPath === false) throw new RuntimeException('Cannot create temporary restore file.');
        $this->securePrivateFile($sqlPath);
        try {
            $this->decryptToSql($real, $sqlPath);
            $this->importSql($sqlPath);
            $update = $this->db->prepare(
                "UPDATE backup_jobs SET status = 'restored' WHERE id = :id"
            );
            $update->execute(['id' => (int) $record['id']]);
        } finally {
            @unlink($sqlPath);
        }
    }

    public function recent(int $limit = 30): array
    {
        $limit = max(1, min(100, $limit));
        return $this->db->query(
            'SELECT id, status, backup_file, file_size_bytes, sha256, database_name,
                started_at, finished_at, error_message
             FROM backup_jobs ORDER BY id DESC LIMIT ' . $limit
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    private function securePrivateFile(string $path): void
    {
        if (!chmod($path, 0600)) {
            throw new RuntimeException('Cannot secure private file permissions.');
        }
        clearstatcache(true, $path);
        $permissions = fileperms($path);
        if ($permissions === false || ($permissions & 0777) !== 0600) {
            throw new RuntimeException('Private file permissions are not securely restricted.');
        }
    }

    private function assertPrivateDirectory(): void
    {
        if (is_link($this->directory) || !is_dir($this->directory)) {
            throw new RuntimeException('Backup directory must exist and must not be a symbolic link.');
        }
        $permissions = fileperms($this->directory);
        if ($permissions === false || ($permissions & 0077) !== 0) {
            throw new RuntimeException('Existing backup directory must already have private permissions (no group or other access).');
        }
    }

    private function ensureDirectory(): void
    {
        if (is_dir($this->directory) || is_link($this->directory)) {
            $this->assertPrivateDirectory();
            return;
        }

        if (file_exists($this->directory) || !mkdir($this->directory, 0700, true)) {
            throw new RuntimeException('Cannot create backup directory.');
        }
        if (!chmod($this->directory, 0700)) {
            throw new RuntimeException('Cannot secure backup directory permissions.');
        }
    }

    private function processEnvironment(): array
    {
        $env = getenv();
        if (!is_array($env)) $env = [];
        foreach ($_SERVER as $key => $value) if (is_string($value)) $env[$key] = $value;
        foreach ($_ENV as $key => $value) if (is_string($value)) $env[$key] = $value;
        $env['MYSQL_PWD'] = (string) $this->database['password'];
        return $env;
    }

    private function command(string $binary): array
    {
        if ($binary === 'mariadb-dump') {
            foreach (['/usr/bin/mariadb-dump', '/usr/local/bin/mariadb-dump', '/usr/bin/mysqldump'] as $candidate) {
                if (is_executable($candidate)) { $binary = $candidate; break; }
            }
        } elseif ($binary === 'mariadb') {
            foreach (['/usr/bin/mariadb', '/usr/local/bin/mariadb', '/usr/bin/mysql'] as $candidate) {
                if (is_executable($candidate)) { $binary = $candidate; break; }
            }
        }
        return [
            $binary,
            '--host=' . $this->database['host'],
            '--port=' . (int) ($this->database['port'] ?? 3306),
            '--user=' . $this->database['username'],
            '--default-character-set=utf8mb4',
        ];
    }

    private function encryptDump(string $path, string $stderrPath): void
    {
        $salt = random_bytes(16);
        $key = hash_hkdf('sha256', $this->encryptionSecret, 32, 'DIMENSI-MITRA-BACKUP-v1', $salt);
        $output = fopen($path, 'xb');
        $error = fopen($stderrPath, 'wb');
        if (!$output || !$error) throw new RuntimeException('Cannot open backup output.');
        $this->writeAll($output, self::MAGIC . $salt);
        $command = array_merge($this->command('mariadb-dump'), [
            '--single-transaction', '--routines', '--triggers', '--events', '--hex-blob',
            (string) $this->database['database'],
        ]);
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => $error], $pipes, null, $this->processEnvironment());
        if (!is_resource($process)) throw new RuntimeException('Cannot start mariadb-dump.');
        fclose($pipes[0]);
        $index = 0;
        try {
            while (!feof($pipes[1])) {
                $plain = fread($pipes[1], self::CHUNK_SIZE);
                if ($plain === false) throw new RuntimeException('Cannot read database dump stream.');
                if ($plain === '') continue;
                $iv = random_bytes(12);
                $tag = '';
                $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, pack('N', $index), 16);
                if ($cipher === false) throw new RuntimeException('Cannot encrypt database dump chunk.');
                $this->writeAll($output, pack('N', strlen($cipher)) . $iv . $tag . $cipher);
                $index++;
            }
            fclose($pipes[1]);
            $exit = proc_close($process);
            if ($exit !== 0) throw new RuntimeException('mariadb-dump failed; verify client installation and database access.');
            $this->writeAll($output, pack('N', 0));
        } catch (Throwable $exception) {
            if (isset($pipes[1]) && is_resource($pipes[1])) fclose($pipes[1]);
            proc_terminate($process);
            proc_close($process);
            throw $exception;
        } finally {
            fclose($output);
            fclose($error);
        }
    }

    private function decryptToSql(string $backupPath, string $sqlPath): void
    {
        $input = fopen($backupPath, 'rb');
        $output = fopen($sqlPath, 'wb');
        if (!$input || !$output) {
            if (is_resource($input)) fclose($input);
            if (is_resource($output)) fclose($output);
            throw new RuntimeException('Cannot open backup for restore.');
        }
        try {
            $header = $this->readExact($input, 21, 'Truncated backup header.');
            if (substr($header, 0, 5) !== self::MAGIC) {
                throw new RuntimeException('Unsupported or damaged backup format.');
            }
            $salt = substr($header, 5, 16);
            $key = hash_hkdf('sha256', $this->encryptionSecret, 32, 'DIMENSI-MITRA-BACKUP-v1', $salt);
            $index = 0;
            $ended = false;
            while (true) {
                $lengthBytes = $this->readExact($input, 4, 'Backup stream is incomplete or truncated.');
                $length = unpack('Nlength', $lengthBytes)['length'];
                if ($length === 0) {
                    $ended = true;
                    if (fread($input, 1) !== '') {
                        throw new RuntimeException('Backup contains unexpected data after its terminator.');
                    }
                    break;
                }
                if ($length > self::CHUNK_SIZE) {
                    throw new RuntimeException('Invalid backup chunk size.');
                }
                $iv = $this->readExact($input, 12, 'Truncated backup chunk IV.');
                $tag = $this->readExact($input, 16, 'Truncated backup chunk authentication tag.');
                $cipher = $this->readExact($input, $length, 'Truncated encrypted backup chunk.');
                $plain = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, pack('N', $index));
                if ($plain === false) {
                    throw new RuntimeException('Backup authentication failed; wrong key or corrupted file.');
                }
                $this->writeAll($output, $plain);
                $index++;
            }
            if (!$ended || $index === 0) {
                throw new RuntimeException('Backup stream is incomplete.');
            }
            if (!fflush($output)) {
                throw new RuntimeException('Cannot flush restored SQL data.');
            }
        } finally {
            fclose($input);
            fclose($output);
        }
    }

    private function readExact($stream, int $length, string $error): string
    {
        $data = '';
        while (strlen($data) < $length && !feof($stream)) {
            $chunk = fread($stream, $length - strlen($data));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $data .= $chunk;
        }
        if (strlen($data) !== $length) {
            throw new RuntimeException($error);
        }
        return $data;
    }

    private function writeAll($stream, string $data): void
    {
        $offset = 0;
        $length = strlen($data);
        while ($offset < $length) {
            $written = fwrite($stream, substr($data, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('Cannot write complete backup data.');
            }
            $offset += $written;
        }
    }

    private function importSql(string $sqlPath): void
    {
        $command = array_merge($this->command('mariadb'), [(string) $this->database['database']]);
        $errorPath = tempnam(sys_get_temp_dir(), 'dm-import-error-');
        if ($errorPath === false) {
            throw new RuntimeException('Cannot create temporary database restore log.');
        }
        $input = fopen($sqlPath, 'rb');
        $error = fopen($errorPath, 'wb');
        if (!$input || !$error) {
            if (is_resource($input)) fclose($input);
            if (is_resource($error)) fclose($error);
            @unlink($errorPath);
            throw new RuntimeException('Cannot prepare database restore process.');
        }
        $process = null;
        try {
            $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => $error], $pipes, null, $this->processEnvironment());
            if (!is_resource($process)) {
                throw new RuntimeException('Cannot start database restore client.');
            }
            fclose($pipes[1]);
            $expectedBytes = filesize($sqlPath);
            $copied = stream_copy_to_stream($input, $pipes[0]);
            $streamFailed = $expectedBytes === false || $copied === false || $copied !== $expectedBytes;
            fclose($pipes[0]);
            fclose($input);
            fclose($error);
            $exit = proc_close($process);
            $process = null;
            $errorText = (string) file_get_contents($errorPath);
            if ($streamFailed || $exit !== 0) {
                $reason = $streamFailed ? 'SQL stream ended before all data was sent' : 'database client exited with code ' . $exit;
                throw new RuntimeException('Database restore failed (' . $reason . '): ' . mb_substr($errorText, 0, 500));
            }
        } finally {
            if (is_resource($input)) fclose($input);
            if (is_resource($error)) fclose($error);
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
            @unlink($errorPath);
        }
    }
}
