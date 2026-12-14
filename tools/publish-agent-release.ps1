# ============================================================================
#  انتشار بستهٔ Agent روی GitHub Releases — از روی رایانهٔ خودتان
#  Publish the Agent ZIP as a GitHub Release (the 33 MB file stays out of git)
# ============================================================================
#
#  چرا اینجا و نه در مخزن؟ GitHub برای فایل مخزن سقف دارد و ZIP باینری در
#  تاریخچهٔ گیت می‌ماند. Asset یک Release با لینک ثابت دانلود می‌شود و SHA-256
#  کنارش می‌نشیند.
#
#  پیش‌نیاز: GitHub CLI  (winget install --id GitHub.cli)  و  gh auth login
#
#  استفاده:
#    .\publish-agent-release.ps1 -Zip "C:\Downloads\HardwareInventory.Agent-1.63.13-win-x64.zip"
#    .\publish-agent-release.ps1 -Zip "…" -DryRun
#
param(
    [Parameter(Mandatory=$true)][string]$Zip,
    [string]$Tag = 'agent-1.63.13-win-x64',
    [string]$Repo = 'alirezarahimy-code/ticket',
    [switch]$DryRun,
    [switch]$Force
)
$ErrorActionPreference = 'Stop'
$assetName = 'HardwareInventory.Agent-1.63.13-win-x64.zip'
$minBytes = 20MB

function Say([string]$t) { Write-Host "[agent] $t" }
function Bad([string]$t) { Write-Host "[agent] STOP: $t" -ForegroundColor Red; exit 1 }

if (-not (Test-Path -LiteralPath $Zip -PathType Leaf)) { Bad "فایل نیست: $Zip" }
$item = Get-Item -LiteralPath $Zip
if ($item.Length -lt $minBytes) { Bad ("حجم فایل {0:N0} بایت است؛ فایل ناقص است." -f $item.Length) }

$sha = (Get-FileHash -LiteralPath $Zip -Algorithm SHA256).Hash.ToLower()

# بسته باید واقعاً Agent باشد، نه یک ZIP دیگر.
Add-Type -AssemblyName System.IO.Compression.FileSystem
$archive = [System.IO.Compression.ZipFile]::OpenRead($item.FullName)
try {
    $exe = @($archive.Entries | Where-Object { $_.Name -ieq 'HardwareInventory.Agent.exe' })
    $entryCount = $archive.Entries.Count
} finally { $archive.Dispose() }
if ($exe.Count -eq 0) { Bad 'HardwareInventory.Agent.exe داخل ZIP نیست — بستهٔ اشتباه است.' }

Say ("فایل: {0}" -f $item.Name)
Say ("حجم : {0:N0} بایت" -f $item.Length)
Say ("عضو : {0} فایل" -f $entryCount)
Say ("هش  : {0}" -f $sha)

if ($DryRun) { Say 'DryRun: هیچ چیزی منتشر نشد.'; return }

if (-not (Get-Command gh -ErrorAction SilentlyContinue)) {
    Bad 'GitHub CLI نصب نیست. اجرا کنید: winget install --id GitHub.cli  سپس  gh auth login'
}
gh auth status *> $null
if ($LASTEXITCODE -ne 0) { Bad 'gh وارد نشده است: gh auth login' }

$notesPath = Join-Path $PSScriptRoot '..\downloads\AGENT-RELEASE-NOTES-FA.md'
if (-not (Test-Path -LiteralPath $notesPath)) { Bad "یادداشت انتشار نیست: $notesPath" }
$notes = (Get-Content -LiteralPath $notesPath -Raw).Replace('__SHA256__', $sha).Replace('__BYTES__', ('{0:N0}' -f $item.Length))
$tempNotes = Join-Path $env:TEMP 'agent-release-notes.md'
[System.IO.File]::WriteAllText($tempNotes, $notes, (New-Object System.Text.UTF8Encoding($false)))

$title = 'بستهٔ نصبی Agent موجودی سخت‌افزار — ۱.۶۳.۱۳ (win-x64)'
gh release view $Tag --repo $Repo *> $null
$exists = ($LASTEXITCODE -eq 0)
if ($exists -and -not $Force) {
    Bad "Release «$Tag» از قبل هست. برای جایگزینی -Force بدهید."
}

if (-not $exists) {
    Say 'ساخت Release…'
    gh release create $Tag $item.FullName --repo $Repo --title $title --notes-file $tempNotes
    if ($LASTEXITCODE -ne 0) { Bad 'ساخت Release ناموفق بود.' }
} else {
    Say 'جایگزینی دارایی و یادداشت…'
    gh release upload $Tag $item.FullName --repo $Repo --clobber
    if ($LASTEXITCODE -ne 0) { Bad 'بارگذاری دارایی ناموفق بود.' }
    gh release edit $Tag --repo $Repo --title $title --notes-file $tempNotes
}

# فایل هش کنار دارایی
$sidecar = Join-Path $env:TEMP ($assetName + '.sha256')
[System.IO.File]::WriteAllText($sidecar, ("{0}  {1}`n" -f $sha, $assetName), (New-Object System.Text.UTF8Encoding($false)))
gh release upload $Tag $sidecar --repo $Repo --clobber

Write-Host ''
Say 'منتشر شد. لینک‌های ثابت:'
Say ("  https://github.com/{0}/releases/download/{1}/{2}" -f $Repo, $Tag, $assetName)
Say ("  https://github.com/{0}/releases/download/{1}/{2}.sha256" -f $Repo, $Tag, $assetName)
Say ("  آخرین نسخه:  https://github.com/{0}/releases/tag/{1}" -f $Repo, $Tag)
