# DIMENSI MITRA Nginx Routing Installer

The installer supports the existing aaPanel `public_html` layout without moving application files or editing another site's vhost.

## Scope and safeguards

- Restricted to `mitra.dimensi.net` and its aaPanel vhost at `/www/server/panel/vhost/nginx/mitra.dimensi.net.conf`.
- Only the unique HTTPS server block with the exact `server_name` is eligible.
- Requires the inspected aaPanel JS/CSS location rule exactly once; otherwise it stops without changes.
- Narrows the legacy optional JS/CSS regex to match only `.js` and `.css` assets. This is required because the original optional extension pattern can also match application routes such as `/login`.
- Adds a `location /` block using `try_files $uri $uri/ /index.php?$query_string;`.
- Adds an explicit 404 deny rule for `/composer.json` and `/composer.lock`, which must not be downloadable from the application document root.
- Preserves existing `error_page 404`, `error_page 502`, PHP 8.4 handler, SSL settings, and security rules.
- Stops if a root `location /` already exists in the vhost, extension includes, or rewrite include.
- Before writing, creates a root-only backup in `/var/backups/dimensi-mitra/nginx/`.
- Runs `nginx -t` before reload. If validation or reload fails, restores the original vhost.
- Re-running detects routing and private-file markers independently. If routing already exists but Composer metadata is still exposed, the installer can add only the missing deny rule without duplicating routing.
- Other websites, PHP-FPM pools, database configuration, and application directory layout are not changed.

## Prerequisites

- Debian with aaPanel Nginx.
- Run from the application root as root.
- Root `index.php` and `public/index.php` must exist.
- Exactly one matching HTTPS server block must exist in the expected aaPanel vhost.
- The expected legacy JS/CSS location rule must be present exactly once.
- The Nginx executable must be available in a known aaPanel/system path.

## Manual mode (read-only)

    /www/server/php/84/bin/php bin/install-nginx-routing.php --mode=manual

Prints the proposed routing block. It does not edit files or reload Nginx.

## Automatic dry run (read-only)

    /www/server/php/84/bin/php bin/install-nginx-routing.php --mode=auto

Checks the vhost and included files, then prints the proposed change. It does not edit files or reload Nginx.

## Automatic apply

Only after reviewing a successful dry run:

    /www/server/php/84/bin/php bin/install-nginx-routing.php --mode=auto --apply

Creates a backup, narrows the JS/CSS asset location pattern when needed, adds the front-controller location when needed, blocks public access to Composer metadata, runs `nginx -t`, and reloads Nginx only after successful validation.

## Routing behavior

Existing files and directories continue to be served normally. Missing application paths are internally routed to the root `index.php` front controller, which dispatches to `public/index.php`. Existing PHP handling remains responsible for PHP execution, and the existing 404 page configuration remains in place.

## Post-install checks

Run HTTP smoke tests for `/`, `/login`, and `/health`, plus checks that static assets work and sensitive paths remain blocked. Routing and filesystem access controls are separate protections.

## Limitations

This is a conservative installer for the currently inspected aaPanel vhost layout. It stops instead of guessing when the configuration differs. The dry run is not a substitute for reviewing the proposed changes before apply.
