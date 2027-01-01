<?php

declare(strict_types=1);

use App\Core\Database;
use App\Security\SecretCipher;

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
        $rekeyCount = 0;
        $rotateV2 = (string) ($_ENV['ROUTER_CREDENTIAL_ENCRYPTION_KEY_PREVIOUS'] ?? '') !== '';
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
                $plaintext = SecretCipher::decrypt($payload);
                if ($rotateV2) {
                    $replacement = SecretCipher::encrypt($plaintext);
                    $rekeyCount++;
                    if ($apply) {
                        $update->execute(['ciphertext' => $replacement, 'id' => (int) $row['id']]);
                        if ($update->rowCount() !== 1) {
                            throw new RuntimeException('A router credential row could not be re-keyed.');
                        }
                    }
                } else {
                    $currentCount++;
                }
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
            sprintf("%s: %d legacy v1 credential(s) ready to migrate; %d v2 credential(s) ready to re-key; %d v2 credential(s) left unchanged.\\n", $mode, $legacyCount, $rekeyCount, $currentCount)
        );
        if (!$apply && ($legacyCount > 0 || $rekeyCount > 0)) {
            fwrite(STDOUT, "Run with --apply to update all selected credentials in one transaction. If a previous key is configured, every v2 credential is re-encrypted with the current key.\\n");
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
