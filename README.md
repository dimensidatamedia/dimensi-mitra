# DIMENSI MITRA

SaaS platform for managing MikroTik Hotspot vouchers, partner operations, sales, invoicing, synchronization, and reporting.

## Technology

- PHP 8.4
- MariaDB 10.11 / InnoDB
- Nginx + PHP-FPM
- MikroTik RouterOS v6/v7 through a private VPN connection

## Project status

The repository is being initialized. This branch contains the application foundation only; database migrations and business modules will be added after schema validation.

## Requirements

- PHP 8.4+
- Composer 2
- PHP extensions: PDO, pdo_mysql, mbstring, openssl, json
- MariaDB 10.11+

## Local setup

1. Copy `.env.example` to `.env`.
2. Set a unique `APP_KEY` and database credentials.
3. Install dependencies with `composer install`.
4. Point the web server document root to `public/`.
5. Ensure `storage/logs` is writable by PHP-FPM.

Do not commit `.env`, credentials, router API secrets, VPN keys, database dumps, or production customer data.

## Deployment target

The intended document root on the VPS is:

`/www/sites/dimensi.net/host/mitra.dimensi.net/public_html`

Only the contents of the repository's `public/` directory should be exposed by Nginx. Application code, configuration, migrations, and storage must remain outside the public document root in the final deployment layout.
