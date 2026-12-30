<?php

declare(strict_types=1);

namespace App\Routers;

use App\Security\SecretCipher;
use PDO;
use RuntimeException;
use Throwable;

final class RouterManagementService
{
    public function __construct(private readonly PDO $db)
    {
    }

    public function create(array $input, int $actorId): int
    {
        $data = $this->validate($input);
        $statement = $this->db->prepare(
            "INSERT INTO routers
                (code, name, routeros_version, vpn_address, api_port, api_tls,
                 api_username, api_password_ciphertext, status, created_by)
             VALUES
                (:code, :name, :version, :address, :port, :tls,
                 :username, :password, 'active', :actor)"
        );
        $statement->execute([
            'code' => $data['code'],
            'name' => $data['name'],
            'version' => $data['version'],
            'address' => $data['address'],
            'port' => $data['port'],
            'tls' => $data['tls'] ? 1 : 0,
            'username' => $data['username'],
            'password' => SecretCipher::encrypt($data['password']),
            'actor' => $actorId,
        ]);

        return (int) $this->db->lastInsertId();
    }

    public function update(int $routerId, array $input): void
    {
        $data = $this->validate($input, false);
        $sql = "UPDATE routers SET code = :code, name = :name, routeros_version = :version,
                vpn_address = :address, api_port = :port, api_tls = :tls,
                api_username = :username";
        $params = [
            'code' => $data['code'],
            'name' => $data['name'],
            'version' => $data['version'],
            'address' => $data['address'],
            'port' => $data['port'],
            'tls' => $data['tls'] ? 1 : 0,
            'username' => $data['username'],
            'id' => $routerId,
        ];

        if ($data['password'] !== '') {
            $sql .= ', api_password_ciphertext = :password';
            $params['password'] = SecretCipher::encrypt($data['password']);
        }

        $sql .= ", updated_at = UTC_TIMESTAMP() WHERE id = :id AND deleted_at IS NULL";
        $statement = $this->db->prepare($sql);
        $statement->execute($params);
        if ($statement->rowCount() < 1) {
            $exists = $this->db->prepare('SELECT 1 FROM routers WHERE id = :id AND deleted_at IS NULL');
            $exists->execute(['id' => $routerId]);
            if ($exists->fetchColumn() === false) {
                throw new RuntimeException('Router tidak ditemukan.');
            }
        }
    }

    public function setStatus(int $routerId, string $status): void
    {
        if (!in_array($status, ['active', 'inactive', 'maintenance'], true)) {
            throw new RuntimeException('Status router tidak valid.');
        }

        $statement = $this->db->prepare(
            'UPDATE routers SET status = :status, updated_at = UTC_TIMESTAMP() WHERE id = :id AND deleted_at IS NULL'
        );
        $statement->execute(['status' => $status, 'id' => $routerId]);
        if ($statement->rowCount() < 1) {
            $exists = $this->db->prepare('SELECT 1 FROM routers WHERE id = :id AND deleted_at IS NULL');
            $exists->execute(['id' => $routerId]);
            if ($exists->fetchColumn() === false) {
                throw new RuntimeException('Router tidak ditemukan.');
            }
        }
    }

    public function assignAgent(int $routerId, int $agentId, int $actorId): void
    {
        $this->db->beginTransaction();
        try {
            $router = $this->db->prepare('SELECT id FROM routers WHERE id = :id AND deleted_at IS NULL FOR UPDATE');
            $router->execute(['id' => $routerId]);
            if ($router->fetchColumn() === false) {
                throw new RuntimeException('Router tidak ditemukan.');
            }

            $agent = $this->db->prepare("SELECT id FROM agents WHERE id = :id AND status = 'active' AND deleted_at IS NULL");
            $agent->execute(['id' => $agentId]);
            if ($agent->fetchColumn() === false) {
                throw new RuntimeException('Mitra tidak aktif atau tidak ditemukan.');
            }

            $active = $this->db->prepare(
                'SELECT id FROM router_agent_assignments WHERE router_id = :router_id AND ended_at IS NULL FOR UPDATE'
            );
            $active->execute(['router_id' => $routerId]);
            if ($active->fetchColumn() !== false) {
                throw new RuntimeException('Router sudah memiliki Mitra aktif. Akhiri penugasan lama terlebih dahulu.');
            }

            $insert = $this->db->prepare(
                'INSERT INTO router_agent_assignments (router_id, agent_id, assigned_by) VALUES (:router, :agent, :actor)'
            );
            $insert->execute(['router' => $routerId, 'agent' => $agentId, 'actor' => $actorId]);
            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $exception;
        }
    }

    public function endAssignment(int $routerId, int $actorId): void
    {
        $statement = $this->db->prepare(
            'UPDATE router_agent_assignments SET ended_at = UTC_TIMESTAMP(), ended_by = :actor
             WHERE router_id = :router AND ended_at IS NULL'
        );
        $statement->execute(['actor' => $actorId, 'router' => $routerId]);
        if ($statement->rowCount() !== 1) {
            throw new RuntimeException('Penugasan aktif tidak ditemukan.');
        }
    }

    public function list(): array
    {
        return $this->db->query(
            "SELECT r.id, r.code, r.name, r.routeros_version, r.vpn_address, r.api_port,
                    r.api_tls, r.api_username, r.status, r.last_connected_at,
                    a.id AS agent_id, a.code AS agent_code, a.display_name AS agent_name
             FROM routers r
             LEFT JOIN router_agent_assignments ra ON ra.router_id = r.id AND ra.ended_at IS NULL
             LEFT JOIN agents a ON a.id = ra.agent_id
             WHERE r.deleted_at IS NULL
             ORDER BY r.id DESC"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    public function listForAgent(int $agentId): array
    {
        $statement = $this->db->prepare(
            "SELECT r.id, r.code, r.name, r.routeros_version, r.vpn_address,
                    r.status, r.last_connected_at
             FROM routers r
             INNER JOIN router_agent_assignments ra ON ra.router_id = r.id
             WHERE ra.agent_id = :agent_id AND ra.ended_at IS NULL
               AND r.status = 'active' AND r.deleted_at IS NULL
             ORDER BY r.name"
        );
        $statement->execute(['agent_id' => $agentId]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    public function connectionCredentials(int $routerId): array
    {
        $statement = $this->db->prepare(
            "SELECT id, vpn_address, api_port, api_tls, api_username, api_password_ciphertext
             FROM routers WHERE id = :id AND status = 'active' AND deleted_at IS NULL"
        );
        $statement->execute(['id' => $routerId]);
        $router = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($router)) {
            throw new RuntimeException('Router aktif tidak ditemukan.');
        }

        return [
            'address' => $router['vpn_address'],
            'port' => (int) $router['api_port'],
            'tls' => (bool) $router['api_tls'],
            'username' => $router['api_username'],
            'password' => SecretCipher::decrypt($router['api_password_ciphertext']),
        ];
    }

    private function isPrivateVpnAddress(string $address): bool
    {
        $packed = @inet_pton($address);
        if ($packed === false) return false;

        if (strlen($packed) === 4) {
            $octets = array_values(unpack('C4', $packed));
            [$a, $b] = $octets;
            return $a === 10
                || ($a === 172 && $b >= 16 && $b <= 31)
                || ($a === 192 && $b === 168);
        }

        return strlen($packed) === 16 && (ord($packed[0]) & 0xfe) === 0xfc;
    }

    private function isValidRouterAddress(string $address): bool
    {
        if ($this->isPrivateVpnAddress($address)) return true;
        if (filter_var($address, FILTER_VALIDATE_IP) !== false) return false;
        if ($address === '' || strlen($address) > 253 || str_ends_with($address, '.')) return false;

        $host = strtolower($address);
        // Only the explicitly configured public gateway is allowed. This prevents
        // arbitrary hostnames from turning the router connector into an SSRF proxy.
        if ($host !== 'remote.dimensi.net') return false;

        $labels = explode('.', $host);
        if (count($labels) < 2) return false;
        foreach ($labels as $label) {
            if (strlen($label) > 63
                || !preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/', $label)) {
                return false;
            }
        }
        return true;
    }

    private function validate(array $input, bool $requirePassword = true): array
    {
        $code = strtoupper(trim((string) ($input['code'] ?? '')));
        $name = trim((string) ($input['name'] ?? ''));
        $version = (string) ($input['version'] ?? 'unknown');
        $address = trim((string) ($input['address'] ?? ''));
        $tls = filter_var($input['tls'] ?? false, FILTER_VALIDATE_BOOL);
        $rawPort = $input['port'] ?? ($tls ? 8729 : 8728);
        $validatedPort = filter_var($rawPort, FILTER_VALIDATE_INT);
        $port = $validatedPort === false ? 0 : $validatedPort;
        $username = trim((string) ($input['username'] ?? ''));
        $password = (string) ($input['password'] ?? '');

        if (!preg_match('/^[A-Z0-9_-]{3,40}$/', $code)) throw new RuntimeException('Kode router harus 3–40 karakter A-Z, 0-9, _ atau -.');
        if ($name === '' || mb_strlen($name) > 120) throw new RuntimeException('Nama router tidak valid.');
        if (!in_array($version, ['v6', 'v7', 'unknown'], true)) throw new RuntimeException('Versi RouterOS tidak valid.');
        if (!$this->isValidRouterAddress($address)) {
            throw new RuntimeException('Alamat router harus berupa IP privat/VPN atau nama host domain yang valid.');
        }
        if (!in_array($port, [2101, 8728, 8729], true)
            || ($tls && $port !== 8729)
            || (!$tls && $port === 8729)) {
            throw new RuntimeException('Port API yang didukung: 2101 atau 8728 tanpa TLS, dan 8729 dengan TLS.');
        }
        if ($username === '' || mb_strlen($username) > 128) throw new RuntimeException('Username API router tidak valid.');
        if (($requirePassword && $password === '') || strlen($password) > 1024) {
            throw new RuntimeException('Password API router wajib diisi dan maksimal 1024 byte.');
        }

        return compact('code', 'name', 'version', 'address', 'port', 'tls', 'username', 'password');
    }
}
