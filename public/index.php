<?php

declare(strict_types=1);

use App\Core\Database;
use App\Security\AuthGuard;
use App\Security\AuthService;
use App\Security\AuditLogger;
use App\Security\CsrfToken;
use App\Security\LoginThrottle;
use App\Security\PermissionGate;
use App\Security\PasswordChangeService;
use App\Security\SessionManager;
use App\Users\UserManagementService;
use App\Packages\PackageManagementService;
use App\Routers\RouterManagementService;
use App\Vouchers\VoucherManagementService;
use App\Sales\FirstLoginSaleService;
use App\Sales\FirstLoginSaleSyncService;
use App\Routers\RouterConnectionService;
use App\Sync\SyncCenterService;
use App\Sync\SyncAnomalyService;
use App\Billing\BillingService;
use App\Reports\PublishedReportService;
use App\Printing\PrintManagementService;
use App\Audit\AuditLogService;
use App\Monitoring\MonitoringService;

try {
    $app = require dirname(__DIR__) . '/bootstrap/app.php';
} catch (Throwable $exception) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Application configuration error.';
    exit;
}

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'self'");
header('Cache-Control: no-store, private');

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$secureCookie = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== '' && $_SERVER['HTTPS'] !== 'off';

if ($method === 'GET' && $path === '/health') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['status' => 'ok'], JSON_UNESCAPED_SLASHES);
    exit;
}

try {
    SessionManager::start($secureCookie);
    SessionManager::enforceLifetime($secureCookie);
    $db = Database::connection($app['config']['database']);
    // Revalidate account state on every request so suspended/deleted users lose existing sessions.
    $sessionUser = AuthGuard::user();
    if ($sessionUser !== null) {
        $activeSession = $db->prepare(
            "SELECT password_hash FROM users
             WHERE id = :id AND status = 'active' AND deleted_at IS NULL
             LIMIT 1"
        );
        $activeSession->execute(['id' => (int) $sessionUser['id']]);
        $currentPasswordHash = $activeSession->fetchColumn();
        $sessionFingerprint = $sessionUser['password_fingerprint'] ?? null;
        if (!is_string($currentPasswordHash)) {
            SessionManager::destroy();
            SessionManager::start($secureCookie);
            SessionManager::enforceLifetime($secureCookie);
        } elseif (!is_string($sessionFingerprint)) {
            // Preserve existing sessions during rollout; subsequent password changes
            // invalidate them because their stored fingerprint will no longer match.
            $_SESSION['auth_user']['password_fingerprint'] = hash('sha256', $currentPasswordHash);
        } elseif (!hash_equals(hash('sha256', $currentPasswordHash), $sessionFingerprint)) {
            SessionManager::destroy();
            SessionManager::start($secureCookie);
            SessionManager::enforceLifetime($secureCookie);
        }
    }
    $audit = new AuditLogger($db);
    $auth = new AuthService($db, new LoginThrottle($db), $audit);
    $passwordChanges = new PasswordChangeService($db, $audit, new LoginThrottle($db));
    $gate = new PermissionGate($db);
    $users = new UserManagementService($db);

    $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $statusBadge = static function (string $status) use ($escape): string {
        $normalized = strtolower(trim($status));
        $slug = preg_replace('/[^a-z0-9]+/', '-', $normalized) ?: 'unknown';
        $label = strtoupper(str_replace(['_', '-'], ' ', trim($status)));
        return '<span class="status-badge status-' . $slug . '">' . $escape($label) . '</span>';
    };
    $page = static function (string $title, string $body) use ($app, $escape, $gate, $path): void {
        header('Content-Type: text/html; charset=utf-8');
        $name = $escape($app['config']['app']['name']);
        $safeTitle = $escape($title);
        $currentUser = AuthGuard::user();
        echo '<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="theme-color" content="#f5f7fb"><title>' . $safeTitle . ' · ' . $name . '</title>';
        echo '<link rel="stylesheet" href="/assets/app.css?v=8"></head><body>';
        if ($currentUser === null) {
            echo '<main class="shell shell-auth"><div class="auth-brand"><span class="brand-mark">DM</span><span>' . $name . '</span></div>' . $body . '</main>';
        } else {
            $groups = [
                'UTAMA' => [
                    ['/dashboard', 'Dashboard', ['dashboard.view']],
                ],
                'OPERASIONAL' => [
                    ['/accounts', 'Manajemen akun', ['users.view', 'agents.view']],
                    ['/routers', 'Router MikroTik', ['routers.manage', 'routers.view']],
                    ['/packages', 'Paket Hotspot', ['packages.manage']],
                    ['/vouchers', 'Voucher Hotspot', ['vouchers.manage']],
                    ['/sales', 'Penjualan', ['sales.view']],
                ],
                'SISTEM' => [
                    ['/sync', 'Sync Center', ['sync.run']],
                    ['/anomalies', 'Anomaly Center', ['sync.anomalies.manage']],
                    ['/invoices', 'Invoice & Pembayaran', ['invoices.view']],
                    ['/reports', 'Laporan', ['reports.view', 'reports.publish']],
                    ['/print-settings', 'Kontrol Cetak', ['printing.manage']],
                ],
                'ADMINISTRASI' => [
                    ['/monitoring', 'Monitoring', ['monitoring.view']],
                    ['/audit', 'Audit Log', ['audit.view']],
                    ['/backups', 'Backup & Restore', ['backups.manage']],
                ],
            ];
            echo '<div class="app-frame"><aside class="sidebar"><a class="sidebar-brand" href="/dashboard"><span class="brand-mark">DM</span><span><strong>' . $name . '</strong><small>MITRA MANAGEMENT</small></span></a><nav class="sidebar-nav" aria-label="Navigasi utama">';
            foreach ($groups as $groupName => $items) {
                $groupLinks = '';
                foreach ($items as [$href, $label, $permissions]) {
                    $allowed = false;
                    foreach ($permissions as $permission) {
                        if ($gate->allows((int) $currentUser['id'], $permission)) {
                            $allowed = true;
                            break;
                        }
                    }
                    if (!$allowed) {
                        continue;
                    }
                    $isActive = $path === $href || ($href !== '/dashboard' && str_starts_with($path, $href . '/'));
                    $active = $isActive ? ' aria-current="page"' : '';
                    $activeClass = $isActive ? ' is-active' : '';
                    $groupLinks .= '<a class="nav-link' . $activeClass . '" href="' . $href . '"' . $active . '><span class="nav-indicator"></span><span>' . $escape($label) . '</span></a>';
                }
                if ($groupLinks !== '') {
                    echo '<div class="nav-group"><div class="nav-heading">' . $escape($groupName) . '</div>' . $groupLinks . '</div>';
                }
            }
            $securityActive = $path === '/account/security';
            $securityClass = $securityActive ? ' is-active' : '';
            $securityCurrent = $securityActive ? ' aria-current="page"' : '';
            echo '</nav><div class="sidebar-footer"><a class="nav-link' . $securityClass . '" href="/account/security"' . $securityCurrent . '><span class="nav-indicator"></span><span>Keamanan akun</span></a><div class="sidebar-user"><span class="user-avatar">' . $escape(strtoupper(substr((string) $currentUser['name'], 0, 1))) . '</span><span class="user-meta"><strong>' . $escape($currentUser['name']) . '</strong><small>' . $escape($currentUser['email']) . '</small></span></div><form method="post" action="/logout"><input type="hidden" name="_token" value="' . $escape(CsrfToken::get()) . '"><button class="logout-button" type="submit">Keluar dari aplikasi</button></form></div></aside><div class="app-main"><header class="app-topbar"><div><span class="topbar-caption">DIMENSI MITRA / ADMIN CONSOLE</span><strong>' . $safeTitle . '</strong></div><div class="topbar-user"><div class="topbar-user-meta"><strong>' . $escape($currentUser['name']) . '</strong><small>' . $escape($currentUser['email']) . '</small></div><span class="user-avatar">' . $escape(strtoupper(substr((string) $currentUser['name'], 0, 1))) . '</span></div></header><main class="content-area">' . $body . '</main></div></div>';
        }
        echo '</body></html>';
    };
    $csrf = static fn (): string => '<input type="hidden" name="_token" value="' . $escape(CsrfToken::get()) . '">';
    $flash = $_SESSION['_flash'] ?? null;
    unset($_SESSION['_flash']);
    $flashHtml = is_string($flash) ? '<div class="success">' . $escape($flash) . '</div>' : '';

    if ($method === 'GET' && $path === '/') {
        header('Location: ' . (AuthGuard::user() ? '/dashboard' : '/login'), true, 302);
        exit;
    }

    if ($method === 'GET' && $path === '/login') {
        if (AuthGuard::user() !== null) {
            header('Location: /dashboard', true, 302);
            exit;
        }
        $page('Masuk', '<section class="panel auth-panel"><h1>Masuk ke DIMENSI MITRA</h1><p>Kelola voucher dan operasional Mitra Anda.</p>' . $flashHtml .
            '<form method="post" action="/login">' . $csrf() .
            '<label for="email">Email</label><input id="email" name="email" type="email" maxlength="190" autocomplete="username" required>' .
            '<label for="password">Password</label><input id="password" name="password" type="password" autocomplete="current-password" required>' .
            '<p><button type="submit">Masuk</button></p></form></section>');
        exit;
    }

    if ($method === 'POST' && $path === '/login') {
        if (!CsrfToken::validate($_POST['_token'] ?? null)) {
            http_response_code(419);
            $page('Sesi kedaluwarsa', '<section class="panel"><h1>Sesi kedaluwarsa</h1><p>Silakan muat ulang halaman login.</p><a class="button" href="/login">Kembali</a></section>');
            exit;
        }
        $ok = $auth->attempt((string) ($_POST['email'] ?? ''), (string) ($_POST['password'] ?? ''), $secureCookie);
        if ($ok) {
            $_SESSION['_flash'] = 'Berhasil masuk.';
            header('Location: /dashboard', true, 303);
            exit;
        }
        $_SESSION['_flash'] = 'Email atau password salah, atau akun sedang dibatasi.';
        header('Location: /login', true, 303);
        exit;
    }

    if ($method === 'POST' && $path === '/logout') {
        AuthGuard::requireAuthenticated();
        if (!CsrfToken::validate($_POST['_token'] ?? null)) {
            http_response_code(419);
            throw new RuntimeException('Token keamanan tidak valid.');
        }
        $auth->logout();
        header('Location: /login', true, 303);
        exit;
    }


    if ($method === 'GET' && $path === '/account/security') {
        AuthGuard::requireAuthenticated();
        $body = '<div class="top"><h1>Keamanan akun</h1><p>Perbarui password untuk melindungi akun Anda.</p></div>' . $flashHtml .
            '<section class="panel"><h2>Ganti password</h2><form method="post" action="/account/security">' . $csrf() .
            '<label for="current_password">Password saat ini</label><input id="current_password" name="current_password" type="password" autocomplete="current-password" maxlength="200" required>' .
            '<label for="new_password">Password baru</label><input id="new_password" name="new_password" type="password" autocomplete="new-password" minlength="12" maxlength="200" required>' .
            '<label for="confirm_password">Ulangi password baru</label><input id="confirm_password" name="confirm_password" type="password" autocomplete="new-password" minlength="12" maxlength="200" required>' .
            '<p><button type="submit">Simpan password baru</button></p></form><p>Password minimal 12 karakter. Mengganti password akan mengeluarkan sesi akun lainnya.</p></section>';
        $page('Keamanan akun', $body);
        exit;
    }

    if ($method === 'POST' && $path === '/account/security') {
        $user = AuthGuard::requireAuthenticated();
        if (!CsrfToken::validate($_POST['_token'] ?? null)) {
            http_response_code(419);
            throw new RuntimeException('Token keamanan tidak valid.');
        }
        $newPassword = (string) ($_POST['new_password'] ?? '');
        $confirmation = (string) ($_POST['confirm_password'] ?? '');
        if (!hash_equals($newPassword, $confirmation)) {
            $_SESSION['_flash'] = 'Konfirmasi password baru tidak cocok.';
        } else {
            try {
                $passwordChanges->change((int) $user['id'], (string) ($_POST['current_password'] ?? ''), $newPassword);
                $_SESSION['_flash'] = 'Password berhasil diperbarui. Sesi lain telah dinonaktifkan.';
            } catch (RuntimeException $exception) {
                $_SESSION['_flash'] = $exception->getMessage();
            }
        }
        header('Location: /account/security', true, 303);
        exit;
    }

    if ($method === 'GET' && $path === '/dashboard') {
        $user = AuthGuard::requirePermission($gate, 'dashboard.view');
        $roleQuery = $db->prepare('SELECT GROUP_CONCAT(r.name ORDER BY r.name SEPARATOR ", ") FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = :id');
        $roleQuery->execute(['id' => $user['id']]);
        $roles = (string) ($roleQuery->fetchColumn() ?: 'Pengguna');
        $body = '<div class="dashboard-welcome"><div><span class="dashboard-eyebrow">OVERVIEW</span><h1>Selamat datang, ' . $escape($user['name']) . '</h1><p>Pantau aktivitas dan performa operasional DIMENSI MITRA.</p></div><div class="dashboard-date"><span class="dashboard-live-dot"></span>SISTEM OPERASIONAL</div></div>' . $flashHtml;
        $kpiCards = '';
        $userId = (int) $user['id'];
        $superadminQuery = $db->prepare(
            "SELECT 1 FROM user_roles ur
             INNER JOIN roles r ON r.id = ur.role_id
             WHERE ur.user_id = :user AND r.slug = 'superadmin'
             LIMIT 1"
        );
        $superadminQuery->execute(['user' => $userId]);
        $isSuperadmin = $superadminQuery->fetchColumn() !== false;
        $agentId = null;
        if (!$isSuperadmin) {
            $agentQuery = $db->prepare(
                "SELECT id FROM agents
                 WHERE user_id = :user AND status = 'active' AND deleted_at IS NULL
                 LIMIT 1"
            );
            $agentQuery->execute(['user' => $userId]);
            $agentValue = $agentQuery->fetchColumn();
            $agentId = $agentValue === false ? 0 : (int) $agentValue;
        }
        $addKpi = static function (string $label, string $value, string $icon) use (&$kpiCards, $escape): void {
            $kpiCards .= '<article class="kpi-card"><span class="kpi-icon">' . $escape($icon) .
                '</span><div class="kpi-copy"><small>' . $escape($label) .
                '</small><strong>' . $escape($value) . '</strong></div></article>';
        };
        if ($gate->allows($userId, 'users.view')) {
            $count = (int) $db->query(
                "SELECT COUNT(*) FROM users WHERE status = 'active' AND deleted_at IS NULL"
            )->fetchColumn();
            $addKpi('Akun aktif', number_format($count), 'A');
        }
        if ($gate->allows($userId, 'agents.view')) {
            $count = (int) $db->query(
                "SELECT COUNT(*) FROM agents WHERE status = 'active' AND deleted_at IS NULL"
            )->fetchColumn();
            $addKpi('Mitra aktif', number_format($count), 'M');
        }
        if ($gate->allows($userId, 'routers.manage')) {
            $count = (int) $db->query(
                "SELECT COUNT(*) FROM routers WHERE status = 'active' AND deleted_at IS NULL"
            )->fetchColumn();
            $addKpi('Router aktif', number_format($count), 'R');
        } elseif ($gate->allows($userId, 'routers.view')) {
            $routerCount = $db->prepare(
                "SELECT COUNT(*) FROM router_agent_assignments ra
                 INNER JOIN routers r ON r.id = ra.router_id
                 WHERE ra.agent_id = :agent AND ra.ended_at IS NULL
                   AND r.status = 'active' AND r.deleted_at IS NULL"
            );
            $routerCount->execute(['agent' => $agentId ?? 0]);
            $addKpi('Router aktif', number_format((int) $routerCount->fetchColumn()), 'R');
        }
        if ($gate->allows($userId, 'packages.manage')) {
            $count = (int) $db->query(
                "SELECT COUNT(*) FROM packages WHERE status = 'active' AND deleted_at IS NULL"
            )->fetchColumn();
            $addKpi('Paket aktif', number_format($count), 'P');
        }
        if ($gate->allows($userId, 'vouchers.manage')) {
            if ($isSuperadmin) {
                $count = (int) $db->query(
                    "SELECT COUNT(*) FROM vouchers WHERE status = 'active'"
                )->fetchColumn();
            } else {
                $voucherCount = $db->prepare(
                    "SELECT COUNT(*) FROM vouchers WHERE status = 'active' AND owner_agent_id = :agent"
                );
                $voucherCount->execute(['agent' => $agentId ?? 0]);
                $count = (int) $voucherCount->fetchColumn();
            }
            $addKpi('Voucher aktif', number_format($count), 'V');
        }
        if ($gate->allows($userId, 'sales.view')) {
            $salesScope = $isSuperadmin ? '' : ' AND owner_agent_id = :agent';
            $salesParams = $isSuperadmin ? [] : ['agent' => $agentId ?? 0];
            $todaySales = $db->prepare(
                "SELECT COUNT(*) AS total, COALESCE(SUM(sell_price), 0) AS revenue
                 FROM sales
                 WHERE status = 'completed' AND sold_at >= UTC_DATE()" . $salesScope
            );
            $todaySales->execute($salesParams);
            $today = $todaySales->fetch(PDO::FETCH_ASSOC) ?: ['total' => 0, 'revenue' => 0];
            $monthSales = $db->prepare(
                "SELECT COALESCE(SUM(sell_price), 0) AS revenue,
                        COALESCE(SUM(margin_amount), 0) AS margin
                 FROM sales
                 WHERE status = 'completed'
                   AND sold_at >= DATE_FORMAT(UTC_DATE(), '%Y-%m-01')" . $salesScope
            );
            $monthSales->execute($salesParams);
            $month = $monthSales->fetch(PDO::FETCH_ASSOC) ?: ['revenue' => 0, 'margin' => 0];
            $addKpi('Penjualan hari ini', number_format((int) $today['total']), 'T');
            $addKpi('Omzet bulan ini', 'Rp ' . number_format((float) $month['revenue'], 0, ',', '.'), 'Rp');
            $addKpi('Margin bulan ini', 'Rp ' . number_format((float) $month['margin'], 0, ',', '.'), '↗');
        }
        if ($gate->allows($userId, 'invoices.view') || $gate->allows($userId, 'invoices.manage')) {
            $invoiceScope = $isSuperadmin ? '' : ' AND agent_id = :agent';
            $invoiceParams = $isSuperadmin ? [] : ['agent' => $agentId ?? 0];
            $invoiceCount = $db->prepare(
                "SELECT COUNT(*) FROM invoices
                 WHERE status IN ('issued', 'partial')" . $invoiceScope
            );
            $invoiceCount->execute($invoiceParams);
            $addKpi('Invoice berjalan', number_format((int) $invoiceCount->fetchColumn()), 'I');
        }
        if ($kpiCards !== '') {
            $body .= '<section class="dashboard-kpis">' . $kpiCards . '</section>';
        }
        if ($gate->allows($userId, 'sales.view')) {
            $dailySalesQuery = $db->prepare(
                "SELECT DATE(sold_at) AS sale_date, COUNT(*) AS total,
                        COALESCE(SUM(sell_price), 0) AS revenue
                 FROM sales
                 WHERE status = 'completed'
                   AND sold_at >= DATE_SUB(UTC_DATE(), INTERVAL 6 DAY)" . $salesScope . "
                 GROUP BY DATE(sold_at)
                 ORDER BY sale_date ASC"
            );
            $dailySalesQuery->execute($salesParams);
            $dailySalesRows = $dailySalesQuery->fetchAll(PDO::FETCH_ASSOC);
            $dailySalesMap = [];
            foreach ($dailySalesRows as $dailyRow) {
                $dailySalesMap[(string) $dailyRow['sale_date']] = $dailyRow;
            }
            $chartMax = 0.0;
            foreach ($dailySalesRows as $dailyRow) {
                $chartMax = max($chartMax, (float) $dailyRow['revenue']);
            }
            $chartBars = '';
            $weekdayLabels = ['Min', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab'];
            $chartToday = new DateTimeImmutable('today', new DateTimeZone('UTC'));
            for ($dayOffset = 6; $dayOffset >= 0; $dayOffset--) {
                $chartDate = $chartToday->modify('-' . $dayOffset . ' days');
                $chartKey = $chartDate->format('Y-m-d');
                $dayData = $dailySalesMap[$chartKey] ?? ['total' => 0, 'revenue' => 0];
                $revenue = (float) $dayData['revenue'];
                $barHeight = $chartMax > 0 ? max(4, (int) round(($revenue / $chartMax) * 100)) : 4;
                $weekday = $weekdayLabels[(int) $chartDate->format('w')];
                $chartBars .= '<div class="dashboard-chart-column"><div class="dashboard-chart-value">Rp ' .
                    $escape(number_format($revenue, 0, ',', '.')) . '</div><div class="dashboard-chart-track"><span style="height:' .
                    $barHeight . '%"></span></div><small>' . $escape($weekday) . '</small></div>';
            }
            $weekTotal = array_sum(array_map(static fn (array $row): float => (float) $row['revenue'], $dailySalesRows));
            $weekTransactions = array_sum(array_map(static fn (array $row): int => (int) $row['total'], $dailySalesRows));
            $body .= '<section class="dashboard-insights"><article class="panel dashboard-chart-panel"><div class="dashboard-panel-heading"><div><span class="dashboard-eyebrow">PERFORMA</span><h2>Aktivitas penjualan</h2><p>Omzet 7 hari terakhir</p></div><span class="dashboard-period">7 HARI</span></div><div class="dashboard-chart-summary"><strong>Rp ' .
                $escape(number_format($weekTotal, 0, ',', '.')) . '</strong><span>' . $escape(number_format($weekTransactions)) .
                ' transaksi</span></div><div class="dashboard-chart">' . $chartBars . '</div></article></section>';
            $recentScope = $isSuperadmin ? '' : ' WHERE s.owner_agent_id = :agent';
            $recentSales = $db->prepare(
                "SELECT s.username_snapshot, s.package_name_snapshot, s.sell_price, s.sold_at,
                        r.name AS router_name
                 FROM sales s
                 INNER JOIN routers r ON r.id = s.router_id" . $recentScope .
                " ORDER BY s.sold_at DESC, s.id DESC LIMIT 5"
            );
            $recentSales->execute($isSuperadmin ? [] : ['agent' => $agentId ?? 0]);
            $recentRows = $recentSales->fetchAll(PDO::FETCH_ASSOC);
            $body .= '<section class="dashboard-section"><div class="dashboard-section-head"><h2>Penjualan terbaru</h2><a href="/sales">Lihat semua</a></div>';
            if ($recentRows === []) {
                $body .= '<div class="panel"><p class="muted">Belum ada transaksi penjualan tercatat.</p></div>';
            } else {
                $body .= '<div class="panel"><div class="table-scroll"><table><thead><tr><th>Waktu</th><th>Voucher</th><th>Paket</th><th>Router</th><th>Harga jual</th></tr></thead><tbody>';
                foreach ($recentRows as $sale) {
                    $body .= '<tr><td>' . $escape($sale['sold_at']) . '</td><td><strong>' . $escape($sale['username_snapshot']) .
                        '</strong></td><td>' . $escape($sale['package_name_snapshot']) . '</td><td>' . $escape($sale['router_name']) .
                        '</td><td>Rp ' . $escape(number_format((float) $sale['sell_price'], 0, ',', '.')) . '</td></tr>';
                }
                $body .= '</tbody></table></div></div>';
            }
            $body .= '</section>';
        }

        $body .= '<section class="dashboard-account"><span class="user-avatar">' . $escape(strtoupper(substr((string) $user['name'], 0, 1))) . '</span><div><strong>' . $escape($user['name']) . '</strong><small>' . $escape($user['email']) . ' · ' . $escape($roles) . '</small></div></section>';
        $page('Dashboard', $body);
        exit;
    }

    if ($method === 'GET' && $path === '/accounts') {
        $user = AuthGuard::user();
        if ($user === null) {
            throw new RuntimeException('Authentication required.');
        }
        $canUsers = $gate->allows((int) $user['id'], 'users.view');
        $canAgents = $gate->allows((int) $user['id'], 'agents.view');
        if (!$canUsers && !$canAgents) {
            http_response_code(403);
            throw new RuntimeException('Permission denied.');
        }
        $rows = $users->listAccounts(100, 0);
        $body = '<div class="top"><div><h1>Manajemen akun</h1><p>Daftar akun Superadmin dan Mitra.</p></div></div>' . $flashHtml;
        if ($gate->allows((int) $user['id'], 'users.create') || $gate->allows((int) $user['id'], 'agents.create')) {
            $body .= '<section class="panel"><h2>Tambah akun</h2><form method="post" action="/accounts"><input type="hidden" name="_token" value="' . $escape(CsrfToken::get()) . '"><label for="type">Jenis akun</label><select id="type" name="type"><option value="mitra">Mitra</option><option value="superadmin">Superadmin</option></select><label for="name">Nama</label><input id="name" name="name" maxlength="150" required><label for="email">Email</label><input id="email" name="email" type="email" maxlength="190" required><label for="password">Password (minimal 12 karakter)</label><input id="password" name="password" type="password" minlength="12" required><label for="code">Kode Mitra (khusus Mitra)</label><input id="code" name="agent_code" maxlength="40" pattern="[A-Za-z0-9_-]{3,40}"><label for="phone">Nomor telepon (opsional)</label><input id="phone" name="phone" maxlength="40"><p><button type="submit">Buat akun</button></p></form></section>';
        }
        $body .= '<section class="panel"><h2>Daftar akun</h2><div class="table-scroll"><table><thead><tr><th>Nama</th><th>Email</th><th>Role</th><th>Kode Mitra</th><th>Status</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            if (!$canUsers && $row['agent_id'] === null) continue;
            $statusCell = $statusBadge((string) $row['status']);
            $isAgent = $row['agent_id'] !== null;
            $canChange = $isAgent
                ? $gate->allows((int) $user['id'], 'agents.update')
                : $gate->allows((int) $user['id'], 'users.suspend');
            if ($canChange && (int) $row['id'] !== (int) $user['id']) {
                $nextStatus = $row['status'] === 'active' ? 'suspended' : 'active';
                $statusCell .= '<form method="post" action="/accounts/status" class="mt-6">' .
                    '<input type="hidden" name="_token" value="' . $escape(CsrfToken::get()) . '">' .
                    '<input type="hidden" name="user_id" value="' . $escape($row['id']) . '">' .
                    '<input type="hidden" name="status" value="' . $escape($nextStatus) . '">' .
                    '<button class="secondary" type="submit">' . ($nextStatus === 'active' ? 'Aktifkan' : 'Nonaktifkan') . '</button></form>';
            }
            $body .= '<tr><td>' . $escape($row['name']) . '</td><td>' . $escape($row['email']) . '</td><td>' . $escape($row['roles']) . '</td><td>' . $escape($row['agent_code'] ?? '-') . '</td><td>' . $statusCell . '</td></tr>';
        }
        $body .= '</tbody></table></div></section>';
        $page('Manajemen akun', $body);
        exit;
    }

    if ($method === 'POST' && $path === '/accounts/status') {
        $actor = AuthGuard::requireAuthenticated();
        if (!CsrfToken::validate($_POST['_token'] ?? null)) {
            http_response_code(419);
            throw new RuntimeException('Token keamanan tidak valid.');
        }
        $targetId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
        $newStatus = (string) ($_POST['status'] ?? '');
        if (!$targetId || (int) $targetId === (int) $actor['id']) {
            throw new RuntimeException('Target akun tidak valid.');
        }
        $targetQuery = $db->prepare(
            'SELECT a.id AS agent_id FROM users u LEFT JOIN agents a ON a.user_id = u.id AND a.deleted_at IS NULL WHERE u.id = :id AND u.deleted_at IS NULL'
        );
        $targetQuery->execute(['id' => $targetId]);
        $target = $targetQuery->fetch(PDO::FETCH_ASSOC);
        if (!is_array($target)) {
            throw new RuntimeException('Akun tidak ditemukan.');
        }
        if ($target['agent_id'] !== null) {
            AuthGuard::requirePermission($gate, 'agents.update');
        } else {
            AuthGuard::requirePermission($gate, 'users.suspend');
        }
        $users->setStatus((int) $targetId, $newStatus);
        $audit->record((int) $actor['id'], 'account.status_changed', 'account', (string) $targetId, ['status' => $newStatus]);
        $_SESSION['_flash'] = 'Status akun berhasil diperbarui.';
        header('Location: /accounts', true, 303);
        exit;
    }

    if ($method === 'POST' && $path === '/accounts') {
        $actor = AuthGuard::requireAuthenticated();
        if (!CsrfToken::validate($_POST['_token'] ?? null)) {
            http_response_code(419);
            throw new RuntimeException('Token keamanan tidak valid.');
        }
        $type = (string) ($_POST['type'] ?? '');
        if ($type === 'mitra') {
            AuthGuard::requirePermission($gate, 'agents.create');
            $createdUserId = $users->createMitra(
                (string) ($_POST['name'] ?? ''),
                (string) ($_POST['email'] ?? ''),
                (string) ($_POST['password'] ?? ''),
                (string) ($_POST['agent_code'] ?? ''),
                isset($_POST['phone']) ? (string) $_POST['phone'] : null,
                (int) $actor['id']
            );
        } elseif ($type === 'superadmin') {
            AuthGuard::requirePermission($gate, 'users.create');
            AuthGuard::requirePermission($gate, 'access.roles.manage');
            $createdUserId = $users->createSuperadmin(
                (string) ($_POST['name'] ?? ''),
                (string) ($_POST['email'] ?? ''),
                (string) ($_POST['password'] ?? ''),
                (int) $actor['id']
            );
        } else {
            throw new RuntimeException('Jenis akun tidak valid.');
        }
        $audit->record((int) $actor['id'], 'account.created', 'user', (string) $createdUserId, ['type' => $type]);
        $_SESSION['_flash'] = 'Akun berhasil dibuat.';
        header('Location: /accounts', true, 303);
        exit;
    }

    if ($method === 'GET' && $path === '/routers') {
        $user = AuthGuard::requireAuthenticated();
        $isAdmin = $gate->allows((int) $user['id'], 'routers.manage');
        if (!$isAdmin && !$gate->allows((int) $user['id'], 'routers.view')) {
            http_response_code(403);
            throw new RuntimeException('Permission denied.');
        }

        $routerService = new \App\Routers\RouterManagementService($db);
        if ($isAdmin) {
            $rows = $routerService->list();
        } else {
            $agentQuery = $db->prepare("SELECT id FROM agents WHERE user_id = :user AND status = 'active' AND deleted_at IS NULL");
            $agentQuery->execute(['user' => $user['id']]);
            $agentId = $agentQuery->fetchColumn();
            $rows = $agentId === false ? [] : $routerService->listForAgent((int) $agentId);
        }

        $body = '<div class="top"><div><h1>Router MikroTik</h1><p>Kelola router melalui VPN/OpenVPN atau endpoint API yang dapat dijangkau server.</p></div></div>' . $flashHtml;
        if ($isAdmin) {
            $body .= '<section class="panel"><h2>Tambah router</h2><form method="post" action="/routers">' . $csrf() .
                '<div class="grid"><div><label>Kode router</label><input name="code" maxlength="40" pattern="[A-Za-z0-9_-]{3,40}" required></div>' .
                '<div><label>Nama router</label><input name="name" maxlength="120" required></div>' .
                '' .
                '<div><label for="router-address">Alamat endpoint</label><input id="router-address" name="address" placeholder="10.10.0.2" autocomplete="off" required></div>' .
                '<div><label for="router-port">Port endpoint</label><input id="router-port" type="number" name="port" min="1" max="65535" value="8728" required></div>' .
                '<input type="hidden" name="tls" value="0">' .
                '<div><label for="router-username">Username API</label><input id="router-username" name="username" maxlength="128" autocomplete="username" required></div>' .
                '<div><label for="router-password">Password API</label><input id="router-password" type="password" name="password" maxlength="1024" autocomplete="new-password" required></div></div>' .
                '<p class="muted">Isi IP privat router yang dapat dijangkau melalui VPN (mis. 10.10.0.2) dan port API 8728. Untuk API-SSL gunakan port 8729 dengan sertifikat tepercaya. Hostname/IP publik dan port NAT ditolak; kredensial disimpan terenkripsi.</p><button type="submit">Simpan router</button></form></section>';
        }

        $body .= '<section class="panel"><h2>Daftar router</h2><div class="table-scroll"><table><thead><tr><th>Kode / Nama</th><th>Endpoint API</th><th>Versi</th><th>Mitra</th><th>Status</th>' . ($isAdmin ? '<th>Aksi</th>' : '') . '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $body .= '<tr><td><strong>' . $escape($row['code']) . '</strong><br>' . $escape($row['name']) . '</td><td>' .
                $escape($row['vpn_address']) . ':' . $escape($row['api_port'] ?? '-') . '</td><td>' . $escape($row['routeros_version']) .
                '</td><td>' . $escape($row['agent_name'] ?? '-') . '</td><td>' . $statusBadge((string) $row['status']) .
                (!empty($row['last_connected_at']) ? '<br><span class="muted">Terhubung: ' . $escape($row['last_connected_at']) . '</span>' : '') . '</td>';
            if ($isAdmin) {
                $body .= '<td><a class="button secondary inline-action mb-8" href="/routers/monitor?router_id=' . $escape($row['id']) . '">Monitoring</a>' .
                    '<form method="post" action="/routers/test" class="mb-8">' . $csrf() .
                    '<input type="hidden" name="router_id" value="' . $escape($row['id']) . '">' .
                    '<button class="secondary" type="submit">Tes koneksi</button></form>' .
                    '<form method="post" action="/routers/status">' . $csrf() .
                    '<input type="hidden" name="router_id" value="' . $escape($row['id']) . '">' .
                    '<select name="status"><option value="active">Aktif</option><option value="inactive">Nonaktif</option><option value="maintenance">Maintenance</option></select>' .
                    '<button class="secondary" type="submit">Ubah</button></form>';
                if (empty($row['agent_id'])) {
                    $agents = $db->query("SELECT id, code, display_name FROM agents WHERE status = 'active' AND deleted_at IS NULL ORDER BY display_name")->fetchAll(PDO::FETCH_ASSOC);
                    if ($agents !== []) {
                        $body .= '<form method="post" action="/routers/assign" class="mt-8">' . $csrf() .
                            '<input type="hidden" name="router_id" value="' . $escape($row['id']) . '"><select name="agent_id" required><option value="">Pilih Mitra</option>';
                        foreach ($agents as $agent) {
                            $body .= '<option value="' . $escape($agent['id']) . '">' . $escape($agent['code'] . ' — ' . $agent['display_name']) . '</option>';
                        }
                        $body .= '</select><button class="secondary" type="submit">Tugaskan</button></form>';
                    }
                } else {
                    $body .= '<form method="post" action="/routers/unassign" class="mt-8">' . $csrf() .
                        '<input type="hidden" name="router_id" value="' . $escape($row['id']) . '"><button class="secondary" type="submit">Akhiri penugasan</button></form>';
                }
                $body .= '</td>';
            }
            $body .= '</tr>';
        }
        if ($rows === []) $body .= '<tr><td colspan="6">Belum ada router yang ditugaskan.</td></tr>';
        $body .= '</tbody></table></div></section>';
        $page('Router MikroTik', $body);
        exit;
    }

    if ($method === 'GET' && $path === '/routers/monitor') {
        header('Refresh: 30');
        $user = AuthGuard::requireAuthenticated();
        $routerId = filter_var($_GET['router_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$routerId) throw new RuntimeException('Router tidak valid.');

        $routerManagement = new RouterManagementService($db);
        $isAdmin = $gate->allows((int) $user['id'], 'routers.manage');
        if (!$isAdmin && !$gate->allows((int) $user['id'], 'routers.view')) {
            http_response_code(403);
            throw new RuntimeException('Permission denied.');
        }
        $availableRouters = $isAdmin
            ? $routerManagement->list()
            : (function () use ($db, $user, $routerManagement): array {
                $agentQuery = $db->prepare('SELECT id FROM agents WHERE user_id = :user_id AND deleted_at IS NULL');
                $agentQuery->execute(['user_id' => (int) $user['id']]);
                $agentId = $agentQuery->fetchColumn();
                return $agentId === false ? [] : $routerManagement->listForAgent((int) $agentId);
            })();
        $router = null;
        foreach ($availableRouters as $candidate) {
            if ((int) $candidate['id'] === (int) $routerId) {
                $router = $candidate;
                break;
            }
        }
        if (!is_array($router)) {
            http_response_code(404);
            throw new RuntimeException('Router tidak ditemukan atau tidak ditugaskan kepada akun ini.');
        }

        $monitor = (new RouterConnectionService($db, $routerManagement))->monitor((int) $routerId);
        $body = '<div class="top"><div><h1>Monitoring MikroTik</h1><p>' . $escape($router['code']) . ' · ' . $escape($router['name']) . ' · ' .
            $escape($router['vpn_address']) . '</p></div><div><a class="button secondary" href="/routers">Kembali ke router</a> ' .
            '<a class="button" href="/routers/monitor?router_id=' . $escape($routerId) . '">Perbarui data</a></div></div>' . $flashHtml;

        if (!$monitor['success']) {
            $body .= '<section class="panel"><strong>Koneksi gagal</strong><p>' . $escape($monitor['message']) . '</p></section>';
            $page('Monitoring MikroTik', $body);
            exit;
        }

        $details = $monitor['details'];
        $resource = $details['resource'];
        $bytes = static function (string $value): string {
            $number = (float) $value;
            if ($number >= 1073741824) return number_format($number / 1073741824, 2) . ' GB';
            if ($number >= 1048576) return number_format($number / 1048576, 1) . ' MB';
            if ($number >= 1024) return number_format($number / 1024, 1) . ' KB';
            return number_format($number, 0) . ' B';
        };
        $metric = static function (string $label, string $value): string {
            return '<div class="panel"><div class="muted">' . htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') .
                '</div><div class="metric">' . htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</div></div>';
        };
        $version = (string) ($resource['version'] ?? 'Tidak diketahui');
        $board = (string) ($resource['board-name'] ?? 'Tidak diketahui');
        $cpu = isset($resource['cpu-load']) ? $resource['cpu-load'] . '%' : '—';
        $memory = isset($resource['free-memory'], $resource['total-memory'])
            ? $bytes($resource['free-memory']) . ' bebas / ' . $bytes($resource['total-memory']) . ' total'
            : '—';
        $storage = isset($resource['free-hdd-space'], $resource['total-hdd-space'])
            ? $bytes($resource['free-hdd-space']) . ' bebas / ' . $bytes($resource['total-hdd-space']) . ' total'
            : '—';
        $body .= '<section class="grid">' .
            $metric('Identity', (string) ($details['identity'] ?? 'MikroTik')) .
            $metric('Board', $board) .
            $metric('Serial Number', (string) ($details['serial_number'] !== '' ? $details['serial_number'] : 'Tidak tersedia')) .
            $metric('RouterOS', $version . ' (' . $details['version_family'] . ')') .
            $metric('CPU', $cpu) .
            $metric('RAM', $memory) .
            $metric('Storage', $storage) .
            $metric('Uptime', (string) ($resource['uptime'] ?? '—')) .
            $metric('Arsitektur', (string) ($resource['architecture-name'] ?? '—')) .
            '</section>';

        $interfaces = $details['interfaces'];
        $runningCount = count(array_filter($interfaces, static fn (array $item): bool =>
            $item['running'] === 'true' && $item['disabled'] !== 'true'
        ));
        $body .= '<section class="panel"><div class="top"><div><h2>Interface</h2><p>' .
            $escape($runningCount) . ' aktif dari ' . $escape(count($interfaces)) . ' interface terdeteksi.</p></div></div>' .
            '<div class="table-wrap"><table><thead><tr><th>Nama</th><th>Tipe</th><th>Status</th><th>MAC Address</th></tr></thead><tbody>';
        foreach ($interfaces as $interface) {
            $status = $interface['disabled'] === 'true' ? 'disabled' : ($interface['running'] === 'true' ? 'online' : 'offline');
            $body .= '<tr><td><strong>' . $escape($interface['name']) . '</strong></td><td>' . $escape($interface['type']) .
                '</td><td>' . $statusBadge($status) . '</td><td>' . $escape($interface['mac_address'] !== '' ? $interface['mac_address'] : '—') . '</td></tr>';
        }
        if ($interfaces === []) $body .= '<tr><td colspan="4">Tidak ada interface yang dikembalikan router.</td></tr>';
        $body .= '</tbody></table></div></section>';
        $body .= '<p class="muted">Data dibaca langsung dari RouterOS dan diperbarui otomatis setiap 30 detik.</p>';
        $page('Monitoring MikroTik', $body);
        exit;
    }

    if ($method === 'POST' && in_array($path, ['/routers', '/routers/status', '/routers/assign', '/routers/unassign', '/routers/test'], true)) {
        $actor = AuthGuard::requirePermission($gate, 'routers.manage');
        if (!CsrfToken::validate($_POST['_token'] ?? null)) {
            http_response_code(419);
            throw new RuntimeException('Token keamanan tidak valid.');
        }

        $routerService = new \App\Routers\RouterManagementService($db);
        if ($path === '/routers') {
            $routerId = $routerService->create([
                'code' => $_POST['code'] ?? '',
                'name' => $_POST['name'] ?? '',
                'version' => 'unknown',
                'address' => $_POST['address'] ?? '',
                'tls' => $_POST['tls'] ?? false,
                'port' => $_POST['port'] ?? (($_POST['tls'] ?? '0') === '1' ? 8729 : 8728),
                'username' => $_POST['username'] ?? '',
                'password' => $_POST['password'] ?? '',
            ], (int) $actor['id']);
            $audit->record((int) $actor['id'], 'router.created', 'router', (string) $routerId);
            $_SESSION['_flash'] = 'Router berhasil ditambahkan.';
        } elseif ($path === '/routers/test') {
            $routerId = filter_var($_POST['router_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$routerId) throw new RuntimeException('Router tidak valid.');
            $connection = (new \App\Routers\RouterConnectionService($db, $routerService))->test((int) $routerId);
            if ($connection['success']) {
                $details = $connection['details'];
                $version = $details['version'] ?? 'versi tidak diketahui';
                $_SESSION['_flash'] = 'Koneksi berhasil: ' . ($details['identity'] ?? 'MikroTik') . ' · ' . $version;
                $audit->record((int) $actor['id'], 'router.connection_succeeded', 'router', (string) $routerId, ['version' => $version]);
            } else {
                $_SESSION['_flash'] = 'Koneksi gagal: ' . $connection['message'];
                $audit->record((int) $actor['id'], 'router.connection_failed', 'router', (string) $routerId);
            }
        } elseif ($path === '/routers/status') {
            $routerId = filter_var($_POST['router_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$routerId) throw new RuntimeException('Router tidak valid.');
            $status = (string) ($_POST['status'] ?? '');
            $routerService->setStatus((int) $routerId, $status);
            $audit->record((int) $actor['id'], 'router.status_changed', 'router', (string) $routerId, ['status' => $status]);
            $_SESSION['_flash'] = 'Status router diperbarui.';
        } elseif ($path === '/routers/assign') {
            $routerId = filter_var($_POST['router_id'] ?? null, FILTER_VALIDATE_INT);
            $agentId = filter_var($_POST['agent_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$routerId || !$agentId) throw new RuntimeException('Router atau Mitra tidak valid.');
            $routerService->assignAgent((int) $routerId, (int) $agentId, (int) $actor['id']);
            $audit->record((int) $actor['id'], 'router.agent_assigned', 'router', (string) $routerId, ['agent_id' => (int) $agentId]);
            $_SESSION['_flash'] = 'Router berhasil ditugaskan kepada Mitra.';
        } else {
            $routerId = filter_var($_POST['router_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$routerId) throw new RuntimeException('Router tidak valid.');
            $routerService->endAssignment((int) $routerId, (int) $actor['id']);
            $audit->record((int) $actor['id'], 'router.agent_unassigned', 'router', (string) $routerId);
            $_SESSION['_flash'] = 'Penugasan router diakhiri.';
        }

        header('Location: /routers', true, 303);
        exit;
    }

    if ($method === 'GET' && $path === '/packages') {
        $actor = AuthGuard::requirePermission($gate, 'packages.manage');
        $packages = new \App\Packages\PackageManagementService($db);
        $rows = $packages->list();
        $mappings = $packages->listMappings();
        $routers = $db->query("SELECT id, code, name FROM routers WHERE status = 'active' AND deleted_at IS NULL ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
        $activePackages = array_values(array_filter($rows, static fn (array $item): bool => $item['status'] === 'active'));
        $body = '<div class="top"><div><h1>Paket Hotspot</h1><p>Master paket dan harga komersial DIMENSI MITRA.</p></div></div>' . $flashHtml;
        $body .= '<section class="panel"><h2>Tambah paket</h2><form method="post" action="/packages">' . $csrf() .
            '<div class="grid"><div><label>Kode paket</label><input name="code" maxlength="40" pattern="[A-Za-z0-9_-]{3,40}" required></div>' .
            '<div><label>Nama paket</label><input name="name" maxlength="120" required></div>' .
            '<div><label>Masa aktif (detik, 0 = tanpa batas)</label><input type="number" name="validity_seconds" min="0" step="1" value="0" required></div>' .
            '<div><label>Batas kuota (byte, 0 = tanpa batas)</label><input type="number" name="data_limit_bytes" min="0" step="1" value="0" required></div>' .
            '<div><label>HPP (Rp)</label><input type="number" name="hpp_price" min="0" step="0.01" required></div>' .
            '<div><label>Harga jual (Rp)</label><input type="number" name="sell_price" min="0" step="0.01" required></div></div>' .
            '<p class="muted">Harga jual wajib sama dengan atau lebih tinggi dari HPP. Nama profil MikroTik dipetakan per router pada bagian bawah halaman.</p><button type="submit">Simpan paket</button></form></section>';
        $body .= '<section class="panel"><h2>Daftar paket</h2><div class="table-scroll"><table><thead><tr><th>Kode / Nama</th><th>Masa aktif</th><th>Kuota</th><th>HPP</th><th>Harga jual</th><th>Status</th><th>Aksi</th><th>Cetak</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            $body .= '<tr><td><strong>' . $escape($row['code']) . '</strong><br>' . $escape($row['name']) . '</td>' .
                '<td>' . $escape($row['validity_seconds']) . ' dtk</td><td>' . $escape($row['data_limit_bytes']) . ' byte</td>' .
                '<td>Rp ' . $escape(number_format((float) $row['hpp_price'], 0, ',', '.')) . '</td>' .
                '<td>Rp ' . $escape(number_format((float) $row['sell_price'], 0, ',', '.')) . '</td><td>' . $statusBadge((string) $row['status']) . '</td><td>' .
                '<form method="post" action="/packages/status">' . $csrf() . '<input type="hidden" name="package_id" value="' . $escape($row['id']) . '">' .
                '<input type="hidden" name="status" value="' . ($row['status'] === 'active' ? 'inactive' : 'active') . '">' .
                '<button class="secondary" type="submit">' . ($row['status'] === 'active' ? 'Nonaktifkan' : 'Aktifkan') . '</button></form></td></tr>';
        }
        if ($rows === []) $body .= '<tr><td colspan="7">Belum ada paket.</td></tr>';
        $body .= '</tbody></table></div></section>';
        $body .= '<section class="panel"><h2>Pemetaan profil MikroTik</h2><p class="muted">Pilih paket DIMENSI MITRA dan nama profil Hotspot yang sudah tersedia pada router. Tahap ini hanya menyimpan pemetaan di database; belum mengubah konfigurasi router.</p>';
        if ($routers !== [] && $activePackages !== []) {
            $body .= '<form method="post" action="/packages/map">' . $csrf() . '<div class="grid"><div><label>Router</label><select name="router_id" required><option value="">Pilih router</option>';
            foreach ($routers as $router) {
                $body .= '<option value="' . $escape($router['id']) . '">' . $escape($router['code'] . ' — ' . $router['name']) . '</option>';
            }
            $body .= '</select></div><div><label>Paket</label><select name="package_id" required><option value="">Pilih paket</option>';
            foreach ($activePackages as $package) {
                $body .= '<option value="' . $escape($package['id']) . '">' . $escape($package['code'] . ' — ' . $package['name']) . '</option>';
            }
            $body .= '</select></div><div><label>Nama profil di MikroTik</label><input name="router_profile_name" maxlength="120" required placeholder="contoh: 10M-1H"></div></div><p><button type="submit">Simpan pemetaan</button></p></form>';
        } else {
            $body .= '<p class="muted">Tambahkan router aktif dan paket aktif terlebih dahulu.</p>';
        }
        $body .= '<div class="table-scroll"><table><thead><tr><th>Router</th><th>Paket DIMENSI MITRA</th><th>Profil MikroTik</th><th>Aksi</th><th>Cetak</th></tr></thead><tbody>';
        foreach ($mappings as $mapping) {
            $body .= '<tr><td>' . $escape($mapping['router_code'] . ' — ' . $mapping['router_name']) . '</td><td>' .
                $escape($mapping['package_code'] . ' — ' . $mapping['package_name']) . '</td><td>' .
                $escape($mapping['router_profile_name']) . '</td><td><form method="post" action="/packages/unmap">' . $csrf() .
                '<input type="hidden" name="mapping_id" value="' . $escape($mapping['id']) . '">' .
                '<button class="secondary" type="submit">Hapus pemetaan</button></form></td></tr>';
        }
        if ($mappings === []) $body .= '<tr><td colspan="4">Belum ada pemetaan profil.</td></tr>';
        $body .= '</tbody></table></div></section>';
        $page('Paket Hotspot', $body);
        exit;
    }

    if ($method === 'POST' && in_array($path, ['/packages', '/packages/status', '/packages/map', '/packages/unmap'], true)) {
        $actor = AuthGuard::requirePermission($gate, 'packages.manage');
        if (!CsrfToken::validate($_POST['_token'] ?? null)) {
            http_response_code(419);
            throw new RuntimeException('Token keamanan tidak valid.');
        }
        $packages = new \App\Packages\PackageManagementService($db);
        if ($path === '/packages/map') {
            $routerId = filter_var($_POST['router_id'] ?? null, FILTER_VALIDATE_INT);
            $packageId = filter_var($_POST['package_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$routerId || !$packageId) throw new RuntimeException('Router atau paket tidak valid.');
            $profileName = (string) ($_POST['router_profile_name'] ?? '');
            $packages->mapProfile((int) $routerId, (int) $packageId, $profileName);
            $audit->record((int) $actor['id'], 'package.router_profile_mapped', 'router', (string) $routerId, ['package_id' => (int) $packageId, 'profile_name' => trim($profileName)]);
            $_SESSION['_flash'] = 'Pemetaan profil MikroTik berhasil disimpan.';
        } elseif ($path === '/packages/unmap') {
            $mappingId = filter_var($_POST['mapping_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$mappingId) throw new RuntimeException('Pemetaan tidak valid.');
            $packages->unmapProfile((int) $mappingId);
            $audit->record((int) $actor['id'], 'package.router_profile_unmapped', 'router_profile_mapping', (string) $mappingId);
            $_SESSION['_flash'] = 'Pemetaan profil berhasil dihapus.';
        } elseif ($path === '/packages') {
            $packageId = $packages->create([
                'code' => $_POST['code'] ?? '',
                'name' => $_POST['name'] ?? '',
                'validity_seconds' => $_POST['validity_seconds'] ?? 0,
                'data_limit_bytes' => $_POST['data_limit_bytes'] ?? 0,
                'hpp_price' => $_POST['hpp_price'] ?? null,
                'sell_price' => $_POST['sell_price'] ?? null,
            ], (int) $actor['id']);
            $audit->record((int) $actor['id'], 'package.created', 'package', (string) $packageId);
            $_SESSION['_flash'] = 'Paket berhasil dibuat.';
        } else {
            $packageId = filter_var($_POST['package_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$packageId) throw new RuntimeException('Paket tidak valid.');
            $status = (string) ($_POST['status'] ?? '');
            $packages->setStatus((int) $packageId, $status);
            $audit->record((int) $actor['id'], 'package.status_changed', 'package', (string) $packageId, ['status' => $status]);
            $_SESSION['_flash'] = 'Status paket diperbarui.';
        }
        header('Location: /packages', true, 303);
        exit;
    }

    if ($method === 'GET' && $path === '/vouchers') {
        $actor = AuthGuard::requirePermission($gate, 'vouchers.manage');
        $voucherService = new VoucherManagementService($db, new RouterManagementService($db));
        $mappings = $voucherService->listMappingsForUser((int) $actor['id']);
        $rows = $voucherService->listRecent(100, (int) $actor['id']);
        $newCredentials = $_SESSION['_voucher_batch'] ?? [];
        unset($_SESSION['_voucher_batch']);
        $body = '<div class="top"><div><h1>Generator Voucher</h1><p>Buat voucher pada router yang sudah memiliki pemetaan profil paket.</p></div></div>' . $flashHtml;
        if ($newCredentials !== []) {
            $body .= '<section class="panel voucher-result"><div class="top"><div><h2>Voucher berhasil dibuat</h2><p>Salin atau cetak kredensial sekarang. Password hanya ditampilkan pada halaman hasil ini.</p></div><span class="status-badge status-success">' . count($newCredentials) . ' BERHASIL</span></div>' .
                '<div class="table-scroll"><table><thead><tr><th>Username</th><th>Password</th><th>Status</th></tr></thead><tbody>';
            foreach ($newCredentials as $credential) {
                $body .= '<tr><td><strong>' . $escape($credential['username'] ?? '') . '</strong></td><td><code>' . $escape($credential['password'] ?? '') . '</code></td><td>' . $statusBadge((string) ($credential['status'] ?? 'active')) . '</td></tr>';
            }
            $body .= '</tbody></table></div><p class="muted voucher-print-note">Simpan kredensial ini sekarang. Untuk mencetak, gunakan Ctrl+P atau perintah Print pada browser.</p></section>';
        }
        $body .= '<section class="panel"><h2>Buat voucher</h2>';
        if ($mappings !== []) {
            $body .= '<form method="post" action="/vouchers">' . $csrf() .
                '<div class="grid"><div><label>Router dan paket</label><select name="mapping" required><option value="">Pilih router / paket</option>';
            foreach ($mappings as $mapping) {
                $body .= '<option value="' . $escape($mapping['router_id'] . ':' . $mapping['package_id']) . '">' .
                    $escape($mapping['router_code'] . ' — ' . $mapping['router_name'] . ' / ' . $mapping['package_code'] . ' — ' . $mapping['package_name'] . ' / profil: ' . $mapping['router_profile_name']) .
                    '</option>';
            }
            $body .= '</select></div><div><label>Jumlah (1–100)</label><input type="number" name="quantity" min="1" max="100" value="10" required></div>' .
                '<div><label>Prefix username (opsional)</label><input name="prefix" maxlength="8" pattern="[A-Za-z0-9]{1,8}" placeholder="MITRA"></div></div>' .
                '<p class="muted">Password dibuat acak dan hanya ditampilkan sekali setelah berhasil dibuat. Salin saat ditampilkan; aplikasi tidak menyimpan salinannya di database. Jika koneksi terputus saat proses kirim, status menjadi UNKNOWN dan tidak akan dikirim ulang otomatis.</p>' .
                '<p><button type="submit">Buat voucher di MikroTik</button></p></form>';
        } else {
            $body .= '<p class="muted">Belum ada router aktif dengan pemetaan profil paket yang dapat digunakan.</p>';
        }
        $body .= '</section><section class="panel"><h2>Voucher terbaru</h2><div class="table-scroll"><table><thead><tr><th>Username</th><th>Router</th><th>Paket / Profil</th><th>Mitra pemilik</th><th>Status</th><th>Dibuat</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            $body .= '<tr><td><strong>' . $escape($row['username']) . '</strong></td><td>' . $escape($row['router_code'] . ' — ' . $row['router_name']) .
                '</td><td>' . $escape($row['package_code_snapshot'] . ' / ' . $row['router_profile_name']) . '</td><td>' .
                $escape($row['agent_code'] ?? 'Belum ditugaskan') . '</td><td>' . $statusBadge((string) $row['status']) .
                ($row['last_error'] ? '<div class="muted">' . $escape($row['last_error']) . '</div>' : '') .
                '</td><td>' . $escape($row['created_at']) . '</td></tr>';
        }
        if ($rows === []) $body .= '<tr><td colspan="6">Belum ada voucher.</td></tr>';
        $body .= '</tbody></table></div></section>';
        $page('Generator Voucher', $body);
        exit;
    }

    if ($method === 'POST' && $path === '/vouchers') {
        $actor = AuthGuard::requirePermission($gate, 'vouchers.manage');
        if (!CsrfToken::validate($_POST['_token'] ?? null)) {
            http_response_code(419);
            throw new RuntimeException('Token keamanan tidak valid.');
        }
        $mapping = explode(':', (string) ($_POST['mapping'] ?? ''), 3);
        $routerId = filter_var($mapping[0] ?? null, FILTER_VALIDATE_INT);
        $packageId = filter_var($mapping[1] ?? null, FILTER_VALIDATE_INT);
        $quantity = filter_var($_POST['quantity'] ?? null, FILTER_VALIDATE_INT);
        if (!$routerId || !$packageId || !$quantity) throw new RuntimeException('Pilihan router, paket, atau jumlah tidak valid.');
        $voucherService = new VoucherManagementService($db, new RouterManagementService($db));
        $result = $voucherService->generateBatch((int) $routerId, (int) $packageId, (int) $quantity, (string) ($_POST['prefix'] ?? ''), (int) $actor['id']);
        $audit->record((int) $actor['id'], 'vouchers.batch_generated', 'router', (string) $routerId, [
            'package_id' => (int) $packageId,
            'requested' => (int) $quantity,
            'created' => count($result['created']),
            'unknown_or_failed' => count($result['errors']),
        ]);
        $_SESSION['_voucher_batch'] = $result['created'];
        $_SESSION['_flash'] = count($result['created']) . ' voucher berhasil dibuat. ' . count($result['errors']) . ' perlu pemeriksaan.';
        header('Location: /vouchers', true, 303);
        exit;
    }

    if ($method === 'GET' && $path === '/sales') {
        $actor = AuthGuard::requirePermission($gate, 'sales.view');
        $salesService = new FirstLoginSaleService($db);
        $rows = $salesService->listRecentForUser((int) $actor['id'], 100);
        $totalHpp = 0.0;
        $totalSell = 0.0;
        $totalMargin = 0.0;
        foreach ($rows as $row) {
            if ($row['status'] !== 'completed') continue;
            $totalHpp += (float) $row['hpp_price'];
            $totalSell += (float) $row['sell_price'];
            $totalMargin += (float) $row['margin_amount'];
        }
        $body = '<div class="top"><div><h1>Riwayat Penjualan</h1><p>Penjualan dicatat saat sinkronisasi mendeteksi penggunaan pertama voucher.</p></div></div>' . $flashHtml;
        $body .= '<section class="panel"><div class="grid"><div><div class="muted">Total HPP (100 terbaru)</div><div class="metric">Rp ' . $escape(number_format($totalHpp, 0, ',', '.')) . '</div></div><div><div class="muted">Total penjualan</div><div class="metric">Rp ' . $escape(number_format($totalSell, 0, ',', '.')) . '</div></div><div><div class="muted">Margin</div><div class="metric">Rp ' . $escape(number_format($totalMargin, 0, ',', '.')) . '</div></div></div></section>';
        $body .= '<section class="panel"><div class="table-scroll"><table><thead><tr><th>Waktu terdeteksi</th><th>Voucher</th><th>Router</th><th>Paket</th><th>Mitra</th><th>HPP</th><th>Harga jual</th><th>Margin</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            $body .= '<tr><td>' . $escape($row['sold_at']) . '</td><td><strong>' . $escape($row['username_snapshot']) .
                '</strong></td><td>' . $escape($row['router_code'] . ' — ' . $row['router_name']) .
                '</td><td>' . $escape($row['package_code_snapshot'] . ' — ' . $row['package_name_snapshot']) .
                '</td><td>' . $escape($row['agent_code'] ?? '—') .
                '</td><td>Rp ' . $escape(number_format((float) $row['hpp_price'], 0, ',', '.')) .
                '</td><td>Rp ' . $escape(number_format((float) $row['sell_price'], 0, ',', '.')) .
                '</td><td>Rp ' . $escape(number_format((float) $row['margin_amount'], 0, ',', '.')) . '</td></tr>';
        }
        if ($rows === []) $body .= '<tr><td colspan="8">Belum ada penjualan yang terdeteksi.</td></tr>';
        $body .= '</tbody></table></div><p class="muted">Menampilkan maksimal 100 transaksi terbaru. Waktu penjualan adalah waktu pertama kali terdeteksi oleh proses sinkronisasi.</p></section>';
        $page('Riwayat Penjualan', $body);
        exit;
    }

    if ($method === 'GET' && $path === '/invoices') {
        $actor = AuthGuard::requirePermission($gate, 'invoices.view');
        $billing = new BillingService($db);
        $isBillingAdmin = $gate->allows((int) $actor['id'], 'invoices.manage');
        $canManagePayments = $gate->allows((int) $actor['id'], 'payments.manage');
        $invoices = $billing->listInvoicesForUser((int) $actor['id'], 150);
        $outstandingTotal = 0.0;
        $overdueCount = 0;
        $openCount = 0;
        foreach ($invoices as $invoiceSummary) {
            $balance = (float) $invoiceSummary['balance_amount'];
            if ($invoiceSummary['status'] === 'void' || $balance <= 0) continue;
            $outstandingTotal += $balance;
            $openCount++;
            if ($invoiceSummary['due_at'] < gmdate('Y-m-d')) $overdueCount++;
        }
        $body = '<div class="top"><div><h1>Invoice & Pembayaran</h1><p>Tagihan Mitra dihitung dari HPP penjualan yang sudah tercatat.</p></div></div>' . $flashHtml;
        $body .= '<section class="grid invoice-summary">' .
            '<div class="panel"><div class="muted">Invoice aktif</div><div class="metric">' . $escape($openCount) . '</div><p>Belum lunas dari 150 data terbaru</p></div>' .
            '<div class="panel"><div class="muted">Perlu perhatian</div><div class="metric">' . $escape($overdueCount) . '</div><p>Invoice melewati jatuh tempo</p></div>' .
            '<div class="panel"><div class="muted">Sisa tagihan</div><div class="metric">Rp ' . $escape(number_format($outstandingTotal, 0, ',', '.')) . '</div><p>Akumulasi invoice aktif yang ditampilkan</p></div>' .
            '</section>';

        if ($isBillingAdmin) {
            $body .= '<section class="panel"><h2>Terbitkan invoice</h2><form method="post" action="/invoices/issue">' . $csrf() .
                '<div class="grid"><div><label>Mitra</label><select name="agent_id" required><option value="">Pilih Mitra</option>';
            foreach ($billing->listAgents() as $agent) {
                $body .= '<option value="' . $escape($agent['id']) . '">' . $escape($agent['code'] . ' — ' . $agent['display_name']) . '</option>';
            }
            $body .= '</select></div><div><label>Tanggal acuan periode</label><input type="date" name="period_date" value="' . $escape(gmdate('Y-m-d')) . '" required></div>' .
                '<div><label>Periode</label><select name="period_type"><option value="ten_day">Per 10 hari (1–10 / 11–20 / 21–akhir bulan)</option><option value="monthly">Bulanan</option></select></div>' .
                '<div><label>Jatuh tempo (hari)</label><input type="number" name="due_days" min="0" max="90" value="7" required></div></div>' .
                '<p class="muted">Invoice hanya mengambil penjualan selesai yang belum pernah diklaim invoice aktif. Nilai tagihan menggunakan HPP, bukan harga jual pelanggan.</p><button type="submit">Terbitkan invoice</button></form></section>';
        }

        $body .= '<section class="panel"><h2>Daftar invoice</h2><div class="table-scroll"><table><thead><tr><th>Nomor</th><th>Mitra</th><th>Periode</th><th>Total HPP</th><th>Dibayar</th><th>Sisa</th><th>Jatuh tempo</th><th>Status</th>' . ($isBillingAdmin ? '<th>Aksi</th>' : '') . '</tr></thead><tbody>';
        foreach ($invoices as $invoice) {
            $overdue = $invoice['status'] !== 'void' && (float) $invoice['balance_amount'] > 0 && $invoice['due_at'] < gmdate('Y-m-d');
            $status = $invoice['status_display'] === 'paid' ? 'lunas' : ($overdue ? 'jatuh_tempo' : (string) $invoice['status_display']);
            $body .= '<tr><td><strong>' . $escape($invoice['invoice_number']) . '</strong></td><td>' . $escape($invoice['agent_code'] . ' — ' . $invoice['agent_name']) .
                '</td><td>' . $escape($invoice['period_start'] . ' s/d ' . $invoice['period_end']) . '</td><td>Rp ' . $escape(number_format((float) $invoice['total_amount'], 0, ',', '.')) .
                '</td><td>Rp ' . $escape(number_format((float) $invoice['paid_amount'], 0, ',', '.')) . '</td><td>Rp ' . $escape(number_format((float) $invoice['balance_amount'], 0, ',', '.')) .
                '</td><td>' . $escape($invoice['due_at']) . '</td><td>' . $statusBadge($status) . '</td>';
            if ($isBillingAdmin) {
                $body .= '<td>' . ($invoice['status'] !== 'void' && (float) $invoice['paid_amount'] <= 0
                    ? '<form method="post" action="/invoices/void">' . $csrf() . '<input type="hidden" name="invoice_id" value="' . $escape($invoice['id']) . '">' .
                        '<input name="reason" maxlength="500" placeholder="Alasan pembatalan" required><button class="secondary" type="submit">Void</button></form>'
                    : '—') . '</td>';
            }
            $body .= '</tr>';
        }
        if ($invoices === []) $body .= '<tr><td colspan="' . ($isBillingAdmin ? '9' : '8') . '">Belum ada invoice.</td></tr>';
        $body .= '</tbody></table></div><p class="muted">Invoice dan item yang dibatalkan tetap tersimpan sebagai arsip. Status jatuh tempo dihitung dari tanggal jatuh tempo dan sisa tagihan.</p></section>';

        if ($canManagePayments) {
            $payments = $billing->listPayments(100);
            $allocations = $billing->listAllocations(100);
            $body .= '<section class="panel"><h2>Catat pembayaran</h2><form method="post" action="/payments">' . $csrf() .
                '<div class="grid"><div><label>Mitra</label><select name="agent_id" required><option value="">Pilih Mitra</option>';
            foreach ($billing->listAgents() as $agent) {
                $body .= '<option value="' . $escape($agent['id']) . '">' . $escape($agent['code'] . ' — ' . $agent['display_name']) . '</option>';
            }
            $body .= '</select></div><div><label>Nominal diterima (Rp)</label><input name="amount" inputmode="decimal" pattern="[0-9]+(\.[0-9]{1,2})?" required></div>' .
                '<div><label>Referensi transfer</label><input name="reference" maxlength="120"></div><div><label>Catatan</label><input name="note" maxlength="500"></div></div><p><button type="submit">Simpan pembayaran</button></p></form></section>';

            $body .= '<section class="panel"><h2>Alokasikan pembayaran</h2><form method="post" action="/payments/allocate">' . $csrf() .
                '<div class="grid"><div><label>Pembayaran</label><select name="payment_id" required><option value="">Pilih pembayaran</option>';
            foreach ($payments as $payment) {
                if ((float) $payment['unallocated_amount'] <= 0 || $payment['status'] !== 'confirmed') continue;
                $body .= '<option value="' . $escape($payment['id']) . '">#' . $escape($payment['id']) . ' · ' . $escape($payment['agent_code']) . ' · sisa Rp ' . $escape(number_format((float) $payment['unallocated_amount'], 0, ',', '.')) . '</option>';
            }
            $body .= '</select></div><div><label>Invoice</label><select name="invoice_id" required><option value="">Pilih invoice</option>';
            foreach ($invoices as $invoice) {
                if ($invoice['status'] === 'void' || (float) $invoice['balance_amount'] <= 0) continue;
                $body .= '<option value="' . $escape($invoice['id']) . '">' . $escape($invoice['invoice_number'] . ' · ' . $invoice['agent_code'] . ' · sisa Rp ' . number_format((float) $invoice['balance_amount'], 0, ',', '.')) . '</option>';
            }
            $body .= '</select></div><div><label>Nominal alokasi (Rp)</label><input name="amount" inputmode="decimal" pattern="[0-9]+(\.[0-9]{1,2})?" required></div></div><p><button type="submit">Alokasikan</button></p></form></section>';

            $body .= '<section class="panel"><h2>Riwayat pembayaran</h2><div class="table-scroll"><table><thead><tr><th>ID</th><th>Mitra</th><th>Nominal</th><th>Belum dialokasikan</th><th>Referensi</th><th>Diterima</th><th>Status</th><th>Aksi</th><th>Cetak</th></tr></thead><tbody>';
            foreach ($payments as $payment) {
                $body .= '<tr><td>#' . $escape($payment['id']) . '</td><td>' . $escape($payment['agent_code'] . ' — ' . $payment['agent_name']) .
                    '</td><td>Rp ' . $escape(number_format((float) $payment['amount'], 0, ',', '.')) . '</td><td>Rp ' .
                    $escape(number_format((float) $payment['unallocated_amount'], 0, ',', '.')) . '</td><td>' . $escape($payment['reference'] ?? '—') .
                    '</td><td>' . $escape($payment['received_at']) . '</td><td>' . $statusBadge((string) $payment['status']) . '</td><td>' .
                    ((float) $payment['unallocated_amount'] > 0 && $payment['status'] === 'confirmed'
                        ? '<form method="post" action="/payments/reverse">' . $csrf() . '<input type="hidden" name="payment_id" value="' . $escape($payment['id']) . '">' .
                            '<input name="amount" inputmode="decimal" pattern="[0-9]+(\\.[0-9]{1,2})?" value="' . $escape(number_format((float) $payment['unallocated_amount'], 2, '.', '')) . '" required>' .
                            '<input name="reason" maxlength="500" placeholder="Alasan reversal" required><button class="secondary" type="submit">Reversal</button></form>'
                        : '—') . '</td></tr>';
            }
            if ($payments === []) $body .= '<tr><td colspan="8">Belum ada pembayaran.</td></tr>';
            $body .= '</tbody></table></div></section>';

            $body .= '<section class="panel"><h2>Pembalikan alokasi</h2><p class="muted">Pembalikan dicatat sebagai baris reversal, tidak menghapus alokasi awal. Void invoice mensyaratkan seluruh alokasi bersih dibalik lebih dahulu.</p>';
            foreach ($allocations as $allocation) {
                $remaining = max(0, (float) $allocation['amount'] - (float) $allocation['reversed_amount']);
                if ($remaining <= 0) continue;
                $body .= '<form method="post" action="/payments/reverse-allocation" class="bordered-list">' . $csrf() .
                    '<input type="hidden" name="allocation_id" value="' . $escape($allocation['id']) . '"><strong>Alokasi #' . $escape($allocation['id']) .
                    '</strong> · ' . $escape($allocation['invoice_number']) . ' · sisa Rp ' . $escape(number_format($remaining, 0, ',', '.')) .
                    '<div class="grid"><div><label>Nominal pembalikan</label><input name="amount" inputmode="decimal" pattern="[0-9]+(\.[0-9]{1,2})?" value="' . $escape(number_format($remaining, 2, '.', '')) . '" required></div>' .
                    '<div><label>Alasan</label><input name="reason" maxlength="500" required></div></div><button class="secondary" type="submit">Balikkan alokasi</button></form>';
            }
            if ($allocations === []) $body .= '<p class="muted">Belum ada alokasi pembayaran.</p>';
            $body .= '</section>';
        }
        $page('Invoice & Pembayaran', $body);
        exit;
    }

    if ($method === 'POST' && $path === '/invoices/issue') {
        $actor = AuthGuard::requirePermission($gate, 'invoices.manage');
        if (!CsrfToken::validate($_POST['_token'] ?? null)) { http_response_code(419); throw new RuntimeException('Token keamanan tidak valid.'); }
        $billing = new BillingService($db);
        $invoiceId = $billing->issueInvoice((int) ($_POST['agent_id'] ?? 0), (string) ($_POST['period_date'] ?? ''), (string) ($_POST['period_type'] ?? ''), (int) $actor['id'], (int) ($_POST['due_days'] ?? 7));
        $audit->record((int) $actor['id'], 'invoice.issued', 'invoice', (string) $invoiceId);
        $_SESSION['_flash'] = 'Invoice berhasil diterbitkan.';
        header('Location: /invoices', true, 303); exit;
    }

    if ($method === 'POST' && $path === '/invoices/void') {
        $actor = AuthGuard::requirePermission($gate, 'invoices.manage');
        if (!CsrfToken::validate($_POST['_token'] ?? null)) { http_response_code(419); throw new RuntimeException('Token keamanan tidak valid.'); }
        $invoiceId = (int) ($_POST['invoice_id'] ?? 0);
        (new BillingService($db))->voidInvoice($invoiceId, (string) ($_POST['reason'] ?? ''), (int) $actor['id']);
        $audit->record((int) $actor['id'], 'invoice.voided', 'invoice', (string) $invoiceId);
        $_SESSION['_flash'] = 'Invoice dibatalkan; riwayat tetap tersimpan dan klaim penjualan dilepas.';
        header('Location: /invoices', true, 303); exit;
    }

    if ($method === 'POST' && $path === '/payments') {
        $actor = AuthGuard::requirePermission($gate, 'payments.manage');
        if (!CsrfToken::validate($_POST['_token'] ?? null)) { http_response_code(419); throw new RuntimeException('Token keamanan tidak valid.'); }
        $paymentId = (new BillingService($db))->recordPayment((int) ($_POST['agent_id'] ?? 0), (string) ($_POST['amount'] ?? ''), (string) ($_POST['reference'] ?? ''), (string) ($_POST['note'] ?? ''), (int) $actor['id']);
        $audit->record((int) $actor['id'], 'payment.recorded', 'payment', (string) $paymentId);
        $_SESSION['_flash'] = 'Pembayaran berhasil dicatat. Lanjutkan dengan alokasi ke invoice.';
        header('Location: /invoices', true, 303); exit;
    }

    if ($method === 'POST' && $path === '/payments/allocate') {
        $actor = AuthGuard::requirePermission($gate, 'payments.manage');
        if (!CsrfToken::validate($_POST['_token'] ?? null)) { http_response_code(419); throw new RuntimeException('Token keamanan tidak valid.'); }
        $allocationId = (new BillingService($db))->allocatePayment((int) ($_POST['payment_id'] ?? 0), (int) ($_POST['invoice_id'] ?? 0), (string) ($_POST['amount'] ?? ''), (int) $actor['id']);
        $audit->record((int) $actor['id'], 'payment.allocated', 'payment_allocation', (string) $allocationId);
        $_SESSION['_flash'] = 'Pembayaran berhasil dialokasikan.';
        header('Location: /invoices', true, 303); exit;
    }

    if ($method === 'POST' && $path === '/payments/reverse') {
        $actor = AuthGuard::requirePermission($gate, 'payments.manage');
        if (!CsrfToken::validate($_POST['_token'] ?? null)) { http_response_code(419); throw new RuntimeException('Token keamanan tidak valid.'); }
        $paymentId = (int) ($_POST['payment_id'] ?? 0);
        (new BillingService($db))->reversePayment($paymentId, (string) ($_POST['amount'] ?? ''), (string) ($_POST['reason'] ?? ''), (int) $actor['id']);
        $audit->record((int) $actor['id'], 'payment.reversed', 'payment', (string) $paymentId);
        $_SESSION['_flash'] = 'Sisa pembayaran berhasil dibalik.';
        header('Location: /invoices', true, 303); exit;
    }

    if ($method === 'POST' && $path === '/payments/reverse-allocation') {
        $actor = AuthGuard::requirePermission($gate, 'payments.manage');
        if (!CsrfToken::validate($_POST['_token'] ?? null)) { http_response_code(419); throw new RuntimeException('Token keamanan tidak valid.'); }
        $allocationId = (int) ($_POST['allocation_id'] ?? 0);
        (new BillingService($db))->reverseAllocation($allocationId, (string) ($_POST['amount'] ?? ''), (string) ($_POST['reason'] ?? ''), (int) $actor['id']);
        $audit->record((int) $actor['id'], 'payment.allocation_reversed', 'payment_allocation', (string) $allocationId);
        $_SESSION['_flash'] = 'Alokasi pembayaran berhasil dibalik.';
        header('Location: /invoices', true, 303); exit;
    }



    if ($method === 'GET' && $path === '/print-settings') {
        $actor = AuthGuard::requirePermission($gate, 'printing.manage');
        $printManager = new PrintManagementService($db);
        $settings = $printManager->settings();
        $template = $printManager->template();
        $checked = static fn (string $value): string => $value === '1' ? ' checked' : '';
        $body = '<div class="top"><div><h1>Kontrol Cetak</h1><p>Pengaturan cetak berlaku secara global untuk seluruh laporan.</p></div></div>' . $flashHtml;
        $body .= '<section class="panel"><h2>Akses cetak global</h2><form method="post" action="/print-settings">' . $csrf() .
            '<label><input class="compact-checkbox" type="checkbox" name="printing_enabled" value="1"' . $checked($settings['printing_enabled']) . '> Aktifkan fitur cetak secara global</label>' .
            '<label><input class="compact-checkbox" type="checkbox" name="printing_superadmin_enabled" value="1"' . $checked($settings['printing_superadmin_enabled']) . '> Izinkan Superadmin mencetak</label>' .
            '<label><input class="compact-checkbox" type="checkbox" name="printing_mitra_enabled" value="1"' . $checked($settings['printing_mitra_enabled']) . '> Izinkan Mitra mencetak laporan miliknya</label>' .
            '<p class="muted">Jika kontrol global dimatikan, seluruh tombol dan endpoint cetak dinonaktifkan.</p><button type="submit">Simpan kontrol</button></form></section>';
        $body .= '<section class="panel"><h2>Template laporan penjualan</h2><form method="post" action="/print-settings/template">' . $csrf() .
            '<label>Nama template</label><input name="display_name" maxlength="150" required value="' . $escape($template['display_name']) . '">' .
            '<div class="grid"><div><label>Ukuran kertas</label><select name="page_size"><option value="A4"' . ($template['page_size'] === 'A4' ? ' selected' : '') . '>A4</option><option value="LETTER"' . ($template['page_size'] === 'LETTER' ? ' selected' : '') . '>Letter</option></select></div>' .
            '<div><label>Orientasi</label><select name="orientation"><option value="portrait"' . ($template['orientation'] === 'portrait' ? ' selected' : '') . '>Portrait</option><option value="landscape"' . ($template['orientation'] === 'landscape' ? ' selected' : '') . '>Landscape</option></select></div></div>' .
            '<label>Teks header</label><input name="header_text" maxlength="180" required value="' . $escape($template['header_text']) . '">' .
            '<label>Teks footer</label><input name="footer_text" maxlength="255" value="' . $escape($template['footer_text']) . '">' .
            '<label><input class="compact-checkbox" type="checkbox" name="show_summary" value="1"' . ((int) $template['show_summary'] === 1 ? ' checked' : '') . '> Tampilkan ringkasan keuangan</label>' .
            '<label><input class="compact-checkbox" type="checkbox" name="show_details" value="1"' . ((int) $template['show_details'] === 1 ? ' checked' : '') . '> Tampilkan rincian transaksi</label>' .
            '<p class="muted">Template hanya menyimpan pengaturan layout dan teks. HTML/PHP bebas tidak diizinkan.</p><button type="submit">Simpan template</button></form></section>';
        $page('Kontrol Cetak', $body);
        exit;
    }

    if ($method === 'POST' && $path === '/print-settings') {
        $actor = AuthGuard::requirePermission($gate, 'printing.manage');
        if (!CsrfToken::validate($_POST['_token'] ?? null)) {
            http_response_code(419);
            throw new RuntimeException('Token keamanan tidak valid.');
        }
        $printManager = new PrintManagementService($db);
        $printManager->saveSettings(
            isset($_POST['printing_enabled']),
            isset($_POST['printing_superadmin_enabled']),
            isset($_POST['printing_mitra_enabled']),
            (int) $actor['id']
        );
        $audit->record((int) $actor['id'], 'printing.settings_updated', 'app_settings', 'global');
        $_SESSION['_flash'] = 'Kontrol cetak global berhasil disimpan.';
        header('Location: /print-settings', true, 303);
        exit;
    }

    if ($method === 'POST' && $path === '/print-settings/template') {
        $actor = AuthGuard::requirePermission($gate, 'printing.manage');
        if (!CsrfToken::validate($_POST['_token'] ?? null)) {
            http_response_code(419);
            throw new RuntimeException('Token keamanan tidak valid.');
        }
        (new PrintManagementService($db))->saveTemplate(
            (string) ($_POST['display_name'] ?? ''),
            (string) ($_POST['page_size'] ?? ''),
            (string) ($_POST['orientation'] ?? ''),
            (string) ($_POST['header_text'] ?? ''),
            (string) ($_POST['footer_text'] ?? ''),
            isset($_POST['show_summary']),
            isset($_POST['show_details']),
            (int) $actor['id']
        );
        $audit->record((int) $actor['id'], 'printing.template_updated', 'print_template', 'sales_summary');
        $_SESSION['_flash'] = 'Template laporan berhasil disimpan.';
        header('Location: /print-settings', true, 303);
        exit;
    }

    if ($method === 'GET' && $path === '/reports/print') {
        $actor = AuthGuard::requireAuthenticated();
        $isSuperadmin = $gate->allows((int) $actor['id'], 'printing.manage');
        if (!$isSuperadmin && !$gate->allows((int) $actor['id'], 'reports.view')) {
            http_response_code(403);
            throw new RuntimeException('Permission denied.');
        }
        $printManager = new PrintManagementService($db);
        $settings = $printManager->settings();
        if (!$printManager->canPrint($settings, $isSuperadmin)) {
            http_response_code(403);
            throw new RuntimeException('Fitur cetak sedang dinonaktifkan.');
        }
        $report = (new PublishedReportService($db))->getForPrint((int) $actor['id'], (int) ($_GET['id'] ?? 0));
        if ($report === null) {
            http_response_code(404);
            throw new RuntimeException('Laporan tidak ditemukan.');
        }
        $template = $printManager->template();
        if ((int) $template['is_active'] !== 1) {
            http_response_code(403);
            throw new RuntimeException('Template cetak tidak aktif.');
        }
        $snapshot = $report['snapshot'] ?? [];
        $summary = $snapshot['summary'] ?? [];
        $formatMoney = static fn (mixed $value): string => 'Rp ' . number_format((float) $value, 2, ',', '.');
        $orientation = $template['orientation'] === 'landscape' ? 'landscape' : 'portrait';
        $paper = $template['page_size'] === 'LETTER' ? 'Letter' : 'A4';
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store, private');
        echo '<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $escape($report['title']) . '</title><style>';
        echo '@page{size:' . $paper . ' ' . $orientation . ';margin:16mm}body{font:12px Arial,sans-serif;color:#172033;margin:0}.toolbar{padding:14px;background:#eef2f7;display:flex;gap:10px}.toolbar button,.toolbar a{border:0;padding:9px 14px;border-radius:6px;background:#2563eb;color:white;text-decoration:none;font:inherit;cursor:pointer}.sheet{max-width:1100px;margin:24px auto;padding:20px}h1{font-size:22px;margin:0 0 5px}.muted{color:#64748b}.meta{margin:18px 0;padding:12px;background:#f8fafc}table{width:100%;border-collapse:collapse;margin-top:12px}th,td{border-bottom:1px solid #dbe2ea;padding:8px;text-align:left}th{background:#f1f5f9}.totals{display:grid;grid-template-columns:repeat(3,1fr);gap:10px;margin:16px 0}.metric{border:1px solid #dbe2ea;padding:12px}.metric strong{display:block;font-size:16px;margin-top:6px}.footer{margin-top:28px;border-top:1px solid #dbe2ea;padding-top:12px;color:#64748b}@media print{.toolbar{display:none}.sheet{margin:0;padding:0;max-width:none}body{-webkit-print-color-adjust:exact;print-color-adjust:exact}}';
        echo '</style></head><body><script src="/assets/print.js" defer></script><div class="toolbar"><button id="print-action" type="button">Cetak</button><a href="/reports">Kembali</a></div><main class="sheet"><h1>' . $escape($template['header_text']) . '</h1><h2>' . $escape($report['title']) . '</h2>';
        echo '<div class="muted">' . $escape($report['agent_code'] . ' — ' . $report['agent_name']) . ' · Periode ' . $escape($report['period_start'] . ' s/d ' . $report['period_end']) . ' · Revisi ' . $escape($report['revision_no']) . '</div>';
        if ((int) $template['show_summary'] === 1) {
            echo '<section class="totals"><div class="metric">Jumlah transaksi<strong>' . $escape($summary['sales_count'] ?? 0) . '</strong></div><div class="metric">Total HPP<strong>' . $escape($formatMoney($summary['hpp_total'] ?? 0)) . '</strong></div><div class="metric">Total harga jual<strong>' . $escape($formatMoney($summary['sell_total'] ?? 0)) . '</strong></div></section><p><strong>Total margin: ' . $escape($formatMoney($summary['margin_total'] ?? 0)) . '</strong></p>';
        }
        if ((int) $template['show_details'] === 1 && is_array($snapshot['sales'] ?? null)) {
            echo '<h3>Rincian transaksi</h3><table><thead><tr><th>No.</th><th>Voucher</th><th>Paket</th><th>Waktu</th><th>HPP</th><th>Harga jual</th><th>Margin</th></tr></thead><tbody>';
            foreach ($snapshot['sales'] as $index => $sale) {
                echo '<tr><td>' . $escape($index + 1) . '</td><td>' . $escape($sale['voucher'] ?? '') . '</td><td>' . $escape($sale['package'] ?? '') . '</td><td>' . $escape($sale['sold_at'] ?? '') . '</td><td>' . $escape($formatMoney($sale['hpp'] ?? 0)) . '</td><td>' . $escape($formatMoney($sale['sell_price'] ?? 0)) . '</td><td>' . $escape($formatMoney($sale['margin'] ?? 0)) . '</td></tr>';
            }
            echo '</tbody></table>';
        }
        echo '<div class="footer">' . $escape($template['footer_text']) . '</div></main></body></html>';
        exit;
    }


    if ($method === 'GET' && $path === '/monitoring') {
        AuthGuard::requirePermission($gate, 'monitoring.view');
        $snapshot = (new MonitoringService($db))->snapshot();
        $body = '<div class="top"><div><h1>Monitoring</h1><p>Status operasional aplikasi · diperiksa ' . $escape($snapshot['checked_at']) . ' UTC</p></div></div>' . $flashHtml;
        $body .= '<section class="panel"><h2>Status keseluruhan: ' . $statusBadge((string) $snapshot['overall']) . '</h2><div class="grid">';
        foreach ($snapshot['checks'] as $check) {
            $body .= '<div class="panel"><div class="muted">' . $escape(strtoupper(str_replace('_', ' ', $check['key']))) . '</div><strong>' . $statusBadge((string) $check['status']) . '</strong><p>' . $escape($check['message']) . '</p>';
            if (!empty($check['last_success'])) $body .= '<div class="muted">Sinkronisasi terakhir berhasil: ' . $escape($check['last_success']) . '</div>';
            if (!empty($check['last_backup_at'])) $body .= '<div class="muted">Backup terakhir: ' . $escape($check['last_backup_at']) . '</div>';
            $body .= '</div>';
        }
        $body .= '</div></section><section class="panel"><h2>Riwayat pemeriksaan</h2>';
        $history = $db->query('SELECT check_key, status, checked_at FROM monitoring_checks ORDER BY id DESC LIMIT 40')->fetchAll(PDO::FETCH_ASSOC);
        $body .= '<div class="table-scroll"><table><thead><tr><th>Komponen</th><th>Status</th><th>Waktu (UTC)</th></tr></thead><tbody>';
        foreach ($history as $item) $body .= '<tr><td>' . $escape($item['check_key']) . '</td><td>' . $statusBadge((string) $item['status']) . '</td><td>' . $escape($item['checked_at']) . '</td></tr>';
        if ($history === []) $body .= '<tr><td colspan="3">Belum ada data monitoring.</td></tr>';
        $body .= '</tbody></table></div></section>';
        $page('Monitoring', $body);
        exit;
    }

    if ($method === 'GET' && $path === '/audit') {
        AuthGuard::requirePermission($gate, 'audit.view');
        $term = trim((string) ($_GET['q'] ?? ''));
        $action = trim((string) ($_GET['action'] ?? ''));
        $pageNumber = max(1, (int) ($_GET['page'] ?? 1));
        $result = (new AuditLogService($db))->search($term, $action, $pageNumber, 50);
        $body = '<div class="top"><div><h1>Audit Log</h1><p>Riwayat aktivitas penting. Data sensitif disamarkan saat ditampilkan.</p></div></div>';
        $body .= '<section class="panel"><form method="get" action="/audit"><div class="grid"><div><label>Cari ID, email, atau subjek</label><input name="q" maxlength="100" value="' . $escape($term) . '"></div><div><label>Action tepat</label><input name="action" maxlength="120" value="' . $escape($action) . '"></div></div><p><button type="submit">Filter</button></p></form>';
        $body .= '<p class="muted">Total ' . $escape($result['total']) . ' aktivitas · halaman ' . $escape($result['page']) . '</p><div class="table-scroll"><table><thead><tr><th>Waktu</th><th>Aktor</th><th>Aktivitas</th><th>Subjek</th><th>Metadata</th></tr></thead><tbody>';
        foreach ($result['rows'] as $row) {
            $metadata = json_encode($row['metadata'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $body .= '<tr><td>' . $escape($row['created_at']) . '</td><td>' . $escape($row['actor_email'] ?? 'System') . '</td><td>' . $escape($row['action']) . '</td><td>' . $escape(($row['subject_type'] ?? '') . ' #' . ($row['subject_id'] ?? '')) . '</td><td><code>' . $escape($metadata ?: '{}') . '</code></td></tr>';
        }
        if ($result['rows'] === []) $body .= '<tr><td colspan="5">Tidak ada aktivitas yang cocok.</td></tr>';
        $body .= '</tbody></table></div>';
        $queryString = http_build_query(['q' => $term, 'action' => $action]);
        $body .= '<div class="actions">';
        if ($pageNumber > 1) $body .= '<a class="button secondary" href="/audit?' . $escape($queryString) . '&page=' . ($pageNumber - 1) . '">Sebelumnya</a>';
        if ($pageNumber * $result['per_page'] < $result['total']) $body .= '<a class="button secondary" href="/audit?' . $escape($queryString) . '&page=' . ($pageNumber + 1) . '">Berikutnya</a>';
        $body .= '</div></section>';
        $page('Audit Log', $body);
        exit;
    }

    if ($method === 'GET' && $path === '/backups') {
        AuthGuard::requirePermission($gate, 'backups.manage');
        $rows = $db->query(
            'SELECT id, status, backup_file, file_size_bytes, sha256, database_name,
                started_at, finished_at, error_message FROM backup_jobs ORDER BY id DESC LIMIT 50'
        )->fetchAll(PDO::FETCH_ASSOC);
        $body = '<div class="top"><div><h1>Backup & Restore</h1><p>Backup database terenkripsi AES-256-GCM, dengan pemulihan melalui CLI saja.</p></div></div>';
        $backupReady = (string) ($_ENV['BACKUP_DIR'] ?? '') !== '' && strlen((string) ($_ENV['BACKUP_ENCRYPTION_KEY'] ?? '')) >= 32;
        $body .= '<section class="panel"><h2>Status konfigurasi</h2><p>' . ($backupReady ? 'Variabel BACKUP_DIR dan BACKUP_ENCRYPTION_KEY tersedia.' : 'Konfigurasi backup belum lengkap. Atur BACKUP_DIR dan BACKUP_ENCRYPTION_KEY pada file environment di luar web root.') . '</p><p class="muted">Backup harus disalin ke lokasi offsite terpisah. Jangan simpan satu-satunya salinan pada VPS yang sama.</p><h3>Buat backup (terminal SSH)</h3><pre>php bin/database-backup.php --create</pre><h3>Restore (destruktif, terminal SSH)</h3><pre>php bin/database-backup.php --restore=NAMA_FILE.dmbak --database=NAMA_DATABASE --confirm</pre><p class="muted">Restore mengganti isi database target. Pastikan nama database tepat, hentikan worker aplikasi, dan lakukan backup kondisi terkini sebelum pemulihan.</p></section>';
        $body .= '<section class="panel"><h2>Riwayat backup</h2><div class="table-scroll"><table><thead><tr><th>ID</th><th>Status</th><th>File</th><th>Database</th><th>Ukuran</th><th>SHA-256</th><th>Waktu</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            $size = $row['file_size_bytes'] === null ? '—' : number_format((int) $row['file_size_bytes']) . ' byte';
            $body .= '<tr><td>' . $escape($row['id']) . '</td><td>' . $statusBadge((string) $row['status']) . '</td><td>' . $escape($row['backup_file'] ?? '—') . '</td><td>' . $escape($row['database_name']) . '</td><td>' . $escape($size) . '</td><td><code>' . $escape($row['sha256'] ?? '—') . '</code></td><td>' . $escape($row['started_at']) . '</td></tr>';
            if (!empty($row['error_message'])) $body .= '<tr><td colspan="7">Kendala: ' . $escape($row['error_message']) . '</td></tr>';
        }
        if ($rows === []) $body .= '<tr><td colspan="7">Belum ada backup.</td></tr>';
        $body .= '</tbody></table></div></section>';
        $page('Backup & Restore', $body);
        exit;
    }

    if ($method === 'GET' && $path === '/reports') {
        $actor = AuthGuard::requireAuthenticated();
        $canPublish = $gate->allows((int) $actor['id'], 'reports.publish');
        if (!$canPublish && !$gate->allows((int) $actor['id'], 'reports.view')) {
            http_response_code(403);
            throw new RuntimeException('Permission denied.');
        }
        $reportService = new PublishedReportService($db);
        $reports = $reportService->listForUser((int) $actor['id'], 100);
        $body = '<div class="top"><div><h1>Laporan</h1><p>Snapshot laporan yang diterbitkan dan tidak dapat diubah oleh Mitra.</p></div></div>' . $flashHtml;
        if ($canPublish) {
            $body .= '<section class="panel"><h2>Publikasikan laporan penjualan</h2><form method="post" action="/reports/publish">' . $csrf() .
                '<div class="grid"><div><label>Mitra</label><select name="agent_id" required><option value="">Pilih Mitra</option>';
            foreach ($reportService->listAgents() as $agent) {
                $body .= '<option value="' . $escape($agent['id']) . '">' . $escape($agent['code'] . ' — ' . $agent['display_name']) . '</option>';
            }
            $body .= '</select></div><div><label>Judul laporan</label><input name="title" maxlength="180" placeholder="Laporan penjualan" required></div>' .
                '<div><label>Mulai periode</label><input type="date" name="period_start" required></div><div><label>Akhir periode</label><input type="date" name="period_end" required></div></div>' .
                '<p><button type="submit">Terbitkan snapshot</button></p></form><p class="muted">Penerbitan ulang pada Mitra dan periode yang sama membuat revisi baru; revisi lama tetap tersimpan.</p></section>';
        }
        $body .= '<section class="panel"><h2>Publikasi laporan</h2><div class="table-scroll"><table><thead><tr><th>Judul</th><th>Mitra</th><th>Periode</th><th>Revisi</th><th>Penjualan</th><th>HPP</th><th>Harga jual</th><th>Margin</th><th>Status</th><th>Aksi</th><th>Cetak</th></tr></thead><tbody>';
        foreach ($reports as $report) {
            $snapshot = $report['snapshot'] ?? [];
            $summary = $snapshot['summary'] ?? [];
            $status = $report['status'] === 'published' ? 'TERBIT' : 'DITARIK';
            $body .= '<tr><td><strong>' . $escape($report['title']) . '</strong></td><td>' . $escape($report['agent_code'] . ' — ' . $report['agent_name']) .
                '</td><td>' . $escape($report['period_start'] . ' s/d ' . $report['period_end']) . '</td><td>' . $escape($report['revision_no'] ?? '—') .
                '</td><td>' . $escape($summary['sales_count'] ?? '—') . '</td><td>Rp ' . $escape(number_format((float) ($summary['hpp_total'] ?? 0), 0, ',', '.')) .
                '</td><td>Rp ' . $escape(number_format((float) ($summary['sell_total'] ?? 0), 0, ',', '.')) .
                '</td><td>Rp ' . $escape(number_format((float) ($summary['margin_total'] ?? 0), 0, ',', '.')) .
                '</td><td>' . $statusBadge($status) . '</td><td>';
            if ($canPublish && $report['status'] === 'published') {
                $body .= '<form method="post" action="/reports/withdraw">' . $csrf() .
                    '<input type="hidden" name="report_id" value="' . $escape($report['id']) . '">' .
                    '<button class="secondary" type="submit">Tarik</button></form>';
            } else {
                $body .= '—';
            }
            $body .= '</td><td>';
            $printManager = new PrintManagementService($db);
            $isSuperadmin = $gate->allows((int) $actor['id'], 'printing.manage');
            if ($report['status'] === 'published' && $printManager->canPrint($printManager->settings(), $isSuperadmin)) {
                $body .= '<a class="button secondary" href="/reports/print?id=' . $escape($report['id']) . '" target="_blank" rel="noopener">Cetak</a>';
            } else {
                $body .= '—';
            }
            $body .= '</td></tr>';
            if (is_array($snapshot['sales'] ?? null) && $snapshot['sales'] !== []) {
                $body .= '<tr><td colspan="11"><details><summary>Lihat rincian ' . $escape(count($snapshot['sales'])) . ' transaksi</summary><div class="table-scroll"><table><thead><tr><th>Voucher</th><th>Paket</th><th>Waktu</th><th>HPP</th><th>Harga jual</th><th>Margin</th></tr></thead><tbody>';
                foreach ($snapshot['sales'] as $sale) {
                    $body .= '<tr><td>' . $escape($sale['voucher'] ?? '') . '</td><td>' . $escape($sale['package'] ?? '') .
                        '</td><td>' . $escape($sale['sold_at'] ?? '') . '</td><td>Rp ' . $escape(number_format((float) ($sale['hpp'] ?? 0), 0, ',', '.')) .
                        '</td><td>Rp ' . $escape(number_format((float) ($sale['sell_price'] ?? 0), 0, ',', '.')) .
                        '</td><td>Rp ' . $escape(number_format((float) ($sale['margin'] ?? 0), 0, ',', '.')) . '</td></tr>';
                }
                $body .= '</tbody></table></div></details></td></tr>';
            }
        }
        if ($reports === []) $body .= '<tr><td colspan="11">Belum ada laporan yang diterbitkan.</td></tr>';
        $body .= '</tbody></table></div></section>';
        $page('Laporan', $body);
        exit;
    }

    if ($method === 'POST' && $path === '/reports/publish') {
        $actor = AuthGuard::requirePermission($gate, 'reports.publish');
        if (!CsrfToken::validate($_POST['_token'] ?? null)) {
            http_response_code(419);
            throw new RuntimeException('Token keamanan tidak valid.');
        }
        $reportId = (new PublishedReportService($db))->publishSalesSummary(
            (int) ($_POST['agent_id'] ?? 0),
            (string) ($_POST['period_start'] ?? ''),
            (string) ($_POST['period_end'] ?? ''),
            (string) ($_POST['title'] ?? ''),
            (int) $actor['id']
        );
        $audit->record((int) $actor['id'], 'report.published', 'published_report', (string) $reportId);
        $_SESSION['_flash'] = 'Laporan berhasil diterbitkan sebagai snapshot.';
        header('Location: /reports', true, 303);
        exit;
    }

    if ($method === 'POST' && $path === '/reports/withdraw') {
        $actor = AuthGuard::requirePermission($gate, 'reports.publish');
        if (!CsrfToken::validate($_POST['_token'] ?? null)) {
            http_response_code(419);
            throw new RuntimeException('Token keamanan tidak valid.');
        }
        $reportId = (int) ($_POST['report_id'] ?? 0);
        (new PublishedReportService($db))->withdraw($reportId, (int) $actor['id']);
        $audit->record((int) $actor['id'], 'report.withdrawn', 'published_report', (string) $reportId);
        $_SESSION['_flash'] = 'Publikasi laporan berhasil ditarik.';
        header('Location: /reports', true, 303);
        exit;
    }

    if ($method === 'POST' && $path === '/anomalies/resolve') {
        $actor = AuthGuard::requirePermission($gate, 'sync.anomalies.manage');
        if (!CsrfToken::validate($_POST['_token'] ?? null)) {
            http_response_code(419);
            throw new RuntimeException('Token keamanan tidak valid.');
        }
        $anomalyId = (int) ($_POST['anomaly_id'] ?? 0);
        $note = trim((string) ($_POST['resolution_note'] ?? ''));
        try {
            (new SyncAnomalyService($db))->resolve($anomalyId, (int) $actor['id'], $note);
            $audit->record((int) $actor['id'], 'sync.anomaly_resolved', 'sync_anomaly', (string) $anomalyId, ['resolution_note' => $note]);
            $_SESSION['_flash'] = 'Anomali #' . $anomalyId . ' ditandai selesai. Tidak ada perubahan pada MikroTik.';
        } catch (RuntimeException $exception) {
            $_SESSION['_flash'] = $exception->getMessage();
        }
        header('Location: /anomalies', true, 303);
        exit;
    }

    if ($method === 'GET' && $path === '/anomalies') {
        AuthGuard::requirePermission($gate, 'sync.anomalies.manage');
        $service = new SyncAnomalyService($db);
        $status = (string) ($_GET['status'] ?? 'open');
        $type = (string) ($_GET['type'] ?? '');
        $routerId = (int) ($_GET['router_id'] ?? 0);
        $pageNumber = max(1, (int) ($_GET['page'] ?? 1));
        $result = $service->list(['status' => $status, 'type' => $type, 'router_id' => $routerId], $pageNumber, 30);
        $counts = $service->counts();
        $typeLabels = [
            'sql_missing_on_router' => 'Voucher SQL tidak ada di router',
            'router_unknown_user' => 'User router tidak dikenal SQL',
            'profile_mismatch' => 'Profil berbeda',
            'comment_mismatch' => 'Komentar berbeda',
            'disabled_mismatch' => 'Status aktif/nonaktif berbeda',
            'duplicate_router_username' => 'Username ganda di router',
        ];
        $body = '<div class="top"><div><h1>Anomaly Center</h1><p>Perbedaan inventaris yang ditemukan saat rekonsiliasi. Penyelesaian di sini hanya mengubah status catatan, bukan RouterOS.</p></div></div>' . $flashHtml;
        $body .= '<section class="grid"><div class="panel"><div class="muted">Anomali terbuka</div><div class="metric">' . $escape($counts['total_open']) . '</div></div><div class="panel"><div class="muted">Critical</div><div class="metric">' . $escape($counts['critical_open']) . '</div></div><div class="panel"><div class="muted">Warning</div><div class="metric">' . $escape($counts['warning_open']) . '</div></div></section>';
        $body .= '<section class="panel"><form method="get" action="/anomalies"><div class="grid"><div><label>Status</label><select name="status"><option value="open"' . ($status === 'open' ? ' selected' : '') . '>Terbuka</option><option value="resolved"' . ($status === 'resolved' ? ' selected' : '') . '>Selesai</option><option value="all"' . ($status === 'all' ? ' selected' : '') . '>Semua</option></select></div><div><label>Jenis anomali</label><select name="type"><option value="">Semua jenis</option>';
        foreach ($typeLabels as $key => $label) $body .= '<option value="' . $escape($key) . '"' . ($type === $key ? ' selected' : '') . '>' . $escape($label) . '</option>';
        $body .= '</select></div><div><label>Router</label><select name="router_id"><option value="0">Semua router</option>';
        foreach ($service->routers() as $router) $body .= '<option value="' . $escape($router['id']) . '"' . ($routerId === (int) $router['id'] ? ' selected' : '') . '>' . $escape($router['code'] . ' — ' . $router['name']) . '</option>';
        $body .= '</select></div></div><p><button type="submit">Terapkan filter</button></p></form>';
        $body .= '<p class="muted">Ditemukan ' . $escape($result['total']) . ' catatan · halaman ' . $escape($result['page']) . '</p>';
        foreach ($result['rows'] as $row) {
            $details = json_encode($row['details'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            $body .= '<article class="detail-card"><div class="top"><div><strong>#' . $escape($row['id']) . ' · ' . $escape($row['username']) . '</strong><div class="muted">' . $escape($row['router_code'] . ' — ' . $row['router_name']) . ' · Voucher SQL #' . $escape($row['voucher_id'] ?? '—') . '</div></div><strong>' . $statusBadge((string) $row['severity']) . ' ' . $statusBadge((string) $row['status']) . '</strong></div>';
            $body .= '<p>' . $escape($typeLabels[$row['anomaly_type']] ?? $row['anomaly_type']) . '</p><pre class="code-block">' . $escape($details ?: '{}') . '</pre>';
            $body .= '<div class="muted">Pertama: ' . $escape($row['first_seen_at']) . ' · Terakhir: ' . $escape($row['last_seen_at']) . ' · Kemunculan: ' . $escape($row['occurrences']) . '</div>';
            if ($row['status'] === 'open') {
                $body .= '<form method="post" action="/anomalies/resolve">' . $csrf() . '<input type="hidden" name="anomaly_id" value="' . $escape($row['id']) . '"><label>Catatan pemeriksaan / penyelesaian (8–500 karakter)</label><input name="resolution_note" minlength="8" maxlength="500" required placeholder="Contoh: Sudah diverifikasi dan diperbaiki manual di router."><p><button class="secondary" type="submit">Tandai selesai</button></p></form>';
            } else {
                $body .= '<div class="muted">Diselesaikan: ' . $escape($row['resolved_at'] ?? '—') . ' oleh ' . $escape($row['resolver_name'] ?? 'Sistem') . '<br>Catatan: ' . $escape($row['resolution_note'] ?? '—') . '</div>';
            }
            $body .= '</article>';
        }
        if ($result['rows'] === []) $body .= '<p class="muted">Tidak ada anomali sesuai filter.</p>';
        $queryString = http_build_query(['status' => $status, 'type' => $type, 'router_id' => $routerId]);
        $body .= '<div class="actions">';
        if ($pageNumber > 1) $body .= '<a class="button secondary" href="/anomalies?' . $escape($queryString) . '&page=' . ($pageNumber - 1) . '">Sebelumnya</a>';
        if ($pageNumber * $result['per_page'] < $result['total']) $body .= '<a class="button secondary" href="/anomalies?' . $escape($queryString) . '&page=' . ($pageNumber + 1) . '">Berikutnya</a>';
        $body .= '</div></section>';
        $page('Anomaly Center', $body);
        exit;
    }

    if ($method === 'POST' && $path === '/sync/run') {
        $actor = AuthGuard::requirePermission($gate, 'sync.run');
        if (!CsrfToken::validate($_POST['_token'] ?? null)) {
            http_response_code(419);
            throw new RuntimeException('Token keamanan tidak valid.');
        }
        $routerManagement = new RouterManagementService($db);
        $center = new SyncCenterService(
            $db,
            new RouterConnectionService($db, $routerManagement),
            new FirstLoginSaleSyncService($db, $routerManagement)
        );
        $jobId = $center->enqueueRouterSync((int) $actor['id']);
        $audit->record((int) $actor['id'], 'sync.job_queued', 'sync_job', (string) $jobId);
        $_SESSION['_flash'] = 'Sinkronisasi masuk antrean sebagai pekerjaan #' . $jobId . '. Worker akan memprosesnya.';
        header('Location: /sync', true, 303);
        exit;
    }

    if ($method === 'GET' && $path === '/sync') {
        AuthGuard::requirePermission($gate, 'sync.run');
        $routerManagement = new RouterManagementService($db);
        $center = new SyncCenterService(
            $db,
            new RouterConnectionService($db, $routerManagement),
            new FirstLoginSaleSyncService($db, $routerManagement)
        );
        $jobs = $center->listRecent(30);
        $body = '<div class="top"><div><h1>Sync Center</h1><p>Antrean sinkronisasi router, status koneksi, dan rekonsiliasi penjualan pertama.</p></div></div>' . $flashHtml;
        $body .= '<section class="panel"><div class="top"><div><h2>Sinkronisasi router</h2><p>Memeriksa koneksi router aktif dan mencocokkan counter penggunaan voucher dengan penjualan SQL.</p></div><form method="post" action="/sync/run">' . $csrf() . '<button type="submit">Jalankan sinkronisasi</button></form></div><p class="muted">Permintaan hanya membuat pekerjaan antrean. Proses berjalan melalui worker CLI, bukan di halaman web.</p></section>';
        $body .= '<section class="panel"><h2>Riwayat pekerjaan</h2>';
        if ($jobs === []) {
            $body .= '<p class="muted">Belum ada pekerjaan sinkronisasi.</p>';
        }
        foreach ($jobs as $job) {
            $body .= '<div class="job-card"><div class="top"><div><strong>Pekerjaan #' . $escape($job['id']) . '</strong><div class="muted">' . $escape($job['created_at']) . ' · ' . $escape($job['requested_by_email'] ?? 'Terjadwal') . '</div></div><strong>' . $statusBadge((string) $job['status']) . '</div><p>Router selesai: ' . $escape($job['completed_routers']) . ' / ' . $escape($job['total_routers']) . ' · Gagal: ' . $escape($job['failed_routers']) . '</p>';
            foreach ($job['items'] as $item) {
                $body .= '<div class="job-item"><strong>' . $escape($item['router_code'] . ' — ' . $item['router_name']) . '</strong> · ' . $statusBadge((string) $item['status']);
                if ($item['status'] === 'completed') {
                    $body .= '<div class="muted">Voucher terdeteksi: ' . $escape($item['observed_vouchers']) . ' · Penjualan baru: ' . $escape($item['new_sales']) . ' · Sudah tercatat: ' . $escape($item['existing_sales']) . '</div>';
                }
                if (!empty($item['error_message'])) $body .= '<div class="muted">Kendala: ' . $escape($item['error_message']) . '</div>';
                $body .= '</div>';
            }
            $body .= '</div>';
        }
        $body .= '</section>';
        $page('Sync Center', $body);
        exit;
    }

    http_response_code(404);
    $page('Tidak ditemukan', '<section class="panel"><h1>Halaman tidak ditemukan</h1><p>Alamat yang diminta tidak tersedia.</p><a class="button" href="/">Kembali</a></section>');
} catch (Throwable $exception) {
    $status = http_response_code();
    if ($status < 400) {
        $status = $exception->getMessage() === 'Authentication required.' ? 401 : 400;
        http_response_code($status);
    }
    header('Content-Type: text/html; charset=utf-8');
    $message = $status === 401 ? 'Silakan masuk untuk melanjutkan.' :
        ($status === 403 ? 'Anda tidak memiliki izin untuk membuka halaman ini.' :
        ($status === 419 ? 'Sesi atau token keamanan tidak valid. Muat ulang halaman.' :
        'Permintaan tidak dapat diproses. Periksa input atau konfigurasi aplikasi.'));
    echo '<!doctype html><html lang="id"><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>Permintaan gagal</title><body class="error-page"><h1>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</h1><a href="/login">Login</a></body></html>';
}
