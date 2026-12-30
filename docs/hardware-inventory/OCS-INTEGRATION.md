# OCS Inventory NG adapter for Ticket Hardware Inventory

## Scope and compatibility

This integration targets the existing 76-field technical profile: 51 automatic
fields and 25 manually maintained fields. It does not alter the profile schema,
the existing 76-field profile schema or the manual-field update rules. The existing Inventory API receives a small backward-compatible optional asset-ID binding guard.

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
  using `/NO_SERVICE`, `/NO_SYSTRAY`, and `/NOTAG`; it then provisions the collector task.
- `client-agent/Configure-OCSInventory-Task.ps1`: copies the collector into
  ProgramData, writes a local runner/log path, and registers a daily SYSTEM task.
- `client-agent/Provision-OCSCredentials.ps1`: imports a per-device credential
  file from a computer-account-restricted share and applies a local ACL limited
  to SYSTEM and Administrators before writing its contents.
- `tests/fixtures/ocs-inventory-sample.xml`: synthetic fixture only; not a
  captured OCS Agent output.
- `tests/test_ocs_inventory_adapter.php`: parser and 76-field contract tests.

## Configuration

Configure `security.ocs_device_secrets` as a map from exact device ID to a
unique high-entropy secret, and `security.ocs_device_bindings` as a map from
device ID to an exact `hostname`, existing `asset_tag`, and at least one of
`serial_number` or `mac_address`. The endpoint rejects XML unless all configured
identity values match. Do not use one shared key for all clients. Do not store secrets in machine environment variables: ordinary local
users can read those values. Instead, place a separate `COMPUTERNAME.ini` file
for each device on a secure share whose ACL grants read access only to that
computer account and administrators. The file contains `device_id`,
`device_secret` (at least 64 hexadecimal characters), and `inventory_token`.
Set the non-secret machine variable `ITSM_OCS_CREDENTIAL_ROOT` to the share
directory. The GPO startup script invokes `Provision-OCSCredentials.ps1`, which
copies the file to ProgramData, restricts its ACL to SYSTEM and Administrators,
and only then writes the secret values. The collector reads that protected
local file; it does not read credentials from environment variables.

The adapter endpoint URL and existing Inventory API URL must both use HTTPS
with certificate validation. Windows 7 clients must have a .NET Framework
version exposing TLS 1.2 and the corresponding Windows updates; the collector
fails fast if TLS 1.2 is unavailable. Do not use `AllowInsecureHttp` in production.
Set the non-secret machine environment variables `ITSM_OCS_ADAPTER_ENDPOINT`,
`ITSM_INVENTORY_ENDPOINT`, and `ITSM_OCS_CREDENTIAL_ROOT` through Group Policy Preferences. The GPO startup
script installs the standalone Agent (with `/NO_SERVICE`) and invokes
`Configure-OCSInventory-Task.ps1`, which creates a daily Scheduled Task at a stable per-device time between 01:00 and 04:59
under Local SYSTEM. The task runs the collector outside user logon and appends
standard output/errors to `%ProgramData%\Ticket-HardwareInventory\logs\collector.log`.
Provision the three machine-level device credentials securely before the first
task run. This standalone model is intentional: `/NO_SERVICE` disables OCS
service registration, while the scheduled task explicitly launches
`OCSInventory.exe` with `/xml` and `/local` for the custom HTTPS handoff.

## Official agent packages

Use the official OCS Inventory NG Windows Agent 2.11.0.1 release archives:

- x86: https://github.com/OCSInventory-NG/WindowsAgent/releases/download/2.11.0.1/OCS-Windows-Agent-2.11.0.1_x86.zip
- x64: https://github.com/OCSInventory-NG/WindowsAgent/releases/download/2.11.0.1/OCS-Windows-Agent-2.11.0.1_x64.zip

Extract each archive administratively and stage the contained
`OCS-NG-Windows-Agent-Setup.exe` under `client-agent/x86/` or
`client-agent/x64/` beside the GPO installer script. The repository does not
redistribute the upstream binary. Verify the downloaded archives against the
official release page and your organization's software approval process.

Example configuration (replace every placeholder; this is not a real secret):

```php
'security' => [
    'ocs_device_secrets' => [
        'OCS-DEVICE-001' => 'REPLACE_WITH_UNIQUE_RANDOM_64_HEX_CHAR_SECRET',
    ],
    'ocs_device_bindings' => [
        'OCS-DEVICE-001' => [
            'hostname' => 'WS-001',
            'asset_tag' => 'PC-0001',
            'serial_number' => 'BIOS-SERIAL-FROM-ASSET',
            'mac_address' => '00:11:22:33:44:55',
        ],
    ],
],
```

The `asset_tag` must already exist in `assets`, and its stored hostname and
configured strong identity must match. Use a different random secret for every
device. Do not put real secrets in Git, a shared script, or SYSVOL.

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
systems. The adapter parses decimal OCS numeric values safely, treats Windows OCS storage
size as MB, and converts `MEMORIES/CAPACITY` from MB to bytes. The 8 GiB module
example (CAPACITY=8192) is consistent with a published OCS Windows-agent capture;
final confirmation against the organization's 2.11.0.1 captures is still required.

The adapter intentionally leaves some values unavailable rather than guessing.
It does not derive LDAP OU, live reachability, SNMP topology, or manual profile
fields. A missing or ambiguous machine identity is rejected, never matched by
hostname alone. The adapter requires the configured asset tag to resolve to
exactly one existing asset row, verifies that row against the configured
hostname and serial/MAC identity, and includes the resolved asset ID in the
handoff. The existing Inventory API validates that ID against the asset tag,
hostname, and at least one strong identity value before updating the row.

### Field coverage policy

The profile remains exactly 51 automatic plus 25 manual fields; the schema and
manual/automatic classification are not changed. OCS values are mapped into the
existing automatic-field contract when the corresponding XML sections contain
usable data. OCS does not expose every WMI-derived value in every environment
(for example, a reliable local-user count, enclosure/case identity, complete
PnP scanner/barcode details, or Windows Security Center antivirus products may
be absent). Such values are marked unknown/not attempted and the existing
profile value is preserved; absence in OCS XML is never treated as proof that a
device has no such component. Therefore, do not interpret a successful OCS
snapshot as proof that all 51 automatic fields were freshly populated.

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

The endpoint applies a file-backed per-device rate limit (12 accepted signed
requests per 10 minutes) and a one-time nonce replay check. Both stores are
local to one application host; multi-node deployments require a shared durable
replay/rate-limit store before enabling this route.

## Acceptance gate

Capture actual OCS XML from Win7 SP1 x86 and Windows 10, compare all mapped
fields and units, run two consecutive imports, and prove that all 25 manual
fields remain byte-for-byte unchanged. No production rollout or removal of the
existing collector is authorized by this change.


## بستهٔ به‌روزرسانی سامانه

بستهٔ نصب‌پذیر این شاخه با ابزار tools/build_ocs_inventory_update.py ساخته می‌شود و فایل اجرایی رسمی Agent 2.11.0.1 برای هر دو معماری x86 و x64 را داخل ZIP قرار می‌دهد. بسته با نسخهٔ 1.63.12 و بدون migration دیتابیس تولید می‌شود؛ نصب مجدد همان نسخه از صفحهٔ «به‌روزرسانی و پشتیبان‌گیری» انجام می‌شود. بستهٔ خروجی فقط روی شاخهٔ arena/ocs-hardware-inventory-delivery ثبت می‌شود و به main انتشار داده نمی‌شود.
