$ErrorActionPreference="Stop"
$project=Join-Path $PSScriptRoot "HardwareInventory.Agent\HardwareInventory.Agent.csproj"
$target=Join-Path $PSScriptRoot "publish\win-x64"
dotnet publish $project -c Release -r win-x64 --self-contained true -p:PublishSingleFile=true -p:IncludeNativeLibrariesForSelfExtract=true -o $target
if($LASTEXITCODE -ne 0){throw "dotnet publish failed: $LASTEXITCODE"}
Get-ChildItem $target -File|Get-FileHash -Algorithm SHA256|Format-Table -AutoSize
