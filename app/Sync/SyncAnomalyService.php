<?php

declare(strict_types=1);

namespace App\Sync;

use PDO;
use RuntimeException;

final class SyncAnomalyService
{
    public function __construct(private readonly PDO $db)
    {
    }

    public function list(array $filters = [], int $page = 1, int $perPage = 50): array
    {
        $page = max(1, $page);
        $perPage = max(10, min(100, $perPage));
        $where = [];
        $params = [];
        $status = (string) ($filters['status'] ?? 'open');
        if (in_array($status, ['open', 'resolved'], true)) {
            $where[] = 'a.status = :status';
            $params['status'] = $status;
        }
        $type = (string) ($filters['type'] ?? '');
        $allowedTypes = ['sql_missing_on_router','router_unknown_user','profile_mismatch','comment_mismatch','disabled_mismatch','duplicate_router_username'];
        if (in_array($type, $allowedTypes, true)) {
            $where[] = 'a.anomaly_type = :type';
            $params['type'] = $type;
        }
        $routerId = (int) ($filters['router_id'] ?? 0);
        if ($routerId > 0) {
            $where[] = 'a.router_id = :router';
            $params['router'] = $routerId;
        }
        $clause = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
        $count = $this->db->prepare('SELECT COUNT(*) FROM sync_anomalies a' . $clause);
        $count->execute($params);
        $total = (int) $count->fetchColumn();

        $query = $this->db->prepare(
            'SELECT a.id, a.router_id, r.code AS router_code, r.name AS router_name, a.voucher_id,
                a.anomaly_type, a.severity, a.username, a.details_json, a.status, a.first_seen_at,
                a.last_seen_at, a.occurrences, a.resolved_at, a.resolution_note, u.name AS resolver_name
             FROM sync_anomalies a
             JOIN routers r ON r.id = a.router_id
             LEFT JOIN users u ON u.id = a.resolved_by' . $clause . '
             ORDER BY CASE a.severity WHEN "critical" THEN 0 ELSE 1 END, a.last_seen_at DESC
             LIMIT :limit OFFSET :offset'
        );
        foreach ($params as $key => $value) $query->bindValue(':' . $key, $value);
        $query->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $query->bindValue(':offset', ($page - 1) * $perPage, PDO::PARAM_INT);
        $query->execute();
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $decoded = json_decode((string) $row['details_json'], true);
            $row['details'] = is_array($decoded) ? $decoded : [];
            unset($row['details_json']);
        }
        unset($row);

        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'per_page' => $perPage];
    }

    public function counts(): array
    {
        $row = $this->db->query(
            "SELECT COUNT(*) AS total_open,
                SUM(severity = 'critical') AS critical_open,
                SUM(severity = 'warning') AS warning_open
             FROM sync_anomalies WHERE status = 'open'"
        )->fetch(PDO::FETCH_ASSOC);
        return array_map('intval', $row ?: ['total_open' => 0, 'critical_open' => 0, 'warning_open' => 0]);
    }

    public function resolve(int $anomalyId, int $actorId, string $note): void
    {
        $note = trim($note);
        if ($anomalyId < 1 || $actorId < 1 || mb_strlen($note) < 8 || mb_strlen($note) > 500) {
            throw new RuntimeException('Catatan penyelesaian wajib 8–500 karakter.');
        }
        $this->db->beginTransaction();
        try {
            $query = $this->db->prepare("SELECT id, status FROM sync_anomalies WHERE id = :id FOR UPDATE");
            $query->execute(['id' => $anomalyId]);
            $row = $query->fetch(PDO::FETCH_ASSOC);
            if (!$row || $row['status'] !== 'open') {
                throw new RuntimeException('Anomali tidak ditemukan atau sudah diselesaikan.');
            }
            $update = $this->db->prepare(
                "UPDATE sync_anomalies SET status = 'resolved', active_fingerprint = NULL,
                    resolved_at = UTC_TIMESTAMP(), resolved_by = :actor, resolution_note = :note
                 WHERE id = :id AND status = 'open'"
            );
            $update->execute(['actor' => $actorId, 'note' => $note, 'id' => $anomalyId]);
            if ($update->rowCount() !== 1) throw new RuntimeException('Status anomali berubah. Muat ulang halaman.');
            $this->db->commit();
        } catch (\Throwable $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $exception;
        }
    }

    public function routers(): array
    {
        return $this->db->query(
            "SELECT DISTINCT r.id, r.code, r.name FROM routers r
             JOIN sync_anomalies a ON a.router_id = r.id ORDER BY r.name"
        )->fetchAll(PDO::FETCH_ASSOC);
    }
}
