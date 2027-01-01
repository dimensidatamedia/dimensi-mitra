<?php

declare(strict_types=1);

use App\Core\Database;
use App\Security\SecretCipher;
use Throwable;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This command can only run in CLI.\n");
    exit(1);
}

$apply = in_array('--apply', $argv, true);
if (in_array('--dry-run', $argv, true) && $apply) {
    fwrite(STDERR, "Choose either --dry-run or --apply, not both.\n");
    exit(2);
}

try {
    $bootstrap = require dirname(__DIR__) . '/bootstrap/app.php';
    $db = Database::connection($bootstrap['config']['database']);
    $lockName = 'dimensi_mitra_router_credential_key_rotation';
    $lock = (int) $db->query('SELECT GET_LOCK(' . $db->quote($lockName) . ', 10)')->fetchColumn();

    if ($lock !== 1) {
        throw new RuntimeException('Could not acquire router credential rotation lock.');
    }

    try {
        $db->beginTransaction();
        $rows = $db->query(
            'SELECT id, api_password_ciphertext FROM routers ORDER BY id FOR UPDATE'
        )->fetchAll(PDO::FETCH_ASSOC);

        $legacyCount = 0;
        $currentCount = 0;
        $update = $db->prepare(
            'UPDATE routers SET api_password_ciphertext = :ciphertext WHERE id = :id'
        );

        foreach ($rows as $row) {
            $payload = (string) $row['api_password_ciphertext'];
            if (str_starts_with($payload, 'v1:')) {
                $plaintext = SecretCipher::decrypt($payload);
                $replacement = SecretCipher::encrypt($plaintext);
                $legacyCount++;
                if ($apply) {
                    $update->execute(['ciphertext' => $replacement, 'id' => (int) $row['id']]);
                    if ($update->rowCount() !== 1) {
                        throw new RuntimeException('A router credential row could not be updated.');
                    }
                }
            } elseif (str_starts_with($payload, 'v2:')) {
                SecretCipher::decrypt($payload);
                $currentCount++;
            } else {
                throw new RuntimeException('An unsupported router credential format was found.');
            }
        }

        if ($apply) {
            $db->commit();
        } else {
            $db->rollBack();
        }

        $mode = $apply ? 'APPLIED' : 'DRY RUN';
        fwrite(
            STDOUT,
            sprintf("%s: %d legacy credential(s) ready to rotate; %d already use v2.\n", $mode, $legacyCount, $currentCount)
        );
        if (!$apply && $legacyCount > 0) {
            fwrite(STDOUT, "Run with --apply to update all credentials in one transaction.\n");
        }
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    } finally {
        $db->query('SELECT RELEASE_LOCK(' . $db->quote($lockName) . ')');
    }
} catch (Throwable $exception) {
    fwrite(STDERR, 'Router credential key rotation failed: ' . $exception->getMessage() . "\n");
    exit(1);
}
