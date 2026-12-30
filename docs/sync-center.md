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


## Read-only router inventory reconciliation

Apply migration `202612300014_create_sync_anomalies.sql`, then run:

```sh
php bin/reconcile-router-inventory.php
```

The CLI worker reads DIMENSI MITRA-tagged Hotspot users from each active router and compares them with SQL voucher records. It records and deduplicates open anomalies for SQL-only vouchers, router-only users, profile/comment/disabled-state mismatches, and duplicate usernames. An anomaly that is absent from a later successful inventory snapshot is marked resolved with an automatic observation note. A per-router MariaDB advisory lock prevents overlapping reconciliation of the same router.

This worker never creates, edits, disables, enables, or deletes RouterOS users. It does not expose voucher passwords. A router read failure leaves prior anomaly state unchanged; it is not treated as an empty inventory. Unknown voucher write outcomes remain a separate manual investigation. The inventory reader uses the RouterOS `/ip/hotspot/user/print` API and still requires controlled RouterOS v6/v7 protocol verification.


## Anomaly Center

Superadmin with `sync.anomalies.manage` can open `/anomalies` to filter open/resolved records by router and anomaly type, inspect safe JSON comparison details, and review severity and occurrence history. Open records can be manually marked resolved only with an 8–500 character note. The actor, timestamp, and note are retained, and the action is written to the audit log.

Manual resolution only closes the current observation record. It does not issue any RouterOS command and does not claim the router was changed. If a later successful reconciliation still detects the discrepancy, a new open observation is recorded. Anomalies that disappear from a successful inventory snapshot are also automatically marked resolved by the reconciliation worker.

Apply the migration before opening the page; the migration grants this permission to the Superadmin role only. Mitra accounts do not receive access.


## RouterOS v6/v7 protocol baseline

See [RouterOS compatibility](routeros-compatibility.md) for the supported login paths, API framing behavior, usage-counter parsing, and the required live test matrix. Automated tests now cover v6/v7 version strings, legacy challenge-response, API length boundaries, RouterOS reply parsing, uptime formats, and first-use counter decisions. The API client also drains `!trap` responses through `!done` before issuing another command.

These are protocol/helper regression tests, not proof of live compatibility with every RouterOS release or device. Controlled live tests through VPN remain required before production sync is enabled.
