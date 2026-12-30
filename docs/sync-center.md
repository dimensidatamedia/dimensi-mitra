# Sync Center

## Current scope
Sync Center queues one router health and first-login sales reconciliation job. It checks each active router through the configured private VPN/API endpoint, reads DIMENSI MITRA Hotspot users with non-zero uptime or traffic counters, and records any first-use sales that are not yet in SQL.

## Queue and status
- Jobs and per-router items are persisted in SQL before processing.
- Only one active queue job of this type is allowed at a time. Repeated manual or scheduled enqueue requests reuse the existing active job.
- Item states are queued, running, completed, or failed.
- Job states are queued, running, completed, partial, or failed.
- Per-router sync state retains the latest attempt, last success, last error, and voucher/sales counters.
- A worker interruption older than 15 minutes is returned to the queue. Sales recording is idempotent, so re-reading router counters is safe.
- A router/API failure is isolated to that router item; other routers continue.

## Run from CLI
Process jobs already queued:

```sh
php bin/sync-center.php
```

Enqueue a scheduled all-active-router sync and process the queue:

```sh
php bin/sync-center.php --enqueue --max=500
```

Recommended cron after VPN, database and migrations are configured:

```cron
* * * * * cd /path/to/dimensi-mitra && php bin/sync-center.php --enqueue --max=500 >> storage/logs/sync-center.log 2>&1
```

Create storage/logs at deployment time and grant write access only to the application runtime account. The directory is excluded from Git.

## Web UI
Superadmin users with the sync.run permission can open /sync, enqueue a run, and inspect job/item status and error summaries. The HTTP request only queues work; RouterOS API calls happen in the CLI worker.

## Scope limitations
- Current sync scope is router reachability and first-login sales reconciliation, not a full bidirectional inventory sync.
- Unknown voucher-write outcomes are not automatically resolved or retried.
- The worker does not delete or modify RouterOS users.
- Live RouterOS v6/v7 verification and production cron installation remain deployment tasks.
