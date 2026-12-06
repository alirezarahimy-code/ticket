$ErrorActionPreference = 'Stop'
$Version = '6.20.0'
$Root = Split-Path -Parent $PSScriptRoot
$Destination = Join-Path $Root 'assets/vendor/maplibre-gl'
$Temp = Join-Path ([System.IO.Path]::GetTempPath()) ('fleet-maplibre-' + [guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path $Temp | Out-Null
try {
    if (-not (Get-Command npm -ErrorAction SilentlyContinue)) { throw 'npm is required only for this build-time asset step.' }
    & npm pack "maplibre-gl@$Version" --pack-destination $Temp --silent
    if ($LASTEXITCODE -ne 0) { throw 'npm pack failed.' }
    $Archive = Join-Path $Temp "maplibre-gl-$Version.tgz"
    if (-not (Test-Path $Archive)) { throw 'Pinned MapLibre archive was not produced.' }
    & tar -xzf $Archive -C $Temp
    if ($LASTEXITCODE -ne 0) { throw 'Unable to extract MapLibre archive.' }
    $Dist = Join-Path $Temp 'package/dist'
    $Files = @('maplibre-gl.mjs','maplibre-gl-worker.mjs','maplibre-gl.css')
    New-Item -ItemType Directory -Force -Path $Destination | Out-Null
    foreach ($File in $Files) {
        $Source = Join-Path $Dist $File
        if (-not (Test-Path $Source)) { throw "Required asset missing: $File" }
        Copy-Item -LiteralPath $Source -Destination (Join-Path $Destination $File) -Force
    }
    $License = Join-Path $Temp 'package/LICENSE.txt'
    if (-not (Test-Path $License)) { $License = Join-Path $Temp 'package/LICENSE' }
    if (-not (Test-Path $License)) { throw 'MapLibre license file missing from npm package.' }
    Copy-Item -LiteralPath $License -Destination (Join-Path $Destination 'LICENSE.txt') -Force
    $HashTargets = ($Files + @('LICENSE.txt')) | ForEach-Object { Join-Path $Destination $_ }
    Get-FileHash -Algorithm SHA256 -Path $HashTargets |
        ForEach-Object { "$($_.Hash.ToLower())  $([IO.Path]::GetFileName($_.Path))" } |
        Set-Content -Encoding ascii (Join-Path $Destination 'SHA256SUMS')
    Write-Host "MapLibre GL JS $Version vendored into assets/vendor/maplibre-gl"
}
finally {
    Remove-Item -LiteralPath $Temp -Recurse -Force -ErrorAction SilentlyContinue
}
