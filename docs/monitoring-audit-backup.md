# Monitoring, Audit Log, Backup and Restore

## Monitoring
Superadmin-only route: `GET /monitoring` (`monitoring.view`).
The page checks database reachability, Sync Center queue counts, last router-sync status, and the most recent completed/failed backup. Each page visit stores component check history in `monitoring_checks`. Public `GET /health` remains a minimal liveness response and exposes no environment or database details.

## Audit Log
Superadmin-only route: `GET /audit` (`audit.view`).
Search supports audit ID, actor email, subject, exact action, and pagination. The UI escapes output and recursively redacts metadata keys containing password, secret, token, credential, API key, private key, or authorization. Audit rows are retained; this module does not provide deletion or editing.

## Backup configuration
Set these values in the protected server environment (never commit the real values):
- `BACKUP_DIR`: absolute directory outside the public web root, e.g. `/var/backups/dimensi-mitra`.
- `BACKUP_ENCRYPTION_KEY`: independent random secret of at least 32 characters. Keep an independent copy in a password manager or offsite secret store. It is not the same as `APP_KEY`.

Example key generation: `openssl rand -base64 48`. Ensure the CLI runtime user can write to the backup directory and that directory permissions are restrictive. Install the MariaDB client utilities (`mariadb-dump` and `mariadb`; compatible MySQL client names are also supported).

## Create a backup
Run from the application root as the protected application/operations user:

```sh
php bin/database-backup.php --create
```

The command uses a consistent InnoDB dump, encrypts it in authenticated AES-256-GCM chunks, writes a `.dmbak` file with restrictive permissions, and stores the filename, size, SHA-256 checksum, status, and database name in `backup_jobs`. Temporary partial files are removed after failure. Old backups are not automatically deleted.

A daily local backup can be scheduled with cron, for example:

```cron
15 2 * * * cd /path/to/dimensi-mitra && /usr/bin/php bin/database-backup.php --create >> /var/log/dimensi-mitra-backup.log 2>&1
```

Move/copy the encrypted backup to a separate offsite destination using an approved backup transport. Offsite replication is an operations configuration and is not performed by this application module.

## Restore
Restore is deliberately not exposed through HTTP. First stop web traffic and background workers, preserve the current database state, and verify the offsite/local encrypted file. Then run:

```sh
php bin/database-backup.php --restore=dimensi-mitra-123-20261230-021500.dmbak --database=dimensi_mitra --confirm
```

The command requires the filename to exist in the configured backup catalog, checks its SHA-256 checksum, authenticates every encrypted chunk, and requires the typed database name to match the configured target. Import replaces database contents; do not run against a database that must be preserved. Test restores against an isolated database first.

## Limitations before production
- Offsite replication provider/credentials and retention policy are not configured by this code.
- Automated restore drills and application-file/configuration backup are still operational tasks.
- Restore validates the exact end-of-stream marker and rejects trailing bytes, truncated headers/chunks, oversized chunks, failed authentication, and incomplete SQL writes/import streams.\n- MariaDB SQL import is not transactional as a whole: if the client fails partway through, the target database may already be partially modified. Preserve a separate pre-restore backup and test recovery against an isolated database first.\n- A successful backup command does not prove a recoverable application until restore is tested.
- Keep `APP_KEY` and `BACKUP_ENCRYPTION_KEY` independently backed up. Losing either key has different consequences.
