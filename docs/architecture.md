# Initial Architecture

## Runtime

- PHP 8.4 with Composer and PSR-4 autoloading.
- MariaDB 10.11 using PDO, native prepared statements, and InnoDB.
- Nginx + PHP-FPM.
- RouterOS v6/v7 API traffic must use a private VPN path; no public router API exposure.

## Application boundaries

- `app/`: application services and domain logic, split into dedicated subdirectories such as `Core/`, `Security/`, `Users/`, and `Routers/`.
- `bootstrap/`: environment loading and application initialization.
- `config/`: non-secret application and database configuration.
- `database/`: versioned schema migrations and seeders, stored in `database/migrations/`.
- `public/`: only web-accessible files and front controller.
- `storage/`: logs, cache, sessions, and temporary runtime files; never web-accessible.

## Deployment document root

The web server document root must expose only the contents of `public/`. The full application source, `.env`, Composer files, database migrations, and storage must be outside the document root.

The requested hosting path is:

`/www/sites/dimensi.net/host/mitra.dimensi.net/public_html`

Before deployment, map this path to the repository's `public/` directory (or copy only its contents there) and place the application core in a sibling directory outside `public_html`. Do not copy the whole repository into a publicly served directory.

## Business architecture

1. Identity and access: Superadmin, Mitra, roles, permissions, and scoped data access.
2. Network: routers and active Mitra assignments.
3. Catalog: packages, router profile mapping, and Mitra package assignments.
4. Voucher lifecycle: creation, ownership history, distribution, and status history.
5. Sales: first successful login events, idempotent sale creation, immutable price snapshots.
6. Billing: invoice claims, invoice items, payments, allocations, and reversals.
7. Operations: synchronization jobs, anomalies, cleanup jobs, and audit trails.

MariaDB is the business record. MikroTik is the operational enforcement layer. Router connectivity or synchronization failures must not erase SQL transaction history.

## Directory naming convention

Use real nested directories, not folder names containing slash characters. For example:
- `database/` contains `migrations/`.
- `storage/` contains `logs/`, `cache/`, and `sessions/`.
- `app/` contains domain folders such as `Routers/` and `Users/`.

In GitHub, a path such as `database/migrations/example.sql` means the file `example.sql` inside the `migrations` directory, itself inside `database`. Never create a single directory literally named `database/migrations`.
