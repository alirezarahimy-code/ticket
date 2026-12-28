# Third-party notices — Hardware Inventory Agent

The Agent uses the following NuGet packages. No source code from the listed inventory products was copied into this module.

| Package | License | Project |
|---|---|---|
| Microsoft.Extensions.Hosting.WindowsServices 10.0.0 | MIT | https://github.com/dotnet/runtime |
| Microsoft.Extensions.Http 10.0.0 | MIT | https://github.com/dotnet/runtime |
| Microsoft.Extensions.Configuration.Binder 10.0.0 | MIT | https://github.com/dotnet/runtime |
| Microsoft.Data.Sqlite 10.0.0 | MIT | https://github.com/dotnet/efcore |
| SQLitePCLRaw.bundle_e_sqlite3 3.0.5 | Apache-2.0 | https://github.com/ericsink/SQLitePCL.raw |
| SQLitePCLRaw.config.e_sqlite3 3.0.5 | Apache-2.0 | https://github.com/ericsink/SQLitePCL.raw |
| SQLite 3.53.4 native package | Public Domain (SQLite) | https://www.sqlite.org/copyright.html |
| System.Management 10.0.0 | MIT | https://github.com/dotnet/runtime |
| System.DirectoryServices.Protocols 10.0.0 | MIT | https://github.com/dotnet/runtime |
| System.Security.Cryptography.ProtectedData 10.0.0 | MIT | https://github.com/dotnet/runtime |

Windows Inventory Lite, Marco, osquery, OCS Inventory and Wazuh were reviewed as references only. GLPI Agent is also an implementation source for the GPL v2 derivatives identified below, including the C# disk inventory code compiled into the Agent. If a future change copies or links any third-party source or binary, its exact version, license text, copyright notice and source URL must be added before distribution.
 
## Upstream projects reviewed (GLPI-derived portions listed separately below)

These repositories were consulted as architecture and feature-coverage references only. Their source code is not copied, linked, or redistributed by this module.

| Project | Upstream repository | License | Use in this module |
|---|---|---|---|
| Windows Inventory Lite | https://github.com/didimozg/windows-inventory-lite | MIT | Inventory field coverage and lightweight dashboard patterns |
| Marco | https://github.com/djlactose/Marco | MIT | Agentless discovery and remote inventory feature comparison |
| GLPI Agent | https://github.com/glpi-project/glpi-agent | GPL-2.0 | Inventory scheduling and agent/server protocol comparison |
| OCS Inventory Windows Agent | https://github.com/OCSInventory-NG/WindowsAgent | GPL-2.0 | Windows hardware/software collection coverage |
| osquery | https://github.com/osquery/osquery | Apache-2.0 OR GPL-2.0-only | Queryable inventory model comparison |
| Wazuh | https://github.com/wazuh/wazuh | Component-specific: GPL-2.0 core; AGPL-3.0-or-later / dual-licensed engine components | Offline queue, agent enrollment and change-detection patterns |

## Code derived from GLPI Agent (added in 1.63.13)

| Our file | Derived from | License | What was ported |
|---|---|---|---|
| `agent/HardwareInventory.Agent/DiskInventory.cs` | GLPI Agent `lib/GLPI/Agent/Task/Inventory/Win32/Storages.pm` (`_getDrives`, `_decodeSerialNumber`), commit `012b1ff` — https://github.com/glpi-project/glpi-agent | GNU GPL v2 (project `LICENSE`) | Disk source order (`MSFT_PhysicalDisk` before `Win32_DiskDrive`), serial rule (`AdapterSerialNumber`, then `SerialNumber`, first token), VirtualBox hex-serial decoding, MediaType/BusType name tables |
| `agent/Collect-HardwareInventory.ps1` (functions `Build-Disks`, `ConvertFrom-HexSerial`, `Get-FirstToken`) | Same GLPI Agent file as above | GNU GPL v2 | PowerShell port of the same disk/serial rules; the rest of the script (WMI/registry collection, outbox, delivery) is original |
| `Profile.php` (`machine_serial` fallback order) | GLPI Agent `.../Win32/Bios.pm` (serial taken from BIOS, then enclosure, then baseboard) | GNU GPL v2 | Fallback order only; the placeholder-serial list is our own |

The ported code is a translation from Perl to C#. **The Agent binary that contains `DiskInventory.cs` is therefore a derivative work under GPL v2.** Using it inside your own organization is allowed; if the Agent is ever given to another organization or person, the corresponding source code of the Agent must be provided with it under GPL v2 and this notice kept. The rest of the module (PHP, other C# files) remains independently written; other projects listed above are still reference-only.

Apart from the GLPI-derived files listed above, no GPL/AGPL source files from these projects are incorporated. The license of a reference project does not automatically apply to this independently written module; any future copied code or redistributed binaries require a separate license review.
