$ErrorActionPreference = 'Stop'
$root = Resolve-Path (Join-Path $PSScriptRoot '..\..')
$php = Get-Command php -ErrorAction Stop
$files = @(
    'fleet.php',
    'fleet-map.php',
    'modules/fleet/FleetService.php',
    'modules/fleet/FleetGeoClient.php',
    'fleet-map-api.php',
    'geo-service/public/index.php',
    'geo-service/import/import-organization-places.php',
    'tests/fleet/geo-client-smoke.php',
    'permissions.php',
    'lib/render.php'
)
$failed = @()
foreach ($relative in $files) {
    $path = Join-Path $root $relative
    if (-not (Test-Path -LiteralPath $path -PathType Leaf)) {
        $failed += "$relative (missing)"
        continue
    }
    & $php.Source -l $path
    if ($LASTEXITCODE -ne 0) { $failed += $relative }
}
if ($failed.Count -gt 0) {
    Write-Error ("PHP lint failed: " + ($failed -join ', '))
    exit 1
}
Write-Host 'PASS: all fleet-related PHP files passed php -l.'
