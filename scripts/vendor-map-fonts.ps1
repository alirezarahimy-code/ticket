$ErrorActionPreference = 'Stop'
$Version = '5.3.0'
$Root = Split-Path -Parent $PSScriptRoot
$Destination = Join-Path $Root 'assets/fonts'
$Temp = Join-Path ([System.IO.Path]::GetTempPath()) ('fleet-fonts-' + [guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path $Temp | Out-Null
try {
    if (-not (Get-Command npm -ErrorAction SilentlyContinue)) { throw 'npm is required only for this build-time asset step.' }
    & npm pack "@fontsource/noto-sans-arabic@$Version" --pack-destination $Temp --silent
    if ($LASTEXITCODE -ne 0) { throw 'npm pack failed.' }
    $Archive = Get-ChildItem -LiteralPath $Temp -Filter '*.tgz' | Select-Object -First 1
    if (-not $Archive) { throw 'Pinned font package was not produced.' }
    & tar -xzf $Archive.FullName -C $Temp
    if ($LASTEXITCODE -ne 0) { throw 'Unable to extract font package.' }
    New-Item -ItemType Directory -Force -Path $Destination | Out-Null
    $Files = @(
      'noto-sans-arabic-arabic-400-normal.woff2',
      'noto-sans-arabic-arabic-700-normal.woff2',
      'noto-sans-arabic-latin-400-normal.woff2',
      'noto-sans-arabic-latin-700-normal.woff2'
    )
    foreach ($File in $Files) {
        $Source = Join-Path $Temp "package/files/$File"
        if (-not (Test-Path $Source)) { throw "Required font asset missing: $File" }
        Copy-Item -LiteralPath $Source -Destination (Join-Path $Destination $File) -Force
    }
    $License = Join-Path $Temp 'package/LICENSE'
    if (-not (Test-Path $License)) { $License = Join-Path $Temp 'package/LICENSE.txt' }
    if (-not (Test-Path $License)) { throw 'OFL license missing from font package.' }
    Copy-Item -LiteralPath $License -Destination (Join-Path $Destination 'OFL-1.1.txt') -Force
    $HashTargets = ($Files + @('OFL-1.1.txt')) | ForEach-Object { Join-Path $Destination $_ }
    Get-FileHash -Algorithm SHA256 -Path $HashTargets |
      ForEach-Object { "$($_.Hash.ToLower())  $([IO.Path]::GetFileName($_.Path))" } |
      Set-Content -Encoding ascii (Join-Path $Destination 'NOTO-SANS-ARABIC-SHA256SUMS')
    Write-Host "Noto Sans Arabic $Version vendored into assets/fonts"
}
finally { Remove-Item -LiteralPath $Temp -Recurse -Force -ErrorAction SilentlyContinue }
