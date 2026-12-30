# Security baseline

## Included
- Argon2id password hashing and verification.
- Database-backed role/permission lookup; permissions must be checked server-side.
- Authentication and role/permission guards.
- Session ID rotation after authentication; HttpOnly and SameSite=Lax cookies.
- Session-bound CSRF token helper.
- Database-backed login throttling (8 failed attempts per email+IP pair in 15 minutes).
- Audit log writer with HMAC-hashed IP addresses.

## Required integration before production
- Call LoginThrottle::isBlocked() before password verification and LoginThrottle::record() for every attempt, including blocked attempts as a security event.
- Use AuditLogger for successful/failed login, logout, role changes, user changes, router changes, voucher operations, invoice/payment changes, and privileged settings.
- Apply AuthGuard::requireAuthenticated(), requireRole(), or requirePermission() to every protected route/action. Never rely on navigation visibility.
- Add permission seed data and controlled initial Superadmin provisioning; no default password is provided.
- Validate CSRF tokens on every state-changing request and use POST/DELETE semantics, not GET.
- Add a scheduled retention job for old login_attempts; retain audit_logs according to policy.
- Configure HTTPS and set the session cookie Secure flag to true in production.
- Test rate-limit concurrency, RBAC denial paths, session fixation, CSRF, and cross-Mitra data isolation.

These files are an implementation baseline, not a production security certification.
