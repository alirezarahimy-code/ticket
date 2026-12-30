#requires -Version 2.0
[CmdletBinding()]
param(
    [Parameter(Mandatory=$true)][string]$SourcePath
)

$ErrorActionPreference = 'Stop'
if (-not (Test-Path -LiteralPath $SourcePath -PathType Leaf)) {
    throw 'فایل اختصاصی اعتبارنامه این دستگاه در مسیر امن پیدا نشد.'
}

$raw = [IO.File]::ReadAllText($SourcePath)
$values = ConvertFrom-StringData $raw
$deviceId = [string]$values['device_id']
$deviceSecret = [string]$values['device_secret']
$inventoryToken = [string]$values['inventory_token']
if ($deviceId -notmatch '^[A-Za-z0-9._:-]{1,128}$') {
    throw 'شناسه دستگاه در فایل اعتبارنامه معتبر نیست.'
}
if ($deviceSecret -notmatch '^[A-Fa-f0-9]{64,128}$') {
    throw 'کلید اختصاصی باید حداقل 256 بیت و به‌شکل Hex باشد.'
}
if ([string]::IsNullOrWhiteSpace($inventoryToken) -or $inventoryToken.Length -gt 4096 -or $inventoryToken -match '[\r\n]') {
    throw 'توکن Inventory در فایل اعتبارنامه معتبر نیست.'
}

$root = Join-Path $env:ProgramData 'Ticket-HardwareInventory'
New-Item -ItemType Directory -Force -Path $root | Out-Null
$destination = Join-Path $root 'device-credentials.ini'
# Create an empty file, restrict its ACL, then write secrets to avoid inheriting
# broad ProgramData permissions while the credential contents are present.
[IO.File]::WriteAllText($destination, '', [Text.Encoding]::ASCII)
& icacls.exe $destination '/inheritance:r' '/grant:r' '*S-1-5-18:(F)' '*S-1-5-32-544:(F)' | Out-Null
if ($LASTEXITCODE -ne 0) {
    Remove-Item -LiteralPath $destination -Force -ErrorAction SilentlyContinue
    throw 'محدودسازی ACL فایل اعتبارنامه ناموفق بود.'
}
$normalized = "device_id=$deviceId`r`ndevice_secret=$deviceSecret`r`ninventory_token=$inventoryToken`r`n"
[IO.File]::WriteAllText($destination, $normalized, [Text.Encoding]::ASCII)
Write-Output 'اعتبارنامه دستگاه در ProgramData با ACL محدود به SYSTEM و Administrators نصب شد.'
