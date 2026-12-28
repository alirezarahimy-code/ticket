# ============================================================================
#  استقرار Collector روی رایانه‌های مجاز دامنه -- بدون رفتن به تکتک
#  Mass deployment of the Collector to every domain computer
# ============================================================================
#
#  مسئله: ۲۰۰ رایانه. رفتن روی تکتک و چسباندن یک خط، عملی نیست.
#
#  راهحل: یک بار این فایل را روی سرور اجرا کنید. سه کار میکند:
#
#    ۱) دو پوشهٔ مشترک میسازد (یکی فقط-خواندنی برای ابزار، یکی فقط-ایجاد برای
#       برای دریافت شناسنامهها) و مجوزهایشان را درست تنظیم میکند
#    ۲) Collector را داخل پوشهٔ مشترک میگذارد
#    ۳) یک GPO (یا اگر نبود، یک اسکریپت توزیع) میسازد که روی هر رایانه
#       هنگام بوت، Collector را نصب و یک وظیفهٔ روزانه میسازد
#
#  نتیجه: هیچکدام از ۲۰۰ رایانه نیازی به دستزدن ندارد. بعد از یک ریاستارت،
#  همه خودشان شناسنامه میفرستند.
#
#  اجرا (روی سرور، PowerShell با Run as administrator):
#
#     .\Deploy-ToDomain.ps1 -DomainNetbios "CORP"
#
#  یا برای آزمایش روی چند رایانهٔ مشخص (بدون GPO):
#
#     .\Deploy-ToDomain.ps1 -Computers "PC-01","PC-02" -SkipGpo
# ============================================================================

[CmdletBinding()]
param(
    # نام کوتاه دامنه، مثل CORP
    [Parameter(Mandatory = $true)][string]$DomainNetbios,

    # ریشهٔ نصب سامانه روی این سرور (برای پیدا کردن Collector)
    [string]$TicketRoot = '',

    # مسیر پوشهٔ مشترک ابزار (فقط-خواندنی برای همه)
    [string]$ToolsShareName = 'hwi-tools$',
    [string]$ToolsDir = 'C:\hwi-tools',

    # مسیر پوشهٔ مشترک ورودی (فقط-نوشتنی برای رایانه‌های عضو گروه مجاز)
    [string]$InboxShareName = 'hwi-inbox$',
    [string]$InboxDir = 'C:\hwi-inbox',

    # فقط رایانه‌های عضو این گروه امنیتی می‌توانند ابزار را بخوانند و در Inbox فایل بسازند.
    [string]$CollectorGroup = '',

    # حساب اجرای Apache/PHP که باید فایل‌های دریافت‌شده را پردازش کند.
    [string]$InboxServiceAccount = 'SYSTEM',

    # نام GPO که ساخته میشود
    [string]$GpoName = 'Ticket Hardware Inventory Collector',

    # ساعت روزانهٔ برداشت
    [string]$DailyAt = '12:30',

    # فقط این رایانهها (اگر خالی باشد، کل دامنه)
    [string[]]$Computers = @(),

    # GPO نساز؛ فقط بررسی/آمادهسازی
    [switch]$SkipGpo,

    # فقط بررسی کن، هیچ تغییری نده
    [switch]$WhatIf
)

$ErrorActionPreference = 'Stop'
$logPath = Join-Path $env:TEMP 'hwi-domain-deploy.log'

function Say([string]$t, [string]$c = '') {
    if ($c) { Write-Host "[HWI] $t" -ForegroundColor $c } else { Write-Host "[HWI] $t" }
    try { Add-Content -LiteralPath $logPath -Encoding utf8 -Value ("{0:yyyy-MM-dd HH:mm:ss}  {1}" -f (Get-Date), $t) } catch { }
}
function Head([string]$t) {
    Write-Host ''
    Write-Host "═══ $t ═══" -ForegroundColor Cyan
    try { Add-Content -LiteralPath $logPath -Encoding utf8 -Value "=== $t ===" } catch { }
}
function Stop-Here([string]$problem, [string]$fix) {
    Write-Host ''
    Write-Host '######################## متوقف شد ########################' -ForegroundColor Red
    Write-Host $problem -ForegroundColor Red
    Write-Host ''
    Write-Host 'راه حل:' -ForegroundColor Yellow
    Write-Host $fix
    Write-Host ''
    Write-Host "گزارش: $logPath" -ForegroundColor DarkGray
    Read-Host 'Enter بزنید' | Out-Null
    exit 1
}

# ---------------------------------------------------------------------------
#  0. بررسیهای اولیه
# ---------------------------------------------------------------------------
$identity = [Security.Principal.WindowsIdentity]::GetCurrent()
$principal = [Security.Principal.WindowsPrincipal]::new($identity)
if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    Stop-Here 'این اسکریپت باید با دسترسی Administrator اجرا شود.' `
        'روی Windows PowerShell راستکلیک کنید و "Run as administrator" را بزنید.'
}

Write-Host ''
Write-Host '############################################################' -ForegroundColor Cyan
Write-Host '#  استقرار گروهی موجودی سختافزار روی دامنه                 #' -ForegroundColor Cyan
Write-Host '#  Mass deployment to the domain                            #' -ForegroundColor Cyan
Write-Host '############################################################' -ForegroundColor Cyan

# Is this machine a domain member? Win32_ComputerSystem answers that without the
# ActiveDirectory module, which is missing on a non-DC server. Get-ADDomain only
# runs when the module is present, and never decides membership by itself.
$computer = Get-CimInstance Win32_ComputerSystem
if (-not $computer.PartOfDomain) {
    Stop-Here 'این رایانه عضو دامنه نیست.' `
        "این ابزار برای دامنه ساخته شده است.`n  اگر رایانه ها در دامنه نیستند، از همان مسیر فایل یا شبکه استفاده کنید."
}
Say ("دامنه: {0}" -f $computer.Domain)

$hasAdModule = $null -ne (Get-Module -ListAvailable -Name ActiveDirectory)
if ($hasAdModule) { Import-Module ActiveDirectory -ErrorAction Stop }

# The inbox is intentionally not writable by Everyone, Users or all domain PCs.
# The allow-list is a security group containing only the authorized computer accounts.
$adSupport = @{ Root = $null; DomainNetbios = '' }
if ($hasAdModule) {
    try { $adDomain = Get-ADDomain -ErrorAction Stop }
    catch { Stop-Here 'دامنهٔ Active Directory پیدا نشد.' 'روی سرور عضو همان دامنه اجرا کنید و اتصال/مجوز Active Directory را بررسی کنید.' }
    $adSupport.DomainNetbios = [string]$adDomain.NetBIOSName
} else {
    # Many member servers do not have RSAT. The three facts this script needs
    # (domain NetBIOS name, group SID, computer-only members) are read directly
    # over LDAP/ADSI so the script works without the ActiveDirectory module.
    Say 'ماژول ActiveDirectory نصب نیست؛ گروه Collector از راه LDAP خوانده می‌شود.' 'Yellow'
    try {
        $adSupport.Root = New-Object System.DirectoryServices.DirectoryEntry("LDAP://$($computer.Domain)")
        $ldapRootDse = New-Object System.DirectoryServices.DirectoryEntry('LDAP://RootDSE')
        $configNc = [string]$ldapRootDse.Properties['configurationNamingContext'][0]
        $configRoot = New-Object System.DirectoryServices.DirectoryEntry("LDAP://$configNc")
        $partSearch = New-Object System.DirectoryServices.DirectorySearcher($configRoot)
        $partSearch.Filter = "(&(objectClass=crossRef)(dnsRoot=$($computer.Domain)))"
        $partSearch.PropertiesToLoad.AddRange(@('nETBIOSName')) | Out-Null
        $partRows = @($partSearch.FindAll())
        if ($partRows.Count -gt 0) { $adSupport.DomainNetbios = [string]$partRows[0].Properties['netbiosname'][0] }
    } catch { }
    if ([string]::IsNullOrWhiteSpace($adSupport.DomainNetbios)) {
        $adSupport.DomainNetbios = ($computer.Domain.Split('.')[0])
    }
}
$adNetbios = [string]$adSupport.DomainNetbios
if ($DomainNetbios -ine $adNetbios) {
    Stop-Here ("نام دامنه با دامنهٔ این سرور یکی نیست: {0}" -f $adNetbios) 'پارامتر -DomainNetbios را با NetBIOS دامنه برابر کنید.'
}
$DomainNetbios = $adNetbios
if ([string]::IsNullOrWhiteSpace($CollectorGroup)) { $CollectorGroup = "$DomainNetbios\HWI-Collectors" }
if ($CollectorGroup -notmatch '^[^\\]+\\[^\\]+$') {
    Stop-Here 'نام گروه Collector معتبر نیست.' 'از قالب DOMAIN\HWI-Collectors استفاده کنید.'
}
$collectorGroupParts = $CollectorGroup.Split('\', 2)
if ($collectorGroupParts[0] -ine $DomainNetbios) {
    Stop-Here 'گروه Collector باید در همین دامنه باشد.' ("گروه مجاز نمونه: {0}\HWI-Collectors" -f $DomainNetbios)
}
$collectorSam = $collectorGroupParts[1]
if ($hasAdModule) {
    try { $collectorAdGroup = Get-ADGroup -Identity $collectorSam -ErrorAction Stop }
    catch { Stop-Here ("گروه امنیتی پیدا نشد: {0}" -f $CollectorGroup) 'یک گروه امنیتی Global به نام HWI-Collectors بسازید و رایانه‌های مجاز را عضو کنید.' }
    if ([string]$collectorAdGroup.GroupCategory -ne 'Security' -or [string]$collectorAdGroup.GroupScope -ne 'Global') {
        Stop-Here 'گروه Collector باید از نوع Global Security باشد.' 'یک گروه Global از نوع Security بسازید؛ از گروه توزیعی یا Domain Computers استفاده نکنید.'
    }
    $collectorMembers = @(Get-ADGroupMember -Identity $collectorAdGroup -Recursive -ErrorAction Stop)
    if ($collectorMembers.Count -eq 0) {
        Stop-Here 'گروه Collector هیچ رایانهٔ مجازی ندارد.' 'فقط حساب‌های رایانه‌ای مجاز (نامی که به $ ختم می‌شود) را عضو گروه کنید.'
    }
    $nonComputerMembers = @($collectorMembers | Where-Object { [string]$_.ObjectClass -ne 'computer' })
    if ($nonComputerMembers.Count -gt 0) {
        Stop-Here 'گروه Collector باید فقط شامل حساب‌های رایانه‌ای باشد.' 'کاربرها و گروه‌های دیگر را حذف کنید؛ Collector با حساب ماشین به SMB می‌رسد.'
    }
    $collectorGroupSid = $collectorAdGroup.SID.Value
    $collectorMemberCount = $collectorMembers.Count
} else {
    $groupSearch = New-Object System.DirectoryServices.DirectorySearcher($adSupport.Root)
    $groupSearch.Filter = "(&(objectClass=group)(sAMAccountName=$collectorSam))"
    $groupSearch.PropertiesToLoad.AddRange(@('distinguishedName', 'groupType', 'member', 'objectSid')) | Out-Null
    $groupRows = @($groupSearch.FindAll())
    if ($groupRows.Count -eq 0) {
        Stop-Here ("گروه امنیتی پیدا نشد: {0}" -f $CollectorGroup) 'یک گروه امنیتی Global به نام HWI-Collectors بسازید و رایانه‌های مجاز را عضو کنید.'
    }
    $collectorGroupRow = $groupRows[0]
    $groupType = [int]$collectorGroupRow.Properties['grouptype'][0]
    # A security group has bit 0x80000000 set (negative as signed Int32); a Global group has bit 0x00000002.
    if ($groupType -ge 0 -or (($groupType -band 0x00000002) -eq 0)) {
        Stop-Here 'گروه Collector باید از نوع Global Security باشد.' 'یک گروه Global از نوع Security بسازید؛ از گروه توزیعی یا Domain Computers استفاده نکنید.'
    }
    $memberDns = @($collectorGroupRow.Properties['member'])
    if ($memberDns.Count -eq 0) {
        Stop-Here 'گروه Collector هیچ رایانهٔ مجازی ندارد.' 'فقط حساب‌های رایانه‌ای مجاز (نامی که به $ ختم می‌شود) را عضو گروه کنید.'
    }
    $nonComputerMembers = @()
    foreach ($memberDn in $memberDns) {
        try {
            $memberEntry = New-Object System.DirectoryServices.DirectoryEntry("LDAP://$memberDn")
            $memberClasses = @($memberEntry.Properties['objectClass']) | ForEach-Object { ([string]$_).ToLowerInvariant() }
            if ($memberClasses -notcontains 'computer') { $nonComputerMembers += [string]$memberEntry.Properties['name'][0] }
        } catch {
            $nonComputerMembers += [string]$memberDn
        }
    }
    if ($nonComputerMembers.Count -gt 0) {
        Stop-Here 'گروه Collector باید فقط شامل حساب‌های رایانه‌ای باشد.' 'کاربرها و گروه‌های دیگر را حذف کنید؛ Collector با حساب ماشین به SMB می‌رسد.'
    }
    $collectorGroupSid = (New-Object System.Security.Principal.SecurityIdentifier(([byte[]]$collectorGroupRow.Properties['objectsid'][0]), 0)).Value
    $collectorMemberCount = $memberDns.Count
}
Say ("گروه مجاز Collector: {0} ({1} رایانه)" -f $CollectorGroup, $collectorMemberCount)

# TicketRoot: find the application
if ([string]::IsNullOrWhiteSpace($TicketRoot)) {
    $candidates = @(
        (Join-Path $PSScriptRoot '..\..\..'),
        (Join-Path $PSScriptRoot '..\..'),
        'C:\xampp\htdocs\ticket', 'D:\xampp\htdocs\ticket',
        'C:\laragon\www\ticket', 'C:\wamp64\www\ticket'
    )
    foreach ($c in $candidates) {
        $full = [IO.Path]::GetFullPath((Join-Path $c '.'))
        if (Test-Path -LiteralPath (Join-Path $full 'VERSION')) { $TicketRoot = $full; break }
    }
}
if ([string]::IsNullOrWhiteSpace($TicketRoot) -or -not (Test-Path -LiteralPath (Join-Path $TicketRoot 'VERSION'))) {
    Stop-Here 'پوشهٔ سامانه پیدا نشد.' `
        "با پارامتر مسیر را بدهید:`n  .\Deploy-ToDomain.ps1 -DomainNetbios `"$DomainNetbios`" -TicketRoot `"C:\xampp\htdocs\ticket`""
}
Say "سامانه: $TicketRoot  (نسخه $((Get-Content (Join-Path $TicketRoot 'VERSION') -Raw).Trim()))"

# The collector must exist in this package
$collectorSrc = Join-Path $TicketRoot 'modules\hardware-inventory\agent\Collect-HardwareInventory.ps1'
$installerSrc = Join-Path $TicketRoot 'modules\hardware-inventory\agent\Install-HardwareInventory.ps1'
foreach ($f in @($collectorSrc, $installerSrc)) {
    if (-not (Test-Path -LiteralPath $f)) {
        Stop-Here "فایل لازم پیدا نشد: $f" `
            'بستهٔ بهروزرسانی ۱.۶۳.۱۳ کاملاً نصب نشده است. اول آن را نصب کنید.'
    }
}

# ---------------------------------------------------------------------------
#  1. ساخت پوشهها و مجوزها
# ---------------------------------------------------------------------------
Head 'آمادهسازی پوشهها'

foreach ($dir in @($ToolsDir, $InboxDir)) {
    if (-not (Test-Path -LiteralPath $dir)) {
        if ($WhatIf) { Say "[WhatIf] ساخت $dir" 'Yellow' }
        else { New-Item -ItemType Directory -Force -Path $dir | Out-Null; Say "ساخته شد: $dir" }
    } else {
        Say "از قبل هست: $dir"
    }
}

if (-not $WhatIf) {
    Copy-Item -LiteralPath $collectorSrc -Destination (Join-Path $ToolsDir 'Collect-HardwareInventory.ps1') -Force
    Copy-Item -LiteralPath $installerSrc -Destination (Join-Path $ToolsDir 'Install-HardwareInventory.ps1') -Force
    $win7Src = Join-Path $PSScriptRoot 'Install-Collector-Win7.ps1'
    if (Test-Path -LiteralPath $win7Src) { Copy-Item -LiteralPath $win7Src -Destination (Join-Path $ToolsDir 'Install-Collector-Win7.ps1') -Force }
    $wmfSrc = Join-Path $PSScriptRoot 'WMF51'
    if (Test-Path -LiteralPath $wmfSrc) { Copy-Item -LiteralPath $wmfSrc -Destination (Join-Path $ToolsDir 'WMF51') -Recurse -Force }
    Say 'Collector و نصبکننده در پوشهٔ ابزار کپی شدند.'

    # Rebuild the directory ACLs from a clean state so inherited Everyone/Users
    # entries cannot silently keep granting access on an older pre-existing folder.
    $systemAce = '*S-1-5-18:(OI)(CI)F'
    $adminsAce = '*S-1-5-32-544:(OI)(CI)F'
    $toolsAces = @($systemAce, $adminsAce, "*$collectorGroupSid`:(OI)(CI)RX")
    & icacls.exe $ToolsDir /reset /T /C /Q | Out-Null
    if ($LASTEXITCODE -ne 0) { Stop-Here 'بازنشانی ACL پوشهٔ ابزار ناموفق بود.' 'مجوزهای NTFS و حساب Administrator را بررسی کنید.' }
    & icacls.exe $ToolsDir /inheritance:r /T /C /Q | Out-Null
    if ($LASTEXITCODE -ne 0) { Stop-Here 'حذف ACL ارث‌رسیدهٔ پوشهٔ ابزار ناموفق بود.' 'مجوزهای NTFS را بررسی کنید.' }
    & icacls.exe $ToolsDir /grant:r @toolsAces /T /C /Q | Out-Null
    if ($LASTEXITCODE -ne 0) { Stop-Here 'اعطای ACL محدود به پوشهٔ ابزار ناموفق بود.' 'عضویت Domain Computers و مجوزهای NTFS را بررسی کنید.' }

    # The Collector receives only X (traverse) + WD (create file) on the inbox
    # directory itself. It cannot list, read, overwrite or delete any uploaded file.
    $inboxAces = @($systemAce, $adminsAce)
    if ($InboxServiceAccount -notin @('SYSTEM', 'NT AUTHORITY\SYSTEM')) {
        $inboxAces += "${InboxServiceAccount}:(OI)(CI)M"
    }
    & icacls.exe $InboxDir /reset /T /C /Q | Out-Null
    if ($LASTEXITCODE -ne 0) { Stop-Here 'بازنشانی ACL پوشهٔ ورودی ناموفق بود.' 'مجوزهای NTFS و حساب Administrator را بررسی کنید.' }
    & icacls.exe $InboxDir /inheritance:r /T /C /Q | Out-Null
    if ($LASTEXITCODE -ne 0) { Stop-Here 'حذف ACL ارث‌رسیدهٔ پوشهٔ ورودی ناموفق بود.' 'مجوزهای NTFS را بررسی کنید.' }
    & icacls.exe $InboxDir /grant:r @inboxAces /T /C /Q | Out-Null
    if ($LASTEXITCODE -ne 0) { Stop-Here 'اعطای ACL سرور به پوشهٔ ورودی ناموفق بود.' 'حساب Apache/PHP را با -InboxServiceAccount مشخص کنید.' }
    & icacls.exe $InboxDir /grant "*$collectorGroupSid`:(X,WD)" | Out-Null
    if ($LASTEXITCODE -ne 0) { Stop-Here 'اعطای مجوز ایجاد فایل به گروه Collector ناموفق بود.' 'SID گروه و مجوز NTFS را بررسی کنید.' }

    function Set-HwiShareAcl([string]$Name, [string]$Path, [string]$Account, [string]$Right) {
        $existing = Get-SmbShare -Name $Name -ErrorAction SilentlyContinue
        if ($existing -and [IO.Path]::GetFullPath($existing.Path).TrimEnd('\') -ine [IO.Path]::GetFullPath($Path).TrimEnd('\')) {
            Stop-Here ("اشتراک {0} از قبل به مسیر دیگری اشاره می‌کند: {1}" -f $Name, $existing.Path) 'مسیر اشتراک موجود را دستی بررسی کنید؛ اسکریپت آن را تغییر نمی‌دهد.'
        }
        if (-not $existing) {
            New-SmbShare -Name $Name -Path $Path -FullAccess 'BUILTIN\Administrators' | Out-Null
        }
        foreach ($ace in @(Get-SmbShareAccess -Name $Name -ErrorAction Stop)) {
            Revoke-SmbShareAccess -Name $Name -AccountName $ace.AccountName -Force -Confirm:$false | Out-Null
        }
        Grant-SmbShareAccess -Name $Name -AccountName 'BUILTIN\Administrators' -AccessRight Full -Force | Out-Null
        Grant-SmbShareAccess -Name $Name -AccountName $Account -AccessRight $Right -Force | Out-Null
        $unexpected = @(Get-SmbShareAccess -Name $Name | Where-Object {
            $_.AccountName -notin @('BUILTIN\Administrators', $Account) -or $_.AccessControlType -ne 'Allow'
        })
        if ($unexpected.Count -gt 0) {
            Stop-Here ("ACL اشتراک {0} شامل مجوز پیش‌بینی‌نشده است." -f $Name) 'ACL اشتراک را دستی بازبینی کنید؛ اشتراک را فعال نگذارید.'
        }
        Say ("ACL اشتراک {0}: مدیران Full، {1} {2}" -f $Name, $Account, $Right) 'Green'
    }

    Set-HwiShareAcl $ToolsShareName $ToolsDir $CollectorGroup 'Read'
    Set-HwiShareAcl $InboxShareName $InboxDir $CollectorGroup 'Change'
    if ($InboxServiceAccount -notin @('SYSTEM', 'NT AUTHORITY\SYSTEM')) {
        Grant-SmbShareAccess -Name $InboxShareName -AccountName $InboxServiceAccount -AccessRight Change -Force | Out-Null
        Say ("ACL اشتراک {0}: {1} Change (حساب اجرای وب برای پردازش فایل‌ها)" -f $InboxShareName, $InboxServiceAccount) 'Green'
    }
    Say 'مجوزها تنظیم شدند: ابزار فقط خواندنی؛ Inbox فقط برای گروه رایانه‌های مجاز و بدون خواندن/فهرست/حذف.'
}

$uncTools = "\\$env:COMPUTERNAME\$ToolsShareName"
$uncInbox = "\\$env:COMPUTERNAME\$InboxShareName"
# In a PHP single-quoted string every backslash must be doubled, so the UNC path
# \\SERVER\hwi-inbox$ is written '\\\\SERVER\\hwi-inbox$' in config.php.
$uncInboxPhp = $uncInbox.Replace('\', '\\')
Say "مسیر ابزار: $uncTools"
Say "مسیر ورودی: $uncInbox"

# ---------------------------------------------------------------------------
#  2. گفتن مسیر ورودی به خود سامانه
# ---------------------------------------------------------------------------
Head 'معرفی پوشهٔ ورودی به سامانه'

$configFile = Join-Path $TicketRoot 'config.php'
if (Test-Path -LiteralPath $configFile) {
    $configText = Get-Content -LiteralPath $configFile -Raw
    if ($configText -match "'hardware_inventory'\s*=>") {
        Say "در config.php بخش hardware_inventory از قبل هست؛ اگر inbox_dir غلط است دستی عوض کنید." 'Yellow'
        Say "  مقدار درست: 'inbox_dir' => '$uncInboxPhp'" 'Yellow'
    } else {
        Say 'config.php باید این بخش را داشته باشد:' 'Yellow'
        Say "  'hardware_inventory' => ['inbox_dir' => '$uncInboxPhp']," 'Yellow'
        Say 'این خط را در آرایهٔ اصلی config.php اضافه کنید و Apache را ریاستارت کنید.' 'Yellow'
    }
} else {
    Say "config.php پیدا نشد در $TicketRoot -- مسیر ورودی را در تنظیمات سامانه وارد کنید." 'Yellow'
}

# ---------------------------------------------------------------------------
#  3. ساخت GPO
# ---------------------------------------------------------------------------
if ($SkipGpo) {
    Head 'GPO ساخته نشد (SkipGpo)'
    Say "برای توزیع دستی روی این رایانه‌ها:" 'Yellow'
    Say "  .\Deploy-ToDomain.ps1 -DomainNetbios $DomainNetbios -CollectorGroup $CollectorGroup -Computers 'PC-01','PC-02'" 'Yellow'
} else {
    Head 'ساخت GPO'

    $gpoCommand = "powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File `"$uncTools\Install-HardwareInventory.ps1`" -ToolsShare `"$uncTools`" -InboxPath `"$uncInbox`" -DailyAt $DailyAt"

    Say 'دستور نصب که روی هر رایانه اجرا می‌شود:'
    Write-Host "  $gpoCommand" -ForegroundColor DarkGray

    # The GroupPolicy module (Get-GPO / New-GPO) and the gpmc.msc console come
    # with the RSAT Group Policy Management Tools and are often missing on the
    # web server. That must never stop the run: folders, shares and the config
    # hint above are already done. Without the module you create the GPO once by
    # hand in gpmc.msc (the same steps as always).
    $hasGpoModule = $null -ne (Get-Module -ListAvailable -Name GroupPolicy)
    if ($hasGpoModule) {
        Import-Module GroupPolicy -ErrorAction SilentlyContinue
    }

    if ($WhatIf) {
        Say '[WhatIf] GPO ساخته نمی‌شود.' 'Yellow'
        if (-not $hasGpoModule) {
            Say '[WhatIf] ماژول GroupPolicy هم نصب نیست؛ برای ساخت خودکار GPO و پنجرهٔ gpmc.msc لازم است.' 'Yellow'
        }
    } else {
        if ($hasGpoModule) {
            try {
                $gpo = Get-GPO -Name $GpoName -ErrorAction SilentlyContinue
                if (-not $gpo) {
                    $gpo = New-GPO -Name $GpoName -Comment 'Collects hardware inventory into the Ticket system'
                    Say "GPO ساخته شد: $GpoName" 'Green'
                } else {
                    Say "GPO از قبل هست: $GpoName"
                }
            } catch {
                Say "ساخت GPO کامل نشد: $($_.Exception.Message)" 'Yellow'
                Say 'راه جایگزین: GPO را دستی در gpmc.msc بسازید (مراحل زیر) یا از -Computers استفاده کنید.' 'Yellow'
            }
        } else {
            Say 'ماژول GroupPolicy روی این رایانه نصب نیست؛ GPO را یک‌بار دستی می‌سازیم.' 'Yellow'
            Say 'نصب روی Windows 10/11: Add-WindowsCapability -Online -Name Rsat.GroupPolicy.Management.Tools~~~~0.0.1.0' 'Yellow'
            Say 'نصب روی Windows Server: Install-WindowsFeature GPMC' 'Yellow'
            Say 'بعد همین اسکریپت را دوباره اجرا کنید تا GPO را خودش بسازد، یا در gpmc.msc دستی بسازید.' 'Yellow'
        }

        # The startup script is always added by hand in gpmc.msc: the GPO's only
        # job is the startup script and adding it needs the GUI window.
        Write-Host ''
        Say 'اسکریپت Startup را در Group Policy Management Console اضافه کنید:' 'Yellow'
        Write-Host ''
        Write-Host '  1) gpmc.msc را باز کنید' -ForegroundColor White
        Write-Host "  2) GPO با نام `"$GpoName`" را پیدا کنید (اگر نبود: Group Policy Objects <- New)" -ForegroundColor White
        Write-Host '  3) Edit <- Computer Configuration <- Policies <- Windows Settings' -ForegroundColor White
        Write-Host '     <- Scripts (Startup/Shutdown) <- Startup' -ForegroundColor White
        Write-Host '  4) Add <- Script Name: powershell.exe' -ForegroundColor White
        Write-Host "     Script Parameters: -NoProfile -NonInteractive -ExecutionPolicy Bypass -File `"$uncTools\Install-HardwareInventory.ps1`" -ToolsShare `"$uncTools`" -InboxPath `"$uncInbox`" -DailyAt $DailyAt" -ForegroundColor White
        Write-Host ''
        Write-Host '  5) GPO را به OU رایانه‌ها لینک کنید' -ForegroundColor White
        Write-Host ''
    }
}

# ---------------------------------------------------------------------------
#  4. توزیع مستقیم روی رایانههای مشخص (بدون GPO)
# ---------------------------------------------------------------------------
if ($Computers.Count -gt 0) {
    Head "توزیع روی $($Computers.Count) رایانه"
    $ok = 0; $failed = @()
    foreach ($name in $Computers) {
        Say "-> $name"
        try {
            $remoteArgs = @(
                '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass',
                '-File', "$uncTools\Install-HardwareInventory.ps1",
                '-ToolsShare', $uncTools,
                '-InboxPath', $uncInbox,
                '-DailyAt', $DailyAt,
                '-RunNow'
            )
            $result = Invoke-Command -ComputerName $name -ScriptBlock {
                param($a) & powershell.exe @a; $LASTEXITCODE
            } -ArgumentList (,$remoteArgs) -ErrorAction Stop
            if ($result -eq 0) { Say "  $name : OK" 'Green'; $ok++ }
            else { Say "  $name : کد خطا $result" 'Yellow'; $failed += $name }
        } catch {
            Say "  $name : ناموفق -- $($_.Exception.Message)" 'Yellow'
            $failed += $name
        }
    }
    Say "نتیجه: $ok موفق، $($failed.Count) ناموفق"
    if ($failed.Count -gt 0) { Say ("ناموفقها: " + ($failed -join ', ')) 'Yellow' }
}

# ---------------------------------------------------------------------------
#  5. پایان
# ---------------------------------------------------------------------------
Head 'پایان'
Write-Host ''
Write-Host ' حالا چه اتفاقی میافتد:' -ForegroundColor White
Write-Host '  * اگر GPO لینک شد: هر رایانه در ریاستارت بعدی Collector را نصب میکند' -ForegroundColor White
Write-Host '  * هیچکدام از ۲۰۰ رایانه نیاز به دستزدن ندارد' -ForegroundColor White
Write-Host ''
Write-Host ' بررسی نتیجه در سامانه:' -ForegroundColor White
Write-Host '  رایانهها و شناسنامه <- "دریافت و پردازش شناسنامهها"' -ForegroundColor Cyan
Write-Host ''
Write-Host " گزارش کامل: $logPath" -ForegroundColor DarkGray
Write-Host ''
Read-Host 'Enter بزنید' | Out-Null
