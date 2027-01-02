# DIMENSI MITRA

SaaS platform for managing MikroTik Hotspot vouchers, partner operations, sales, invoicing, synchronization, and reporting.

## Technology

- PHP 8.4
- MariaDB 10.11 / InnoDB
- Nginx + PHP-FPM
- MikroTik RouterOS v6/v7 through a private VPN connection

## Project status

The feature branch contains the PHP application foundation, authentication baseline, Superadmin/Mitra account management, and the first RouterOS inventory module. The router module stores VPN-only endpoints, encrypts API credentials, maintains Mitra assignment history, and includes an explicit RouterOS API connection test over the VPN. Database migrations have not been executed and no live router has been connected.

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
6. Run `composer lint` and `composer test` before opening a deployment request.

## Router API

- Register only private VPN IP addresses for routers.
- Port `8728` is plain RouterOS API and must remain reachable only through the VPN.
- Port `8729` requires a trusted TLS certificate. Configure `ROUTER_API_CA_FILE` and, when needed, `ROUTER_API_TLS_PEER_NAME`.
- Back up `APP_KEY` securely. Router API credentials encrypted with this key cannot be decrypted if the key is lost or changed.

Do not commit `.env`, credentials, router API secrets, VPN keys, database dumps, or production customer data.

## Deployment target

The intended document root on the VPS is:

`/www/sites/dimensi.net/host/mitra.dimensi.net/public_html`

Only the contents of the repository's `public/` directory should be exposed by Nginx. Application code, configuration, migrations, and storage must remain outside the public document root in the final deployment layout.

## aaPanel installation and routing

For the current aaPanel deployment layout, the repository includes a root front controller and a conservative Nginx routing installer. See [Nginx routing installer guide](docs/installer-nginx-routing.md).

- Manual preview: `php bin/install-nginx-routing.php --mode=manual`
- Automatic dry run: `php bin/install-nginx-routing.php --mode=auto`
- Apply after reviewing: `php bin/install-nginx-routing.php --mode=auto --apply`

The automatic mode backs up the matching HTTPS vhost, changes only the mitra.dimensi.net server block, validates with the aaPanel Nginx binary, and reloads only after validation succeeds. It stops safely if the vhost layout is ambiguous or already has a conflicting 404 handler. It does not move the application or modify other websites.
