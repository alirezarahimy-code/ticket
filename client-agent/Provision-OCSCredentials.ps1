#requires -Version 2.0
[CmdletBinding()]
param([Parameter(Mandatory=$true)][string]$SourcePath)

$ErrorActionPreference = 'Stop'
if (-not (Test-Path -LiteralPath $SourcePath -PathType Leaf)) { throw 'فایل اعتبارنامه اختصاصی این رایانه پیدا نشد.' }
$values = ConvertFrom-StringData ([IO.File]::ReadAllText($SourcePath))
$agentId = [string]$values['agent_id']
$agentToken = [string]$values['agent_token']
if ($agentId -notmatch '^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-4[0-9a-fA-F]{3}-[89abAB][0-9a-fA-F]{3}-[0-9a-fA-F]{12}$') { throw 'شناسه Agent معتبر نیست.' }
if ($agentToken -notmatch '^[A-Za-z0-9_-]{32,160}$') { throw 'توکن Agent معتبر نیست.' }

$root = Join-Path $env:ProgramData 'Ticket-HardwareInventory'
New-Item -ItemType Directory -Force -Path $root | Out-Null
& icacls.exe $root '/inheritance:r' '/grant:r' '*S-1-5-18:(OI)(CI)(F)' '*S-1-5-32-544:(OI)(CI)(F)' | Out-Null
if ($LASTEXITCODE -ne 0) { throw 'محدودسازی ACL پوشه ProgramData ناموفق بود.' }

$destination = Join-Path $root 'device-credentials.ini'
[IO.File]::WriteAllText($destination, '', [Text.Encoding]::ASCII)
& icacls.exe $destination '/inheritance:r' '/grant:r' '*S-1-5-18:(F)' '*S-1-5-32-544:(F)' | Out-Null
if ($LASTEXITCODE -ne 0) {
    Remove-Item -LiteralPath $destination -Force -ErrorAction SilentlyContinue
    throw 'محدودسازی ACL فایل اعتبارنامه ناموفق بود.'
}
$normalized = "agent_id=$agentId" + [Environment]::NewLine + "agent_token=$agentToken" + [Environment]::NewLine
[IO.File]::WriteAllText($destination, $normalized, [Text.Encoding]::ASCII)
$check = Get-Acl -LiteralPath $destination
if (-not $check.AreAccessRulesProtected) { throw 'ACL فایل اعتبارنامه به‌درستی محافظت نشده است.' }
Write-Output 'اعتبارنامه OCS در ProgramData با دسترسی محدود به SYSTEM و Administrators نصب شد.'
