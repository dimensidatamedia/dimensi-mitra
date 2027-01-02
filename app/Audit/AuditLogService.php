<?php

declare(strict_types=1);

namespace App\Audit;

use PDO;

final class AuditLogService
{
    public function __construct(private readonly PDO $db)
    {
    }

    public function search(string $term = '', string $action = '', int $page = 1, int $perPage = 50): array
    {
        $page = max(1, $page);
        $perPage = max(10, min(100, $perPage));
        $where = [];
        $params = [];
        if ($term !== '') {
            $where[] = '(CAST(l.id AS CHAR) = :id_term OR u.email LIKE :term OR l.subject_id LIKE :term_subject)';
            $params['id_term'] = ctype_digit($term) ? $term : '-1';
            $params['term'] = '%' . mb_substr($term, 0, 100) . '%';
            $params['term_subject'] = '%' . mb_substr($term, 0, 100) . '%';
        }
        if ($action !== '') {
            $where[] = 'l.action = :action';
            $params['action'] = mb_substr($action, 0, 120);
        }
        $clause = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
        $count = $this->db->prepare(
            'SELECT COUNT(*) FROM audit_logs l LEFT JOIN users u ON u.id = l.actor_user_id' . $clause
        );
        $count->execute($params);
        $total = (int) $count->fetchColumn();

        $query = $this->db->prepare(
            'SELECT l.id, l.actor_user_id, u.name AS actor_name, u.email AS actor_email,
                l.action, l.subject_type, l.subject_id, l.metadata_json, l.ip_hash,
                l.user_agent, l.created_at
             FROM audit_logs l LEFT JOIN users u ON u.id = l.actor_user_id' . $clause . '
             ORDER BY l.id DESC LIMIT :limit OFFSET :offset'
        );
        foreach ($params as $key => $value) $query->bindValue(':' . $key, $value);
        $query->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $query->bindValue(':offset', ($page - 1) * $perPage, PDO::PARAM_INT);
        $query->execute();
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $metadata = json_decode((string) $row['metadata_json'], true);
            $row['metadata'] = is_array($metadata) ? $this->redact($metadata) : [];
            unset($row['metadata_json']);
        }
        unset($row);
        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'per_page' => $perPage];
    }

    private function redact(array $data): array
    {
        // Normalize separators and casing so apiKey, api_key, and API-KEY are treated equally.
        $sensitive = [
            'password', 'secret', 'token', 'credential', 'apikey',
            'privatekey', 'authorization', 'bearer', 'accesskey',
            'clientkey', 'cookie', 'sessionid',
        ];
        foreach ($data as $key => $value) {
            $normalized = strtolower((string) preg_replace('/[^a-zA-Z0-9]/', '', (string) $key));
            foreach ($sensitive as $needle) {
                if (str_contains($normalized, $needle)) {
                    $data[$key] = '[REDACTED]';
                    continue 2;
                }
            }
            if (is_array($value)) $data[$key] = $this->redact($value);
        }
        return $data;
    }
}
