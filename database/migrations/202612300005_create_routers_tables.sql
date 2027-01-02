-- MikroTik management endpoints are private VPN addresses only.
-- Never expose API credentials in SELECT/list responses.
CREATE TABLE IF NOT EXISTS routers (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    code VARCHAR(40) NOT NULL,
    name VARCHAR(120) NOT NULL,
    routeros_version ENUM('v6', 'v7', 'unknown') NOT NULL DEFAULT 'unknown',
    vpn_address VARCHAR(45) NOT NULL,
    api_port SMALLINT UNSIGNED NOT NULL DEFAULT 8728,
    api_tls TINYINT(1) NOT NULL DEFAULT 0,
    api_username VARCHAR(128) NOT NULL,
    api_password_ciphertext TEXT NOT NULL,
    status ENUM('active', 'inactive', 'maintenance') NOT NULL DEFAULT 'active',
    last_connected_at DATETIME NULL,
    last_connection_error VARCHAR(500) NULL,
    created_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_routers_code (code),
    UNIQUE KEY uq_routers_vpn_endpoint (vpn_address, api_port),
    KEY idx_routers_status (status),
    CONSTRAINT fk_routers_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT chk_routers_api_port CHECK (api_port BETWEEN 1 AND 65535),
    CONSTRAINT chk_routers_api_tls_port CHECK ((api_tls = 0 AND api_port = 8728) OR (api_tls = 1 AND api_port = 8729))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS router_agent_assignments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    router_id BIGINT UNSIGNED NOT NULL,
    agent_id BIGINT UNSIGNED NOT NULL,
    assigned_by BIGINT UNSIGNED NULL,
    assigned_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ended_at DATETIME NULL,
    ended_by BIGINT UNSIGNED NULL,
    active_router_id BIGINT UNSIGNED GENERATED ALWAYS AS (
        CASE WHEN ended_at IS NULL THEN router_id ELSE NULL END
    ) STORED,
    PRIMARY KEY (id),
    UNIQUE KEY uq_router_active_assignment (active_router_id),
    KEY idx_router_assignment_agent (agent_id, ended_at),
    KEY idx_router_assignment_history (router_id, assigned_at),
    CONSTRAINT fk_router_assignment_router FOREIGN KEY (router_id) REFERENCES routers(id) ON DELETE RESTRICT,
    CONSTRAINT fk_router_assignment_agent FOREIGN KEY (agent_id) REFERENCES agents(id) ON DELETE RESTRICT,
    CONSTRAINT fk_router_assignment_actor FOREIGN KEY (assigned_by) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_router_assignment_ender FOREIGN KEY (ended_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
