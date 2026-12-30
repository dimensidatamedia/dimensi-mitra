<?php

declare(strict_types=1);

use App\Core\Database;
use App\Security\AuthGuard;
use App\Security\AuthService;
use App\Security\AuditLogger;
use App\Security\CsrfToken;
use App\Security\LoginThrottle;
use App\Security\PermissionGate;
use App\Security\SessionManager;
use App\Users\UserManagementService;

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
    echo json_encode([
        'application' => $app['config']['app']['name'],
        'status' => 'ok',
        'environment' => $app['config']['app']['env'],
    ], JSON_UNESCAPED_SLASHES);
    exit;
}

try {
    SessionManager::start($secureCookie);
    $db = Database::connection($app['config']['database']);
    $audit = new AuditLogger($db);
    $auth = new AuthService($db, new LoginThrottle($db), $audit);
    $gate = new PermissionGate($db);
    $users = new UserManagementService($db);

    $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $page = static function (string $title, string $body) use ($app, $escape): void {
        header('Content-Type: text/html; charset=utf-8');
        $name = $escape($app['config']['app']['name']);
        $safeTitle = $escape($title);
        echo '<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . $safeTitle . ' · ' . $name . '</title>';
        echo '<style>
        :root{color-scheme:light;font-family:Inter,ui-sans-serif,system-ui,-apple-system,"Segoe UI",sans-serif;background:#f4f7fb;color:#172033}
        *{box-sizing:border-box}body{margin:0;min-height:100vh}.shell{max-width:1080px;margin:0 auto;padding:36px 20px}
        .top{display:flex;justify-content:space-between;align-items:center;gap:16px;margin-bottom:28px}.brand{font-weight:800;letter-spacing:.02em;color:#2563eb}
        .panel{background:#fff;border:1px solid #e5eaf2;border-radius:16px;padding:24px;box-shadow:0 8px 28px rgba(25,45,80,.05);margin-bottom:18px}
        h1{font-size:26px;margin:0 0 8px}h2{font-size:18px;margin:0 0 16px}p{color:#64748b;line-height:1.55}
        label{display:block;font-size:13px;font-weight:650;margin:14px 0 6px}input,select{width:100%;padding:12px;border:1px solid #cbd5e1;border-radius:9px;font:inherit;background:#fff}
        button,.button{display:inline-block;border:0;border-radius:9px;background:#2563eb;color:white;padding:11px 16px;font:inherit;font-weight:650;text-decoration:none;cursor:pointer}
        .secondary{background:#eaf0fb;color:#1e40af}.muted{font-size:13px;color:#64748b}.error{background:#fff1f2;color:#9f1239;padding:12px;border-radius:9px;margin:14px 0}
        .success{background:#ecfdf5;color:#166534;padding:12px;border-radius:9px;margin:14px 0}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:14px}
        .metric{font-size:28px;font-weight:800;color:#1d4ed8}table{width:100%;border-collapse:collapse;font-size:14px}th,td{text-align:left;padding:11px 8px;border-bottom:1px solid #edf0f5}th{color:#64748b;font-weight:650}
        .inline{display:inline}.actions{display:flex;gap:8px;align-items:center}@media(max-width:600px){.shell{padding:20px 14px}.top{align-items:flex-start;flex-direction:column}.panel{padding:18px}}
        </style></head><body><main class="shell"><div class="top"><div class="brand">' . $name . '</div></div>' . $body . '</main></body></html>';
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
        $page('Masuk', '<section class="panel" style="max-width:430px;margin:8vh auto"><h1>Masuk ke DIMENSI MITRA</h1><p>Kelola voucher dan operasional Mitra Anda.</p>' . $flashHtml .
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

    if ($method === 'GET' && $path === '/dashboard') {
        $user = AuthGuard::requirePermission($gate, 'dashboard.view');
        $roleQuery = $db->prepare('SELECT GROUP_CONCAT(r.name ORDER BY r.name SEPARATOR ", ") FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = :id');
        $roleQuery->execute(['id' => $user['id']]);
        $roles = (string) ($roleQuery->fetchColumn() ?: 'Pengguna');
        $body = '<div class="top"><div><h1>Dashboard</h1><p>Selamat datang, ' . $escape($user['name']) . '.</p></div><form method="post" action="/logout">' . $csrf() . '<button class="secondary" type="submit">Keluar</button></form></div>' . $flashHtml;
        $body .= '<section class="grid"><div class="panel"><div class="muted">Akun</div><div style="font-weight:750">' . $escape($user['name']) . '</div><p>' . $escape($user['email']) . '</p></div><div class="panel"><div class="muted">Hak akses</div><div style="font-weight:750">' . $escape($roles) . '</div><p>Kontrol akses berbasis role dan permission.</p></div></section>';
        if ($gate->allows((int) $user['id'], 'users.view') || $gate->allows((int) $user['id'], 'agents.view')) {
            $body .= '<section class="panel"><div class="top"><div><h2>Manajemen akun</h2><p>Kelola akun platform dan profil Mitra.</p></div><a class="button" href="/accounts">Buka akun</a></div></section>';
        }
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
        $body = '<div class="top"><div><h1>Manajemen akun</h1><p>Daftar akun Superadmin dan Mitra.</p></div><a class="button secondary" href="/dashboard">Dashboard</a></div>' . $flashHtml;
        if ($gate->allows((int) $user['id'], 'users.create') || $gate->allows((int) $user['id'], 'agents.create')) {
            $body .= '<section class="panel"><h2>Tambah akun</h2><form method="post" action="/accounts"><input type="hidden" name="_token" value="' . $escape(CsrfToken::get()) . '"><label for="type">Jenis akun</label><select id="type" name="type"><option value="mitra">Mitra</option><option value="superadmin">Superadmin</option></select><label for="name">Nama</label><input id="name" name="name" maxlength="150" required><label for="email">Email</label><input id="email" name="email" type="email" maxlength="190" required><label for="password">Password (minimal 12 karakter)</label><input id="password" name="password" type="password" minlength="12" required><label for="code">Kode Mitra (khusus Mitra)</label><input id="code" name="agent_code" maxlength="40" pattern="[A-Za-z0-9_-]{3,40}"><label for="phone">Nomor telepon (opsional)</label><input id="phone" name="phone" maxlength="40"><p><button type="submit">Buat akun</button></p></form></section>';
        }
        $body .= '<section class="panel"><h2>Daftar akun</h2><div style="overflow-x:auto"><table><thead><tr><th>Nama</th><th>Email</th><th>Role</th><th>Kode Mitra</th><th>Status</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            if (!$canUsers && $row['agent_id'] === null) continue;
            $statusCell = $escape($row['status']);
            $isAgent = $row['agent_id'] !== null;
            $canChange = $isAgent
                ? $gate->allows((int) $user['id'], 'agents.update')
                : $gate->allows((int) $user['id'], 'users.suspend');
            if ($canChange && (int) $row['id'] !== (int) $user['id']) {
                $nextStatus = $row['status'] === 'active' ? 'suspended' : 'active';
                $statusCell .= '<form method="post" action="/accounts/status" style="margin-top:6px">' .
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
            $users->createMitra(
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
            $users->createSuperadmin(
                (string) ($_POST['name'] ?? ''),
                (string) ($_POST['email'] ?? ''),
                (string) ($_POST['password'] ?? ''),
                (int) $actor['id']
            );
        } else {
            throw new RuntimeException('Jenis akun tidak valid.');
        }
        $audit->record((int) $actor['id'], 'account.created', 'account', (string) $db->lastInsertId(), ['type' => $type]);
        $_SESSION['_flash'] = 'Akun berhasil dibuat.';
        header('Location: /accounts', true, 303);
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
    echo '<!doctype html><html lang="id"><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>Permintaan gagal</title><body style="font:16px system-ui;background:#f4f7fb;padding:40px"><h1>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</h1><a href="/login">Login</a></body></html>';
}
