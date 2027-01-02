<?php

declare(strict_types=1);

namespace App\Security;

use PDO;

final class LoginThrottle
{
    public function __construct(
        private readonly PDO $db,
        private readonly int $maxAttempts = 8,
        private readonly int $windowMinutes = 15,
        private readonly int $maxIpAttempts = 40
    ) {
    }

    public function isBlocked(string $email, string $ip): bool
    {
        [$emailHash, $ipHash] = $this->identifiers($email, $ip);

        // Account throttling follows the account across source IPs.
        $accountStatement = $this->db->prepare(
            "SELECT COUNT(*) FROM login_attempts
             WHERE email_hash = :email_hash
               AND succeeded = 0
               AND attempted_at >= (UTC_TIMESTAMP() - INTERVAL :window MINUTE)"
        );
        $accountStatement->bindValue(':email_hash', $emailHash);
        $accountStatement->bindValue(':window', $this->windowMinutes, PDO::PARAM_INT);
        $accountStatement->execute();
        if ((int) $accountStatement->fetchColumn() >= $this->maxAttempts) {
            return true;
        }

        // Also cap failed attempts from one source IP across many account names.
        // A dedicated leading index keeps this check efficient at scale.
        $ipStatement = $this->db->prepare(
            "SELECT COUNT(*) FROM login_attempts
             WHERE ip_hash = :ip_hash
               AND succeeded = 0
               AND attempted_at >= (UTC_TIMESTAMP() - INTERVAL :window MINUTE)"
        );
        $ipStatement->bindValue(':ip_hash', $ipHash);
        $ipStatement->bindValue(':window', $this->windowMinutes, PDO::PARAM_INT);
        $ipStatement->execute();

        return (int) $ipStatement->fetchColumn() >= $this->maxIpAttempts;
    }

    public function record(string $email, string $ip, bool $succeeded): void
    {
        [$emailHash, $ipHash] = $this->identifiers($email, $ip);
        $statement = $this->db->prepare(
            'INSERT INTO login_attempts (email_hash, ip_hash, succeeded, attempted_at)
             VALUES (:email_hash, :ip_hash, :succeeded, UTC_TIMESTAMP())'
        );
        $statement->execute([
            'email_hash' => $emailHash,
            'ip_hash' => $ipHash,
            'succeeded' => $succeeded ? 1 : 0,
        ]);

        // Old rows no longer contribute to the 15-minute throttle window.
        // Prune in small batches so an attack cannot grow this operational table forever.
        $this->db->exec(
            "DELETE FROM login_attempts
             WHERE attempted_at < (UTC_TIMESTAMP() - INTERVAL 24 HOUR)
             ORDER BY attempted_at ASC
             LIMIT 500"
        );
    }

    private function identifiers(string $email, string $ip): array
    {
        $key = (string) ($_ENV['APP_KEY'] ?? '');

        if (strlen($key) < 32) {
            throw new \RuntimeException('APP_KEY must be configured before login throttling is used.');
        }

        return [
            hash_hmac('sha256', mb_strtolower(trim($email)), $key),
            hash_hmac('sha256', $ip, $key),
        ];
    }
}
