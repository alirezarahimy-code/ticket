# Third-party notices — Hardware Inventory r27 OCS

## OCS Inventory NG Windows Agent 2.11.0.1

This r27 update redistributes the **unmodified official OCS Inventory NG Windows Agent 2.11.0.1 Setup packages** for x86 and x64.

- Upstream project: https://github.com/OCSInventory-NG/WindowsAgent
- Release tag: 2.11.0.1
- Exact upstream tag commit: 7ef210646f45ac1b292c2f1ff89a1cba43ac6f24
- Upstream source at the exact tag: https://github.com/OCSInventory-NG/WindowsAgent/tree/2.11.0.1
- Upstream source archive: https://github.com/OCSInventory-NG/WindowsAgent/archive/refs/tags/2.11.0.1.zip
- License: GNU General Public License version 2 (GPL-2.0); the full upstream LICENSE.TXT is included in docs/third-party/OCS-Windows-Agent-LICENSE-2.11.0.1.txt and in the original upstream x86/x64 release archives embedded in the update.
- The Setup executables are extracted byte-for-byte from the official upstream release archives. Ticket does not patch or recompile OCS Agent.

The workflow pins and verifies the original release archives before extracting Setup executables:
- x86 archive SHA-256: c665f2a9f2f1ed29744b80c950af6f64eb6608f7af05016b22d34bb45a6234b6
- x64 archive SHA-256: 50273e19eddd63eb235dfba9114411e16a38ea6f5fdb96cec151a3769c449d01

The upstream OCS license notes that its product is also subject to the license agreements of bundled components including zlib, OpenSSL, cURL, TinyXML and ZipArchive. The original upstream release archives are included in the update so their accompanying notices are retained. Consult the upstream project for the complete corresponding source and component-specific license information.

## Legacy Ticket .NET Agent dependencies

The repository still contains source code for the earlier Ticket-specific .NET Agent. Its NuGet dependencies are listed below for source-code maintenance only. The compiled .NET Agent is **not** the OCS Agent and is **not shipped in the r27 OCS update ZIP**.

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

## Other upstream projects reviewed (not redistributed)

The following repositories were consulted as architecture or field-coverage references only; their source and binaries are not included in r27.

| Project | Upstream repository | License |
|---|---|---|
| Windows Inventory Lite | https://github.com/didimozg/windows-inventory-lite | MIT |
| Marco | https://github.com/djlactose/Marco | MIT |
| GLPI Agent | https://github.com/glpi-project/glpi-agent | GPL-2.0 |
| osquery | https://github.com/osquery/osquery | Apache-2.0 OR GPL-2.0-only |
| Wazuh | https://github.com/wazuh/wazuh | Component-specific |

No source code from the above projects is copied into the independently written Ticket adapter or UI. The OCS Agent Setup binaries are the only third-party executable binaries intentionally redistributed by this r27 package.
