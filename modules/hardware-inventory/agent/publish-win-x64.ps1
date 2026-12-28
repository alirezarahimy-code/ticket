# ساخت فایل اجرایی Agent برای همان مسیری که سامانه انتظار دارد.
# این فایل فقط پوستهٔ نازک روی build-agent.ps1 است تا تنظیمات ساخت در یک جا
# بماند: single-file، self-contained، همراه با استخراج کتابخانه‌های native،
# فشرده‌سازی و بدون فایل pdb. بدون IncludeNativeLibrariesForSelfExtract فایل
# اجرایی تک‌فایلی هنگام خواندن WMI از کار می‌افتد و بدون فشرده‌سازی حجم بسته
# حدود دو برابر می‌شود.
$ErrorActionPreference = 'Stop'
$builder = Join-Path $PSScriptRoot 'build-agent.ps1'
if (-not (Test-Path -LiteralPath $builder)) { throw "build-agent.ps1 not found next to $PSScriptRoot" }
& $builder -Configuration Release -Runtime win-x64
if ($LASTEXITCODE -ne 0) { throw "build-agent.ps1 failed with exit code $LASTEXITCODE" }
$target = Join-Path $PSScriptRoot 'publish\win-x64'
Get-ChildItem -LiteralPath $target -File | Get-FileHash -Algorithm SHA256 | Format-Table -AutoSize
