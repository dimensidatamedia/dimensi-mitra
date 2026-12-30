<?php

declare(strict_types=1);

/**
 * Conservative aaPanel Nginx routing installer.
 *
 * --mode=manual              Print proposed directives; no changes.
 * --mode=auto                Dry run; no changes.
 * --mode=auto --apply        Backup, patch, nginx -t, then reload.
 *
 * This first version is intentionally limited to mitra.dimensi.net.
 */

const ROUTING_DOMAIN = 'mitra.dimensi.net';
const ROUTING_MARKER = '# BEGIN DIMENSI MITRA ROUTING';
const ROUTING_END_MARKER = '# END DIMENSI MITRA ROUTING';
const ROUTING_LOCATION = '@dimensi_mitra_front_controller';

function fail(string $message): never
{
    fwrite(STDERR, "ERROR: {$message}\n");
    exit(1);
}

function option(string $name, string $default): string
{
    global $argv;
    foreach ($argv as $argument) {
        if (str_starts_with($argument, $name . '=')) {
            return substr($argument, strlen($name) + 1);
        }
    }
    return $default;
}

function hasFlag(string $flag): bool
{
    global $argv;
    return in_array($flag, $argv, true);
}

function matchingBrace(string $source, int $open): ?int
{
    $depth = 0;
    $quote = null;
    $escaped = false;
    $comment = false;

    for ($i = $open, $length = strlen($source); $i < $length; $i++) {
        $char = $source[$i];

        if ($comment) {
            if ($char === "\n") {
                $comment = false;
            }
            continue;
        }
        if ($quote !== null) {
            if ($escaped) {
                $escaped = false;
                continue;
            }
            if ($char === "\\") {
                $escaped = true;
                continue;
            }
            if ($char === $quote) {
                $quote = null;
            }
            continue;
        }

        if ($char === '#') {
            $comment = true;
        } elseif ($char === '"' || $char === "'") {
            $quote = $char;
        } elseif ($char === '{') {
            $depth++;
        } elseif ($char === '}') {
            if (--$depth === 0) {
                return $i;
            }
        }
    }
    return null;
}

function findHttpsServerBlock(string $source, string $domain): array
{
    preg_match_all('/\bserver\s*\{/i', $source, $matches, PREG_OFFSET_CAPTURE);
    $candidates = [];

    foreach ($matches[0] as [$match, $start]) {
        $open = strpos($source, '{', $start);
        if ($open === false) {
            continue;
        }
        $close = matchingBrace($source, $open);
        if ($close === null) {
            continue;
        }

        $block = substr($source, $open + 1, $close - $open - 1);
        if (!preg_match('/\bserver_name\s+([^;]+);/i', $block, $nameMatch)) {
            continue;
        }
        $names = preg_split('/\s+/', trim($nameMatch[1])) ?: [];
        if (!in_array($domain, $names, true)) {
            continue;
        }
        if (preg_match('/\blisten\s+[^;]*\b443\b[^;]*;/i', $block)) {
            $candidates[] = ['open' => $open, 'close' => $close, 'block' => $block];
        }
    }

    if (count($candidates) !== 1) {
        fail('Expected exactly one HTTPS server block for ' . $domain . '; found ' . count($candidates) . '. No changes made.');
    }
    return $candidates[0];
}

function nginxBinary(): string
{
    foreach (['/www/server/nginx/sbin/nginx', '/usr/sbin/nginx', '/usr/bin/nginx'] as $candidate) {
        if (is_file($candidate) && is_executable($candidate)) {
            return $candidate;
        }
    }
    fail('Nginx executable not found in known aaPanel/system paths.');
}

function logEvent(string $message): void
{
    $directory = '/var/log/dimensi-mitra';
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        fail('Unable to create installer log directory.');
    }
    chmod($directory, 0700);
    $file = $directory . '/installer.log';
    if (file_put_contents($file, '[' . date('c') . '] ' . $message . PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
        fail('Unable to write installer log.');
    }
    chmod($file, 0600);
}

function runCommand(array $command): array
{
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        fail('Unable to start command: ' . implode(' ', $command));
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    return [proc_close($process), trim((string) $stdout), trim((string) $stderr)];
}

$nginx = nginxBinary();
$mode = option('--mode', 'manual');
$domain = option('--domain', ROUTING_DOMAIN);
$apply = hasFlag('--apply');

if (!in_array($mode, ['manual', 'auto'], true)) {
    fail('Mode must be manual or auto.');
}
if ($domain !== ROUTING_DOMAIN) {
    fail('This installer version is restricted to ' . ROUTING_DOMAIN . '.');
}
if (PHP_SAPI !== 'cli') {
    fail('Run this installer from CLI only.');
}
if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
    fail('Run as root.');
}

$root = dirname(__DIR__);
if (!is_file($root . '/index.php') || !is_file($root . '/public/index.php')) {
    fail('Root index.php and public/index.php are required.');
}

$vhost = '/www/server/panel/vhost/nginx/' . $domain . '.conf';
$realVhost = realpath($vhost);
$allowedDir = realpath('/www/server/panel/vhost/nginx');
if ($realVhost === false || $allowedDir === false || !str_starts_with($realVhost, $allowedDir . DIRECTORY_SEPARATOR)) {
    fail('Expected aaPanel vhost not found: ' . $vhost);
}
$source = file_get_contents($realVhost);
if ($source === false) {
    fail('Unable to read vhost.');
}

$server = findHttpsServerBlock($source, $domain);
$block = $server['block'];
$installed = str_contains($block, ROUTING_MARKER) && str_contains($block, ROUTING_END_MARKER);

$legacyAssetLocation = 'location ~ .*\\.(js|css)?
echo "DIMENSI MITRA Nginx Routing Installer\n";
echo "Mode: {$mode}" . ($apply ? ' (APPLY)' : ' (DRY RUN)') . "\n";
echo "Domain: {$domain}\nVhost: {$realVhost}\n";

if ($installed) {
    echo "Routing already installed; no duplicate change required.\n";
    exit(0);
}


if ($mode === 'manual') {
    echo "\nThe installer will narrow the aaPanel JS/CSS location rule to exact .js/.css files and add this block:\n{$snippet}\nExisting error_page 404, PHP 8.4, SSL, and security rules are retained.\nNo files changed.\n";
    exit(0);
}
if (!$apply) {
    echo "Dry run only. Re-run with --mode=auto --apply to apply.\n";
    exit(0);
}

logEvent('Starting routing installation for ' . $domain . ' using ' . $realVhost);
$backupDir = '/var/backups/dimensi-mitra/nginx';
if (!is_dir($backupDir) && !mkdir($backupDir, 0700, true) && !is_dir($backupDir)) {
    fail('Unable to create backup directory.');
}
chmod($backupDir, 0700);
$backup = $backupDir . '/' . basename($realVhost) . '.' . date('Ymd-His') . '.bak';
if (!copy($realVhost, $backup)) {
    fail('Backup failed; no changes made.');
}
chmod($backup, 0600);

$updatedBlock = $normalizedBlock . $snippet;
$updated = substr($source, 0, $server['open'] + 1) . $updatedBlock . substr($source, $server['close']);
$temp = $realVhost . '.dimensi-mitra.tmp';
$permissions = fileperms($realVhost);

if (file_put_contents($temp, $updated, LOCK_EX) === false) {
    fail('Unable to write temporary vhost.');
}
if ($permissions !== false) {
    chmod($temp, $permissions & 0777);
}
if (!rename($temp, $realVhost)) {
    @unlink($temp);
    fail('Unable to replace vhost; original remains unchanged.');
}

[$testStatus, $testOut, $testErr] = runCommand([$nginx, '-t']);
if ($testStatus !== 0) {
    copy($backup, $realVhost);
    logEvent('nginx -t failed; restored backup ' . $backup);
    fail('nginx -t failed; original vhost restored. ' . ($testErr ?: $testOut));
}

[$reloadStatus, $reloadOut, $reloadErr] = runCommand([$nginx, '-s', 'reload']);
if ($reloadStatus !== 0) {
    copy($backup, $realVhost);
    runCommand([$nginx, '-t']);
    logEvent('Nginx reload failed; restored backup ' . $backup);
    fail('Nginx reload failed; original vhost restored. ' . ($reloadErr ?: $reloadOut));
}

logEvent('Routing installed successfully for ' . $domain . '; backup=' . $backup);
echo "Backup: {$backup}\nnginx -t: successful\nNginx reload: successful\nRouting installed.\nLog: /var/log/dimensi-mitra/installer.log\n";
;
if (substr_count($block, $legacyAssetLocation) !== 1) {
    fail('Expected exactly one aaPanel legacy JS/CSS location rule. Refusing to guess.');
}

$extensionDirectory = '/www/server/panel/vhost/nginx/extension/' . $domain;
$rewriteFile = '/www/server/panel/vhost/rewrite/' . $domain . '.conf';
$includedFiles = array_merge(glob($extensionDirectory . '/*.conf') ?: [], is_file($rewriteFile) ? [$rewriteFile] : []);
foreach ($includedFiles as $includedFile) {
    $includedSource = file_get_contents($includedFile);
    if ($includedSource === false) {
        fail('Unable to inspect included Nginx file: ' . $includedFile);
    }
    if (preg_match('/^\s*location\s+(?:(?:=|\^~)\s*)?\/\s*\{/m', $includedSource)) {
        fail('A root location block exists in included Nginx file: ' . $includedFile);
    }
}

if (preg_match('/^\s*location\s+(?:(?:=|\^~)\s*)?\/\s*\{/m', $block)) {
    fail('A root location block already exists in the target server. Refusing to duplicate it.');
}

$normalizedBlock = str_replace($legacyAssetLocation, 'location ~* \\.(?:js|css)
echo "DIMENSI MITRA Nginx Routing Installer\n";
echo "Mode: {$mode}" . ($apply ? ' (APPLY)' : ' (DRY RUN)') . "\n";
echo "Domain: {$domain}\nVhost: {$realVhost}\n";

if ($installed) {
    echo "Routing already installed; no duplicate change required.\n";
    exit(0);
}
if (preg_match('/\berror_page\s+404\b/i', $block)) {
    fail('Existing error_page 404 found in target HTTPS server block. Refusing to override it.');
}
if (preg_match('/\blocation\s+' . preg_quote(ROUTING_LOCATION, '/') . '\b/', $block)) {
    fail('Reserved named location already exists without installer markers.');
}

if ($mode === 'manual') {
    echo "\nAdd this block inside the matching HTTPS server block:\n{$snippet}\nNo files changed.\n";
    exit(0);
}
if (!$apply) {
    echo "Dry run only. Re-run with --mode=auto --apply to apply.\n";
    exit(0);
}

logEvent('Starting routing installation for ' . $domain . ' using ' . $realVhost);
$backupDir = '/var/backups/dimensi-mitra/nginx';
if (!is_dir($backupDir) && !mkdir($backupDir, 0700, true) && !is_dir($backupDir)) {
    fail('Unable to create backup directory.');
}
chmod($backupDir, 0700);
$backup = $backupDir . '/' . basename($realVhost) . '.' . date('Ymd-His') . '.bak';
if (!copy($realVhost, $backup)) {
    fail('Backup failed; no changes made.');
}
chmod($backup, 0600);

$updated = substr($source, 0, $server['close']) . $snippet . substr($source, $server['close']);
$temp = $realVhost . '.dimensi-mitra.tmp';
$permissions = fileperms($realVhost);

if (file_put_contents($temp, $updated, LOCK_EX) === false) {
    fail('Unable to write temporary vhost.');
}
if ($permissions !== false) {
    chmod($temp, $permissions & 0777);
}
if (!rename($temp, $realVhost)) {
    @unlink($temp);
    fail('Unable to replace vhost; original remains unchanged.');
}

[$testStatus, $testOut, $testErr] = runCommand([$nginx, '-t']);
if ($testStatus !== 0) {
    copy($backup, $realVhost);
    logEvent('nginx -t failed; restored backup ' . $backup);
    fail('nginx -t failed; original vhost restored. ' . ($testErr ?: $testOut));
}

[$reloadStatus, $reloadOut, $reloadErr] = runCommand([$nginx, '-s', 'reload']);
if ($reloadStatus !== 0) {
    copy($backup, $realVhost);
    runCommand([$nginx, '-t']);
    logEvent('Nginx reload failed; restored backup ' . $backup);
    fail('Nginx reload failed; original vhost restored. ' . ($reloadErr ?: $reloadOut));
}

logEvent('Routing installed successfully for ' . $domain . '; backup=' . $backup);
echo "Backup: {$backup}\nnginx -t: successful\nNginx reload: successful\nRouting installed.\nLog: /var/log/dimensi-mitra/installer.log\n";
, $block);

$snippet = "\n    " . ROUTING_MARKER . "\n"
    . '    location / {' . "\n"
    . '        try_files $uri $uri/ /index.php?$query_string;' . "\n"
    . '    }' . "\n"
    . "    " . ROUTING_END_MARKER . "\n";

echo "DIMENSI MITRA Nginx Routing Installer\n";
echo "Mode: {$mode}" . ($apply ? ' (APPLY)' : ' (DRY RUN)') . "\n";
echo "Domain: {$domain}\nVhost: {$realVhost}\n";

if ($installed) {
    echo "Routing already installed; no duplicate change required.\n";
    exit(0);
}
if (preg_match('/\berror_page\s+404\b/i', $block)) {
    fail('Existing error_page 404 found in target HTTPS server block. Refusing to override it.');
}
if (preg_match('/\blocation\s+' . preg_quote(ROUTING_LOCATION, '/') . '\b/', $block)) {
    fail('Reserved named location already exists without installer markers.');
}

if ($mode === 'manual') {
    echo "\nAdd this block inside the matching HTTPS server block:\n{$snippet}\nNo files changed.\n";
    exit(0);
}
if (!$apply) {
    echo "Dry run only. Re-run with --mode=auto --apply to apply.\n";
    exit(0);
}

logEvent('Starting routing installation for ' . $domain . ' using ' . $realVhost);
$backupDir = '/var/backups/dimensi-mitra/nginx';
if (!is_dir($backupDir) && !mkdir($backupDir, 0700, true) && !is_dir($backupDir)) {
    fail('Unable to create backup directory.');
}
chmod($backupDir, 0700);
$backup = $backupDir . '/' . basename($realVhost) . '.' . date('Ymd-His') . '.bak';
if (!copy($realVhost, $backup)) {
    fail('Backup failed; no changes made.');
}
chmod($backup, 0600);

$updated = substr($source, 0, $server['close']) . $snippet . substr($source, $server['close']);
$temp = $realVhost . '.dimensi-mitra.tmp';
$permissions = fileperms($realVhost);

if (file_put_contents($temp, $updated, LOCK_EX) === false) {
    fail('Unable to write temporary vhost.');
}
if ($permissions !== false) {
    chmod($temp, $permissions & 0777);
}
if (!rename($temp, $realVhost)) {
    @unlink($temp);
    fail('Unable to replace vhost; original remains unchanged.');
}

[$testStatus, $testOut, $testErr] = runCommand([$nginx, '-t']);
if ($testStatus !== 0) {
    copy($backup, $realVhost);
    logEvent('nginx -t failed; restored backup ' . $backup);
    fail('nginx -t failed; original vhost restored. ' . ($testErr ?: $testOut));
}

[$reloadStatus, $reloadOut, $reloadErr] = runCommand([$nginx, '-s', 'reload']);
if ($reloadStatus !== 0) {
    copy($backup, $realVhost);
    runCommand([$nginx, '-t']);
    logEvent('Nginx reload failed; restored backup ' . $backup);
    fail('Nginx reload failed; original vhost restored. ' . ($reloadErr ?: $reloadOut));
}

logEvent('Routing installed successfully for ' . $domain . '; backup=' . $backup);
echo "Backup: {$backup}\nnginx -t: successful\nNginx reload: successful\nRouting installed.\nLog: /var/log/dimensi-mitra/installer.log\n";
