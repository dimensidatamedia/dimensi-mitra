-- Hotspot packages define the commercial offer; router profile names are mapped separately.
CREATE TABLE IF NOT EXISTS packages (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    code VARCHAR(40) NOT NULL,
    name VARCHAR(120) NOT NULL,
    validity_seconds BIGINT UNSIGNED NOT NULL DEFAULT 0,
    data_limit_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
    hpp_price DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    sell_price DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    status ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
    created_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_packages_code (code),
    KEY idx_packages_status (status, deleted_at),
    CONSTRAINT fk_packages_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT chk_packages_prices CHECK (hpp_price >= 0 AND sell_price >= hpp_price),
    CONSTRAINT chk_packages_limits CHECK (validity_seconds >= 0 AND data_limit_bytes >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS router_package_profiles (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    router_id BIGINT UNSIGNED NOT NULL,
    package_id BIGINT UNSIGNED NOT NULL,
    router_profile_name VARCHAR(120) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_router_package_mapping (router_id, package_id),
    UNIQUE KEY uq_router_profile_name (router_id, router_profile_name),
    CONSTRAINT fk_router_package_router FOREIGN KEY (router_id) REFERENCES routers(id) ON DELETE RESTRICT,
    CONSTRAINT fk_router_package_package FOREIGN KEY (package_id) REFERENCES packages(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
