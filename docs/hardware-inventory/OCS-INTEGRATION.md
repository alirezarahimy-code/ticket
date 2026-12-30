# OCS Inventory NG adapter for Ticket Hardware Inventory

## Scope and compatibility

This integration targets the existing 76-field technical profile: 51 automatic
fields and 25 manually maintained fields. It does not alter the profile schema,
the existing Inventory API, or the manual-field update rules.

The PHP adapter translates OCS XML into the existing collector contract. It
does not write to the database. LDAP/OU, reachability, and SNMP remain owned by
their current collection paths.

## Added components

- `adapters/ocs-adapter.php`: parser/normalizer with a 5 MiB limit, DTD/entity
  rejection, and network-disabled XML parsing.
- `api/ocs-adapter.php`: HMAC-authenticated XML-to-Snapshot endpoint. It uses
  per-device secrets from `security.ocs_device_secrets`, a 5-minute timestamp
  window, one-time nonce files, and returns a normalized JSON payload. It does
  not persist inventory data.
- `client-agent/Collect-OCSInventory.ps1`: invokes OCS in local XML mode,
  calls the adapter endpoint, then submits the normalized JSON to the existing
  Inventory API using its existing `X-Inventory-Token` contract. The script
  uses .NET HTTP APIs and JavaScriptSerializer for Windows PowerShell 2.0
  compatibility.
- `client-agent/Install-OCSAgent-GPO.bat`: silent standalone installation
  using `/NO_SERVICE`, `/NO_SYSTRAY`, and `/NOTAG`.
- `tests/fixtures/ocs-inventory-sample.xml`: synthetic fixture only; not a
  captured OCS Agent output.
- `tests/test_ocs_inventory_adapter.php`: parser and 76-field contract tests.

## Configuration

Configure `security.ocs_device_secrets` as a map from exact device ID to a
unique high-entropy secret, and `security.ocs_device_bindings` as a map from
device ID to an exact `hostname`, existing `asset_tag`, and at least one of
`serial_number` or `mac_address`. The endpoint rejects XML unless all configured
identity values match. Do not use one shared key for all clients. On each
client, provision these machine-level environment variables through a secure
device-specific mechanism (not a plaintext SYSVOL script):

- `ITSM_OCS_DEVICE_ID`
- `ITSM_OCS_DEVICE_SECRET`
- `ITSM_INVENTORY_TOKEN` (the existing Inventory API token)

The adapter endpoint URL and existing Inventory API URL must both use HTTPS
with certificate validation. Do not use `AllowInsecureHttp` in production.

## OCS command-line notes

OCS documentation describes `/NO_SERVICE` as preventing service registration,
`/local` as preventing communication with the OCS Communication Server, and
`/xml` as requesting uncompressed XML output. The collector uses both
`/local` and `/xml`. Exact output behavior, executable paths, installer names,
and command-line parsing must be validated against approved 2.11.0.1 x86/x64
installers on Windows 7 SP1 x86 and Windows 10 before GPO rollout.

## Data quality cautions

The XML fixture is synthetic. OCS XML field names, optional nodes, and units
must be confirmed against real 2.11.0.1 captures from both target operating
systems. The current adapter treats OCS storage size as MB and memory-module
capacity as KB according to the expected Windows inventory representation;
these conversions are provisional until validated against actual XML.

The adapter intentionally leaves some values unavailable rather than guessing.
It does not derive LDAP OU, live reachability, SNMP topology, or manual profile
fields. A missing or ambiguous machine identity must be quarantined, never
matched by hostname alone. The current adapter endpoint returns a normalized
payload but does not independently bind the signed device ID to an existing
asset identity; this must be added before production acceptance.

## Security and production gate

1. HTTPS with certificate validation.
2. Unique device ID and unique secret per client; no domain-wide shared secret.
3. HMAC-SHA256 over device ID, timestamp, nonce, and body SHA-256.
4. Server-side timestamp window and one-time nonce reservation.
5. Strict device-to-asset identity binding before import.
6. XML maximum size, DTD/XXE rejection, malformed XML rejection, and rate limits.
7. Adapter output must be allow-listed to the 51 automatic profile fields.
8. The 25 manual fields must be excluded from every automated update transaction.
9. Keep the existing collector running in parallel until acceptance tests pass.

The endpoint's nonce files are local to one application host. Multi-node
deployments require a shared durable replay store before enabling this route.
The endpoint applies a file-backed per-device rate limit (12 accepted signed
requests per 10 minutes) in addition to the nonce replay check. The rate and
nonce stores are local to one application host; multi-node deployments require
a shared durable replay/rate-limit store before enabling this route.

## Acceptance gate

Capture actual OCS XML from Win7 SP1 x86 and Windows 10, compare all mapped
fields and units, run two consecutive imports, and prove that all 25 manual
fields remain byte-for-byte unchanged. No production rollout or removal of the
existing collector is authorized by this change.
