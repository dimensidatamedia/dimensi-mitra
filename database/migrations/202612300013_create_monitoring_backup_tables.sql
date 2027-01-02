-- Monitoring snapshots, backup catalog, and dedicated permissions.
CREATE TABLE IF NOT EXISTS monitoring_checks (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    check_key VARCHAR(80) NOT NULL,
    status ENUM('ok', 'warning', 'critical') NOT NULL,
    details_json JSON NOT NULL,
    checked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_monitoring_checks_key_time (check_key, checked_at),
    KEY idx_monitoring_checks_time (checked_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS backup_jobs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    status ENUM('running', 'completed', 'failed', 'restored') NOT NULL DEFAULT 'running',
    backup_file VARCHAR(255) NULL,
    file_size_bytes BIGINT UNSIGNED NULL,
    sha256 CHAR(64) NULL,
    encryption VARCHAR(40) NOT NULL DEFAULT 'AES-256-GCM-CHUNKED',
    database_name VARCHAR(128) NOT NULL,
    started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    finished_at DATETIME NULL,
    created_by BIGINT UNSIGNED NULL,
    error_message VARCHAR(500) NULL,
    PRIMARY KEY (id),
    KEY idx_backup_jobs_status_time (status, started_at),
    CONSTRAINT fk_backup_jobs_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO permissions (name, slug, module, description) VALUES
('View monitoring dashboard', 'monitoring.view', 'monitoring', 'View application health and operational queue metrics.'),
('Manage database backups', 'backups.manage', 'backups', 'Create and restore encrypted database backups.'),
('View audit logs', 'audit.view', 'audit', 'View security audit logs and application activity.')
ON DUPLICATE KEY UPDATE name = VALUES(name), module = VALUES(module), description = VALUES(description);

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p
WHERE r.slug = 'superadmin' AND p.slug IN ('monitoring.view', 'backups.manage', 'audit.view');
