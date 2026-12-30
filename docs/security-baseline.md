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
