<?php

declare(strict_types=1);

namespace App\Packages;

use PDO;
use RuntimeException;

final class PackageManagementService
{
    public function __construct(private readonly PDO $db)
    {
    }

    public function create(array $input, int $actorId): int
    {
        $data = $this->validate($input);
        $statement = $this->db->prepare(
            "INSERT INTO packages
                (code, name, validity_seconds, data_limit_bytes, hpp_price, sell_price, created_by)
             VALUES
                (:code, :name, :validity, :data_limit, :hpp, :sell, :actor)"
        );
        try {
            $statement->execute([
                'code' => $data['code'],
                'name' => $data['name'],
                'validity' => $data['validity_seconds'],
                'data_limit' => $data['data_limit_bytes'],
                'hpp' => $data['hpp_price'],
                'sell' => $data['sell_price'],
                'actor' => $actorId,
            ]);
        } catch (\PDOException $exception) {
            if ((string) $exception->getCode() === '23000') {
                throw new RuntimeException('Kode paket sudah digunakan.');
            }
            throw $exception;
        }

        return (int) $this->db->lastInsertId();
    }

    public function list(): array
    {
        return $this->db->query(
            "SELECT id, code, name, validity_seconds, data_limit_bytes, hpp_price, sell_price, status
             FROM packages WHERE deleted_at IS NULL ORDER BY id DESC"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    public function setStatus(int $packageId, string $status): void
    {
        if (!in_array($status, ['active', 'inactive'], true)) {
            throw new RuntimeException('Status paket tidak valid.');
        }
        $statement = $this->db->prepare(
            'UPDATE packages SET status = :status, updated_at = UTC_TIMESTAMP()
             WHERE id = :id AND deleted_at IS NULL'
        );
        $statement->execute(['status' => $status, 'id' => $packageId]);
        if ($statement->rowCount() === 0) {
            $check = $this->db->prepare('SELECT 1 FROM packages WHERE id = :id AND deleted_at IS NULL');
            $check->execute(['id' => $packageId]);
            if ($check->fetchColumn() === false) {
                throw new RuntimeException('Paket tidak ditemukan.');
            }
        }
    }

    public function listMappings(): array
    {
        return $this->db->query(
            "SELECT rpm.id, rpm.router_id, rpm.package_id, rpm.router_profile_name,
                    r.code AS router_code, r.name AS router_name,
                    p.code AS package_code, p.name AS package_name
             FROM router_package_profiles rpm
             INNER JOIN routers r ON r.id = rpm.router_id AND r.deleted_at IS NULL
             INNER JOIN packages p ON p.id = rpm.package_id AND p.deleted_at IS NULL
             ORDER BY r.name, p.name"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    public function mapProfile(int $routerId, int $packageId, string $profileName): void
    {
        $profileName = trim($profileName);
        if ($routerId < 1 || $packageId < 1 || $profileName === '' || mb_strlen($profileName) > 120) {
            throw new RuntimeException('Data pemetaan profil tidak valid.');
        }

        $router = $this->db->prepare(
            "SELECT id FROM routers WHERE id = :id AND status = 'active' AND deleted_at IS NULL"
        );
        $router->execute(['id' => $routerId]);
        if ($router->fetchColumn() === false) {
            throw new RuntimeException('Router tidak aktif atau tidak ditemukan.');
        }

        $package = $this->db->prepare(
            "SELECT id FROM packages WHERE id = :id AND status = 'active' AND deleted_at IS NULL"
        );
        $package->execute(['id' => $packageId]);
        if ($package->fetchColumn() === false) {
            throw new RuntimeException('Paket tidak aktif atau tidak ditemukan.');
        }

        try {
            $statement = $this->db->prepare(
                'INSERT INTO router_package_profiles (router_id, package_id, router_profile_name)
                 VALUES (:router, :package, :profile)'
            );
            $statement->execute(['router' => $routerId, 'package' => $packageId, 'profile' => $profileName]);
        } catch (\PDOException $exception) {
            if ((string) $exception->getCode() === '23000') {
                throw new RuntimeException('Paket atau nama profil tersebut sudah dipetakan pada router ini.');
            }
            throw $exception;
        }
    }

    public function unmapProfile(int $mappingId): void
    {
        $statement = $this->db->prepare('DELETE FROM router_package_profiles WHERE id = :id');
        $statement->execute(['id' => $mappingId]);
        if ($statement->rowCount() !== 1) {
            throw new RuntimeException('Pemetaan profil tidak ditemukan.');
        }
    }

    private function validate(array $input): array
    {
        $code = strtoupper(trim((string) ($input['code'] ?? '')));
        $name = trim((string) ($input['name'] ?? ''));
        $validity = filter_var($input['validity_seconds'] ?? 0, FILTER_VALIDATE_INT);
        $dataLimit = filter_var($input['data_limit_bytes'] ?? 0, FILTER_VALIDATE_INT);
        $hpp = $input['hpp_price'] ?? null;
        $sell = $input['sell_price'] ?? null;

        if (!preg_match('/^[A-Z0-9_-]{3,40}$/', $code)) {
            throw new RuntimeException('Kode paket harus 3–40 karakter A-Z, 0-9, _ atau -.');
        }
        if ($name === '' || mb_strlen($name) > 120) {
            throw new RuntimeException('Nama paket tidak valid.');
        }
        if ($validity === false || $validity < 0 || $dataLimit === false || $dataLimit < 0) {
            throw new RuntimeException('Batas waktu dan kuota harus berupa bilangan bulat nol atau lebih.');
        }
        foreach (['HPP' => $hpp, 'harga jual' => $sell] as $label => $price) {
            if (!is_scalar($price) || !preg_match('/^\d{1,12}(?:\.\d{1,2})?$/', (string) $price)) {
                throw new RuntimeException("Nilai {$label} tidak valid.");
            }
        }
        if (self::toCents((string) $sell) < self::toCents((string) $hpp)) {
            throw new RuntimeException('Harga jual tidak boleh lebih rendah dari HPP.');
        }

        return [
            'code' => $code,
            'name' => $name,
            'validity_seconds' => $validity,
            'data_limit_bytes' => $dataLimit,
            'hpp_price' => self::formatCents(self::toCents((string) $hpp)),
            'sell_price' => self::formatCents(self::toCents((string) $sell)),
        ];
    }

    private static function toCents(string $amount): int
    {
        if (!preg_match('/^\\d{1,12}(?:\\.\\d{1,2})?$/D', $amount)) {
            throw new RuntimeException('Nominal paket tidak valid.');
        }

        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
        $whole = ltrim($whole, '0');
        $whole = $whole === '' ? '0' : $whole;
        return ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
    }

    private static function formatCents(int $cents): string
    {
        return intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }
}
