-- Add an IP-leading index for account-independent login throttling.
ALTER TABLE login_attempts
    ADD INDEX idx_login_attempts_ip_window (ip_hash, attempted_at, succeeded);
