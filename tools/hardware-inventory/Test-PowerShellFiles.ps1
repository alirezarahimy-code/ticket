# ============================================================================
#  بررسی فایل های PowerShell قبل از تحویل
#  Validate PowerShell files before shipping them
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
#  اجرا:
#    .\Test-PowerShellFiles.ps1 -Root C:\xampp\htdocs\ticket
#    .\Test-PowerShellFiles.ps1 -Root C:\xampp\htdocs\ticket -Fix
# ============================================================================

[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)][string]$Root,
    [switch]$Fix
)

$ErrorActionPreference = 'Stop'
$problems = @()
$checked = 0

function Report([string]$file, [string]$kind, [string]$detail) {
    $script:problems += [pscustomobject]@{ File = $file; Kind = $kind; Detail = $detail }
    Write-Host ("  FAIL  {0}  --  {1}" -f $kind, $detail) -ForegroundColor Red
}

$psFiles = @(Get-ChildItem -LiteralPath $Root -Recurse -File -Include *.ps1, *.psm1 -ErrorAction SilentlyContinue)
$cmdFiles = @(Get-ChildItem -LiteralPath $Root -Recurse -File -Include *.cmd, *.bat -ErrorAction SilentlyContinue)

Write-Host ''
Write-Host ("بررسی {0} فایل PowerShell و {1} فایل batch" -f $psFiles.Count, $cmdFiles.Count) -ForegroundColor Cyan
Write-Host ''

foreach ($file in $psFiles) {
    $checked++
    $bytes = [IO.File]::ReadAllBytes($file.FullName)

    # 1) BOM: without it Windows PowerShell 5.1 reads the file as ANSI and every
    #    Persian string becomes mojibake, which then breaks the parser.
    $hasBom = $bytes.Length -ge 3 -and $bytes[0] -eq 0xEF -and $bytes[1] -eq 0xBB -and $bytes[2] -eq 0xBF
    if (-not $hasBom) {
        $hasPersian = [bool](Select-String -LiteralPath $file.FullName -Pattern '[\u0600-\u06FF]' -Quiet)
        if ($hasPersian) {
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
    $bareLf = ($bytes | Where-Object { $_ -eq 10 }).Count - (($bytes.Length - 1) | ForEach-Object { 0 })
    # cheaper: count \n and \r\n pairs
    $text = [Text.Encoding]::ASCII.GetString($bytes)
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
    Write-Host ("همه درست است: {0} فایل بررسی شد، صفر مشکل" -f $checked) -ForegroundColor Green
    exit 0
}
Write-Host ("{0} مشکل پیدا شد:" -f $problems.Count) -ForegroundColor Red
$problems | Format-Table -AutoSize
if (-not $Fix) { Write-Host 'برای اصلاح خودکار: همین فایل را با -Fix اجرا کنید' -ForegroundColor Yellow }
exit 1
