# RouterOS v6/v7 compatibility baseline

## Implemented protocol behavior

The API client uses the same RouterOS API sentence framing for RouterOS v6 and v7:
- Variable-length word framing is implemented for the 1-, 2-, 3-, 4-, and 5-byte length forms. Boundary tests cover each transition, including the 32-bit length form.
- Login first attempts the modern `/login` username/password exchange. If the router returns a `ret` challenge, the client computes the legacy `00 + MD5(0x00 + password + challenge)` response used by older RouterOS API login implementations (pre-6.43).
- A `!trap` reply is retained while the client drains the command response through `!done`, preventing a stale terminator from contaminating the next command.
- API reads remain read-only for profile checks, usage-counter reads, and inventory reconciliation. Voucher creation remains an explicit separate operation.
- Router endpoints must be private VPN/LAN IPs (IPv4 RFC1918 or IPv6 ULA); public IPs, hostnames, and public NAT-forwarded ports are rejected. Plain API (8728) is sent only to the private address. API-SSL (8729) verifies the certificate chain and peer name.

## Compatibility matrix

| RouterOS family | Login path | API commands covered by code | Automated validation |
|---|---|---|---|
| v6 before 6.43 | Legacy challenge response when `ret` is returned | `/system/resource/print`, `/ip/hotspot/user/print`, `/ip/hotspot/user/profile/print` | Challenge algorithm, version parsing, API framing and parser helper tests |
| v6.43 and later | Modern username/password exchange | Same API paths | Static protocol and helper tests; live router test pending |
| v7.x | Modern username/password exchange | Same API paths | Static protocol and helper tests; live router test pending |

The application classifies the router version from `/system/resource/print` and reports `v6`, `v7`, `unsupported`, or `unknown`. The compatibility classification is informational; it does not change router configuration.

## Usage detection

First-use detection considers a voucher used when its RouterOS uptime parses to a positive duration or either traffic counter (`bytes-in`, `bytes-out`) is positive. Zero uptime such as `0s` or `00:00:00` with zero counters is not a sale. Supported uptime forms include tokenized durations (for example `1w2d3h4m5s`) and clock-like forms (for example `1d02:03:04`). Invalid uptime text alone is never treated as usage.

## Required controlled live test before production

No live RouterOS router was available to this CI job. Before enabling production sync, test a non-production router for each supported target:
1. Record exact RouterOS version, API service port, TLS mode, certificate name, and API account policy.
2. Confirm login succeeds with the intended account and least-privilege policy.
3. Read `/system/resource/print`; verify reported version, board and uptime.
4. Read Hotspot user inventory and confirm `name`, `profile`, `comment`, `disabled`, `uptime`, `bytes-in`, and `bytes-out` fields.
5. Confirm unused users have zero usage and used users expose positive uptime or counters.
6. Verify profile lookup and DIMENSI MITRA comment filtering.
7. Test an invalid credential and a deliberately denied API command; confirm errors are reported without leaving the connection stream out of sync.
8. For TLS, verify both a trusted matching certificate succeeds and an untrusted/mismatched certificate is rejected.
9. Confirm no test step creates, edits, disables, enables, or deletes Hotspot users.

Keep production sync disabled until the applicable RouterOS v6/v7 live tests are signed off. Do not expose API port 8728 to the public internet.

## Read-only live test runner

The repository includes `bin/routeros-live-test.php`. It reads an existing active router record and its encrypted credentials from the DIMENSI MITRA database, then performs only these RouterOS API reads:
- `/system/resource/print`
- `/ip/hotspot/user/print` (DIMENSI MITRA comment filter)
- `/ip/hotspot/user/profile/print`

It validates API login, reported RouterOS family versus the version configured in the router record, inventory parsing, profile availability, usage counters, and duplicate usernames. It does not create, edit, enable, disable, or delete router objects; it does not write to DIMENSI MITRA tables or create sync/anomaly records.

Run it from a host that already has VPN routing to the isolated test router, after the application dependencies and database configuration are installed:

```bash
php bin/routeros-live-test.php --router-id=123
php bin/routeros-live-test.php --router-id=123 --json
```

Replace `123` with the router record ID for the non-production test router. Use a separate active router record for each RouterOS v6/v7 test device. The configured version must be `v6` or `v7` to enforce a family match; `unknown` reports the observed family without comparing it. Exit code 0 means all checks passed (possibly with warnings); exit code 1 means a check failed; exit code 2 means invalid CLI usage.

For API-SSL, set `ROUTER_API_CA_FILE` to a trusted CA bundle and `ROUTER_API_TLS_PEER_NAME` to the certificate DNS name before running the test. The peer name is currently application-wide, so use a test endpoint whose certificate matches that configured name. Router records accept only private VPN/LAN IP addresses. For plain API port 8728, run only over the private VPN and restrict the RouterOS API service to the VPN source address. Do not configure a public DNS name or public NAT port such as 2101; configure the router's private VPN address and internal API port 8728 (or 8729 for API-SSL).

Create a dedicated least-privilege RouterOS account with only the `api` and `read` policies needed for these reads. Do not use a full-administrator account. Do not test intentionally invalid passwords on a live router because login protection may lock out the test account. A separate denied-command test is not included because the runner deliberately issues no write or privileged commands.

The runner does not test VPN tunnel establishment, firewall reachability independently of API connectivity, certificate failure cases, or all historical RouterOS patch releases. Run one test per target v6/v7 device and retain the JSON output as the integration sign-off record. Do not run it against production routers without a separately approved maintenance/test window.


## Router credential encryption key

Router API credentials use a dedicated `ROUTER_CREDENTIAL_ENCRYPTION_KEY` (at least 32 characters), separate from `APP_KEY` and `BACKUP_ENCRYPTION_KEY`. Generate it with `openssl rand -base64 48`, store it in the protected server environment and an approved independent secret store, and never commit the real value.

New credentials are written as authenticated AES-256-GCM `v2` ciphertext using the dedicated key. Existing `v1` credentials remain readable with the original `APP_KEY` until they are re-encrypted. Before rotating `APP_KEY`, configure the dedicated key and run the rotation command from the application root:

```sh
php bin/rotate-router-credential-key.php --dry-run
php bin/rotate-router-credential-key.php --apply
```

The command validates every router credential and performs updates in one database transaction under an advisory lock. Keep the original `APP_KEY` until the command completes successfully and verify router connectivity afterward. For a later rotation of the dedicated RouterOS key, set `ROUTER_CREDENTIAL_ENCRYPTION_KEY` to the new key and `ROUTER_CREDENTIAL_ENCRYPTION_KEY_PREVIOUS` to the old key, then run the same `--dry-run` and `--apply` sequence. During that window, v2 decryption accepts either key while new ciphertext is written only with the new current key. After the apply command succeeds and connectivity is verified, remove `ROUTER_CREDENTIAL_ENCRYPTION_KEY_PREVIOUS` from the environment. When a previous key is configured, the migration command re-encrypts all v2 rows with the current key. Voucher passwords are sent to RouterOS and shown once to the creating user; the application does not retain a password copy in the database. Back up the database and both keys before any RouterOS key rotation.


## Voucher password retention

Generated voucher passwords are sent to RouterOS and returned only for the one-time result page. The application does not store plaintext or encrypted voucher passwords in its database. Existing installations remove the obsolete `vouchers.password_ciphertext` column through migration `202701020000_remove_voucher_password_ciphertext.sql`. The result is kept only in the authenticated user's server-side session until the result page consumes it; that page is sent with `Cache-Control: no-store, private`. If the user leaves before viewing the result, the password cannot be retrieved from DIMENSI MITRA and must be reset on RouterOS if needed.
