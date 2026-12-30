<?php

declare(strict_types=1);

namespace App\Sync;

use App\Routers\RouterManagementService;
use App\Routers\RouterOsApiClient;
use PDO;
use RuntimeException;
use Throwable;

final class RouterInventoryReconciliationService
{
    public function __construct(
        private readonly PDO $db,
        private readonly RouterManagementService $routers
    ) {
    }

    /**
     * Pure comparison helper, also used by protocol-independent tests.
     *
     * @return array<int,array{type:string,severity:string,username:string,voucher_id:?int,details:array}>
     */
    public static function compare(array $sqlVouchers, array $routerUsers): array
    {
        $sqlByName = [];
        foreach ($sqlVouchers as $voucher) {
            $name = (string) ($voucher['username'] ?? '');
            if ($name !== '') $sqlByName[$name] = $voucher;
        }

        $routerByName = [];
        foreach ($routerUsers as $user) {
            $name = (string) ($user['username'] ?? '');
            if ($name !== '') $routerByName[$name][] = $user;
        }

        $anomalies = [];
        foreach ($routerByName as $username => $matches) {
            if (count($matches) > 1) {
                $anomalies[] = [
                    'type' => 'duplicate_router_username',
                    'severity' => 'critical',
                    'username' => $username,
                    'voucher_id' => isset($sqlByName[$username]) ? (int) $sqlByName[$username]['id'] : null,
                    'details' => ['router_entries' => count($matches)],
                ];
            }
        }

        foreach ($sqlByName as $username => $voucher) {
            $routerMatches = $routerByName[$username] ?? [];
            if ($routerMatches === []) {
                $status = (string) ($voucher['status'] ?? '');
                if (in_array($status, ['active', 'pending', 'unknown'], true)) {
                    $anomalies[] = [
                        'type' => 'sql_missing_on_router',
                        'severity' => $status === 'active' ? 'critical' : 'warning',
                        'username' => $username,
                        'voucher_id' => (int) $voucher['id'],
                        'details' => ['sql_status' => $status, 'expected_profile' => $voucher['router_profile_name']],
                    ];
                }
                continue;
            }

            $routerUser = $routerMatches[0];
            if ((string) ($routerUser['profile'] ?? '') !== (string) $voucher['router_profile_name']) {
                $anomalies[] = [
                    'type' => 'profile_mismatch',
                    'severity' => 'warning',
                    'username' => $username,
                    'voucher_id' => (int) $voucher['id'],
                    'details' => ['sql_profile' => $voucher['router_profile_name'], 'router_profile' => $routerUser['profile'] ?? null],
                ];
            }
            if ((string) ($routerUser['comment'] ?? '') !== (string) $voucher['router_comment']) {
                $anomalies[] = [
                    'type' => 'comment_mismatch',
                    'severity' => 'warning',
                    'username' => $username,
                    'voucher_id' => (int) $voucher['id'],
                    'details' => ['sql_comment' => $voucher['router_comment'], 'router_comment' => $routerUser['comment'] ?? null],
                ];
            }
            $routerDisabled = filter_var($routerUser['disabled'] ?? false, FILTER_VALIDATE_BOOL);
            $sqlDisabled = (string) ($voucher['status'] ?? '') === 'disabled';
            if ($routerDisabled !== $sqlDisabled) {
                $anomalies[] = [
                    'type' => 'disabled_mismatch',
                    'severity' => 'warning',
                    'username' => $username,
                    'voucher_id' => (int) $voucher['id'],
                    'details' => ['sql_disabled' => $sqlDisabled, 'router_disabled' => $routerDisabled],
                ];
            }
        }

        foreach ($routerByName as $username => $matches) {
            if (!isset($sqlByName[$username])) {
                $anomalies[] = [
                    'type' => 'router_unknown_user',
                    'severity' => 'warning',
                    'username' => $username,
                    'voucher_id' => null,
                    'details' => [
                        'router_entries' => count($matches),
                        'profile' => $matches[0]['profile'] ?? null,
                        'comment' => $matches[0]['comment'] ?? null,
                        'disabled' => filter_var($matches[0]['disabled'] ?? false, FILTER_VALIDATE_BOOL),
                    ],
                ];
            }
        }

        return $anomalies;
    }

    /**
     * Reads router inventory and compares it with SQL. It never writes to RouterOS.
     */
    public function reconcileRouter(int $routerId): array
    {
        $lockName = 'dm_inventory_' . $routerId;
        $lock = $this->db->prepare('SELECT GET_LOCK(:name, 0)');
        $lock->execute(['name' => $lockName]);
        if ((int) $lock->fetchColumn() !== 1) {
            throw new RuntimeException('Rekonsiliasi router ini sedang berjalan di worker lain.');
        }

        try {
            $credentials = $this->routers->connectionCredentials($routerId);
            $client = new RouterOsApiClient($credentials['address'], $credentials['port'], $credentials['tls'], 15);
            $routerUsers = $client->listDimensiVoucherInventory($credentials['username'], $credentials['password']);

            $sql = $this->db->prepare(
                "SELECT id, username, router_profile_name, router_comment, status
                 FROM vouchers WHERE router_id = :router
                 ORDER BY id"
            );
            $sql->execute(['router' => $routerId]);
            $sqlVouchers = $sql->fetchAll(PDO::FETCH_ASSOC);
            $anomalies = self::compare($sqlVouchers, $routerUsers);

            $this->db->beginTransaction();
            try {
                $upsert = $this->db->prepare(
                    "INSERT INTO sync_anomalies
                        (router_id, voucher_id, anomaly_type, severity, fingerprint, active_fingerprint, username, details_json,
                         status, first_seen_at, last_seen_at, occurrences)
                     VALUES
                        (:router, :voucher, :type, :severity, :fingerprint, :active_fingerprint, :username, :details,
                         'open', UTC_TIMESTAMP(), UTC_TIMESTAMP(), 1)
                     ON DUPLICATE KEY UPDATE
                        voucher_id = VALUES(voucher_id), severity = VALUES(severity),
                        details_json = VALUES(details_json), last_seen_at = UTC_TIMESTAMP(),
                        occurrences = occurrences + 1"
                );

                $activeFingerprints = [];
                foreach ($anomalies as $anomaly) {
                    $fingerprint = hash('sha256', implode('|', [
                        $routerId, $anomaly['type'], $anomaly['username'], $anomaly['voucher_id'] ?? 'none',
                    ]));
                    $activeFingerprints[] = $fingerprint;
                    $upsert->execute([
                        'router' => $routerId,
                        'voucher' => $anomaly['voucher_id'],
                        'type' => $anomaly['type'],
                        'severity' => $anomaly['severity'],
                        'fingerprint' => $fingerprint,
                        'active_fingerprint' => $fingerprint,
                        'username' => $anomaly['username'],
                        'details' => json_encode($anomaly['details'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                    ]);
                }

                $open = $this->db->prepare(
                    "SELECT id, fingerprint FROM sync_anomalies WHERE router_id = :router AND status = 'open'"
                );
                $open->execute(['router' => $routerId]);
                $resolve = $this->db->prepare(
                    "UPDATE sync_anomalies SET status = 'resolved', active_fingerprint = NULL, resolved_at = UTC_TIMESTAMP(),
                     resolution_note = 'Tidak ditemukan pada hasil rekonsiliasi terbaru.'
                     WHERE id = :id AND status = 'open'"
                );
                foreach ($open->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    if (!in_array($row['fingerprint'], $activeFingerprints, true)) {
                        $resolve->execute(['id' => $row['id']]);
                    }
                }

                $this->db->commit();
            } catch (Throwable $exception) {
                if ($this->db->inTransaction()) $this->db->rollBack();
                throw $exception;
            }

            return [
                'router_id' => $routerId,
                'sql_vouchers' => count($sqlVouchers),
                'router_vouchers' => count($routerUsers),
                'anomalies' => count($anomalies),
                'by_type' => array_count_values(array_column($anomalies, 'type')),
            ];
        } finally {
            $release = $this->db->prepare('SELECT RELEASE_LOCK(:name)');
            $release->execute(['name' => $lockName]);
        }
    }

    public function listActiveRouterIds(): array
    {
        return array_map('intval', $this->db->query(
            "SELECT id FROM routers WHERE status = 'active' AND deleted_at IS NULL ORDER BY id"
        )->fetchAll(PDO::FETCH_COLUMN));
    }
}
