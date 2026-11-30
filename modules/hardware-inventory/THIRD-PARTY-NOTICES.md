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

The referenced upstream inventory projects (Windows Inventory Lite, Marco, GLPI Agent, osquery, OCS Inventory and Wazuh) were used as architectural/field-coverage references only. Their implementation code is not vendored here. If a future change copies or links any third-party source or binary, its exact version, license text, copyright notice and source URL must be added before distribution.
 
## Upstream projects reviewed (not included in this distribution)

These repositories were consulted as architecture and feature-coverage references only. Their source code is not copied, linked, or redistributed by this module.

| Project | Upstream repository | License | Use in this module |
|---|---|---|---|
| Windows Inventory Lite | https://github.com/didimozg/windows-inventory-lite | MIT | Inventory field coverage and lightweight dashboard patterns |
| Marco | https://github.com/djlactose/Marco | MIT | Agentless discovery and remote inventory feature comparison |
| GLPI Agent | https://github.com/glpi-project/glpi-agent | GPL-2.0 | Inventory scheduling and agent/server protocol comparison |
| OCS Inventory Windows Agent | https://github.com/OCSInventory-NG/WindowsAgent | GPL-2.0 | Windows hardware/software collection coverage |
| osquery | https://github.com/osquery/osquery | Apache-2.0 OR GPL-2.0-only | Queryable inventory model comparison |
| Wazuh | https://github.com/wazuh/wazuh | Component-specific: GPL-2.0 core; AGPL-3.0-or-later / dual-licensed engine components | Offline queue, agent enrollment and change-detection patterns |

No GPL/AGPL source files from these projects are incorporated. The license of a reference project does not automatically apply to this independently written module; any future copied code or redistributed binaries require a separate license review.
