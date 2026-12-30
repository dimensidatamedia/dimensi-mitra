# RouterOS v6/v7 compatibility baseline

## Implemented protocol behavior

The API client uses the same RouterOS API sentence framing for RouterOS v6 and v7:
- Variable-length word framing is implemented for the 1-, 2-, 3-, 4-, and 5-byte length forms. Boundary tests cover each transition, including the 32-bit length form.
- Login first attempts the modern `/login` username/password exchange. If the router returns a `ret` challenge, the client computes the legacy `00 + MD5(0x00 + password + challenge)` response used by older RouterOS API login implementations (pre-6.43).
- A `!trap` reply is retained while the client drains the command response through `!done`, preventing a stale terminator from contaminating the next command.
- API reads remain read-only for profile checks, usage-counter reads, and inventory reconciliation. Voucher creation remains an explicit separate operation.
- TLS mode verifies the certificate chain and peer name. Plain API (8728) must be restricted to a trusted private VPN; API-SSL (8729) must use a trusted certificate and matching peer name.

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
