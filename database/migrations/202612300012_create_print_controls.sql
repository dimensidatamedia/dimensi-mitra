-- Global print controls and non-executable report template configuration.
CREATE TABLE IF NOT EXISTS app_settings (
    setting_key VARCHAR(100) NOT NULL,
    setting_value VARCHAR(500) NOT NULL,
    updated_by BIGINT UNSIGNED NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (setting_key),
    CONSTRAINT fk_app_settings_updater FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS print_templates (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    template_key VARCHAR(80) NOT NULL,
    display_name VARCHAR(150) NOT NULL,
    page_size ENUM('A4', 'LETTER') NOT NULL DEFAULT 'A4',
    orientation ENUM('portrait', 'landscape') NOT NULL DEFAULT 'portrait',
    header_text VARCHAR(180) NOT NULL DEFAULT 'DIMENSI MITRA',
    footer_text VARCHAR(255) NOT NULL DEFAULT 'Dokumen ini diterbitkan melalui DIMENSI MITRA.',
    show_summary TINYINT(1) NOT NULL DEFAULT 1,
    show_details TINYINT(1) NOT NULL DEFAULT 1,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    updated_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_print_templates_key (template_key),
    CONSTRAINT fk_print_templates_updater FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO app_settings (setting_key, setting_value) VALUES
('printing_enabled', '0'),
('printing_superadmin_enabled', '1'),
('printing_mitra_enabled', '0')
ON DUPLICATE KEY UPDATE setting_key = VALUES(setting_key);

INSERT INTO print_templates
(template_key, display_name, page_size, orientation, header_text, footer_text, show_summary, show_details, is_active)
VALUES
('sales_summary', 'Laporan Penjualan', 'A4', 'portrait', 'DIMENSI MITRA', 'Dokumen ini diterbitkan melalui DIMENSI MITRA.', 1, 1, 1)
ON DUPLICATE KEY UPDATE template_key = VALUES(template_key);

INSERT INTO permissions (name, slug, module, description) VALUES
('Manage global print controls and templates', 'printing.manage', 'printing', 'Configure global print access and safe report template options.')
ON DUPLICATE KEY UPDATE name = VALUES(name), module = VALUES(module), description = VALUES(description);

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.slug = 'printing.manage'
WHERE r.slug = 'superadmin';
