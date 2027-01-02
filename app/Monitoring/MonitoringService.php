<?php

declare(strict_types=1);

namespace App\Monitoring;

use PDO;
use Throwable;

final class MonitoringService
{
    public function __construct(private readonly PDO $db)
    {
    }

    public function snapshot(): array
    {
        $checks = [];
        try {
            $this->db->query('SELECT 1')->fetchColumn();
            $checks[] = ['key' => 'database', 'status' => 'ok', 'message' => 'Koneksi database tersedia.'];
        } catch (Throwable) {
            $checks[] = ['key' => 'database', 'status' => 'critical', 'message' => 'Koneksi database gagal.'];
        }

        $queue = $this->db->query(
            "SELECT
                SUM(status = 'queued') AS queued,
                SUM(status = 'running') AS running,
                SUM(status IN ('partial', 'failed')) AS attention
             FROM sync_jobs"
        )->fetch(PDO::FETCH_ASSOC) ?: [];
        $checks[] = [
            'key' => 'sync_queue',
            'status' => ((int) ($queue['attention'] ?? 0) > 0 ? 'warning' : 'ok'),
            'message' => 'Antrean: ' . (int) ($queue['queued'] ?? 0) . ' menunggu, ' .
                (int) ($queue['running'] ?? 0) . ' berjalan, ' . (int) ($queue['attention'] ?? 0) . ' perlu perhatian.',
        ];

        $routerState = $this->db->query(
            'SELECT COUNT(*) AS total, SUM(last_error IS NOT NULL) AS errors,
                MAX(last_success_at) AS last_success FROM router_sync_states'
        )->fetch(PDO::FETCH_ASSOC) ?: [];
        $checks[] = [
            'key' => 'router_sync',
            'status' => ((int) ($routerState['errors'] ?? 0) > 0 ? 'warning' : 'ok'),
            'message' => (int) ($routerState['total'] ?? 0) . ' router memiliki status sinkronisasi; ' .
                (int) ($routerState['errors'] ?? 0) . ' menyimpan error terakhir.',
            'last_success' => $routerState['last_success'] ?? null,
        ];

        $backup = $this->db->query(
            "SELECT status, started_at, backup_file, file_size_bytes
             FROM backup_jobs WHERE status IN ('completed', 'failed')
             ORDER BY id DESC LIMIT 1"
        )->fetch(PDO::FETCH_ASSOC) ?: null;
        $checks[] = [
            'key' => 'backup',
            'status' => $backup === null || $backup['status'] !== 'completed' ? 'warning' : 'ok',
            'message' => $backup === null ? 'Belum ada backup berhasil.' :
                ($backup['status'] === 'completed' ? 'Backup terakhir berhasil.' : 'Backup terakhir gagal.'),
            'last_backup_at' => $backup['started_at'] ?? null,
            'backup_file' => $backup['backup_file'] ?? null,
        ];

        $save = $this->db->prepare(
            'INSERT INTO monitoring_checks (check_key, status, details_json, checked_at)
             SELECT :key, :status, :details, UTC_TIMESTAMP()
             WHERE NOT EXISTS (
                SELECT 1 FROM monitoring_checks
                WHERE check_key = :recent_key
                  AND checked_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 5 MINUTE)
             )'
        );
        foreach ($checks as $check) {
            $save->execute([
                'key' => $check['key'],
                'status' => $check['status'],
                'details' => json_encode($check, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                'recent_key' => $check['key'],
            ]);
        }

        // Monitoring snapshots are operational telemetry, not permanent audit records.
        // Prune a bounded batch on each snapshot request to prevent unbounded table growth.
        $this->db->exec(
            'DELETE FROM monitoring_checks
             WHERE checked_at < (UTC_TIMESTAMP() - INTERVAL 30 DAY)
             ORDER BY checked_at ASC
             LIMIT 500'
        );

        return [
            'checked_at' => gmdate('Y-m-d H:i:s'),
            'overall' => in_array('critical', array_column($checks, 'status'), true) ? 'critical' :
                (in_array('warning', array_column($checks, 'status'), true) ? 'warning' : 'ok'),
            'checks' => $checks,
        ];
    }
}
