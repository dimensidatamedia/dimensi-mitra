<?php

declare(strict_types=1);

namespace App\Routers;

use RuntimeException;

final class RouterOsApiClient
{
    private const MAX_WORD_BYTES = 1_048_576;
    private const MAX_SENTENCE_BYTES = 2_097_152;
    private const MAX_SENTENCE_WORDS = 256;
    private const MAX_REPLY_BYTES = 33_554_432;
    private const MAX_REPLY_SENTENCES = 100_000;

    private $stream = null;

    public function __construct(
        private readonly string $address,
        private readonly int $port,
        private readonly bool $tls,
        private readonly int $timeoutSeconds = 5
    ) {
        if ($timeoutSeconds < 1 || $timeoutSeconds > 30) {
            throw new RuntimeException('Timeout koneksi router tidak valid.');
        }
    }

    public function connect(string $username, string $password): array
    {
        $this->openSocket();
        try {
            $this->authenticate($username, $password);
            $resource = $this->talk(['/system/resource/print']);
            if ($this->findSentence($resource, '!done') === null) {
                throw new RuntimeException($this->trapMessage($resource) ?? 'Router tidak merespons perintah resource.');
            }

            $record = $this->findSentence($resource, '!re') ?? [];
            return [
                'identity' => $record['board-name'] ?? 'MikroTik',
                'version' => $record['version'] ?? null,
                'uptime' => $record['uptime'] ?? null,
                'architecture' => $record['architecture-name'] ?? null,
                'version_family' => RouterOsCompatibility::family(isset($record['version']) ? (string) $record['version'] : null),
            ];
        } finally {
            $this->close();
        }
    }

    /**
     * Read-only monitoring snapshot for the router dashboard.
     *
     * @return array{identity:string,resource:array<string,string>,interfaces:list<array<string,string>>}
     */
    public function readMonitoringSnapshot(string $username, string $password): array
    {
        $this->openSocket();
        try {
            $this->authenticateFromCredentials($username, $password);

            $resourceReply = $this->talk(['/system/resource/print']);
            if ($this->findSentence($resourceReply, '!done') === null) {
                throw new RuntimeException($this->trapMessage($resourceReply) ?? 'Gagal membaca resource MikroTik.');
            }
            $resource = $this->findSentence($resourceReply, '!re') ?? [];

            $identityReply = $this->talk(['/system/identity/print']);
            if ($this->findSentence($identityReply, '!done') === null) {
                throw new RuntimeException($this->trapMessage($identityReply) ?? 'Gagal membaca identity MikroTik.');
            }
            $identityRecord = $this->findSentence($identityReply, '!re') ?? [];

            // RouterBOARD details are optional: CHR and some virtual devices may not expose them.
            $boardReply = $this->talk(['/system/routerboard/print']);
            $boardRecord = $this->findSentence($boardReply, '!re') ?? [];

            $interfaceReply = $this->talk(['/interface/print']);
            if ($this->findSentence($interfaceReply, '!done') === null) {
                throw new RuntimeException($this->trapMessage($interfaceReply) ?? 'Gagal membaca interface MikroTik.');
            }

            $interfaces = [];
            foreach ($interfaceReply as $sentence) {
                if (($sentence['!type'] ?? null) !== '!re') continue;
                $interfaces[] = [
                    'name' => (string) ($sentence['name'] ?? '-'),
                    'type' => (string) ($sentence['type'] ?? '-'),
                    'running' => (string) ($sentence['running'] ?? 'false'),
                    'disabled' => (string) ($sentence['disabled'] ?? 'false'),
                    'mac_address' => (string) ($sentence['mac-address'] ?? ''),
                    'rx_byte' => (string) ($sentence['rx-byte'] ?? ''),
                    'tx_byte' => (string) ($sentence['tx-byte'] ?? ''),
                ];
            }

            $allowedResourceFields = [
                'version', 'board-name', 'architecture-name', 'uptime',
                'cpu-load', 'cpu-count', 'cpu-frequency',
                'free-memory', 'total-memory', 'free-hdd-space', 'total-hdd-space',
            ];
            $safeResource = [];
            foreach ($allowedResourceFields as $field) {
                if (isset($resource[$field])) $safeResource[$field] = (string) $resource[$field];
            }

            return [
                'identity' => (string) ($identityRecord['name'] ?? 'MikroTik'),
                'serial_number' => (string) ($boardRecord['serial-number'] ?? ''),
                'resource' => $safeResource,
                'interfaces' => $interfaces,
            ];
        } finally {
            $this->close();
        }
    }

    public function addHotspotUser(
        string $apiUsername,
        string $apiPassword,
        string $voucherUsername,
        string $voucherPassword,
        string $profile,
        int $validitySeconds,
        int $dataLimitBytes,
        string $comment
    ): void {
        if ($apiUsername === '' || $apiPassword === '' || $voucherUsername === '' || $voucherPassword === '' || $profile === '') {
            throw new RuntimeException('Username, password, dan profil voucher wajib diisi.');
        }
        if ($validitySeconds < 0 || $dataLimitBytes < 0) {
            throw new RuntimeException('Batas voucher tidak valid.');
        }

        $this->openSocket();
        try {
            // RouterOS creates the account only after a successful API login.
            $this->authenticateFromCredentials($apiUsername, $apiPassword);
            $words = [
                '/ip/hotspot/user/add',
                '=name=' . $voucherUsername,
                '=password=' . $voucherPassword,
                '=profile=' . $profile,
                '=comment=' . $comment,
                '=disabled=no',
            ];
            if ($validitySeconds > 0) {
                $words[] = '=limit-uptime=' . $this->formatRouterDuration($validitySeconds);
            }
            if ($dataLimitBytes > 0) {
                $words[] = '=limit-bytes-total=' . $dataLimitBytes;
            }

            $result = $this->talk($words);
            if ($this->findSentence($result, '!done') === null) {
                throw new RuntimeException($this->trapMessage($result) ?? 'RouterOS menolak pembuatan voucher.');
            }
        } finally {
            $this->close();
        }
    }

    /**
     * Returns DIMENSI MITRA vouchers that have accumulated usage on this router.
     * RouterOS user counters are used as the sync observation; SQL enforces one sale per voucher.
     */
    public function listUsedDimensiVoucherUsers(string $apiUsername, string $apiPassword): array
    {
        $this->openSocket();
        try {
            $this->authenticateFromCredentials($apiUsername, $apiPassword);
            $result = $this->talk(['/ip/hotspot/user/print', '?comment~dimensi-mitra']);
            if ($this->findSentence($result, '!done') === null) {
                throw new RuntimeException($this->trapMessage($result) ?? 'Gagal membaca statistik voucher Hotspot.');
            }

            $users = [];
            foreach ($result as $sentence) {
                if (($sentence['!type'] ?? null) !== '!re') continue;
                $username = (string) ($sentence['name'] ?? '');
                $comment = (string) ($sentence['comment'] ?? '');
                if ($username === '' || !str_starts_with($comment, 'dimensi-mitra|')) continue;
                if (($sentence['disabled'] ?? 'false') === 'true') continue;

                $uptime = (string) ($sentence['uptime'] ?? '0s');
                $bytesIn = max(0, (int) ($sentence['bytes-in'] ?? 0));
                $bytesOut = max(0, (int) ($sentence['bytes-out'] ?? 0));
                if (!RouterOsCompatibility::hasUsage($uptime, $bytesIn, $bytesOut)) continue;

                $users[] = [
                    'username' => $username,
                    'comment' => $comment,
                    'uptime' => $uptime,
                    'bytes_in' => $bytesIn,
                    'bytes_out' => $bytesOut,
                ];
            }
            return $users;
        } finally {
            $this->close();
        }
    }

    /**
     * Read every DIMENSI MITRA Hotspot user, including disabled and unused users.
     * This endpoint is deliberately read-only and does not expose voucher passwords.
     */
    public function listDimensiVoucherInventory(string $apiUsername, string $apiPassword): array
    {
        $this->openSocket();
        try {
            $this->authenticateFromCredentials($apiUsername, $apiPassword);
            $result = $this->talk(['/ip/hotspot/user/print', '?comment~dimensi-mitra']);
            if ($this->findSentence($result, '!done') === null) {
                throw new RuntimeException($this->trapMessage($result) ?? 'Gagal membaca inventaris voucher Hotspot.');
            }

            $users = [];
            foreach ($result as $sentence) {
                if (($sentence['!type'] ?? null) !== '!re') continue;
                $username = (string) ($sentence['name'] ?? '');
                $comment = (string) ($sentence['comment'] ?? '');
                if ($username === '' || !str_starts_with($comment, 'dimensi-mitra|')) continue;
                $users[] = [
                    'username' => $username,
                    'profile' => (string) ($sentence['profile'] ?? ''),
                    'comment' => $comment,
                    'disabled' => (string) ($sentence['disabled'] ?? 'false'),
                    'router_id' => (string) ($sentence['.id'] ?? ''),
                    'uptime' => (string) ($sentence['uptime'] ?? '0s'),
                    'bytes_in' => (int) ($sentence['bytes-in'] ?? 0),
                    'bytes_out' => (int) ($sentence['bytes-out'] ?? 0),
                ];
            }
            return $users;
        } finally {
            $this->close();
        }
    }

    /**
     * Read Hotspot profile names without changing router configuration.
     *
     * @return list<string>
     */
    public function listHotspotProfiles(string $apiUsername, string $apiPassword): array
    {
        $this->openSocket();
        try {
            $this->authenticateFromCredentials($apiUsername, $apiPassword);
            $result = $this->talk(['/ip/hotspot/user/profile/print']);
            if ($this->findSentence($result, '!done') === null) {
                throw new RuntimeException($this->trapMessage($result) ?? 'Gagal membaca daftar profil Hotspot router.');
            }

            $profiles = [];
            foreach ($result as $sentence) {
                if (($sentence['!type'] ?? null) !== '!re') continue;
                $name = trim((string) ($sentence['name'] ?? ''));
                if ($name !== '') $profiles[$name] = true;
            }
            $names = array_keys($profiles);
            sort($names, SORT_NATURAL | SORT_FLAG_CASE);
            return $names;
        } finally {
            $this->close();
        }
    }

    public function hasHotspotProfile(string $apiUsername, string $apiPassword, string $profileName): bool
    {
        if ($profileName === '') return false;
        $this->openSocket();
        try {
            $this->authenticateFromCredentials($apiUsername, $apiPassword);
            $result = $this->talk(['/ip/hotspot/user/profile/print', '?name=' . $profileName]);
            if ($this->findSentence($result, '!done') === null) {
                throw new RuntimeException($this->trapMessage($result) ?? 'Gagal membaca profil Hotspot router.');
            }
            foreach ($result as $sentence) {
                if (($sentence['!type'] ?? null) === '!re' && ($sentence['name'] ?? null) === $profileName) {
                    return true;
                }
            }
            return false;
        } finally {
            $this->close();
        }
    }

    private function authenticateFromCredentials(string $apiUsername, string $apiPassword): void
    {
        $login = $this->talk(['/login', '=name=' . $apiUsername, '=password=' . $apiPassword]);
        $done = $this->findSentence($login, '!done');

        if ($done !== null && isset($done['ret'])) {
            $response = RouterOsCompatibility::legacyLoginResponse($apiPassword, (string) $done['ret']);
            $login = $this->talk(['/login', '=name=' . $apiUsername, '=response=' . $response]);
        }

        if ($this->findSentence($login, '!done') === null) {
            throw new RuntimeException($this->trapMessage($login) ?? 'Autentikasi API router gagal.');
        }
    }

    private function authenticate(string $username, string $password): void
    {
        $this->authenticateFromCredentials($username, $password);
    }

    private function formatRouterDuration(int $seconds): string
    {
        $days = intdiv($seconds, 86400);
        $seconds %= 86400;
        $hours = intdiv($seconds, 3600);
        $seconds %= 3600;
        $minutes = intdiv($seconds, 60);
        $seconds %= 60;

        return ($days > 0 ? $days . 'd' : '') .
            ($hours > 0 ? $hours . 'h' : '') .
            ($minutes > 0 ? $minutes . 'm' : '') .
            ($seconds > 0 ? $seconds . 's' : '');
    }

    private function socketUri(): string
    {
        $host = filter_var($this->address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
            ? '[' . $this->address . ']'
            : $this->address;

        return ($this->tls ? 'tls' : 'tcp') . '://' . $host . ':' . $this->port;
    }

    private function openSocket(): void
    {
        $scheme = $this->tls ? 'tls' : 'tcp';
        $contextOptions = [];
        if ($this->tls) {
            $contextOptions['ssl'] = [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'peer_name' => (string) ($_ENV['ROUTER_API_TLS_PEER_NAME'] ?? $this->address),
                'allow_self_signed' => false,
            ];
            $caFile = (string) ($_ENV['ROUTER_API_CA_FILE'] ?? '');
            if ($caFile !== '') {
                if (!is_file($caFile) || !is_readable($caFile)) {
                    throw new RuntimeException('File CA Router API tidak dapat dibaca.');
                }
                $contextOptions['ssl']['cafile'] = $caFile;
            }
        }

        $context = stream_context_create($contextOptions);
        $errno = 0;
        $error = '';
        $stream = @stream_socket_client(
            $this->socketUri(),
            $errno,
            $error,
            $this->timeoutSeconds,
            STREAM_CLIENT_CONNECT,
            $context
        );

        if (!is_resource($stream)) {
            throw new RuntimeException('Koneksi ke router gagal (code ' . $errno . ').');
        }

        stream_set_timeout($stream, $this->timeoutSeconds);
        $this->stream = $stream;
    }

    private function talk(array $words): array
    {
        $this->writeSentence($words);
        $sentences = [];

        $replyBytes = 0;
        while (true) {
            $sentence = $this->readSentence();
            if ($sentence === []) {
                throw new RuntimeException('Respons API RouterOS berisi kalimat kosong yang tidak valid.');
            }

            if (count($sentences) >= self::MAX_REPLY_SENTENCES) {
                throw new RuntimeException('Respons API RouterOS melampaui batas ukuran yang diizinkan.');
            }
            foreach ($sentence as $word) {
                $replyBytes += strlen($word);
                if ($replyBytes > self::MAX_REPLY_BYTES) {
                    throw new RuntimeException('Respons API RouterOS melampaui batas ukuran yang diizinkan.');
                }
            }

            $parsed = $this->parseSentence($sentence);
            $sentences[] = $parsed;

            // RouterOS may send !trap followed by !done. Drain the complete
            // sentence so a later command cannot consume a stale reply terminator.
            if ($sentence[0] === '!done' || $sentence[0] === '!fatal') {
                return $sentences;
            }
        }
    }

    private function writeSentence(array $words): void
    {
        if (count($words) > self::MAX_SENTENCE_WORDS) {
            throw new RuntimeException('Kalimat API RouterOS memiliki terlalu banyak kata.');
        }
        $totalBytes = 0;
        foreach ($words as $word) {
            $length = strlen($word);
            $totalBytes += $length;
            if ($length > self::MAX_WORD_BYTES || $totalBytes > self::MAX_SENTENCE_BYTES) {
                throw new RuntimeException('Kalimat API RouterOS melampaui batas ukuran yang diizinkan.');
            }
            $this->writeAll($this->encodeLength($length) . $word);
        }
        $this->writeAll("\x00");
    }

    private function readSentence(): array
    {
        $words = [];
        $totalBytes = 0;
        while (true) {
            $length = $this->readLength();
            if ($length === 0) return $words;
            if ($length > self::MAX_WORD_BYTES || count($words) >= self::MAX_SENTENCE_WORDS) {
                throw new RuntimeException('Kalimat API RouterOS melampaui batas ukuran yang diizinkan.');
            }
            $totalBytes += $length;
            if ($totalBytes > self::MAX_SENTENCE_BYTES) {
                throw new RuntimeException('Kalimat API RouterOS melampaui batas ukuran yang diizinkan.');
            }
            $word = $this->readExact($length);
            $words[] = $word;
        }
    }

    private function encodeLength(int $length): string
    {
        if ($length < 0 || $length > 0xffffffff) {
            throw new RuntimeException('Panjang kata API RouterOS berada di luar rentang protokol.');
        }
        if ($length < 0x80) return chr($length);
        if ($length < 0x4000) return chr(($length >> 8) | 0x80) . chr($length & 0xff);
        if ($length < 0x200000) return chr(($length >> 16) | 0xc0) . chr(($length >> 8) & 0xff) . chr($length & 0xff);
        if ($length < 0x10000000) {
            return chr(($length >> 24) | 0xe0) . chr(($length >> 16) & 0xff) .
                chr(($length >> 8) & 0xff) . chr($length & 0xff);
        }

        return "\xf0" . pack('N', $length);
    }

    private function readLength(): int
    {
        $first = ord($this->readExact(1));
        if (($first & 0x80) === 0) return $first;
        if (($first & 0xc0) === 0x80) {
            return (($first & 0x3f) << 8) | ord($this->readExact(1));
        }
        if (($first & 0xe0) === 0xc0) {
            return (($first & 0x1f) << 16) | (ord($this->readExact(1)) << 8) | ord($this->readExact(1));
        }
        if (($first & 0xf0) === 0xe0) {
            return (($first & 0x0f) << 24) | (ord($this->readExact(1)) << 16) |
                (ord($this->readExact(1)) << 8) | ord($this->readExact(1));
        }
        if ($first === 0xf0) {
            $unpacked = unpack('Nlength', $this->readExact(4));
            return (int) $unpacked['length'];
        }

        throw new RuntimeException('Panjang paket API RouterOS tidak valid.');
    }

    private function readExact(int $length): string
    {
        if (!is_resource($this->stream)) throw new RuntimeException('Socket router belum aktif.');
        $data = '';
        while (strlen($data) < $length) {
            $chunk = fread($this->stream, $length - strlen($data));
            if ($chunk === false || $chunk === '') {
                $meta = stream_get_meta_data($this->stream);
                throw new RuntimeException(!empty($meta['timed_out']) ? 'Koneksi router timeout.' : 'Koneksi router terputus.');
            }
            $data .= $chunk;
        }
        return $data;
    }

    private function writeAll(string $data): void
    {
        if (!is_resource($this->stream)) throw new RuntimeException('Socket router belum aktif.');
        $offset = 0;
        while ($offset < strlen($data)) {
            $written = fwrite($this->stream, substr($data, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('Gagal mengirim data ke router.');
            }
            $offset += $written;
        }
    }

    private function parseSentence(array $words): array
    {
        $result = ['!type' => array_shift($words)];
        foreach ($words as $word) {
            if (str_starts_with($word, '=')) {
                $separator = strpos($word, '=', 1);
                if ($separator !== false) {
                    $result[substr($word, 1, $separator - 1)] = substr($word, $separator + 1);
                }
            }
        }
        return $result;
    }

    private function findSentence(array $sentences, string $type): ?array
    {
        foreach ($sentences as $sentence) {
            if (($sentence['!type'] ?? null) === $type) return $sentence;
        }
        return null;
    }

    private function trapMessage(array $sentences): ?string
    {
        $trap = $this->findSentence($sentences, '!trap') ?? $this->findSentence($sentences, '!fatal');
        return isset($trap['message']) ? (string) $trap['message'] : null;
    }

    private function close(): void
    {
        if (is_resource($this->stream)) fclose($this->stream);
        $this->stream = null;
    }

    public function __destruct()
    {
        $this->close();
    }
}
