# Security baseline

## Included
- Argon2id password hashing and verification.
- Database-backed role/permission lookup; permissions are checked server-side.
- Login, logout, dashboard, account listing, account creation, and account-status routes in `public/index.php`.
- Authentication and permission guards on protected routes/actions.
- Session ID rotation after authentication; HttpOnly and SameSite=Lax cookies.
- Session-bound CSRF tokens on login, logout, account creation, and account-status changes.
- Database-backed login throttling (8 failed attempts per email+IP pair in 15 minutes).
- Audit events for authentication and account create/status-change actions.
- Controlled CLI-only first Superadmin provisioning; password is prompted interactively.
- Mitra role receives dashboard, sales-view, and assigned-router read permissions only. Agent directory access is reserved for platform administrators.
- Router inventory accepts private RFC1918/IPv6 ULA VPN addresses only.
- Router API credentials are encrypted with AES-256-GCM using a key derived from APP_KEY; plaintext passwords are never included in router listing queries.
- Router-to-Mitra assignments retain history and enforce one active Mitra assignment per router.
- RouterOS API client uses bounded socket timeouts, supports modern and legacy challenge login, and verifies TLS certificates when API TLS is enabled.
- API port 8728 is intended only inside the VPN. API TLS on 8729 requires a trusted certificate/CA; self-signed certificates are not accepted by default.

## Current route map
| Method | Path | Access |
| --- | --- | --- |
| GET | /health | Public, minimal health response |
| GET | /login | Guest |
| POST | /login | Guest + CSRF + login throttle |
| POST | /logout | Authenticated + CSRF |
| GET | /dashboard | `dashboard.view` |
| GET | /accounts | `users.view` or `agents.view` |
| GET | /routers | `routers.manage` or `routers.view` (Mitra receives assigned routers only) |
| POST | /routers | `routers.manage` + CSRF |
| POST | /routers/test | `routers.manage` + CSRF; explicitly opens a 5-second connection test |
| POST | /routers/status, /routers/assign, /routers/unassign | `routers.manage` + CSRF |
| POST | /accounts | `agents.create` for Mitra profile or `users.create` + `access.roles.manage` for Superadmin |
| POST | /accounts/status | `agents.update` for Mitra or `users.suspend` for other accounts |

## Migration order
1. `202612300000_create_users_table.sql`
2. `202612300001_create_access_control_tables.sql`
3. `202612300002_create_security_logs.sql`
4. `202612300003_create_agents_table.sql`
5. `202612300004_seed_permissions.sql`
6. `202612300005_create_routers_tables.sql`
6. `202612300005_create_routers_tables.sql`

## Required integration and verification before production
- Run the PHP 8.4 GitHub Actions validation workflow; current local test script covers AES-GCM encryption, decryption, tamper rejection, and APP_KEY length.
- Add tenant-scoped Mitra data access before implementing voucher, sales, invoice, or report endpoints. Never expose global records to a Mitra.
- Run automated protocol tests and perform a controlled RouterOS v6/v7 connection test through the configured VPN. The API adapter is implemented, but no live router request has been made.
- Add account edit, password reset, and role-assignment workflows with audit coverage.
- Add a scheduled retention job for old `login_attempts`; retain `audit_logs` according to policy.
- Back up APP_KEY securely; changing it without a credential re-encryption procedure makes stored router API passwords unreadable.
- Configure HTTPS and set the session cookie Secure flag to true in production.
- Validate rate-limit concurrency, RBAC denial paths, session fixation, CSRF, and cross-Mitra data isolation.
- Review reverse-proxy HTTPS handling before enabling secure cookies behind Nginx.

These files are an implementation baseline, not a production security certification. Migrations and live integration tests have not been run.
