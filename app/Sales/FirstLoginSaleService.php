<?php

declare(strict_types=1);

namespace App\Sales;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;
use Throwable;

final class FirstLoginSaleService
{
    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * Record the first successful use of a voucher observed by a trusted router sync.
     * Repeated observations are idempotent: one voucher can create at most one sale.
     *
     * @return array{sale_id:int,created:bool}
     */
    public function listRecentForUser(int $userId, int $limit = 100): array
    {
        $limit = max(1, min(200, $limit));
        $isSuperadmin = $this->isSuperadmin($userId);
        $scope = '';
        $params = [];
        if (!$isSuperadmin) {
            $agentQuery = $this->db->prepare(
                "SELECT id FROM agents WHERE user_id = :user AND status = 'active' AND deleted_at IS NULL"
            );
            $agentQuery->execute(['user' => $userId]);
            $agentId = $agentQuery->fetchColumn();
            if ($agentId === false) return [];
            $scope = ' WHERE s.owner_agent_id = :agent';
            $params['agent'] = (int) $agentId;
        }

        $query = $this->db->prepare(
            "SELECT s.id, s.username_snapshot, s.package_code_snapshot, s.package_name_snapshot,
                    s.hpp_price, s.sell_price, s.margin_amount, s.sold_at, s.status,
                    r.code AS router_code, r.name AS router_name,
                    a.code AS agent_code, a.display_name AS agent_name
             FROM sales s
             INNER JOIN routers r ON r.id = s.router_id
             LEFT JOIN agents a ON a.id = s.owner_agent_id" . $scope .
            " ORDER BY s.sold_at DESC, s.id DESC LIMIT " . $limit
        );
        $query->execute($params);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    private function isSuperadmin(int $userId): bool
    {
        $query = $this->db->prepare(
            "SELECT 1 FROM user_roles ur INNER JOIN roles r ON r.id = ur.role_id
             WHERE ur.user_id = :user AND r.slug = 'superadmin' LIMIT 1"
        );
        $query->execute(['user' => $userId]);
        return $query->fetchColumn() !== false;
    }

    public function recordFirstLogin(
        int $routerId,
        string $username,
        string $source = 'router_sync',
        ?DateTimeImmutable $observedAt = null,
        array $observation = []
    ): array {
        if ($routerId < 1 || $username === '' || strlen($username) > 64) {
            throw new RuntimeException('Identitas router atau voucher tidak valid.');
        }
        if (!in_array($source, ['router_sync', 'router_hook', 'manual_reconciliation'], true)) {
            throw new RuntimeException('Sumber event penjualan tidak valid.');
        }

        $observedAt ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $utcObservedAt = $observedAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $payload = json_encode($observation, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $this->db->beginTransaction();
        try {
            $voucherQuery = $this->db->prepare(
                "SELECT id, router_id, owner_agent_id, username, package_code_snapshot,
                        package_name_snapshot, hpp_price, sell_price, status
                 FROM vouchers
                 WHERE router_id = :router AND username = :username
                 FOR UPDATE"
            );
            $voucherQuery->execute(['router' => $routerId, 'username' => $username]);
            $voucher = $voucherQuery->fetch(PDO::FETCH_ASSOC);
            if (!is_array($voucher)) throw new RuntimeException('Voucher tidak ditemukan pada inventaris SQL.');
            if ($voucher['status'] !== 'active') throw new RuntimeException('Voucher belum berstatus active; penjualan tidak dicatat.');

            $existing = $this->db->prepare('SELECT id FROM sales WHERE voucher_id = :voucher LIMIT 1');
            $existing->execute(['voucher' => $voucher['id']]);
            $existingId = $existing->fetchColumn();
            if ($existingId !== false) {
                $this->db->commit();
                return ['sale_id' => (int) $existingId, 'created' => false];
            }

            $eventKey = 'voucher-first-login:' . (int) $voucher['id'];
            $eventInsert = $this->db->prepare(
                "INSERT INTO sale_events
                    (router_id, event_key, event_type, source, observed_at, payload_json)
                 VALUES (:router, :event_key, 'voucher_first_login', :source, :observed_at, :payload)"
            );
            $eventInsert->execute([
                'router' => $routerId,
                'event_key' => $eventKey,
                'source' => $source,
                'observed_at' => $utcObservedAt,
                'payload' => $payload,
            ]);
            $eventId = (int) $this->db->lastInsertId();

            $hpp = (string) $voucher['hpp_price'];
            $sell = (string) $voucher['sell_price'];
            $margin = self::formatCents(self::toCents($sell) - self::toCents($hpp));
            $saleInsert = $this->db->prepare(
                "INSERT INTO sales
                    (sale_event_id, voucher_id, router_id, owner_agent_id,
                     package_code_snapshot, package_name_snapshot, username_snapshot,
                     hpp_price, sell_price, margin_amount, sold_at, status)
                 VALUES
                    (:event, :voucher, :router, :agent, :package_code, :package_name,
                     :username, :hpp, :sell, :margin, :sold_at, 'completed')"
            );
            $saleInsert->execute([
                'event' => $eventId,
                'voucher' => $voucher['id'],
                'router' => $routerId,
                'agent' => $voucher['owner_agent_id'],
                'package_code' => $voucher['package_code_snapshot'],
                'package_name' => $voucher['package_name_snapshot'],
                'username' => $voucher['username'],
                'hpp' => $hpp,
                'sell' => $sell,
                'margin' => $margin,
                'sold_at' => $utcObservedAt,
            ]);

            $saleId = (int) $this->db->lastInsertId();
            $processed = $this->db->prepare('UPDATE sale_events SET processed_at = UTC_TIMESTAMP() WHERE id = :id');
            $processed->execute(['id' => $eventId]);
            $this->db->commit();

            return ['sale_id' => $saleId, 'created' => true];
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $exception;
        }
    }

    private static function toCents(string $amount): int
    {
        if (!preg_match('/^\\d{1,12}(?:\\.\\d{1,2})?$/D', $amount)) {
            throw new RuntimeException('Nominal penjualan tidak valid.');
        }

        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
        $whole = ltrim($whole, '0');
        $whole = $whole === '' ? '0' : $whole;
        return ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
    }

    private static function formatCents(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $absolute = abs($cents);
        return $sign . intdiv($absolute, 100) . '.' . str_pad((string) ($absolute % 100), 2, '0', STR_PAD_LEFT);
    }
}
