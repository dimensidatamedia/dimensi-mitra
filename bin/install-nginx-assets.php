<?php
declare(strict_types=1);

/**
 * Install the /assets/ alias for the aaPanel vhost of mitra.dimensi.net.
 * Creates a private backup, validates Nginx, reloads, and rolls back on failure.
 * Usage: php bin/install-nginx-assets.php [--apply]
 */

const DOMAIN = 'mitra.dimensi.net';
const ROOT = '/www/sites/dimensi.net/host/mitra.dimensi.net/public_html';
const VHOST = '/www/server/panel/vhost/nginx/mitra.dimensi.net.conf';
const START = '# BEGIN DIMENSI MITRA ASSETS';
const END = '# END DIMENSI MITRA ASSETS';

function stop(string $message): never {
    fwrite(STDERR, "ERROR: {$message}\n");
    exit(1);
}
function braceEnd(string $source, int $open): ?int {
    $depth = 0; $quote = null; $escape = false; $comment = false;
    for ($i = $open, $n = strlen($source); $i < $n; $i++) {
        $c = $source[$i];
        if ($comment) { if ($c === "\n") $comment = false; continue; }
        if ($quote !== null) {
            if ($escape) { $escape = false; continue; }
            if ($c === "\\\\") { $escape = true; continue; }
            if ($c === $quote) $quote = null;
            continue;
        }
        if ($c === '#') $comment = true;
        elseif ($c === '"' || $c === "'") $quote = $c;
        elseif ($c === '{') $depth++;
        elseif ($c === '}' && --$depth === 0) return $i;
    }
    return null;
}
function run(array $cmd): array {
    $p = proc_open($cmd, [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes);
    if (!is_resource($p)) stop('Cannot execute: '.implode(' ', $cmd));
    fclose($pipes[0]); $out = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $err = stream_get_contents($pipes[2]); fclose($pipes[2]);
    return [proc_close($p), trim((string)$out), trim((string)$err)];
}

if (PHP_SAPI !== 'cli') stop('CLI only.');
if (function_exists('posix_geteuid') && posix_geteuid() !== 0) stop('Run as root.');
$apply = in_array('--apply', $argv, true);
$assetDir = ROOT.'/public/assets';
foreach (['app.css', 'print.js'] as $file) {
    if (!is_file($assetDir.'/'.$file)) stop('Required asset missing: '.$assetDir.'/'.$file);
}
if (!is_file(VHOST)) stop('aaPanel vhost not found: '.VHOST);
$nginx = is_executable('/www/server/nginx/sbin/nginx') ? '/www/server/nginx/sbin/nginx' : '/usr/sbin/nginx';
if (!is_executable($nginx)) stop('Nginx executable not found.');

$source = file_get_contents(VHOST);
if ($source === false) stop('Cannot read vhost.');
preg_match_all('/\\bserver\\s*\\{/i', $source, $matches, PREG_OFFSET_CAPTURE);
$candidates = [];
foreach ($matches[0] as [$match, $offset]) {
    $open = strpos($source, '{', $offset);
    if ($open === false) continue;
    $close = braceEnd($source, $open);
    if ($close === null) continue;
    $block = substr($source, $open + 1, $close - $open - 1);
    if (!preg_match('/\\bserver_name\\s+([^;]+);/i', $block, $m)) continue;
    $names = preg_split('/\\s+/', trim($m[1])) ?: [];
    if (in_array(DOMAIN, $names, true) && preg_match('/\\blisten\\s+[^;]*\\b443\\b[^;]*;/i', $block)) {
        $candidates[] = ['open'=>$open, 'close'=>$close, 'block'=>$block];
    }
}
if (count($candidates) !== 1) stop('Expected exactly one HTTPS server block; found '.count($candidates).'.');
$server = $candidates[0];
$block = $server['block'];
$hasStart = str_contains($block, START);
$hasEnd = str_contains($block, END);
if ($hasStart !== $hasEnd) stop('Incomplete asset markers; manual review required.');
$snippet = "\n    ".START."\n"
    ."    location ^~ /assets/ {\n"
    ."        alias ".ROOT."/public/assets/;\n"
    ."        expires 12h;\n"
    ."        access_log off;\n"
    ."    }\n"
    ."    ".END."\n";
if ($hasStart) {
    if (!str_contains($block, 'location ^~ /assets/') || !str_contains($block, 'alias '.ROOT.'/public/assets/;')) {
        stop('Existing asset block differs from expected configuration; refusing to overwrite.');
    }
    echo "Asset mapping already installed and verified. No changes made.\n";
    exit(0);
}
$insertAt = strpos($block, '# BEGIN DIMENSI MITRA ROUTING');
if ($insertAt === false) stop('Expected routing marker not found; refusing to guess insertion point.');
$updatedBlock = substr($block, 0, $insertAt).$snippet."\n    ".substr($block, $insertAt);
$updated = substr($source, 0, $server['open'] + 1).$updatedBlock.substr($source, $server['close']);
echo "Target: ".VHOST."\n";
echo "Alias: /assets/ -> ".ROOT."/public/assets/\n";
if (!$apply) {
    echo "Dry run passed. No files changed. Re-run with --apply to install.\n";
    exit(0);
}
$backupDir = '/var/backups/dimensi-mitra/nginx';
if (!is_dir($backupDir) && !mkdir($backupDir, 0700, true) && !is_dir($backupDir)) stop('Cannot create backup directory.');
chmod($backupDir, 0700);
$backup = $backupDir.'/mitra.dimensi.net.assets.'.date('Ymd-His').'.bak';
if (!copy(VHOST, $backup)) stop('Backup failed; no changes made.');
chmod($backup, 0600);
$temp = VHOST.'.assets.tmp';
$perms = fileperms(VHOST);
if (file_put_contents($temp, $updated, LOCK_EX) === false) stop('Cannot write temporary vhost.');
if ($perms !== false) chmod($temp, $perms & 0777);
if (!rename($temp, VHOST)) { @unlink($temp); stop('Cannot replace vhost.'); }
[$test, $out, $err] = run([$nginx, '-t']);
if ($test !== 0) {
    copy($backup, VHOST);
    stop('nginx -t failed; original config restored. '.($err ?: $out));
}
[$reload, $out, $err] = run([$nginx, '-s', 'reload']);
if ($reload !== 0) {
    copy($backup, VHOST);
    run([$nginx, '-t']);
    stop('Nginx reload failed; original config restored. '.($err ?: $out));
}
echo "Installed successfully. nginx -t passed; Nginx reloaded.\nBackup: {$backup}\n";
