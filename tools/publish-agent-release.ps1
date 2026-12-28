# ============================================================================
#  انتشار immutable بستهٔ Agent روی GitHub Release — از روی رایانهٔ خودتان
#  هر بازسازی باید Release Tag تازه داشته باشد؛ این ابزار هیچ‌گاه overwrite نمی‌کند.
#
#  پیش‌نیاز: GitHub CLI و اتصال معتبر Arena/GitHub.
#  استفاده:
#    .\publish-agent-release.ps1 -Zip "C:\Downloads\HardwareInventory.Agent-1.63.13-win-x64.zip"
#    .\publish-agent-release.ps1 -Zip "..." -DryRun
# ============================================================================

param(
    [Parameter(Mandatory=$true)][string]$Zip,
    [string]$Tag = 'agent-1.63.13-win-x64-r6',
    [string]$Repo = 'alirezarahimy-code/ticket',
    [switch]$DryRun
)
$ErrorActionPreference = 'Stop'
$assetName = 'HardwareInventory.Agent-1.63.13-win-x64.zip'
$minBytes = 20MB

function Say([string]$t) { Write-Host "[agent] $t" }
function Bad([string]$t) { Write-Host "[agent] STOP: $t" -ForegroundColor Red; exit 1 }

if (-not (Test-Path -LiteralPath $Zip -PathType Leaf)) { Bad "فایل نیست: $Zip" }
$item = Get-Item -LiteralPath $Zip
if ($item.Name -ne $assetName) { Bad "نام ZIP باید دقیقاً $assetName باشد." }
if ($item.Length -lt $minBytes) { Bad ("حجم فایل {0:N0} بایت است؛ فایل ناقص است." -f $item.Length) }
if ($Tag -notmatch '^agent-1\.63\.13-win-x64-r[1-9][0-9]*$') { Bad 'Tag باید نسخه‌دار و immutable باشد؛ نمونه: agent-1.63.13-win-x64-r6' }

$sha = (Get-FileHash -LiteralPath $Zip -Algorithm SHA256).Hash.ToLower()
Add-Type -AssemblyName System.IO.Compression.FileSystem
$archive = [System.IO.Compression.ZipFile]::OpenRead($item.FullName)
try {
    $exe = @($archive.Entries | Where-Object { $_.Name -ieq 'HardwareInventory.Agent.exe' })
    $entryCount = $archive.Entries.Count
    $exeBytes = if ($exe.Count -eq 1) { $exe[0].Length } else { 0 }
} finally { $archive.Dispose() }
if ($exe.Count -ne 1) { Bad 'ZIP باید دقیقاً یک HardwareInventory.Agent.exe داشته باشد.' }
if ($exeBytes -lt $minBytes) { Bad 'HardwareInventory.Agent.exe از آستانهٔ ایمنی کوچک‌تر است.' }

Say ("فایل: {0}" -f $item.Name)
Say ("حجم : {0:N0} بایت" -f $item.Length)
Say ("exe  : {0:N0} بایت" -f $exeBytes)
Say ("عضو : {0} فایل" -f $entryCount)
Say ("هش  : {0}" -f $sha)
if ($DryRun) { Say 'DryRun: هیچ چیزی منتشر نشد.'; return }

if (-not (Get-Command gh -ErrorAction SilentlyContinue)) { Bad 'GitHub CLI نصب نیست.' }
gh auth status *> $null
if ($LASTEXITCODE -ne 0) { Bad 'اتصال gh نامعتبر است؛ اتصال GitHub را در Arena بررسی کنید.' }

$notesPath = Join-Path $PSScriptRoot '..\downloads\AGENT-RELEASE-NOTES-FA.md'
if (-not (Test-Path -LiteralPath $notesPath)) { Bad "یادداشت انتشار نیست: $notesPath" }
$notes = (Get-Content -LiteralPath $notesPath -Raw -Encoding utf8).
    Replace('__SHA256__', $sha).
    Replace('__BYTES__', ('{0:N0}' -f $item.Length)).
    Replace('__EXEBYTES__', ('{0:N0}' -f $exeBytes))
if ($notes -match '__[A-Z0-9]+__') { Bad 'یادداشت انتشار هنوز جای‌نگهدار دارد.' }

# Fail closed unless GitHub confirms that this exact versioned tag does not exist.
$viewOutput = gh release view $Tag --repo $Repo 2>&1
$viewExit = $LASTEXITCODE
if ($viewExit -eq 0) { Bad "Release «$Tag» از قبل وجود دارد؛ هیچ دارایی جایگزین نمی‌شود. Tag تازه انتخاب کنید." }
$viewText = ($viewOutput | Out-String)
if ($viewText -notmatch '(?i)release not found|HTTP 404') {
    Bad "وجود Release قابل بررسی نیست؛ برای جلوگیری از overwrite انتشار متوقف شد. $viewText"
}

$tagOutput = gh api "repos/$Repo/git/ref/tags/$Tag" 2>&1
$tagExit = $LASTEXITCODE
if ($tagExit -eq 0) { Bad "Git tag immutable «$Tag» از قبل وجود دارد؛ هیچ چیزی منتشر نشد." }
$tagText = ($tagOutput | Out-String)
if ($tagText -notmatch '(?i)Not Found|HTTP 404') {
    Bad "نبود Git tag قابل بررسی نیست؛ برای جلوگیری از انتشار روی tag موجود متوقف شد. $tagText"
}

$tempDir = Join-Path $env:TEMP ('hwi-agent-release-' + [guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path $tempDir -Force | Out-Null
$sidecar = Join-Path $tempDir ($assetName + '.sha256')
$tempNotes = Join-Path $tempDir 'release-notes.md'
[System.IO.File]::WriteAllText($sidecar, ("{0}  {1}`n" -f $sha, $assetName), [System.Text.Encoding]::ASCII)
[System.IO.File]::WriteAllText($tempNotes, $notes, (New-Object System.Text.UTF8Encoding($false)))
try {
    # Both files are attached in the one create operation. No --clobber, edit or force path.
    gh release create $Tag $item.FullName $sidecar --repo $Repo `
      --title 'بستهٔ نصبی Agent موجودی سخت‌افزار — ۱.۶۳.۱۳ r6 (win-x64)' `
      --notes-file $tempNotes
    if ($LASTEXITCODE -ne 0) { Bad 'ساخت Release immutable ناموفق بود؛ هیچ دارایی قبلی تغییر نکرد.' }
} finally {
    Remove-Item -LiteralPath $tempDir -Recurse -Force -ErrorAction SilentlyContinue
}

Say 'Release immutable ساخته شد. لینک‌های این نسخه:'
Say ("  https://github.com/{0}/releases/download/{1}/{2}" -f $Repo, $Tag, $assetName)
Say ("  https://github.com/{0}/releases/download/{1}/{2}.sha256" -f $Repo, $Tag, $assetName)
Say ("  https://github.com/{0}/releases/tag/{1}" -f $Repo, $Tag)
