<?php

declare(strict_types=1);

namespace App\\Vouchers;

use App\\Routers\\RouterManagementService;
use App\\Routers\\RouterOsApiClient;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

final class VoucherManagementService
{
    public function __construct(
        private readonly PDO $db,
        private readonly RouterManagementService $routers
    ) {
    }

    public function generateBatch(int $routerId, int $packageId, int $quantity, string $prefix, int $actorId): array
    {
        if ($quantity < 1 || $quantity > 100) throw new RuntimeException('Jumlah voucher harus 1–100.');
        $prefix = strtoupper(trim($prefix));
        if ($prefix !== '' && !preg_match('/^[A-Z0-9]{1,8}$/', $prefix)) {
            throw new RuntimeException('Prefix hanya boleh 1–8 karakter A–Z atau 0–9.');
        }

        $statement = $this->db->prepare(
            "SELECT r.id AS router_id, r.vpn_address, r.api_port, r.api_tls,
                    rpm.router_profile_name, p.id AS package_id, p.code, p.name,
                    p.validity_seconds, p.data_limit_bytes, p.hpp_price, p.sell_price,
                    (SELECT ra.agent_id FROM router_agent_assignments ra
                     WHERE ra.router_id = r.id AND ra.ended_at IS NULL LIMIT 1) AS owner_agent_id
             FROM routers r
             INNER JOIN router_package_profiles rpm ON rpm.router_id = r.id AND rpm.package_id = :package_id
             INNER JOIN packages p ON p.id = rpm.package_id
             WHERE r.id = :router_id AND r.status = 'active' AND r.deleted_at IS NULL
               AND p.status = 'active' AND p.deleted_at IS NULL"
        );
        $statement->execute(['router_id' => $routerId, 'package_id' => $packageId]);
        $mapping = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($mapping)) throw new RuntimeException('Router aktif dan pemetaan profil paket tidak ditemukan.');

        $credentials = $this->routers->connectionCredentials($routerId);
        $client = new RouterOsApiClient($credentials['address'], $credentials['port'], $credentials['tls'], 8);
        $created = [];
        $errors = [];

        for ($i = 0; $i < $quantity; $i++) {
            $username = $this->newUsername($prefix);
            $password = strtoupper(bin2hex(random_bytes(6)));
            $comment = 'dimensi-mitra|pkg=' . $mapping['code'] . '|voucher=' . $username;
            $voucherId = null;

            for ($attempt = 0; $attempt < 5; $attempt++) {
                try {
                    $insert = $this->db->prepare(
                        "INSERT INTO vouchers
                            (router_id, package_id, owner_agent_id, created_by, username, password_ciphertext,
                             router_profile_name, package_code_snapshot, package_name_snapshot,
                             validity_seconds, data_limit_bytes, hpp_price, sell_price, router_comment, status)
                         VALUES
                            (:router, :package, :agent, :actor, :username, :password,
                             :profile, :package_code, :package_name, :validity, :data_limit,
                             :hpp, :sell, :comment, 'pending')"
                    );
                    $insert->execute([
                        'router' => $routerId,
                        'package' => $packageId,
                        'agent' => $mapping['owner_agent_id'],
                        'actor' => $actorId,
                        'username' => $username,
                        'password' => VoucherSecretCipher::encrypt($password),
                        'profile' => $mapping['router_profile_name'],
                        'package_code' => $mapping['code'],
                        'package_name' => $mapping['name'],
                        'validity' => $mapping['validity_seconds'],
                        'data_limit' => $mapping['data_limit_bytes'],
                        'hpp' => $mapping['hpp_price'],
                        'sell' => $mapping['sell_price'],
                        'comment' => $comment,
                    ]);
                    $voucherId = (int) $this->db->lastInsertId();
                    break;
                } catch (PDOException $exception) {
                    if ((string) $exception->getCode() !== '23000') throw $exception;
                    $username = $this->newUsername($prefix);
                }
            }

            if ($voucherId === null) {
                $errors[] = ['username' => $username, 'message' => 'Gagal membuat username unik setelah beberapa percobaan.'];
                continue;
            }

            try {
                $client->addHotspotUser(
                    $credentials['username'],
                    $credentials['password'],
                    $username,
                    $password,
                    (string) $mapping['router_profile_name'],
                    (int) $mapping['validity_seconds'],
                    (int) $mapping['data_limit_bytes'],
                    $comment
                );
                $update = $this->db->prepare(
                    "UPDATE vouchers SET status = 'active', router_created_at = UTC_TIMESTAMP(),
                     last_error = NULL, updated_at = UTC_TIMESTAMP() WHERE id = :id AND status = 'pending'"
                );
                $update->execute(['id' => $voucherId]);
                $created[] = ['id' => $voucherId, 'username' => $username, 'status' => 'active'];
            } catch (Throwable $exception) {
                // A timeout can happen after RouterOS accepted the add command. Never retry blindly.
                $safeError = mb_substr($exception->getMessage(), 0, 500);
                $update = $this->db->prepare(
                    "UPDATE vouchers SET status = 'unknown', last_error = :error, updated_at = UTC_TIMESTAMP()
                     WHERE id = :id AND status = 'pending'"
                );
                $update->execute(['error' => $safeError, 'id' => $voucherId]);
                $errors[] = ['id' => $voucherId, 'username' => $username, 'status' => 'unknown',
                    'message' => 'Hasil kirim ke router belum dapat dipastikan. Periksa router sebelum mencoba ulang.'];
            }
        }

        return ['created' => $created, 'errors' => $errors];
    }

    public function listRecent(int $limit = 100): array
    {
        $limit = max(1, min(200, $limit));
        return $this->db->query(
            "SELECT v.id, v.username, v.router_profile_name, v.package_code_snapshot,
                    v.package_name_snapshot, v.status, v.last_error, v.created_at,
                    r.code AS router_code, r.name AS router_name,
                    a.code AS agent_code, a.display_name AS agent_name
             FROM vouchers v
             INNER JOIN routers r ON r.id = v.router_id
             LEFT JOIN agents a ON a.id = v.owner_agent_id
             ORDER BY v.id DESC LIMIT " . $limit
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    private function newUsername(string $prefix): string
    {
        return ($prefix === '' ? '' : $prefix . '-') . strtoupper(bin2hex(random_bytes(4)));
    }
}
