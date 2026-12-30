<?php

declare(strict_types=1);

namespace App\Reports;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;
use Throwable;

final class PublishedReportService
{
    public function __construct(private readonly PDO $db)
    {
    }

    public function listForUser(int $userId, int $limit = 100): array
    {
        $limit = max(1, min(200, $limit));
        if ($this->isSuperadmin($userId)) {
            $query = $this->db->query(
                "SELECT pr.*, a.code AS agent_code, a.display_name AS agent_name,
                    rr.revision_no, rr.snapshot_json, rr.published_at
                 FROM published_reports pr
                 JOIN agents a ON a.id = pr.agent_id
                 LEFT JOIN published_report_revisions rr ON rr.id = (
                    SELECT r2.id FROM published_report_revisions r2
                    WHERE r2.report_id = pr.id ORDER BY r2.revision_no DESC LIMIT 1
                 )
                 ORDER BY pr.updated_at DESC, pr.id DESC LIMIT " . $limit
            );
            return $this->decodeRows($query->fetchAll(PDO::FETCH_ASSOC));
        }

        $agent = $this->db->prepare("SELECT id FROM agents WHERE user_id = :user AND status = 'active' AND deleted_at IS NULL");
        $agent->execute(['user' => $userId]);
        $agentId = $agent->fetchColumn();
        if ($agentId === false) return [];

        $query = $this->db->prepare(
            "SELECT pr.*, a.code AS agent_code, a.display_name AS agent_name,
                rr.revision_no, rr.snapshot_json, rr.published_at
             FROM published_reports pr
             JOIN agents a ON a.id = pr.agent_id
             LEFT JOIN published_report_revisions rr ON rr.id = (
                SELECT r2.id FROM published_report_revisions r2
                WHERE r2.report_id = pr.id ORDER BY r2.revision_no DESC LIMIT 1
             )
             WHERE pr.agent_id = :agent AND pr.status = 'published'
             ORDER BY pr.updated_at DESC, pr.id DESC LIMIT " . $limit
        );
        $query->execute(['agent' => (int) $agentId]);
        return $this->decodeRows($query->fetchAll(PDO::FETCH_ASSOC));
    }

    public function getForPrint(int $userId, int $reportId): ?array
    {
        if ($userId < 1 || $reportId < 1) return null;
        if ($this->isSuperadmin($userId)) {
            $query = $this->db->prepare(
                "SELECT pr.*, a.code AS agent_code, a.display_name AS agent_name,
                    rr.revision_no, rr.snapshot_json, rr.published_at
                 FROM published_reports pr
                 JOIN agents a ON a.id = pr.agent_id
                 JOIN published_report_revisions rr ON rr.id = (
                    SELECT r2.id FROM published_report_revisions r2
                    WHERE r2.report_id = pr.id ORDER BY r2.revision_no DESC LIMIT 1
                 )
                 WHERE pr.id = :id AND pr.status = 'published' LIMIT 1"
            );
            $query->execute(['id' => $reportId]);
        } else {
            $query = $this->db->prepare(
                "SELECT pr.*, a.code AS agent_code, a.display_name AS agent_name,
                    rr.revision_no, rr.snapshot_json, rr.published_at
                 FROM published_reports pr
                 JOIN agents a ON a.id = pr.agent_id
                 JOIN published_report_revisions rr ON rr.id = (
                    SELECT r2.id FROM published_report_revisions r2
                    WHERE r2.report_id = pr.id ORDER BY r2.revision_no DESC LIMIT 1
                 )
                 JOIN agents own_agent ON own_agent.id = pr.agent_id
                 WHERE pr.id = :id AND pr.status = 'published'
                   AND own_agent.user_id = :user AND own_agent.status = 'active'
                   AND own_agent.deleted_at IS NULL LIMIT 1"
            );
            $query->execute(['id' => $reportId, 'user' => $userId]);
        }
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        $row['snapshot'] = json_decode((string) $row['snapshot_json'], true);
        unset($row['snapshot_json']);
        return $row;
    }

    public function listAgents(): array
    {
        return $this->db->query(
            "SELECT id, code, display_name FROM agents
             WHERE status = 'active' AND deleted_at IS NULL ORDER BY display_name"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    public function publishSalesSummary(int $agentId, string $periodStart, string $periodEnd, string $title, int $actorId): int
    {
        $start = $this->validDate($periodStart);
        $end = $this->validDate($periodEnd);
        if ($agentId < 1 || $actorId < 1 || $end < $start) {
            throw new RuntimeException('Rentang laporan tidak valid.');
        }
        $title = trim($title);
        if ($title === '' || mb_strlen($title) > 180) {
            throw new RuntimeException('Judul laporan wajib diisi maksimal 180 karakter.');
        }

        $this->db->beginTransaction();
        try {
            $agentQuery = $this->db->prepare(
                "SELECT id, code, display_name FROM agents
                 WHERE id = :id AND status = 'active' AND deleted_at IS NULL FOR UPDATE"
            );
            $agentQuery->execute(['id' => $agentId]);
            $agent = $agentQuery->fetch(PDO::FETCH_ASSOC);
            if (!$agent) throw new RuntimeException('Mitra aktif tidak ditemukan.');

            $salesQuery = $this->db->prepare(
                "SELECT id, username_snapshot, package_name_snapshot, sold_at,
                    hpp_price, sell_price, margin_amount
                 FROM sales
                 WHERE owner_agent_id = :agent AND status = 'completed'
                   AND sold_at >= :period_start AND sold_at < DATE_ADD(:period_end, INTERVAL 1 DAY)
                 ORDER BY sold_at, id"
            );
            $salesQuery->execute(['agent' => $agentId, 'period_start' => $start, 'period_end' => $end]);
            $sales = $salesQuery->fetchAll(PDO::FETCH_ASSOC);

            $hppCents = 0;
            $sellCents = 0;
            $marginCents = 0;
            $details = [];
            foreach ($sales as $sale) {
                $hppCents += $this->toCents((string) $sale['hpp_price']);
                $sellCents += $this->toCents((string) $sale['sell_price']);
                $marginCents += $this->toCents((string) $sale['margin_amount']);
                $details[] = [
                    'sale_id' => (int) $sale['id'],
                    'voucher' => (string) $sale['username_snapshot'],
                    'package' => (string) $sale['package_name_snapshot'],
                    'sold_at' => (string) $sale['sold_at'],
                    'hpp' => (string) $sale['hpp_price'],
                    'sell_price' => (string) $sale['sell_price'],
                    'margin' => (string) $sale['margin_amount'],
                ];
            }

            $snapshot = [
                'schema_version' => 1,
                'title' => $title,
                'agent' => ['code' => $agent['code'], 'name' => $agent['display_name']],
                'period' => ['start' => $start, 'end' => $end],
                'generated_at' => gmdate('Y-m-d H:i:s'),
                'summary' => [
                    'sales_count' => count($sales),
                    'hpp_total' => $this->fromCents($hppCents),
                    'sell_total' => $this->fromCents($sellCents),
                    'margin_total' => $this->fromCents($marginCents),
                ],
                'sales' => $details,
            ];
            $json = json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            $reportQuery = $this->db->prepare(
                "SELECT id FROM published_reports
                 WHERE agent_id = :agent AND report_type = 'sales_summary'
                   AND period_start = :period_start AND period_end = :period_end
                 FOR UPDATE"
            );
            $reportQuery->execute(['agent' => $agentId, 'period_start' => $start, 'period_end' => $end]);
            $reportId = $reportQuery->fetchColumn();

            if ($reportId === false) {
                $insertReport = $this->db->prepare(
                    "INSERT INTO published_reports
                    (agent_id, report_type, title, period_start, period_end, status, created_by)
                    VALUES (:agent, 'sales_summary', :title, :period_start, :period_end, 'published', :actor)"
                );
                $insertReport->execute([
                    'agent' => $agentId, 'title' => $title, 'period_start' => $start,
                    'period_end' => $end, 'actor' => $actorId,
                ]);
                $reportId = (int) $this->db->lastInsertId();
            } else {
                $reportId = (int) $reportId;
                $update = $this->db->prepare(
                    "UPDATE published_reports SET title = :title, status = 'published' WHERE id = :id"
                );
                $update->execute(['title' => $title, 'id' => $reportId]);
            }

            $revisionQuery = $this->db->prepare(
                'SELECT COALESCE(MAX(revision_no), 0) + 1 FROM published_report_revisions WHERE report_id = :report'
            );
            $revisionQuery->execute(['report' => $reportId]);
            $revision = (int) $revisionQuery->fetchColumn();

            $insertRevision = $this->db->prepare(
                'INSERT INTO published_report_revisions (report_id, revision_no, snapshot_json, published_by)
                 VALUES (:report, :revision, :snapshot, :actor)'
            );
            $insertRevision->execute([
                'report' => $reportId, 'revision' => $revision, 'snapshot' => $json, 'actor' => $actorId,
            ]);

            $this->db->commit();
            return $reportId;
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $exception;
        }
    }

    public function withdraw(int $reportId, int $actorId): void
    {
        if ($reportId < 1 || $actorId < 1) throw new RuntimeException('Laporan tidak valid.');
        $query = $this->db->prepare(
            "UPDATE published_reports SET status = 'withdrawn'
             WHERE id = :id AND status = 'published'"
        );
        $query->execute(['id' => $reportId]);
        if ($query->rowCount() !== 1) throw new RuntimeException('Laporan tidak ditemukan atau sudah ditarik.');
    }

    private function decodeRows(array $rows): array
    {
        foreach ($rows as &$row) {
            $decoded = json_decode((string) ($row['snapshot_json'] ?? ''), true);
            $row['snapshot'] = is_array($decoded) ? $decoded : null;
            unset($row['snapshot_json']);
        }
        unset($row);
        return $rows;
    }

    private function validDate(string $date): string
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
        if (!$parsed || $parsed->format('Y-m-d') !== $date) throw new RuntimeException('Tanggal laporan tidak valid.');
        return $date;
    }

    private function toCents(string $amount): int
    {
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '00');
        $whole = ltrim($whole, '0');
        $whole = $whole === '' ? '0' : $whole;
        return ((int) $whole * 100) + ((int) ($fraction[0] ?? '0') * 10) + (int) ($fraction[1] ?? '0');
    }

    private function fromCents(int $cents): string
    {
        return intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    private function isSuperadmin(int $userId): bool
    {
        $query = $this->db->prepare(
            "SELECT 1 FROM user_roles ur JOIN roles r ON r.id = ur.role_id
             WHERE ur.user_id = :user AND r.slug = 'superadmin' LIMIT 1"
        );
        $query->execute(['user' => $userId]);
        return $query->fetchColumn() !== false;
    }
}
