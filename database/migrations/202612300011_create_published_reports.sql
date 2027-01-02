-- Published report snapshots are immutable revisions. Mitra access is read-only.
CREATE TABLE IF NOT EXISTS published_reports (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    agent_id BIGINT UNSIGNED NOT NULL,
    report_type ENUM('sales_summary') NOT NULL DEFAULT 'sales_summary',
    title VARCHAR(180) NOT NULL,
    period_start DATE NOT NULL,
    period_end DATE NOT NULL,
    status ENUM('published', 'withdrawn') NOT NULL DEFAULT 'published',
    created_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_published_report_scope (agent_id, report_type, period_start, period_end),
    KEY idx_published_reports_agent_status (agent_id, status, created_at),
    CONSTRAINT fk_published_reports_agent FOREIGN KEY (agent_id) REFERENCES agents(id) ON DELETE RESTRICT,
    CONSTRAINT fk_published_reports_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT chk_published_report_period CHECK (period_end >= period_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS published_report_revisions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    report_id BIGINT UNSIGNED NOT NULL,
    revision_no INT UNSIGNED NOT NULL,
    snapshot_json JSON NOT NULL,
    published_by BIGINT UNSIGNED NULL,
    published_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_published_report_revision (report_id, revision_no),
    KEY idx_published_report_revision_date (report_id, published_at),
    CONSTRAINT fk_published_report_revision_report FOREIGN KEY (report_id) REFERENCES published_reports(id) ON DELETE RESTRICT,
    CONSTRAINT fk_published_report_revision_publisher FOREIGN KEY (published_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO permissions (name, slug, module, description) VALUES
('View published reports', 'reports.view', 'reports', 'View reports published to the authenticated Mitra.'),
('Publish reports', 'reports.publish', 'reports', 'Publish or withdraw read-only report snapshots.')
ON DUPLICATE KEY UPDATE name = VALUES(name), module = VALUES(module), description = VALUES(description);

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.slug = 'reports.publish'
WHERE r.slug = 'superadmin';

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.slug = 'reports.view'
WHERE r.slug = 'mitra';
