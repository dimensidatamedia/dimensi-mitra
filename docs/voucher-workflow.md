# Voucher generation workflow

## Scope
The voucher generator creates individual RouterOS Hotspot users and records a SQL inventory row for each request. The SQL row is created before the RouterOS API write so an interrupted request is not silently lost.

## Preconditions
- Router is active and has a private VPN endpoint configured.
- Package is active and mapped to an exact RouterOS Hotspot user profile on that router.
- Mitra can operate only on a router with a current active assignment to that Mitra. Superadmin can operate across routers.
- Router API credentials are decrypted only in server memory and are never returned to the browser.

## Generation
- Batch size is limited to 1–100.
- Usernames use an optional A–Z/0–9 prefix and random hexadecimal suffix.
- Passwords are generated from cryptographically secure random bytes.
- Voucher password is encrypted at rest with AES-256-GCM and a voucher-specific authenticated-data label.
- SQL stores package/profile, HPP, sell-price and limit snapshots.
- RouterOS user receives profile, comment, validity limit and data limit where non-zero.
- The mapped RouterOS profile is checked before any voucher is created.
- The cleartext password is displayed once after generation in the authenticated session. It is not included in audit metadata or the regular voucher list.

## Delivery and failure states
- pending: SQL record exists and RouterOS write has not yet been confirmed.
- active: RouterOS returned a successful completion response.
- unknown: the API operation failed or timed out after it may have reached RouterOS. Do not retry automatically; reconcile the username against RouterOS first.
- failed and disabled are reserved for controlled follow-up workflows.

## Operational safety
- The generator does not delete users or modify Hotspot profiles.
- It does not automatically retry ambiguous RouterOS writes.
- It does not mark a voucher as sold. Sale recording remains a separate first-successful-login workflow.
- No production database migration or live router operation is performed by CI.
