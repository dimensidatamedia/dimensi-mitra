# Security Baseline

- Never commit `.env`, passwords, API credentials, VPN private keys, database dumps, or customer data.
- Use Argon2id password hashes; never reversible password encryption.
- Regenerate session IDs after authentication; use Secure, HttpOnly, and SameSite cookies.
- Require CSRF protection for every state-changing browser request.
- Enforce authorization and Mitra row-level scoping in backend services, not only in the UI.
- Use PDO prepared statements and context-aware output escaping.
- Encrypt stored router credentials with an application key stored outside the database.
- Keep RouterOS API reachable only over VPN or a tightly restricted private network.
- Validate TLS certificates whenever TLS is used.
- Record security-sensitive actions in append-only audit history.
- Keep logs free of passwords, tokens, API secrets, and sensitive customer data.
- Back up database and application configuration to an offsite destination and test restores.
- Keep automatic voucher cleanup disabled until sync reconciliation and recovery tests pass.

## Deployment safety

The initial application scaffold is not production-ready. Do not point a public domain at it until authentication, authorization, CSRF, error handling, rate limits, migrations, backups, and security tests are implemented.


## Monitoring, audit, and backup operations

- Public `/health` is a minimal liveness response and does not disclose environment names or infrastructure details.
- Operational checks are available only to users with `monitoring.view`; they record database, Sync Center, router-sync, and backup status history.
- Audit history is searchable by authorized administrators. Metadata keys resembling passwords, tokens, secrets, credentials, API keys, or private keys are redacted recursively in the viewer.
- Database backup files use chunked AES-256-GCM authenticated encryption. The backup encryption key is independent of `APP_KEY` and must be kept outside the repository and separate from the backup files.
- Backup files must be stored outside the public web root with restrictive filesystem permissions. The application does not delete old backups automatically.
- Restore is CLI-only, requires an explicit `--confirm` flag and an exact target database name, and verifies the encrypted file against its catalog checksum and GCM authentication tags.
- A same-host encrypted backup is not disaster recovery. Configure offsite replication and test restoration to an isolated database/host before production readiness.
