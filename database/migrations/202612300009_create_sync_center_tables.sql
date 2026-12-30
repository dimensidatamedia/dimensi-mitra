-- Durable Sync Center queue and per-router reconciliation state.
CREATE TABLE IF NOT EXISTS sync_jobs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    job_type ENUM('router_health_sales') NOT NULL DEFAULT 'router_health_sales',
    status ENUM('queued', 'running', 'completed', 'partial', 'failed', 'cancelled') NOT NULL DEFAULT 'queued',
    active_job_key VARCHAR(64) GENERATED ALWAYS AS (CASE WHEN status IN ('queued', 'running') THEN job_type ELSE NULL END) STORED,
    requested_by BIGINT UNSIGNED NULL,
    total_routers INT UNSIGNED NOT NULL DEFAULT 0,
    completed_routers INT UNSIGNED NOT NULL DEFAULT 0,
    failed_routers INT UNSIGNED NOT NULL DEFAULT 0,
    started_at DATETIME NULL,
    finished_at DATETIME NULL,
    summary_json JSON NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_sync_jobs_active (active_job_key),
    KEY idx_sync_jobs_queue (status, created_at),
    KEY idx_sync_jobs_requester (requested_by, created_at),
    CONSTRAINT fk_sync_jobs_requester FOREIGN KEY (requested_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sync_job_items (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    sync_job_id BIGINT UNSIGNED NOT NULL,
    router_id BIGINT UNSIGNED NOT NULL,
    status ENUM('queued', 'running', 'completed', 'failed') NOT NULL DEFAULT 'queued',
    observed_vouchers INT UNSIGNED NOT NULL DEFAULT 0,
    new_sales INT UNSIGNED NOT NULL DEFAULT 0,
    existing_sales INT UNSIGNED NOT NULL DEFAULT 0,
    error_message VARCHAR(500) NULL,
    started_at DATETIME NULL,
    finished_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_sync_job_router (sync_job_id, router_id),
    KEY idx_sync_items_queue (status, created_at),
    CONSTRAINT fk_sync_items_job FOREIGN KEY (sync_job_id) REFERENCES sync_jobs(id) ON DELETE CASCADE,
    CONSTRAINT fk_sync_items_router FOREIGN KEY (router_id) REFERENCES routers(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS router_sync_states (
    router_id BIGINT UNSIGNED NOT NULL,
    last_attempted_at DATETIME NULL,
    last_success_at DATETIME NULL,
    last_error VARCHAR(500) NULL,
    last_observed_vouchers INT UNSIGNED NOT NULL DEFAULT 0,
    last_new_sales INT UNSIGNED NOT NULL DEFAULT 0,
    last_existing_sales INT UNSIGNED NOT NULL DEFAULT 0,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (router_id),
    CONSTRAINT fk_router_sync_state_router FOREIGN KEY (router_id) REFERENCES routers(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
