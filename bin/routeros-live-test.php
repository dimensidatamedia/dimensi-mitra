<?php

declare(strict_types=1);

use App\Core\Database;
use App\Routers\RouterManagementService;
use App\Routers\RouterOsApiClient;
use App\Routers\RouterOsCompatibility;

$root = dirname(__DIR__);
require_once $root . '/vendor/autoload.php';

$options = getopt('', ['router-id:', 'json']);
$routerId = filter_var($options['router-id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$jsonOutput = array_key_exists('json', $options);

if ($routerId === false || $routerId === null) {
    fwrite(STDERR, "Usage: php bin/routeros-live-test.php --router-id=ID [--json]\n");
    exit(2);
}

$checks = [];
$addCheck = static function (string $name, string $status, string $message) use (&$checks): void {
    $checks[] = ['check' => $name, 'status' => $status, 'message' => $message];
};

try {
    $bootstrap = require $root . '/bootstrap/app.php';
    $db = Database::connection($bootstrap['config']['database']);
    $routerQuery = $db->prepare(
        "SELECT id, name, routeros_version, status
         FROM routers WHERE id = :id AND deleted_at IS NULL"
    );
    $routerQuery->execute(['id' => $routerId]);
    $router = $routerQuery->fetch(PDO::FETCH_ASSOC);
    if (!is_array($router)) {
        throw new RuntimeException('Router ID tidak ditemukan.');
    }
    if ($router['status'] !== 'active') {
        throw new RuntimeException('Router tidak berstatus active; live test dibatalkan.');
    }
    $addCheck('database_router_record', 'passed', 'Data router ditemukan dan status active.');

    $manager = new RouterManagementService($db);
    $credentials = $manager->connectionCredentials((int) $routerId);
    $client = new RouterOsApiClient(
        (string) $credentials['address'],
        (int) $credentials['port'],
        (bool) $credentials['tls'],
        15
    );

    $resource = $client->connect($credentials['username'], $credentials['password']);
    $family = RouterOsCompatibility::family(isset($resource['version']) ? (string) $resource['version'] : null);
    $addCheck(
        'api_connect_and_login',
        'passed',
        'API login berhasil; transport ' . ($credentials['tls'] ? 'TLS' : 'TCP via VPN') . '.'
    );

    $versionStatus = in_array($family, ['v6', 'v7'], true) ? 'passed' : 'warning';
    $versionMessage = 'RouterOS ' . ($resource['version'] ?? 'versi tidak terbaca') . ' (' . $family . ').';
    if (in_array($router['routeros_version'], ['v6', 'v7'], true) && $router['routeros_version'] !== $family) {
        $versionStatus = 'failed';
        $versionMessage .= ' Tidak cocok dengan versi yang dicatat pada data router.';
    }
    $addCheck('routeros_version', $versionStatus, $versionMessage);

    $inventory = $client->listDimensiVoucherInventory($credentials['username'], $credentials['password']);
    $addCheck('hotspot_user_inventory', 'passed', count($inventory) . ' voucher DIMENSI MITRA terbaca; password tidak diminta atau ditampilkan.');

    $profiles = $client->listHotspotProfiles($credentials['username'], $credentials['password']);
    $profileSet = array_fill_keys($profiles, true);
    $missingProfiles = [];
    foreach ($inventory as $user) {
        $profile = (string) ($user['profile'] ?? '');
        if ($profile !== '' && !isset($profileSet[$profile])) $missingProfiles[$profile] = true;
    }
    if ($missingProfiles === []) {
        $addCheck('hotspot_profile_inventory', 'passed', count($profiles) . ' profil Hotspot terbaca; semua profil voucher yang ditemukan tersedia.');
    } else {
        $addCheck('hotspot_profile_inventory', 'failed', count($missingProfiles) . ' nama profil pada voucher tidak ditemukan dalam daftar profil router.');
    }

    $used = $client->listUsedDimensiVoucherUsers($credentials['username'], $credentials['password']);
    $addCheck('usage_counters', 'passed', count($used) . ' voucher menunjukkan uptime atau counter penggunaan positif.');

    $inventoryNames = [];
    foreach ($inventory as $user) {
        $name = (string) ($user['username'] ?? '');
        if ($name !== '') $inventoryNames[$name] = ($inventoryNames[$name] ?? 0) + 1;
    }
    $duplicates = count(array_filter($inventoryNames, static fn (int $count): bool => $count > 1));
    $addCheck(
        'inventory_integrity',
        $duplicates === 0 ? 'passed' : 'warning',
        $duplicates === 0 ? 'Tidak ditemukan username duplikat pada hasil inventaris.' : $duplicates . ' username duplikat ditemukan pada hasil inventaris.'
    );

    $summary = [
        'router_id' => (int) $routerId,
        'router_name' => (string) $router['name'],
        'routeros_version' => $resource['version'] ?? null,
        'version_family' => $family,
        'identity' => $resource['identity'] ?? null,
        'api_transport' => $credentials['tls'] ? 'tls' : 'tcp_via_vpn',
        'hotspot_users' => count($inventory),
        'hotspot_profiles' => count($profiles),
        'used_vouchers' => count($used),
        'duplicate_usernames' => $duplicates,
        'checks' => $checks,
    ];
    $failed = count(array_filter($checks, static fn (array $check): bool => $check['status'] === 'failed')) > 0;
    $summary['result'] = $failed ? 'failed' : 'passed_with_possible_warnings';

    if ($jsonOutput) {
        echo json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
    } else {
        echo "DIMENSI MITRA — RouterOS Live Test\n";
        echo 'Router: ' . $summary['router_name'] . ' (#' . $summary['router_id'] . ")\n";
        echo 'RouterOS: ' . ($summary['routeros_version'] ?? 'unknown') . ' / ' . $family . "\n";
        echo 'Identity: ' . ($summary['identity'] ?? 'unknown') . "\n";
        echo 'Voucher: ' . $summary['hotspot_users'] . ' | Profiles: ' . $summary['hotspot_profiles'] . ' | Used: ' . $summary['used_vouchers'] . "\n";
        foreach ($checks as $check) {
            echo '[' . strtoupper($check['status']) . '] ' . $check['check'] . ': ' . $check['message'] . "\n";
        }
        echo 'RESULT: ' . strtoupper($summary['result']) . "\n";
    }

    exit($failed ? 1 : 0);
} catch (Throwable $exception) {
    $addCheck('live_test', 'failed', $exception->getMessage());
    $summary = [
        'router_id' => (int) $routerId,
        'result' => 'failed',
        'checks' => $checks,
    ];
    if ($jsonOutput) {
        echo json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
    } else {
        fwrite(STDERR, 'LIVE TEST FAILED: ' . $exception->getMessage() . PHP_EOL);
    }
    exit(1);
}
