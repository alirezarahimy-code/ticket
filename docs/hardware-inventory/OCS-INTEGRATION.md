# OCS Inventory NG adapter for Ticket Hardware Inventory

## Scope and compatibility

This integration targets the existing 76-field technical profile: 51 automatic
fields and 25 manually maintained fields. It does not alter the profile schema,
the existing Inventory API, or the manual-field update rules.

The PHP adapter is a pure translator: it parses OCS XML and returns the same
normalized inventory contract used by the current collector. It never writes
to the database. LDAP/OU, reachability, and SNMP remain owned by their current
collection paths.

## Current implementation status

- `ocs-adapter.php`: parser/normalizer with size limits, DTD/entity rejection,
  and network-disabled XML parsing.
- `client-agent/Collect-OCSInventory.ps1`: invokes OCS in local XML mode and
  demonstrates signed HTTPS upload headers. Device credentials must be
  provisioned individually; do not place a shared secret in SYSVOL/GPO.
- `client-agent/Install-OCSAgent-GPO.bat`: silent standalone installation
  using `/NO_SERVICE`, `/NO_SYSTRAY`, and `/NOTAG`.
- The authenticated receiving endpoint, durable replay store, production XML
  fixture, and end-to-end import are not yet enabled. Do not deploy this
  collector to production until those components and real Win7/Win10 XML
  samples have been verified.

## OCS command-line notes

The OCS Windows Agent documentation describes `/NO_SERVICE` as preventing
service registration, `/local` as preventing communication with the OCS
Communication Server, and `/xml` as requesting uncompressed XML output.
The collection script uses both `/local` and `/xml`. The exact executable
path, installer names, output behavior, and argument parsing must be validated
against the approved 2.11.0.1 x86/x64 installers on the target operating
systems before GPO rollout.

## Data quality and mapping cautions

OCS XML field availability and units can vary by hardware, OS, and Agent build.
The adapter currently treats OCS storage size as MB and memory module capacity
as KB according to the Windows inventory format; these conversions must be
confirmed against captured 2.11.0.1 XML from a Windows 7 SP1 x86 device and a
Windows 10 device before accepting the values into technical profiles.
A missing or ambiguous machine identity must be quarantined, never matched by
hostname alone.

## Security requirements before production

1. HTTPS with certificate validation.
2. A unique device ID and unique secret per client; no domain-wide shared secret.
3. HMAC-SHA256 over device ID, timestamp, nonce, and body SHA-256.
4. Server-side timestamp window and persistent one-time nonce storage.
5. Strict device-to-asset identity binding before import.
6. XML maximum size, DTD/XXE rejection, malformed XML rejection, and rate limits.
7. Adapter output must be allow-listed to the 51 automatic profile fields.
8. The 25 manual fields must be excluded from every automated update transaction.
9. Keep the existing collector running in parallel until acceptance tests pass.

## Acceptance gate

Capture actual OCS XML from Win7 SP1 x86 and Windows 10, compare all mapped
fields and units, run two consecutive imports, and prove that all 25 manual
fields remain byte-for-byte unchanged. No production rollout or removal of
the existing collector is authorized by this adapter-only change.
