<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Billing\BillingService;
use App\Sales\FirstLoginSaleService;
use App\Vouchers\VoucherManagementService;
use App\Routers\RouterManagementService;
use App\Reports\PublishedReportService;
use App\Printing\PrintManagementService;
use App\Audit\AuditLogService;
use App\Monitoring\MonitoringService;
use App\Backups\EncryptedDatabaseBackupService;
use App\Sync\SyncAnomalyService;
$dsn = getenv('TEST_DB_DSN');
if (!$dsn) {
    fwrite(STDOUT, "Skipped billing integration checks (TEST_DB_DSN is not set).\n");
    exit(0);
}

$db = new PDO($dsn, getenv('TEST_DB_USER') ?: 'root', getenv('TEST_DB_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);

$tests = 0;
$assert = static function (bool $condition, string $message) use (&$tests): void {
    $tests++;
    if (!$condition) throw new RuntimeException('Billing integration failed: ' . $message);
};

$insertUser = $db->prepare("INSERT INTO users (name, email, password_hash, status) VALUES (:name, :email, 'test-hash', 'active')");
$insertUser->execute(['name' => 'Billing Test Admin', 'email' => 'billing-admin-' . bin2hex(random_bytes(4)) . '@example.test']);
$adminId = (int) $db->lastInsertId();
$insertUser->execute(['name' => 'Billing Test Mitra', 'email' => 'billing-mitra-' . bin2hex(random_bytes(4)) . '@example.test']);
$mitraUserId = (int) $db->lastInsertId();

$roleId = (int) $db->query("SELECT id FROM roles WHERE slug = 'superadmin'")->fetchColumn();
$db->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (:user, :role)')->execute(['user' => $adminId, 'role' => $roleId]);

$db->prepare("INSERT INTO agents (user_id, code, display_name, status) VALUES (:user, :code, 'Billing Test Mitra', 'active')")
    ->execute(['user' => $mitraUserId, 'code' => 'BT-' . strtoupper(bin2hex(random_bytes(3)))]);
$agentId = (int) $db->lastInsertId();

$db->prepare("INSERT INTO routers (code, name, routeros_version, vpn_address, api_port, api_tls, api_username, api_password_ciphertext, status, created_by)
    VALUES (:code, 'Billing Test Router', 'v7', :address, 8728, 0, 'test-api', 'test-ciphertext', 'active', :actor)")
    ->execute(['code' => 'BTR-' . strtoupper(bin2hex(random_bytes(3))), 'address' => '10.77.' . random_int(1, 200) . '.' . random_int(1, 200), 'actor' => $adminId]);
$routerId = (int) $db->lastInsertId();

$anomalyInsert = $db->prepare(
    "INSERT INTO sync_anomalies (router_id, anomaly_type, severity, fingerprint, active_fingerprint, username, details_json)
     VALUES (:router, 'router_unknown_user', 'warning', :fingerprint, :active_fingerprint, 'UNKNOWN-TEST',
        '{\"profile\":\"default\"}')"
);
$fingerprint = hash('sha256', 'integration-anomaly-' . bin2hex(random_bytes(5)));
$anomalyInsert->execute(['router' => $routerId, 'fingerprint' => $fingerprint, 'active_fingerprint' => $fingerprint]);
$anomalyId = (int) $db->lastInsertId();
$anomalies = new SyncAnomalyService($db);
$anomalyList = $anomalies->list(['status' => 'open', 'router_id' => $routerId], 1, 10);
$assert(count($anomalyList['rows']) === 1 && (int) $anomalyList['rows'][0]['id'] === $anomalyId, 'Anomaly Center filters and lists router anomalies');
$anomalyCounts = $anomalies->counts();
$assert($anomalyCounts['total_open'] >= 1 && $anomalyCounts['warning_open'] >= 1, 'Anomaly Center summarizes open anomaly severity');
$anomalies->resolve($anomalyId, $adminId, 'Sudah diverifikasi secara manual.');
$resolved = $anomalies->list(['status' => 'resolved', 'router_id' => $routerId], 1, 10);
$resolvedRow = array_values(array_filter($resolved['rows'], static fn (array $row): bool => (int) $row['id'] === $anomalyId))[0] ?? null;
$assert($resolvedRow !== null && $resolvedRow['resolution_note'] === 'Sudah diverifikasi secara manual.', 'Anomaly Center stores manual resolution note');
$assert($resolvedRow['resolver_name'] === 'Billing Test Admin', 'Anomaly Center records resolver identity');
$secondResolveRejected = false;
try {
    $anomalies->resolve($anomalyId, $adminId, 'Mencoba menyelesaikan kembali.');
} catch (RuntimeException) {
    $secondResolveRejected = true;
}
$assert($secondResolveRejected, 'Anomaly Center rejects resolving an already resolved record');

$db->prepare("INSERT INTO packages (code, name, hpp_price, sell_price, status, created_by)
    VALUES (:code, 'Billing Test Package', 100.00, 150.00, 'active', :actor)")
    ->execute(['code' => 'BTP-' . strtoupper(bin2hex(random_bytes(3))), 'actor' => $adminId]);
$packageId = (int) $db->lastInsertId();

$voucherPasswordColumn = $db->prepare(
    "SELECT COUNT(*) FROM information_schema.columns
     WHERE table_schema = DATABASE() AND table_name = 'vouchers' AND column_name = 'password_ciphertext'"
);
$voucherPasswordColumn->execute();
$assert((int) $voucherPasswordColumn->fetchColumn() === 0, 'voucher schema does not retain password ciphertext');


$db->prepare("INSERT INTO vouchers (router_id, package_id, owner_agent_id, created_by, username, router_profile_name,
    package_code_snapshot, package_name_snapshot, hpp_price, sell_price, router_comment, status)
    VALUES (:router, :package, :agent, :actor, :username, 'profile-test', 'BTP', 'Billing Test Package', 100.00, 150.00, 'dimensi-mitra:test', 'active')")
    ->execute([
        'router' => $routerId, 'package' => $packageId, 'agent' => $agentId, 'actor' => $adminId,
        'username' => 'bill-' . bin2hex(random_bytes(5)),
    ]);
$voucherId = (int) $db->lastInsertId();

$db->prepare("INSERT INTO sale_events (router_id, event_key, event_type, source, observed_at, processed_at)
    VALUES (:router, :event, 'first_login', 'router_sync', '2026-12-05 12:00:00', UTC_TIMESTAMP())")
    ->execute(['router' => $routerId, 'event' => 'billing-test-' . bin2hex(random_bytes(8))]);
$eventId = (int) $db->lastInsertId();

$db->prepare("INSERT INTO sales (sale_event_id, voucher_id, router_id, owner_agent_id, package_code_snapshot, package_name_snapshot,
    username_snapshot, hpp_price, sell_price, margin_amount, sold_at, status)
    VALUES (:event, :voucher, :router, :agent, 'BTP', 'Billing Test Package', 'billing-voucher', 100.00, 150.00, 50.00, '2026-12-05 12:00:00', 'completed')")
    ->execute(['event' => $eventId, 'voucher' => $voucherId, 'router' => $routerId, 'agent' => $agentId]);
$saleId = (int) $db->lastInsertId();

$billing = new BillingService($db);
$invoiceId = $billing->issueInvoice($agentId, '2026-12-05', 'ten_day', $adminId, 7);
$invoice = $billing->listInvoicesForUser($mitraUserId, 10)[0] ?? null;
$assert($invoice !== null && (int) $invoice['id'] === $invoiceId, 'Mitra can see its own invoice');
$assert((string) $invoice['total_amount'] === '100.00', 'invoice uses HPP snapshot, not selling price');
$assert(count($billing->listInvoicesForUser($adminId, 10)) === 1, 'Superadmin sees invoice');

$duplicateRejected = false;
try {
    $billing->issueInvoice($agentId, '2026-12-09', 'ten_day', $adminId, 7);
} catch (RuntimeException) {
    $duplicateRejected = true;
}
$assert($duplicateRejected, 'a sale cannot be claimed by two active invoices');

$paymentOne = $billing->recordPayment($agentId, '60.00', 'TEST-TRANSFER-1', 'integration test', $adminId);

$overAllocationRejected = false;
try {
    $billing->allocatePayment($paymentOne, $invoiceId, '60.01', $adminId);
} catch (RuntimeException) {
    $overAllocationRejected = true;
}
$assert($overAllocationRejected, 'allocation cannot exceed payment balance');

$otherUser = $db->prepare("INSERT INTO users (name, email, password_hash, status) VALUES ('Other Mitra', :email, 'test-hash', 'active')");
$otherUser->execute(['email' => 'billing-other-' . bin2hex(random_bytes(4)) . '@example.test']);
$otherUserId = (int) $db->lastInsertId();
$db->prepare("INSERT INTO agents (user_id, code, display_name, status) VALUES (:user, :code, 'Other Mitra', 'active')")
    ->execute(['user' => $otherUserId, 'code' => 'OT-' . strtoupper(bin2hex(random_bytes(3)))]);
$otherAgentId = (int) $db->lastInsertId();


$db->prepare('INSERT INTO router_package_profiles (router_id, package_id, router_profile_name) VALUES (:router, :package, :profile)')
    ->execute(['router' => $routerId, 'package' => $packageId, 'profile' => 'profile-test']);

$voucherAccess = new VoucherManagementService($db, new RouterManagementService($db));
$unassignedMappings = $voucherAccess->listMappingsForUser($adminId);
$assert($unassignedMappings === [], 'Superadmin voucher mapping list excludes routers without an active Mitra assignment');
$voucherCountBeforeUnassignedAttempt = (int) $db->query('SELECT COUNT(*) FROM vouchers WHERE router_id = ' . $routerId)->fetchColumn();
$unassignedVoucherRejected = false;
try {
    $voucherAccess->generateBatch($routerId, $packageId, 1, 'TEST', $adminId);
} catch (RuntimeException $exception) {
    $unassignedVoucherRejected = str_contains($exception->getMessage(), 'Router harus ditugaskan ke Mitra aktif');
}
$voucherCountAfterUnassignedAttempt = (int) $db->query('SELECT COUNT(*) FROM vouchers WHERE router_id = ' . $routerId)->fetchColumn();
$assert($unassignedVoucherRejected, 'Superadmin cannot generate vouchers on a router without an active Mitra assignment');
$assert($voucherCountAfterUnassignedAttempt === $voucherCountBeforeUnassignedAttempt, 'unassigned router voucher attempt creates no orphan database rows');

$mitraVouchers = $voucherAccess->listRecent(100, $mitraUserId);
$assert(count($mitraVouchers) === 1 && (int) $mitraVouchers[0]['id'] === $voucherId, 'Mitra can view its own voucher only');
$assert(count($voucherAccess->listRecent(100, $otherUserId)) === 0, 'Mitra cannot view another Mitra voucher');
$salesAccess = new FirstLoginSaleService($db);
$mitraSales = $salesAccess->listRecentForUser($mitraUserId, 100);
$assert(count($mitraSales) === 1 && (int) $mitraSales[0]['id'] === $saleId, 'Mitra can view its own sale only');
$assert(count($salesAccess->listRecentForUser($otherUserId, 100)) === 0, 'Mitra cannot view another Mitra sale');

$reports = new PublishedReportService($db);
$reportId = $reports->publishSalesSummary($agentId, '2026-12-01', '2026-12-10', 'Laporan uji penjualan', $adminId);
$mitraReports = $reports->listForUser($mitraUserId, 10);
$assert(count($mitraReports) === 1 && (int) $mitraReports[0]['id'] === $reportId, 'Mitra can view its published report');
$reportSummary = $mitraReports[0]['snapshot']['summary'] ?? [];
$assert(($reportSummary['sales_count'] ?? null) === 1, 'published report snapshots the sale count');
$assert(($reportSummary['hpp_total'] ?? null) === '100.00' && ($reportSummary['sell_total'] ?? null) === '150.00', 'published report snapshots exact HPP and sell totals');
$assert(count($reports->listForUser($otherUserId, 10)) === 0, 'Mitra cannot see another Mitra published report');
$reports->publishSalesSummary($agentId, '2026-12-01', '2026-12-10', 'Laporan revisi', $adminId);
$revised = $reports->listForUser($mitraUserId, 10)[0];
$assert((int) $revised['revision_no'] === 2 && $revised['title'] === 'Laporan revisi', 'republishing creates a new immutable revision');
$revisionCount = (int) $db->query('SELECT COUNT(*) FROM published_report_revisions WHERE report_id = ' . $reportId)->fetchColumn();
$assert($revisionCount === 2, 'previous report revisions remain archived');

$printing = new PrintManagementService($db);
$defaultPrintSettings = $printing->settings();
$assert($printing->canPrint($defaultPrintSettings, true) === false, 'global printing is disabled by default');
$printing->saveSettings(true, true, false, $adminId);
$activePrintSettings = $printing->settings();
$assert($printing->canPrint($activePrintSettings, true) === true, 'Superadmin printing follows global and role controls');
$assert($printing->canPrint($activePrintSettings, false) === false, 'Mitra printing remains disabled until explicitly enabled');
$printing->saveSettings(true, true, true, $adminId);
$assert($printing->canPrint($printing->settings(), false) === true, 'Mitra printing can be explicitly enabled');
$printing->saveTemplate('Template Integrasi', 'A4', 'landscape', 'DIMENSI MITRA TEST', 'Footer test', true, false, $adminId);
$template = $printing->template();
$assert($template['display_name'] === 'Template Integrasi' && $template['orientation'] === 'landscape', 'print template layout settings persist');
$assert((int) $template['show_summary'] === 1 && (int) $template['show_details'] === 0, 'print template section toggles persist');
$printableReport = $reports->getForPrint($mitraUserId, $reportId);
$assert($printableReport !== null && (int) $printableReport['id'] === $reportId, 'Mitra can retrieve its own published report for printing');
$assert($reports->getForPrint($adminId, $reportId) !== null, 'Superadmin can retrieve a published report for printing');
$assert($reports->getForPrint($otherUserId, $reportId) === null, 'Mitra cannot print another Mitra report');
$invalidTemplateRejected = false;
try {
    $printing->saveTemplate('Invalid', 'LEGAL', 'portrait', 'Header', 'Footer', true, true, $adminId);
} catch (RuntimeException) {
    $invalidTemplateRejected = true;
}
$assert($invalidTemplateRejected, 'print template rejects unsupported paper sizes');
$reports->withdraw($reportId, $adminId);
$assert($reports->getForPrint($mitraUserId, $reportId) === null, 'withdrawn report is no longer printable');
$assert(count($reports->listForUser($mitraUserId, 10)) === 0, 'withdrawn reports are hidden from Mitra');
$adminReports = $reports->listForUser($adminId, 10);
$assert(count($adminReports) === 1 && $adminReports[0]['status'] === 'withdrawn', 'Superadmin retains visibility of withdrawn report history');

$assert(count($billing->listInvoicesForUser($otherUserId, 10)) === 0, 'Mitra cannot see another Mitra invoice');
$otherPayment = $billing->recordPayment($otherAgentId, '25.00', 'TEST-CROSS-TENANT', 'integration test', $adminId);
$crossTenantRejected = false;
try {
    $billing->allocatePayment($otherPayment, $invoiceId, '25.00', $adminId);
} catch (RuntimeException) {
    $crossTenantRejected = true;
}
$assert($crossTenantRejected, 'payment cannot be allocated to another Mitra invoice');
$billing->reversePayment($otherPayment, '25.00', 'cleanup test receipt', $adminId);

$allocationOne = $billing->allocatePayment($paymentOne, $invoiceId, '40.00', $adminId);
$invoice = $billing->listInvoicesForUser($mitraUserId, 10)[0];
$assert($invoice['status_display'] === 'partial' && (string) $invoice['balance_amount'] === '60.00', 'partial payment updates invoice balance');

$billing->reverseAllocation($allocationOne, '10.00', 'test partial allocation reversal', $adminId);
$paymentTwo = $billing->recordPayment($agentId, '70.00', 'TEST-TRANSFER-2', 'integration test', $adminId);
$allocationTwo = $billing->allocatePayment($paymentTwo, $invoiceId, '70.00', $adminId);
$invoice = $billing->listInvoicesForUser($mitraUserId, 10)[0];
$assert($invoice['status_display'] === 'paid' && (string) $invoice['balance_amount'] === '0.00', 'multiple payments can settle invoice');

$billing->reverseAllocation($allocationOne, '30.00', 'complete first allocation reversal', $adminId);
$billing->reverseAllocation($allocationTwo, '70.00', 'complete second allocation reversal', $adminId);
$billing->reversePayment($paymentOne, '60.00', 'reverse unallocated receipt after allocation reversal', $adminId);
$billing->reversePayment($paymentTwo, '70.00', 'reverse unallocated receipt after allocation reversal', $adminId);
$invoice = $billing->listInvoicesForUser($mitraUserId, 10)[0];
$assert($invoice['status_display'] === 'issued' && (string) $invoice['balance_amount'] === '100.00', 'reversals restore the invoice balance');

$billing->voidInvoice($invoiceId, 'integration test void', $adminId);
$reissuedId = $billing->issueInvoice($agentId, '2026-12-07', 'ten_day', $adminId, 7);
$assert($reissuedId !== $invoiceId, 'released sale can be re-invoiced after void');
$itemCount = (int) $db->query('SELECT COUNT(*) FROM invoice_items WHERE sale_id = ' . $saleId)->fetchColumn();
$claimCount = (int) $db->query('SELECT COUNT(*) FROM invoice_sale_claims WHERE sale_id = ' . $saleId)->fetchColumn();
$activeClaims = (int) $db->query('SELECT COUNT(*) FROM invoice_sale_claims WHERE sale_id = ' . $saleId . ' AND released_at IS NULL')->fetchColumn();
$assert($itemCount === 2 && $claimCount === 2 && $activeClaims === 1, 'void history is retained and exactly one active claim remains');

$auditInsert = $db->prepare(
    'INSERT INTO audit_logs (actor_user_id, action, subject_type, subject_id, metadata_json, created_at)
     VALUES (:actor, :action, :type, :subject, :metadata, UTC_TIMESTAMP())'
);
$auditInsert->execute([
    'actor' => $adminId,
    'action' => 'integration.audit_redaction',
    'type' => 'test',
    'subject' => 'audit-redaction',
    'metadata' => json_encode(['password' => 'never-show-this', 'safe_value' => 'visible', 'nested' => ['api_token' => 'hidden']]),
]);
$auditResult = (new AuditLogService($db))->search('audit-redaction', 'integration.audit_redaction', 1, 10);
$assert(count($auditResult['rows']) === 1, 'audit search filters action and subject');
$assert($auditResult['rows'][0]['metadata']['password'] === '[REDACTED]', 'audit viewer redacts password metadata');
$assert($auditResult['rows'][0]['metadata']['nested']['api_token'] === '[REDACTED]', 'audit viewer recursively redacts API tokens');
$assert($auditResult['rows'][0]['metadata']['safe_value'] === 'visible', 'audit viewer preserves safe metadata');

$monitoring = new MonitoringService($db);
$monitoringSnapshot = $monitoring->snapshot();
$assert(in_array($monitoringSnapshot['overall'], ['ok', 'warning', 'critical'], true), 'monitoring reports a valid overall health state');
$checkRows = (int) $db->query('SELECT COUNT(*) FROM monitoring_checks')->fetchColumn();
$assert($checkRows >= 4, 'monitoring persists component check history');

$backupKeyRejected = false;
try {
    new EncryptedDatabaseBackupService($db, ['database' => 'test_db'], sys_get_temp_dir() . '/dimensi-test-backups', 'short');
} catch (RuntimeException) {
    $backupKeyRejected = true;
}
$assert($backupKeyRejected, 'backup service rejects a weak encryption key');
$publicBackupRejected = false;
try {
    new EncryptedDatabaseBackupService($db, ['database' => 'test_db'], dirname(__DIR__) . '/public/test-backups', str_repeat('backup-test-key-', 3));
} catch (RuntimeException) {
    $publicBackupRejected = true;
}
$assert($publicBackupRejected, 'backup service rejects backup directories inside public web root');

fwrite(STDOUT, "Passed {$tests} billing integration checks.\n");
