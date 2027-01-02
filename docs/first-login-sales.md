# First-login sales workflow

## Business rule
A voucher is recorded as sold only once, when RouterOS usage counters first show that the DIMENSI MITRA voucher has been used. The sale snapshots the voucher's HPP and sell price, package identity, router, username and current Mitra owner. Margin is sell price minus HPP.

## Detection and idempotency
- The worker reads Hotspot users whose comments begin with the DIMENSI MITRA marker.
- A user is considered used when RouterOS reports non-zero uptime or traffic counters.
- The sync observation is stored as a sale event and linked to one sales row.
- A unique voucher constraint and row lock prevent duplicate sales if the worker observes the same voucher repeatedly or overlaps.
- Only SQL vouchers in active state are eligible. Unknown, pending, disabled and missing inventory records are not sold.
- Repeated observations return the existing sale and do not create another invoice-eligible sale.

## Worker
Run from the application root using PHP CLI:

```sh
php bin/sync-first-login-sales.php
```

Recommended cron cadence is once per minute after the application database and router VPN connectivity are operational:

```cron
* * * * * cd /path/to/dimensi-mitra && php bin/sync-first-login-sales.php >> storage/logs/first-login-sales.log 2>&1
```

Create storage/logs and grant write access to the application runtime user before enabling cron. Log files are ignored by Git.

## Timestamp semantics
The recorded sold_at is the UTC time when the sync worker first detects non-zero usage, not a guaranteed exact RouterOS login timestamp. With a one-minute cron cadence, the delay is normally bounded by the sync interval plus connection time.

## Operational constraints
- Do not run this worker from a public HTTP route.
- Router API credentials remain server-side and are not logged.
- A router sync failure is reported without exposing credentials.
- The worker uses a per-router MariaDB advisory lock to avoid overlapping work for the same router.
- The worker does not modify or delete RouterOS users.
