# DIMENSI MITRA Nginx Routing Installer

The installer supports the existing aaPanel public_html layout without moving application files or editing another site's vhost.

## Scope and safeguards

- The first version is restricted to mitra.dimensi.net.
- Expected vhost: /www/server/panel/vhost/nginx/mitra.dimensi.net.conf.
- Only the HTTPS server block with the exact server_name is eligible.
- Ambiguous vhosts, an existing error_page 404, and a conflicting named location cause a safe stop.
- Before writing, a root-only backup is created in /var/backups/dimensi-mitra/nginx/.
- nginx -t must pass before Nginx is reloaded.
- If validation or reload fails, the original vhost is restored.
- Re-running detects installer markers and does not add duplicate directives.
- Other websites, PHP-FPM pools, database configuration, and application directory layout are not changed.

## Prerequisites

- Debian with aaPanel Nginx.
- Run from the application root as root.
- Root index.php and public/index.php must exist.
- Exactly one matching HTTPS server block must exist in the expected aaPanel vhost.
- The nginx command must be available in PATH.

## Manual mode (read-only)

    /www/server/php/84/bin/php bin/install-nginx-routing.php --mode=manual

Prints the proposed directives. It does not edit files or reload Nginx.

## Automatic dry run (read-only)

    /www/server/php/84/bin/php bin/install-nginx-routing.php --mode=auto

Detects the vhost and validates that the target block is safe to modify. It does not edit files.

## Automatic apply

After reviewing the dry run:

    /www/server/php/84/bin/php bin/install-nginx-routing.php --mode=auto --apply

Creates a backup, patches only the matching HTTPS server block, runs nginx -t, and reloads Nginx only after successful validation.

## Routing behavior

Existing files continue to be served normally. Missing paths are internally routed to the root index.php front controller, which dispatches to public/index.php.

## Limitations

This is a conservative first version for the current aaPanel vhost layout. It stops instead of guessing when the configuration differs. HTTP smoke tests must be run after installation for /, /login, and /health. Routing and filesystem access controls are separate protections.
