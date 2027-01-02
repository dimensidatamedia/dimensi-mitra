<?php

declare(strict_types=1);

namespace App\Sync;

use App\Routers\RouterConnectionService;
use App\Sales\FirstLoginSaleSyncService;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

final class SyncCenterService
{
    public function __construct(
        private readonly PDO $db,
        private readonly RouterConnectionService $connections,
        private readonly FirstLoginSaleSyncService $salesSync
    ) {
    }

    public function enqueueRouterSync(?int $actorId): int
    {
        $this->db->beginTransaction();
        try {
            $routerIds = $this->db->query(
                "SELECT id FROM routers WHERE status = 'active' AND deleted_at IS NULL ORDER BY id"
            )->fetchAll(PDO::FETCH_COLUMN);
            if ($routerIds === []) {
                throw new RuntimeException('Tidak ada router aktif untuk disinkronkan.');
            }

            $job = $this->db->prepare(
                "INSERT INTO sync_jobs (job_type, status, requested_by, total_routers)
                 VALUES ('router_health_sales', 'queued', :actor, :total)"
            );
            $job->execute(['actor' => $actorId, 'total' => count($routerIds)]);
            $jobId = (int) $this->db->lastInsertId();

            $item = $this->db->prepare(
                "INSERT INTO sync_job_items (sync_job_id, router_id, status)
                 VALUES (:job, :router, 'queued')"
            );
            foreach ($routerIds as $routerId) {
                $item->execute(['job' => $jobId, 'router' => (int) $routerId]);
            }
            $this->db->commit();
            return $jobId;
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            if ($exception instanceof PDOException && $exception->getCode() === '23000') {
                $active = $this->db->query(
                    "SELECT id FROM sync_jobs WHERE status IN ('queued', 'running') ORDER BY id DESC LIMIT 1"
                )->fetchColumn();
                if ($active !== false) return (int) $active;
            }
            throw $exception;
        }
    }

    /**
     * Requeue only stale items whose router is not currently owned by a worker.
     * The advisory lock is shared with processNext() and is connection-scoped.
     */
    public function recoverStaleItems(int $staleMinutes = 15): int
    {
        $staleMinutes = max(5, min(120, $staleMinutes));
        $candidates = $this->db->query(
            "SELECT id, router_id FROM sync_job_items
             WHERE status = 'running'
               AND started_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL " . $staleMinutes . " MINUTE)
             ORDER BY started_at, id LIMIT 500"
        )->fetchAll(PDO::FETCH_ASSOC);

        $recovered = 0;
        foreach ($candidates as $candidate) {
            $routerId = (int) $candidate['router_id'];
            if (!$this->acquireRouterLock($routerId)) {
                continue;
            }

            try {
                $recover = $this->db->prepare(
                    "UPDATE sync_job_items
                     SET status = 'queued', started_at = NULL,
                         error_message = 'Worker terhenti; pekerjaan dikembalikan ke antrean.'
                     WHERE id = :id AND router_id = :router
                       AND status = 'running'
                       AND started_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL " . $staleMinutes . " MINUTE)"
                );
                $recover->execute([
                    'id' => (int) $candidate['id'],
                    'router' => $routerId,
                ]);
                $recovered += $recover->rowCount();
            } finally {
                $this->releaseRouterLock($routerId);
            }
        }

        $this->db->exec(
            "UPDATE sync_jobs j
             SET j.status = 'queued', j.finished_at = NULL
             WHERE j.status = 'running'
               AND EXISTS (SELECT 1 FROM sync_job_items i WHERE i.sync_job_id = j.id AND i.status = 'queued')"
        );
        $this->db->exec(
            "UPDATE sync_jobs j
             SET j.status = IF(
                 EXISTS (SELECT 1 FROM sync_job_items i WHERE i.sync_job_id = j.id AND i.status = 'failed'),
                 'partial', 'completed'
             ),
             j.completed_routers = (SELECT COUNT(*) FROM sync_job_items i WHERE i.sync_job_id = j.id AND i.status = 'completed'),
             j.failed_routers = (SELECT COUNT(*) FROM sync_job_items i WHERE i.sync_job_id = j.id AND i.status = 'failed'),
             j.finished_at = UTC_TIMESTAMP()
             WHERE j.status = 'running'
               AND NOT EXISTS (SELECT 1 FROM sync_job_items i WHERE i.sync_job_id = j.id AND i.status IN ('queued', 'running'))"
        );

        return $recovered;
    }

    public function listRecent(int $limit = 30): array
    {
        $limit = max(1, min(100, $limit));
        $query = $this->db->query(
            "SELECT j.id, j.job_type, j.status, j.total_routers, j.completed_routers,
                    j.failed_routers, j.started_at, j.finished_at, j.created_at,
                    u.email AS requested_by_email
             FROM sync_jobs j LEFT JOIN users u ON u.id = j.requested_by
             ORDER BY j.id DESC LIMIT " . $limit
        );
        $jobs = $query->fetchAll(PDO::FETCH_ASSOC);
        if ($jobs === []) return [];

        $ids = array_map(static fn (array $job): int => (int) $job['id'], $jobs);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $itemsQuery = $this->db->prepare(
            "SELECT i.sync_job_id, i.router_id, i.status, i.observed_vouchers, i.new_sales,
                    i.existing_sales, i.error_message, i.started_at, i.finished_at,
                    r.code AS router_code, r.name AS router_name
             FROM sync_job_items i INNER JOIN routers r ON r.id = i.router_id
             WHERE i.sync_job_id IN (" . $placeholders . ")
             ORDER BY i.id"
        );
        $itemsQuery->execute($ids);
        $items = $itemsQuery->fetchAll(PDO::FETCH_ASSOC);
        $grouped = [];
        foreach ($items as $item) $grouped[(int) $item['sync_job_id']][] = $item;
        foreach ($jobs as &$job) $job['items'] = $grouped[(int) $job['id']] ?? [];
        unset($job);
        return $jobs;
    }

    /**
     * Claim and execute one queued router item. The per-router advisory lock
     * prevents a stale recovery or another worker from overlapping its work.
     */
    public function processNext(): bool
    {
        $this->db->beginTransaction();
        try {
            $claim = $this->db->query(
                "SELECT i.id, i.sync_job_id, i.router_id
                 FROM sync_job_items i
                 INNER JOIN sync_jobs j ON j.id = i.sync_job_id
                 WHERE i.status = 'queued' AND j.status IN ('queued', 'running')
                 ORDER BY j.id, i.id LIMIT 1 FOR UPDATE SKIP LOCKED"
            );
            $item = $claim->fetch(PDO::FETCH_ASSOC);
            if (!is_array($item)) {
                $this->db->commit();
                return false;
            }

            $update = $this->db->prepare(
                "UPDATE sync_job_items SET status = 'running', started_at = UTC_TIMESTAMP(),
                 error_message = NULL WHERE id = :id AND status = 'queued'"
            );
            $update->execute(['id' => $item['id']]);
            $jobUpdate = $this->db->prepare(
                "UPDATE sync_jobs SET status = 'running', started_at = COALESCE(started_at, UTC_TIMESTAMP())
                 WHERE id = :id AND status = 'queued'"
            );
            $jobUpdate->execute(['id' => $item['sync_job_id']]);
            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $exception;
        }

        $itemId = (int) $item['id'];
        $routerId = (int) $item['router_id'];
        if (!$this->acquireRouterLock($routerId)) {
            $requeue = $this->db->prepare(
                "UPDATE sync_job_items
                 SET status = 'queued', started_at = NULL,
                     error_message = 'Router sedang diproses worker lain; pekerjaan menunggu antrean.'
                 WHERE id = :id AND status = 'running'"
            );
            $requeue->execute(['id' => $itemId]);
            return true;
        }

        try {
            $summary = null;
            $error = null;
            try {
                $connection = $this->connections->test($routerId);
                if (!$connection['success']) {
                    throw new RuntimeException((string) ($connection['message'] ?? 'Koneksi router gagal.'));
                }
                $summary = $this->salesSync->syncRouter($routerId);
                if ($summary['errors'] !== []) {
                    $firstError = $summary['errors'][0]['message'] ?? 'Sebagian voucher gagal direkonsiliasi.';
                    throw new RuntimeException('Sebagian data tidak tersinkron: ' . $firstError);
                }
            } catch (Throwable $exception) {
                $error = mb_substr($exception->getMessage(), 0, 500);
            }

            $this->db->beginTransaction();
            try {
                if ($error === null && $summary !== null) {
                    $finish = $this->db->prepare(
                        "UPDATE sync_job_items SET status = 'completed', observed_vouchers = :observed,
                         new_sales = :created, existing_sales = :existing, finished_at = UTC_TIMESTAMP()
                         WHERE id = :id AND status = 'running'"
                    );
                    $finish->execute([
                        'observed' => $summary['observed'],
                        'created' => $summary['created'],
                        'existing' => $summary['already_recorded'],
                        'id' => $itemId,
                    ]);
                    $state = $this->db->prepare(
                        "INSERT INTO router_sync_states
                            (router_id, last_attempted_at, last_success_at, last_error,
                             last_observed_vouchers, last_new_sales, last_existing_sales)
                         VALUES (:router, UTC_TIMESTAMP(), UTC_TIMESTAMP(), NULL, :observed, :created, :existing)
                         ON DUPLICATE KEY UPDATE last_attempted_at = UTC_TIMESTAMP(),
                             last_success_at = UTC_TIMESTAMP(), last_error = NULL,
                             last_observed_vouchers = VALUES(last_observed_vouchers),
                             last_new_sales = VALUES(last_new_sales),
                             last_existing_sales = VALUES(last_existing_sales)"
                    );
                    $state->execute([
                        'router' => $routerId,
                        'observed' => $summary['observed'],
                        'created' => $summary['created'],
                        'existing' => $summary['already_recorded'],
                    ]);
                } else {
                    $finish = $this->db->prepare(
                        "UPDATE sync_job_items SET status = 'failed', error_message = :error,
                         finished_at = UTC_TIMESTAMP() WHERE id = :id AND status = 'running'"
                    );
                    $finish->execute(['error' => $error ?? 'Sinkronisasi gagal.', 'id' => $itemId]);
                    $state = $this->db->prepare(
                        "INSERT INTO router_sync_states (router_id, last_attempted_at, last_error)
                         VALUES (:router, UTC_TIMESTAMP(), :error)
                         ON DUPLICATE KEY UPDATE last_attempted_at = UTC_TIMESTAMP(), last_error = VALUES(last_error)"
                    );
                    $state->execute(['router' => $routerId, 'error' => $error ?? 'Sinkronisasi gagal.']);
                }

                $jobId = (int) $item['sync_job_id'];
                $counts = $this->db->prepare(
                    "SELECT
                        SUM(status IN ('completed', 'failed')) AS finished,
                        SUM(status = 'failed') AS failed,
                        SUM(status IN ('queued', 'running')) AS pending
                     FROM sync_job_items WHERE sync_job_id = :job"
                );
                $counts->execute(['job' => $jobId]);
                $totals = $counts->fetch(PDO::FETCH_ASSOC);
                if ((int) $totals['pending'] === 0) {
                    $jobStatus = (int) $totals['failed'] > 0 ? 'partial' : 'completed';
                    $finalize = $this->db->prepare(
                        "UPDATE sync_jobs SET status = :status, completed_routers = :completed,
                         failed_routers = :failed, finished_at = UTC_TIMESTAMP()
                         WHERE id = :id"
                    );
                    $finalize->execute([
                        'status' => $jobStatus,
                        'completed' => (int) $totals['finished'] - (int) $totals['failed'],
                        'failed' => (int) $totals['failed'],
                        'id' => $jobId,
                    ]);
                } else {
                    $progress = $this->db->prepare(
                        "UPDATE sync_jobs SET completed_routers = (
                            SELECT COUNT(*) FROM sync_job_items WHERE sync_job_id = :job AND status = 'completed'
                         ), failed_routers = (
                            SELECT COUNT(*) FROM sync_job_items WHERE sync_job_id = :job2 AND status = 'failed'
                         ) WHERE id = :id"
                    );
                    $progress->execute(['job' => $jobId, 'job2' => $jobId, 'id' => $jobId]);
                }
                $this->db->commit();
            } catch (Throwable $exception) {
                if ($this->db->inTransaction()) $this->db->rollBack();
                throw $exception;
            }
        } finally {
            $this->releaseRouterLock($routerId);
        }

        return true;
    }

    private function acquireRouterLock(int $routerId): bool
    {
        $statement = $this->db->prepare('SELECT GET_LOCK(:lock_name, 0)');
        $statement->execute(['lock_name' => 'dm_sync_router_' . $routerId]);

        return (int) $statement->fetchColumn() === 1;
    }

    private function releaseRouterLock(int $routerId): void
    {
        $statement = $this->db->prepare('SELECT RELEASE_LOCK(:lock_name)');
        $statement->execute(['lock_name' => 'dm_sync_router_' . $routerId]);
    }

}
