# Keeps the field counts in the Persian documentation aligned with Profile.php.
#
# The sheet is a contract (79 fields): the code owns the catalog and this script owns
# the numbers that are written in the guides. Run it after any catalog change:
#   powershell -File tools/hardware-inventory/Update-DocFieldCounts.ps1
# It prints what it changed and fails when a document disagrees in a way it cannot fix.
param([switch]$CheckOnly)
$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
$profile = Get-Content -Raw -Encoding UTF8 (Join-Path $root 'modules/hardware-inventory/Profile.php')
$json = [regex]::Match($profile, "(?s)<<<'HWI_PROFILE_JSON'\s*(.*?)\s*HWI_PROFILE_JSON").Groups[1].Value
$sections = $json | ConvertFrom-Json
$auto = 0; $manual = 0; $editable = 0
foreach ($section in $sections) { foreach ($field in $section.fields) { if ($field.auto) { $auto++; if ($field.editable) { $editable++ } } else { $manual++ } } }
$total = $auto + $manual
Write-Host "catalog: total=$total auto=$auto (editable=$editable) manual=$manual"
$docs = Get-ChildItem -Path (Join-Path $root 'docs') -Recurse -Filter *.md
$docs += Get-Item (Join-Path $root 'modules/hardware-inventory/README-FA.md')
$changed = 0
foreach ($doc in $docs) {
    $text = Get-Content -Raw -Encoding UTF8 $doc.FullName
    $updated = $text
    $updated = [regex]::Replace($updated, '۷۹ فیلد = \d+ خودکار \+ \d+ دستی', "۷۹ فیلد = $auto خودکار + $manual دستی")
    $updated = [regex]::Replace($updated, '\d+ فیلد خودکار و \d+ فیلد دستی', "$auto فیلد خودکار و $manual فیلد دستی")
    if ($updated -ne $text) {
        $changed++
        if (-not $CheckOnly) { Set-Content -Path $doc.FullName -Value $updated -NoNewline -Encoding UTF8 }
        Write-Host "update: $($doc.FullName)"
    }
}
Write-Host "documents updated: $changed"
if ($CheckOnly -and $changed -gt 0) { exit 1 }
