<?php

declare(strict_types=1);

namespace App\Billing;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;
use Throwable;

final class BillingService
{
    public function __construct(private readonly PDO $db)
    {
    }

    /** @return array{start:string,end:string,type:string} */
    public function period(string $date, string $type): array
    {
        if (!in_array($type, ['ten_day', 'monthly'], true)) {
            throw new RuntimeException('Jenis periode tagihan tidak valid.');
        }
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
        if (!$day || $day->format('Y-m-d') !== $date) {
            throw new RuntimeException('Tanggal periode tidak valid.');
        }
        $first = $day->modify('first day of this month');
        if ($type === 'monthly') {
            return ['start' => $first->format('Y-m-d'), 'end' => $first->modify('last day of this month')->format('Y-m-d'), 'type' => $type];
        }
        $number = (int) $day->format('j');
        if ($number <= 10) {
            $start = $first;
            $end = $first->setDate((int) $first->format('Y'), (int) $first->format('n'), 10);
        } elseif ($number <= 20) {
            $start = $first->setDate((int) $first->format('Y'), (int) $first->format('n'), 11);
            $end = $first->setDate((int) $first->format('Y'), (int) $first->format('n'), 20);
        } else {
            $start = $first->setDate((int) $first->format('Y'), (int) $first->format('n'), 21);
            $end = $first->modify('last day of this month');
        }
        return ['start' => $start->format('Y-m-d'), 'end' => $end->format('Y-m-d'), 'type' => $type];
    }

    public function listInvoicesForUser(int $userId, int $limit = 100): array
    {
        $limit = max(1, min(200, $limit));
        $admin = $this->isSuperadmin($userId);
        $where = '';
        $params = [];
        if (!$admin) {
            $where = ' WHERE i.agent_id = (SELECT id FROM agents WHERE user_id = :user AND deleted_at IS NULL LIMIT 1)';
            $params['user'] = $userId;
        }
        $sql = "SELECT i.*, a.code AS agent_code, a.display_name AS agent_name,
                    COALESCE((SELECT SUM(pa.amount) FROM payment_allocations pa WHERE pa.invoice_id = i.id), 0)
                    - COALESCE((SELECT SUM(ar.amount) FROM payment_allocation_reversals ar
                        JOIN payment_allocations pa2 ON pa2.id = ar.allocation_id WHERE pa2.invoice_id = i.id), 0) AS paid_amount
                FROM invoices i JOIN agents a ON a.id = i.agent_id" . $where .
                " ORDER BY i.issued_at DESC, i.id DESC LIMIT " . $limit;
        $query = $this->db->prepare($sql);
        $query->execute($params);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['paid_amount'] = $this->money((string) $row['paid_amount']);
            $balanceCents = max(0, $this->toCents((string) $row['total_amount']) - $this->toCents($row['paid_amount']));
            $row['balance_amount'] = $this->fromCents($balanceCents);
            $row['status_display'] = $row['status'] === 'void' ? 'void' :
                ($balanceCents === 0 ? 'paid' : ($this->compareMoney($row['paid_amount'], '0.00') > 0 ? 'partial' : 'issued'));
        }
        unset($row);
        return $rows;
    }

    public function listAgents(): array
    {
        return $this->db->query("SELECT id, code, display_name FROM agents WHERE status = 'active' AND deleted_at IS NULL ORDER BY display_name")->fetchAll(PDO::FETCH_ASSOC);
    }

    public function listAllocations(int $limit = 100): array
    {
        $limit = max(1, min(200, $limit));
        return $this->db->query(
            "SELECT pa.id, pa.payment_id, pa.invoice_id, pa.amount, pa.allocated_at,
                COALESCE((SELECT SUM(ar.amount) FROM payment_allocation_reversals ar WHERE ar.allocation_id = pa.id), 0) AS reversed_amount,
                p.agent_id, p.reference, i.invoice_number, a.code AS agent_code
             FROM payment_allocations pa
             JOIN payments p ON p.id = pa.payment_id
             JOIN invoices i ON i.id = pa.invoice_id
             JOIN agents a ON a.id = p.agent_id
             ORDER BY pa.allocated_at DESC, pa.id DESC LIMIT " . $limit
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    public function listPayments(int $limit = 100): array
    {
        $limit = max(1, min(200, $limit));
        return $this->db->query(
            "SELECT p.*, a.code AS agent_code, a.display_name AS agent_name,
                p.amount - COALESCE((SELECT SUM(pr.amount) FROM payment_reversals pr WHERE pr.payment_id = p.id), 0)
                - COALESCE((SELECT SUM(pa.amount) FROM payment_allocations pa
                    LEFT JOIN (SELECT allocation_id, SUM(amount) AS amount FROM payment_allocation_reversals GROUP BY allocation_id) ar
                    ON ar.allocation_id = pa.id WHERE pa.payment_id = p.id), 0)
                + COALESCE((SELECT SUM(ar.amount) FROM payment_allocation_reversals ar
                    JOIN payment_allocations pa2 ON pa2.id = ar.allocation_id WHERE pa2.payment_id = p.id), 0)
                AS unallocated_amount
             FROM payments p JOIN agents a ON a.id = p.agent_id
             ORDER BY p.received_at DESC, p.id DESC LIMIT " . $limit
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    public function issueInvoice(int $agentId, string $periodDate, string $periodType, int $actorId, int $dueDays = 7): int
    {
        if ($agentId < 1 || $actorId < 1 || $dueDays < 0 || $dueDays > 90) {
            throw new RuntimeException('Data penerbitan invoice tidak valid.');
        }
        $period = $this->period($periodDate, $periodType);
        $this->db->beginTransaction();
        try {
            $agent = $this->db->prepare("SELECT id, code FROM agents WHERE id = :id AND status = 'active' AND deleted_at IS NULL FOR UPDATE");
            $agent->execute(['id' => $agentId]);
            $agentRow = $agent->fetch(PDO::FETCH_ASSOC);
            if (!$agentRow) throw new RuntimeException('Mitra aktif tidak ditemukan.');

            $sales = $this->db->prepare(
                "SELECT s.id, s.username_snapshot, s.package_name_snapshot, s.sold_at, s.hpp_price
                 FROM sales s
                 LEFT JOIN invoice_sale_claims c ON c.active_sale_id = s.id
                 WHERE s.owner_agent_id = :agent AND s.status = 'completed'
                   AND s.sold_at >= :period_start AND s.sold_at < DATE_ADD(:period_end, INTERVAL 1 DAY)
                   AND c.id IS NULL
                 ORDER BY s.sold_at, s.id FOR UPDATE"
            );
            $sales->execute(['agent' => $agentId, 'period_start' => $period['start'], 'period_end' => $period['end']]);
            $items = $sales->fetchAll(PDO::FETCH_ASSOC);
            if ($items === []) throw new RuntimeException('Tidak ada penjualan HPP yang belum ditagihkan pada periode ini.');

            // Derive the invoice total from the exact locked line-item set, avoiding
            // a second read that could observe a different set of sales.
            $totalCents = 0;
            foreach ($items as $item) {
                [$whole, $fraction] = array_pad(explode('.', (string) $item['hpp_price'], 2), 2, '0');
                $totalCents += ((int) $whole * 100) + (((int) ($fraction[0] ?? '0') * 10) + (int) ($fraction[1] ?? '0'));
                if ($totalCents > 99999999999999) {
                    throw new RuntimeException('Total invoice melampaui kapasitas nominal database.');
                }
            }
            $total = intdiv($totalCents, 100) . '.' . str_pad((string) ($totalCents % 100), 2, '0', STR_PAD_LEFT);
            $initialStatus = $totalCents === 0 ? 'paid' : 'issued';

            $invoiceNumber = 'INV-' . $agentRow['code'] . '-' . str_replace('-', '', $period['start']) . '-' . strtoupper(bin2hex(random_bytes(3)));
            $insert = $this->db->prepare(
                "INSERT INTO invoices (agent_id, invoice_number, period_type, period_start, period_end,
                    issued_at, due_at, total_amount, status, created_by)
                 VALUES (:agent, :number, :type, :start, :end, UTC_TIMESTAMP(), DATE_ADD(UTC_DATE(), INTERVAL :due DAY), :total, :status, :actor)"
            );
            $insert->bindValue(':agent', $agentId, PDO::PARAM_INT);
            $insert->bindValue(':number', $invoiceNumber);
            $insert->bindValue(':type', $periodType);
            $insert->bindValue(':start', $period['start']);
            $insert->bindValue(':end', $period['end']);
            $insert->bindValue(':due', $dueDays, PDO::PARAM_INT);
            $insert->bindValue(':total', $total);
            $insert->bindValue(':status', $initialStatus);
            $insert->bindValue(':actor', $actorId, PDO::PARAM_INT);
            $insert->execute();
            $invoiceId = (int) $this->db->lastInsertId();

            $itemInsert = $this->db->prepare(
                'INSERT INTO invoice_items (invoice_id, sale_id, voucher_username_snapshot, package_name_snapshot, sold_at_snapshot, hpp_amount)
                 VALUES (:invoice, :sale, :username, :package, :sold_at, :hpp)'
            );
            $claimInsert = $this->db->prepare('INSERT INTO invoice_sale_claims (sale_id, invoice_id) VALUES (:sale, :invoice)');
            foreach ($items as $item) {
                $itemInsert->execute([
                    'invoice' => $invoiceId, 'sale' => $item['id'], 'username' => $item['username_snapshot'],
                    'package' => $item['package_name_snapshot'], 'sold_at' => $item['sold_at'], 'hpp' => $item['hpp_price'],
                ]);
                $claimInsert->execute(['sale' => $item['id'], 'invoice' => $invoiceId]);
            }
            $this->db->commit();
            return $invoiceId;
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $exception;
        }
    }

    public function recordPayment(int $agentId, string $amount, ?string $reference, ?string $note, int $actorId): int
    {
        $value = $this->money($amount);
        if ($agentId < 1 || $actorId < 1 || $this->compareMoney($value, '0.00') <= 0) throw new RuntimeException('Pembayaran tidak valid.');
        $this->db->beginTransaction();
        try {
            $agent = $this->db->prepare("SELECT id FROM agents WHERE id = :id AND status = 'active' AND deleted_at IS NULL FOR UPDATE");
            $agent->execute(['id' => $agentId]);
            if ($agent->fetchColumn() === false) throw new RuntimeException('Mitra aktif tidak ditemukan.');
            $query = $this->db->prepare("INSERT INTO payments (agent_id, amount, received_at, reference, note, status, created_by)
                VALUES (:agent, :amount, UTC_TIMESTAMP(), :reference, :note, 'confirmed', :actor)");
            $query->execute(['agent' => $agentId, 'amount' => $value, 'reference' => $reference ?: null, 'note' => $note ?: null, 'actor' => $actorId]);
            $paymentId = (int) $this->db->lastInsertId();
            $this->db->commit();
            return $paymentId;
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $exception;
        }
    }

    public function allocatePayment(int $paymentId, int $invoiceId, string $amount, int $actorId): int
    {
        $value = $this->money($amount);
        if ($paymentId < 1 || $invoiceId < 1 || $actorId < 1 || $this->compareMoney($value, '0.00') <= 0) throw new RuntimeException('Alokasi pembayaran tidak valid.');
        $this->db->beginTransaction();
        try {
            $paymentQuery = $this->db->prepare("SELECT * FROM payments WHERE id = :id AND status = 'confirmed' FOR UPDATE");
            $paymentQuery->execute(['id' => $paymentId]);
            $payment = $paymentQuery->fetch(PDO::FETCH_ASSOC);
            if (!$payment) throw new RuntimeException('Pembayaran tidak ditemukan atau sudah dibalik.');

            $invoiceQuery = $this->db->prepare("SELECT * FROM invoices WHERE id = :id AND status <> 'void' FOR UPDATE");
            $invoiceQuery->execute(['id' => $invoiceId]);
            $invoice = $invoiceQuery->fetch(PDO::FETCH_ASSOC);
            if (!$invoice || (int) $invoice['agent_id'] !== (int) $payment['agent_id']) {
                throw new RuntimeException('Pembayaran dan invoice harus milik Mitra yang sama.');
            }

            $paymentBalanceQuery = $this->db->prepare(
                "SELECT CAST(p.amount - COALESCE((SELECT SUM(pr.amount) FROM payment_reversals pr WHERE pr.payment_id = p.id), 0)
                    - COALESCE((SELECT SUM(pa.amount) FROM payment_allocations pa WHERE pa.payment_id = p.id), 0)
                    + COALESCE((SELECT SUM(ar.amount) FROM payment_allocation_reversals ar
                        JOIN payment_allocations pa2 ON pa2.id = ar.allocation_id WHERE pa2.payment_id = p.id), 0) AS DECIMAL(14,2))
                 FROM payments p WHERE p.id = :id"
            );
            $paymentBalanceQuery->execute(['id' => $paymentId]);
            $paymentBalance = (string) $paymentBalanceQuery->fetchColumn();

            $invoiceBalanceQuery = $this->db->prepare(
                "SELECT CAST(i.total_amount - COALESCE((SELECT SUM(pa.amount) FROM payment_allocations pa WHERE pa.invoice_id = i.id), 0)
                    + COALESCE((SELECT SUM(ar.amount) FROM payment_allocation_reversals ar
                        JOIN payment_allocations pa2 ON pa2.id = ar.allocation_id WHERE pa2.invoice_id = i.id), 0) AS DECIMAL(14,2))
                 FROM invoices i WHERE i.id = :id"
            );
            $invoiceBalanceQuery->execute(['id' => $invoiceId]);
            $invoiceBalance = (string) $invoiceBalanceQuery->fetchColumn();
            if ($this->compareMoney($value, $paymentBalance) > 0) throw new RuntimeException('Alokasi melebihi sisa pembayaran.');
            if ($this->compareMoney($value, $invoiceBalance) > 0) throw new RuntimeException('Alokasi melebihi sisa tagihan.');

            $insert = $this->db->prepare('INSERT INTO payment_allocations (payment_id, invoice_id, amount, created_by) VALUES (:payment, :invoice, :amount, :actor)');
            $insert->execute(['payment' => $paymentId, 'invoice' => $invoiceId, 'amount' => $value, 'actor' => $actorId]);
            $allocationId = (int) $this->db->lastInsertId();
            $this->refreshInvoiceStatus($invoiceId);
            $this->db->commit();
            return $allocationId;
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $exception;
        }
    }

    public function reverseAllocation(int $allocationId, string $amount, string $reason, int $actorId): void
    {
        $value = $this->money($amount);
        if ($allocationId < 1 || $actorId < 1 || trim($reason) === '' || $this->compareMoney($value, '0.00') <= 0) throw new RuntimeException('Data pembalikan alokasi tidak valid.');
        $this->db->beginTransaction();
        try {
            // Match allocatePayment lock order: payment, invoice, then allocation.
            $reference = $this->db->prepare('SELECT payment_id, invoice_id FROM payment_allocations WHERE id = :id');
            $reference->execute(['id' => $allocationId]);
            $ids = $reference->fetch(PDO::FETCH_ASSOC);
            if (!$ids) throw new RuntimeException('Alokasi tidak ditemukan.');

            $paymentLock = $this->db->prepare('SELECT id FROM payments WHERE id = :id FOR UPDATE');
            $paymentLock->execute(['id' => $ids['payment_id']]);
            if ($paymentLock->fetchColumn() === false) throw new RuntimeException('Pembayaran tidak ditemukan.');

            $invoiceLock = $this->db->prepare('SELECT id, status FROM invoices WHERE id = :id FOR UPDATE');
            $invoiceLock->execute(['id' => $ids['invoice_id']]);
            $lockedInvoice = $invoiceLock->fetch(PDO::FETCH_ASSOC);
            if (!$lockedInvoice || $lockedInvoice['status'] === 'void') {
                throw new RuntimeException('Invoice tidak ditemukan atau sudah dibatalkan.');
            }

            $query = $this->db->prepare('SELECT * FROM payment_allocations WHERE id = :id FOR UPDATE');
            $query->execute(['id' => $allocationId]);
            $allocation = $query->fetch(PDO::FETCH_ASSOC);
            if (!$allocation) throw new RuntimeException('Alokasi tidak ditemukan.');
            $used = $this->db->prepare('SELECT CAST(COALESCE(SUM(amount), 0) AS DECIMAL(14,2)) FROM payment_allocation_reversals WHERE allocation_id = :id');
            $used->execute(['id' => $allocationId]);
            $remainingCents = $this->toCents((string) $allocation['amount']) - $this->toCents((string) $used->fetchColumn());
            $remaining = $this->fromCents(max(0, $remainingCents));
            if ($this->compareMoney($value, $remaining) > 0) throw new RuntimeException('Pembalikan melebihi nilai alokasi tersisa.');
            $insert = $this->db->prepare('INSERT INTO payment_allocation_reversals (allocation_id, amount, reason, created_by) VALUES (:id, :amount, :reason, :actor)');
            $insert->execute(['id' => $allocationId, 'amount' => $value, 'reason' => mb_substr($reason, 0, 500), 'actor' => $actorId]);
            $this->refreshInvoiceStatus((int) $allocation['invoice_id']);
            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $exception;
        }
    }

    public function voidInvoice(int $invoiceId, string $reason, int $actorId): void
    {
        if ($invoiceId < 1 || $actorId < 1 || trim($reason) === '') throw new RuntimeException('Alasan pembatalan invoice wajib diisi.');
        $this->db->beginTransaction();
        try {
            $query = $this->db->prepare('SELECT * FROM invoices WHERE id = :id FOR UPDATE');
            $query->execute(['id' => $invoiceId]);
            $invoice = $query->fetch(PDO::FETCH_ASSOC);
            if (!$invoice || $invoice['status'] === 'void') throw new RuntimeException('Invoice tidak ditemukan atau sudah dibatalkan.');
            $allocated = $this->db->prepare(
                "SELECT CAST(COALESCE(SUM(pa.amount), 0) - COALESCE((SELECT SUM(ar.amount) FROM payment_allocation_reversals ar
                    JOIN payment_allocations pa2 ON pa2.id = ar.allocation_id WHERE pa2.invoice_id = :invoice_id2), 0) AS DECIMAL(14,2))
                 FROM payment_allocations pa WHERE pa.invoice_id = :invoice_id1"
            );
            $allocated->execute(['invoice_id1' => $invoiceId, 'invoice_id2' => $invoiceId]);
            if ($this->compareMoney((string) $allocated->fetchColumn(), '0.00') > 0) throw new RuntimeException('Balikkan seluruh alokasi pembayaran sebelum membatalkan invoice.');
            $release = $this->db->prepare('UPDATE invoice_sale_claims SET released_at = UTC_TIMESTAMP(), release_reason = :reason WHERE invoice_id = :id AND released_at IS NULL');
            $release->execute(['reason' => mb_substr($reason, 0, 500), 'id' => $invoiceId]);
            $update = $this->db->prepare("UPDATE invoices SET status = 'void', voided_at = UTC_TIMESTAMP(), void_reason = :reason WHERE id = :id");
            $update->execute(['reason' => mb_substr($reason, 0, 500), 'id' => $invoiceId]);
            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $exception;
        }
    }

    private function refreshInvoiceStatus(int $invoiceId): void
    {
        $query = $this->db->prepare(
            "SELECT i.total_amount
                - COALESCE((SELECT SUM(pa.amount) FROM payment_allocations pa WHERE pa.invoice_id = i.id), 0)
                + COALESCE((SELECT SUM(ar.amount) FROM payment_allocation_reversals ar
                    JOIN payment_allocations pa2 ON pa2.id = ar.allocation_id WHERE pa2.invoice_id = i.id), 0) AS balance,
                COALESCE((SELECT SUM(pa.amount) FROM payment_allocations pa WHERE pa.invoice_id = i.id), 0)
                - COALESCE((SELECT SUM(ar.amount) FROM payment_allocation_reversals ar
                    JOIN payment_allocations pa2 ON pa2.id = ar.allocation_id WHERE pa2.invoice_id = i.id), 0) AS paid
             FROM invoices i WHERE i.id = :id"
        );
        $query->execute(['id' => $invoiceId]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!$row) return;
        $status = $this->compareMoney((string) $row['balance'], '0.00') <= 0 ? 'paid' : ($this->compareMoney((string) $row['paid'], '0.00') > 0 ? 'partial' : 'issued');
        $update = $this->db->prepare("UPDATE invoices SET status = :status WHERE id = :id AND status <> 'void'");
        $update->execute(['status' => $status, 'id' => $invoiceId]);
    }

    public function reversePayment(int $paymentId, string $amount, string $reason, int $actorId): void
    {
        $value = $this->money($amount);
        if ($paymentId < 1 || $actorId < 1 || trim($reason) === '' || $this->compareMoney($value, '0.00') <= 0) {
            throw new RuntimeException('Data pembalikan pembayaran tidak valid.');
        }
        $this->db->beginTransaction();
        try {
            $query = $this->db->prepare("SELECT * FROM payments WHERE id = :id AND status = 'confirmed' FOR UPDATE");
            $query->execute(['id' => $paymentId]);
            $payment = $query->fetch(PDO::FETCH_ASSOC);
            if (!$payment) throw new RuntimeException('Pembayaran tidak ditemukan atau sudah dibalik.');
            $balanceQuery = $this->db->prepare(
                "SELECT CAST(p.amount
                    - COALESCE((SELECT SUM(pr.amount) FROM payment_reversals pr WHERE pr.payment_id = p.id), 0)
                    - COALESCE((SELECT SUM(pa.amount) FROM payment_allocations pa WHERE pa.payment_id = p.id), 0)
                    + COALESCE((SELECT SUM(ar.amount) FROM payment_allocation_reversals ar
                        JOIN payment_allocations pa2 ON pa2.id = ar.allocation_id WHERE pa2.payment_id = p.id), 0)
                    AS DECIMAL(14,2)) FROM payments p WHERE p.id = :id"
            );
            $balanceQuery->execute(['id' => $paymentId]);
            $available = (string) $balanceQuery->fetchColumn();
            if ($this->compareMoney($value, $available) > 0) {
                throw new RuntimeException('Pembalikan hanya dapat menggunakan dana yang belum dialokasikan.');
            }
            $insert = $this->db->prepare('INSERT INTO payment_reversals (payment_id, amount, reason, created_by) VALUES (:id, :amount, :reason, :actor)');
            $insert->execute(['id' => $paymentId, 'amount' => $value, 'reason' => mb_substr($reason, 0, 500), 'actor' => $actorId]);
            $reversedQuery = $this->db->prepare('SELECT CAST(COALESCE(SUM(amount), 0) AS DECIMAL(14,2)) FROM payment_reversals WHERE payment_id = :id');
            $reversedQuery->execute(['id' => $paymentId]);
            if ($this->compareMoney((string) $reversedQuery->fetchColumn(), (string) $payment['amount']) === 0) {
                $statusUpdate = $this->db->prepare("UPDATE payments SET status = 'reversed' WHERE id = :id");
                $statusUpdate->execute(['id' => $paymentId]);
            }
            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $exception;
        }
    }

    private function compareMoney(string $left, string $right): int
    {
        return $this->toCents($left) <=> $this->toCents($right);
    }

    private function toCents(string $value): int
    {
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '0');
        $whole = ltrim($whole, '0');
        $whole = $whole === '' ? '0' : $whole;
        return ((int) $whole * 100) + (((int) ($fraction[0] ?? '0') * 10) + (int) ($fraction[1] ?? '0'));
    }

    private function fromCents(int $cents): string
    {
        return intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    private function money(string $amount): string
    {
        $amount = trim($amount);
        if (!preg_match('/^\d{1,12}(?:\.\d{1,2})?$/', $amount)) {
            throw new RuntimeException('Format nominal harus angka dengan maksimal dua desimal.');
        }
        $cents = $this->toCents($amount);
        return intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    private function isSuperadmin(int $userId): bool
    {
        $query = $this->db->prepare("SELECT 1 FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = :user AND r.slug = 'superadmin' LIMIT 1");
        $query->execute(['user' => $userId]);
        return $query->fetchColumn() !== false;
    }
}
