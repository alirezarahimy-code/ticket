# ============================================================================
#  بررسی فایل های PowerShell قبل از تحویل
#  Validate PowerShell files before shipping
# ============================================================================
#
#  چرا این فایل؟
#  کدهایی که روی لینوکس نوشته و روی ویندوز اجرا می شوند سه بار خراب شدند:
#   1) بدون BOM: PowerShell 5.1 فایل را ANSI می خواند و فارسی خراب می شود
#   2) خط پایان LF: cmd.exe فایل batch را بد می خواند
#   3) بدون بررسی سینتکس: خطا فقط روی رایانه کاربر پیدا می شود
#
#  این فایل هر سه را قبل از بسته شدن بررسی می کند.
#
#  اجرا (هیچ پارامتری لازم نیست؛ مسیر سامانه را از محل خودش پیدا می کند):
#    .\tools\hardware-inventory\Test-PowerShellFiles.ps1
#    .\tools\hardware-inventory\Test-PowerShellFiles.ps1 -Fix
#    .\tools\hardware-inventory\Test-PowerShellFiles.ps1 -All
#    .\tools\hardware-inventory\Test-PowerShellFiles.ps1 -Root C:\xampp\htdocs\ticket
#
#  به صورت پیش فرض فقط فایل های خود ماژول موجودی سخت افزار بررسی می شوند
#  (tools\hardware-inventory، modules\hardware-inventory و سه فایل کنار ریشه).
#  با -All همه فایل های .ps1/.psm1/.cmd/.bat کل سامانه بررسی می شوند.
#  فایل های کهنهٔ بیرون از ماژول (لاگ گیری، Worker غذا) ممکن است در حالت -All ایراد داشته باشند؛
#  حالت پیش فرض آن ها را بررسی نمی کند. پوشهٔ publish\win-x64 (کپی بستهٔ Agent) هم
#  در بررسی پیش فرض کنار گذاشته می شود؛ آن فایل ها از Release خود Agent می آیند.
# ============================================================================

[CmdletBinding()]
param(
    [string]$Root = '',
    [switch]$Fix,
    [switch]$All
)

$ErrorActionPreference = 'Stop'
$problems = @()
$checked = 0

function Report([string]$file, [string]$kind, [string]$detail) {
    $script:problems += [pscustomobject]@{ File = $file; Kind = $kind; Detail = $detail }
    Write-Host ("  FAIL  {0}  --  {1}" -f $kind, $detail) -ForegroundColor Red
}

# 1) مسیر سامانه: اگر -Root داده نشده، از جای همین فایل پیدا می شود
#    (<app>\tools\hardware-inventory\Test-PowerShellFiles.ps1 -> دو پوشه بالاتر)
if ([string]::IsNullOrWhiteSpace($Root)) {
    $Root = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
}
if (-not (Test-Path -LiteralPath (Join-Path $Root 'VERSION'))) {
    Write-Host ("پوشهٔ سامانه پیدا نشد: {0}" -f $Root) -ForegroundColor Red
    Write-Host 'با پارامتر مسیر را بدهید:  .\Test-PowerShellFiles.ps1 -Root C:\xampp\htdocs\ticket' -ForegroundColor Yellow
    exit 2
}

# 2) کدام فایل ها بررسی شوند
$psFiles = @()
$cmdFiles = @()
# -Include is ignored when -LiteralPath is used, and the check then parses every
# file in the tree (EXE, JSON, TTF) as PowerShell. A wildcard -Path is required
# for the filter to apply, so the scan only ever sees script files.
$scriptsPattern = Join-Path $Root '*'
if ($All) {
    $scopeText = 'همه فایل های سامانه'
    $psFiles = @(Get-ChildItem -Path $scriptsPattern -Recurse -File -Include *.ps1, *.psm1 -ErrorAction SilentlyContinue)
    $cmdFiles = @(Get-ChildItem -Path $scriptsPattern -Recurse -File -Include *.cmd, *.bat -ErrorAction SilentlyContinue)
} else {
    $scopeText = 'فایل های ماژول موجودی سخت افزار'
    $ownedDirs = @(
        (Join-Path $Root 'tools\hardware-inventory'),
        (Join-Path $Root 'modules\hardware-inventory')
    )
    $ownedFiles = @(
        (Join-Path $Root 'tools\publish-agent-release.ps1'),
        (Join-Path $Root 'INSTALL-INVENTORY.cmd'),
        (Join-Path $Root 'Install-Inventory.ps1')
    )
    foreach ($dir in $ownedDirs) {
        if (-not (Test-Path -LiteralPath $dir)) { continue }
        $dirPattern = Join-Path $dir '*'
        $psFiles += @(Get-ChildItem -Path $dirPattern -Recurse -File -Include *.ps1, *.psm1 -ErrorAction SilentlyContinue)
        $cmdFiles += @(Get-ChildItem -Path $dirPattern -Recurse -File -Include *.cmd, *.bat -ErrorAction SilentlyContinue)
    }
    foreach ($f in $ownedFiles) {
        if (-not (Test-Path -LiteralPath $f -PathType Leaf)) { continue }
        if ($f -match '\.(ps1|psm1)$') { $psFiles += Get-Item -LiteralPath $f }
        else { $cmdFiles += Get-Item -LiteralPath $f }
    }
    $psFiles = @($psFiles | Where-Object { $_.FullName -notmatch '\\publish\\' } | Sort-Object FullName)
    $cmdFiles = @($cmdFiles | Where-Object { $_.FullName -notmatch '\\publish\\' } | Sort-Object FullName)
}

Write-Host ''
Write-Host ("مسیر سامانه: {0}" -f $Root) -ForegroundColor Cyan
Write-Host ("بررسی {0} فایل PowerShell و {1} فایل batch ({2})" -f $psFiles.Count, $cmdFiles.Count, $scopeText) -ForegroundColor Cyan
Write-Host ''

foreach ($file in $psFiles) {
    $checked++
    $bytes = [IO.File]::ReadAllBytes($file.FullName)

    # 1) BOM: without it Windows PowerShell 5.1 reads the file as ANSI and every
    #    Persian string becomes mojibake, which then breaks the parser.
    $hasBom = $bytes.Length -ge 3 -and $bytes[0] -eq 0xEF -and $bytes[1] -eq 0xBB -and $bytes[2] -eq 0xBF
    if (-not $hasBom) {
        # Any non-ASCII byte means the file can be misread under the ANSI code page,
        # so the BOM is required. This is checked on the bytes themselves: a text
        # search can miss Persian text when the console code page is not UTF-8.
        $hasNonAscii = $false
        foreach ($byte in $bytes) { if ($byte -gt 127) { $hasNonAscii = $true; break } }
        if ($hasNonAscii) {
            Report $file.FullName 'BOM' 'فایل فارسی است ولی BOM ندارد (PowerShell 5.1 آن را ANSI می خواند)'
            if ($Fix) {
                $text = [IO.File]::ReadAllText($file.FullName, [Text.Encoding]::UTF8)
                [IO.File]::WriteAllText($file.FullName, $text, [Text.UTF8Encoding]::new($true))
                Write-Host ('  fixed  {0}' -f $file.Name) -ForegroundColor Green
            }
        }
    }

    # 2) Syntax: parse without executing. This is what failed on the operator's
    #    screen with "Missing closing '}'".
    $errors = $null
    $tokens = $null
    [void][System.Management.Automation.Language.Parser]::ParseFile($file.FullName, [ref]$tokens, [ref]$errors)
    if ($errors -and $errors.Count -gt 0) {
        foreach ($e in $errors) {
            Report $file.FullName 'Syntax' ("خط {0}: {1}" -f $e.Extent.StartLineNumber, $e.Message)
        }
    }
}

foreach ($file in $cmdFiles) {
    $checked++
    $bytes = [IO.File]::ReadAllBytes($file.FullName)
    # 3) line endings: count \n and \r\n pairs; batch files must be CRLF only
    $text = [Text.Encoding]::GetEncoding(28591).GetString($bytes)
    $lfCount = ([regex]::Matches($text, "`n")).Count
    $crlfCount = ([regex]::Matches($text, "`r`n")).Count
    if ($lfCount -ne $crlfCount) {
        Report $file.FullName 'CRLF' 'خط پایان LF دارد؛ cmd.exe فایل batch را اشتباه می خواند'
        if ($Fix) {
            $fixed = $text -replace "`r`n", "`n" -replace "`n", "`r`n"
            [IO.File]::WriteAllText($file.FullName, $fixed, [Text.UTF8Encoding]::new($false))
            Write-Host ('  fixed  {0}' -f $file.Name) -ForegroundColor Green
        }
    }
}

Write-Host ''
if ($problems.Count -eq 0) {
    Write-Host ("همه درست است: {0} فایل بررسی شد" -f $checked) -ForegroundColor Green
    Write-Host '0 problems' -ForegroundColor Green
    exit 0
}
Write-Host ("{0} مشکل پیدا شد:" -f $problems.Count) -ForegroundColor Red
$problems | Format-Table -AutoSize
if (-not $Fix) { Write-Host 'برای اصلاح خودکار: همین فایل را با -Fix اجرا کنید' -ForegroundColor Yellow }
exit 1
