# ============================================================================
#  انتشار immutable Agent و بستهٔ updater r6 روی GitHub Release
#  هر دو ZIP و sidecarهای SHA-256 باید نهایی و هم‌نسخه باشند.
# ============================================================================

param(
    [Parameter(Mandatory=$true)][string]$Zip,
    [string]$Updater = (Join-Path $PSScriptRoot '..\downloads\ticket-update-1.63.13-hardware-inventory-cumulative-20261204-r6.zip'),
    [string]$Tag = 'agent-1.63.13-win-x64-r6',
    [string]$Repo = 'alirezarahimy-code/ticket',
    [switch]$DryRun
)
$ErrorActionPreference = 'Stop'
$agentName = 'HardwareInventory.Agent-1.63.13-win-x64.zip'
$updaterName = 'ticket-update-1.63.13-hardware-inventory-cumulative-20261204-r6.zip'
$agentExePath = 'modules/hardware-inventory/agent/publish/win-x64/HardwareInventory.Agent.exe'
$minBytes = 20MB

function Bad([string]$Text) { Write-Host "[release] STOP: $Text" -ForegroundColor Red; exit 1 }
function Get-Sha256([string]$Path) { return (Get-FileHash -LiteralPath $Path -Algorithm SHA256).Hash.ToLowerInvariant() }
function Test-Sidecar([string]$Path, [string]$Digest) {
    $side = "$Path.sha256"
    if (-not (Test-Path -LiteralPath $side -PathType Leaf)) { Bad "فایل SHA-256 پیدا نشد: $side" }
    $parts = ([IO.File]::ReadAllText($side, [Text.Encoding]::ASCII).Trim() -split '\s+')
    if ($parts.Count -lt 2 -or $parts[0].ToLowerInvariant() -ne $Digest -or $parts[1] -ne [IO.Path]::GetFileName($Path)) {
        Bad "فایل SHA-256 با ZIP نمی‌خواند: $Path"
    }
}

if (-not (Test-Path -LiteralPath $Zip -PathType Leaf)) { Bad "ZIP Agent نیست: $Zip" }
if (-not (Test-Path -LiteralPath $Updater -PathType Leaf)) { Bad "ZIP نهایی updater نیست: $Updater" }
$agentItem = Get-Item -LiteralPath $Zip
$updateItem = Get-Item -LiteralPath $Updater
if ($agentItem.Name -ne $agentName) { Bad "نام Agent باید دقیقاً $agentName باشد." }
if ($updateItem.Name -ne $updaterName) { Bad "نام updater باید دقیقاً $updaterName باشد." }
if ($Tag -notmatch '^agent-1\.63\.13-win-x64-r[1-9][0-9]*$') { Bad 'Tag باید نسخه‌دار و immutable باشد؛ نمونه: agent-1.63.13-win-x64-r6' }

Add-Type -AssemblyName System.IO.Compression.FileSystem
$agentArchive = [IO.Compression.ZipFile]::OpenRead($agentItem.FullName)
try {
    $exeEntries = @($agentArchive.Entries | Where-Object { $_.Name -ieq 'HardwareInventory.Agent.exe' })
    if ($exeEntries.Count -ne 1) { Bad 'ZIP Agent باید دقیقاً یک EXE معتبر داشته باشد.' }
    $exeBytes = $exeEntries[0].Length
    if ($exeBytes -lt $minBytes) { Bad 'EXE داخل ZIP Agent باید دست‌کم 20 MiB باشد.' }
    $agentExeStream = $exeEntries[0].Open()
    $agentExeHasher = [Security.Cryptography.SHA256]::Create()
    try {
        $agentExeHash = -join ($agentExeHasher.ComputeHash($agentExeStream) | ForEach-Object { $_.ToString('x2') })
    } finally { $agentExeStream.Dispose(); $agentExeHasher.Dispose() }
} finally { $agentArchive.Dispose() }
if ($agentItem.Length -lt $minBytes) { Bad 'ZIP Agent از 20 MiB کوچک‌تر است.' }

$updateArchive = [IO.Compression.ZipFile]::OpenRead($updateItem.FullName)
try {
    $manifestEntry = $updateArchive.GetEntry('manifest.json')
    if ($null -eq $manifestEntry) { Bad 'manifest.json در updater نیست.' }
    $reader = [IO.StreamReader]::new($manifestEntry.Open())
    try { $manifest = $reader.ReadToEnd() | ConvertFrom-Json } finally { $reader.Dispose() }
    if ($manifest.version -ne '1.63.13' -or $manifest.revision -ne 'r6' -or $manifest.release_status -ne 'RELEASE') {
        Bad 'updater باید نسخهٔ 1.63.13 r6 و release_status=RELEASE باشد.'
    }
    if ($manifest.files -notcontains $agentExePath) { Bad 'manifest updater فایل اجرایی Agent را اعلام نکرده است.' }
    $embedded = $updateArchive.GetEntry("files/$agentExePath")
    if ($null -eq $embedded -or $embedded.Length -lt $minBytes) { Bad 'فایل اجرایی Agent داخل updater نیست یا کوچک است.' }
    $declaredExeHash = [string]$manifest.sha256.PSObject.Properties[$agentExePath].Value
    if ($declaredExeHash -notmatch '^[a-f0-9]{64}$') { Bad 'SHA-256 Agent در manifest updater نامعتبر است.' }
    $embeddedStream = $embedded.Open()
    $hasher = [Security.Cryptography.SHA256]::Create()
    try {
        $embeddedHash = -join ($hasher.ComputeHash($embeddedStream) | ForEach-Object { $_.ToString('x2') })
    } finally { $embeddedStream.Dispose(); $hasher.Dispose() }
    if ($embeddedHash -ne $declaredExeHash) { Bad 'SHA-256 Agent داخل updater با manifest نمی‌خواند.' }
    if ($embeddedHash -ne $agentExeHash) { Bad 'EXE مستقل Agent با فایل اجرایی توکار updater یکسان نیست.' }
} finally { $updateArchive.Dispose() }

$agentSha = Get-Sha256 $agentItem.FullName
$updateSha = Get-Sha256 $updateItem.FullName
Test-Sidecar $updateItem.FullName $updateSha
Write-Host ("Agent ZIP: {0:N0} bytes; SHA-256 {1}" -f $agentItem.Length, $agentSha)
Write-Host ("Updater ZIP: {0:N0} bytes; SHA-256 {1}" -f $updateItem.Length, $updateSha)
Write-Host ("Embedded EXE: {0:N0} bytes" -f $exeBytes)
if ($DryRun) { Write-Host 'DryRun: هر دو ZIP بررسی شدند؛ چیزی منتشر نشد.'; return }

if (-not (Get-Command gh -ErrorAction SilentlyContinue)) { Bad 'GitHub CLI gh نصب نیست.' }
gh auth status *> $null
if ($LASTEXITCODE -ne 0) { Bad 'اتصال GitHub در دسترس نیست؛ اتصال GitHub را در Arena بررسی کنید.' }

$notesPath = Join-Path $PSScriptRoot '..\downloads\AGENT-RELEASE-NOTES-FA.md'
if (-not (Test-Path -LiteralPath $notesPath)) { Bad "یادداشت انتشار نیست: $notesPath" }
$notes = [IO.File]::ReadAllText($notesPath, [Text.Encoding]::UTF8)
$notes = $notes.Replace('__SHA256__', $agentSha).
    Replace('__BYTES__', ('{0:N0}' -f $agentItem.Length)).
    Replace('__EXEBYTES__', ('{0:N0}' -f $exeBytes)).
    Replace('__UPDATESHA256__', $updateSha).
    Replace('__UPDATEBYTES__', ('{0:N0}' -f $updateItem.Length))
if ($notes -match '__[A-Z0-9]+__') { Bad 'یادداشت انتشار هنوز جای‌نگهدار دارد.' }

$viewOutput = gh release view $Tag --repo $Repo 2>&1
if ($LASTEXITCODE -eq 0) { Bad "Release «$Tag» از قبل وجود دارد؛ هیچ دارایی جایگزین نمی‌شود." }
$viewText = ($viewOutput | Out-String)
if ($viewText -notmatch '(?i)release not found|HTTP 404') { Bad "وجود Release قابل بررسی نیست؛ انتشار متوقف شد. $viewText" }
$tagOutput = gh api "repos/$Repo/git/ref/tags/$Tag" 2>&1
if ($LASTEXITCODE -eq 0) { Bad "Git tag «$Tag» از قبل وجود دارد؛ هیچ چیزی منتشر نشد." }
$tagText = ($tagOutput | Out-String)
if ($tagText -notmatch '(?i)Not Found|HTTP 404') { Bad "نبود Git tag قابل بررسی نیست؛ انتشار متوقف شد. $tagText" }

$commit = (git rev-parse HEAD).Trim()
if ($LASTEXITCODE -ne 0 -or $commit -notmatch '^[a-f0-9]{40}$') { Bad 'commit جاری Git قابل تعیین نیست.' }
$tempDir = Join-Path $env:TEMP ('hwi-r6-release-' + [guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path $tempDir -Force | Out-Null
$agentSide = Join-Path $tempDir ($agentName + '.sha256')
$tempNotes = Join-Path $tempDir 'release-notes.md'
[IO.File]::WriteAllText($agentSide, ("{0}  {1}`n" -f $agentSha, $agentName), [Text.Encoding]::ASCII)
[IO.File]::WriteAllText($tempNotes, $notes, [Text.UTF8Encoding]::new($false))
try {
    gh release create $Tag $agentItem.FullName $agentSide $updateItem.FullName "$($updateItem.FullName).sha256" --repo $Repo --target $commit `
      --title 'Hardware Inventory 1.63.13 r6 — Agent + updater' `
      --notes-file $tempNotes
    if ($LASTEXITCODE -ne 0) { Bad 'ساخت Release immutable با هر دو ZIP و sidecarهایشان ناموفق بود.' }
} finally {
    Remove-Item -LiteralPath $tempDir -Recurse -Force -ErrorAction SilentlyContinue
}

Write-Host 'Release r6 منتشر شد:'
Write-Host "  https://github.com/$Repo/releases/download/$Tag/$agentName"
Write-Host "  https://github.com/$Repo/releases/download/$Tag/$agentName.sha256"
Write-Host "  https://github.com/$Repo/releases/download/$Tag/$updaterName"
Write-Host "  https://github.com/$Repo/releases/download/$Tag/$updaterName.sha256"
