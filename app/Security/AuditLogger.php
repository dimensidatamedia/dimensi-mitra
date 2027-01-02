<?php

declare(strict_types=1);

namespace App\Security;

use PDO;

final class AuditLogger
{
    public function __construct(private readonly PDO $db)
    {
    }

    public function record(
        ?int $actorId,
        string $action,
        ?string $subjectType = null,
        ?string $subjectId = null,
        array $metadata = []
    ): void {
        $statement = $this->db->prepare(
            'INSERT INTO audit_logs
                (actor_user_id, action, subject_type, subject_id, metadata_json, ip_hash, user_agent, created_at)
             VALUES
                (:actor_id, :action, :subject_type, :subject_id, :metadata, :ip_hash, :user_agent, UTC_TIMESTAMP())'
        );

        $key = (string) ($_ENV['APP_KEY'] ?? '');
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $ipHash = strlen($key) >= 32 && $ip !== ''
            ? hash_hmac('sha256', $ip, $key)
            : null;

        $statement->execute([
            'actor_id' => $actorId,
            'action' => mb_substr($action, 0, 120),
            'subject_type' => $subjectType === null ? null : mb_substr($subjectType, 0, 80),
            'subject_id' => $subjectId === null ? null : mb_substr($subjectId, 0, 100),
            'metadata' => json_encode(AuditMetadataRedactor::redact($metadata), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'ip_hash' => $ipHash,
            'user_agent' => mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500),
        ]);
    }
}
