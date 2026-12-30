-- Durable, deduplicated read-only RouterOS inventory discrepancies.
CREATE TABLE IF NOT EXISTS sync_anomalies (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    router_id BIGINT UNSIGNED NOT NULL,
    voucher_id BIGINT UNSIGNED NULL,
    anomaly_type ENUM(
        'sql_missing_on_router',
        'router_unknown_user',
        'profile_mismatch',
        'comment_mismatch',
        'disabled_mismatch',
        'duplicate_router_username'
    ) NOT NULL,
    severity ENUM('warning', 'critical') NOT NULL DEFAULT 'warning',
    fingerprint CHAR(64) NOT NULL,
    status ENUM('open', 'resolved') NOT NULL DEFAULT 'open',
    active_fingerprint CHAR(64) NULL,
    username VARCHAR(64) NOT NULL,
    details_json JSON NOT NULL,
    first_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    occurrences INT UNSIGNED NOT NULL DEFAULT 1,
    resolved_at DATETIME NULL,
    resolved_by BIGINT UNSIGNED NULL,
    resolution_note VARCHAR(500) NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_sync_anomalies_active_fingerprint (active_fingerprint),
    KEY idx_sync_anomalies_router_status (router_id, status, last_seen_at),
    KEY idx_sync_anomalies_voucher (voucher_id, status),
    KEY idx_sync_anomalies_type (anomaly_type, status),
    CONSTRAINT fk_sync_anomalies_router FOREIGN KEY (router_id) REFERENCES routers(id) ON DELETE RESTRICT,
    CONSTRAINT fk_sync_anomalies_voucher FOREIGN KEY (voucher_id) REFERENCES vouchers(id) ON DELETE SET NULL,
    CONSTRAINT fk_sync_anomalies_resolver FOREIGN KEY (resolved_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO permissions (name, slug, module, description)
VALUES ('Manage sync anomalies', 'sync.anomalies.manage', 'sync', 'Review and manually resolve router inventory anomalies.')
ON DUPLICATE KEY UPDATE name = VALUES(name), module = VALUES(module), description = VALUES(description);

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.slug = 'sync.anomalies.manage'
WHERE r.slug = 'superadmin';
