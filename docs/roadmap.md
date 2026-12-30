# Implementation Roadmap

- [x] Repository baseline and PHP application scaffold.
- [ ] Validate and finalize the MariaDB schema and migration strategy.
- [x] Implement roles, permissions, Superadmin, and Mitra authentication.
- [x] Implement VPN-only router inventory, encrypted API credentials, and Mitra assignment history.
- [x] Implement bounded RouterOS API transport, modern/legacy login, and TLS certificate verification.
- [x] Add RouterOS v6/v7 protocol compatibility helpers and automated framing, legacy login, version, uptime, and API response parser tests.
- [x] Add a read-only RouterOS live test runner for resource, inventory, profiles, usage counters, and TLS-aware connectivity checks.
- [ ] Execute the live runner against isolated RouterOS v6/v7 test devices through VPN and retain signed-off JSON results.
- [ ] Implement package/profile mapping and assignments.
- [x] Implement the initial SQL voucher generator and pending/active/unknown lifecycle baseline.
- [x] Implement first-login sale detection from RouterOS usage counters with SQL idempotency (live protocol validation remains open).
- [x] Implement read-only RouterOS inventory reconciliation, durable anomaly detection, and Superadmin Anomaly Center with audited manual resolution (live protocol verification remains open).
- [x] Implement HPP invoices, partial payments, allocations, reversals, voids, and reissue history.
- [x] Implement immutable sales-report snapshots, revisions, Mitra read-only access, and withdrawal history.
- [x] Implement global print controls, safe report templates, and ownership-checked controlled printing.
- [x] Implement operational monitoring, searchable audit logs, and encrypted CLI database backup/restore baseline (offsite replication and scheduled restore drills remain deployment tasks).
- [ ] Complete live RouterOS v6/v7 integration and security testing (requires reachable test routers and certificate/API account setup).
- [ ] Deploy with isolated Nginx/PHP-FPM configuration.

No production server, database, or MikroTik changes are authorized by this repository scaffold.
