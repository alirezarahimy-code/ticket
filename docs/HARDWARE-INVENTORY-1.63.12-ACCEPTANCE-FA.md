# Hardware Inventory 1.63.12 — وضعیت و پذیرش فنی

## مرز معماری
ماژول Hardware Inventory مستقل است. داده‌های عملیاتی آن در جدول‌های اختصاصی hardware_inventory_* ذخیره می‌شود. هیچ تغییر ساختاری روی جدول‌های قدیمی assets یا tickets اعمال نشده و API قدیمی inventory.php وابستگی این ماژول نیست.

## قابلیت‌های پیاده‌سازی‌شده در شاخه
- مهاجرت 043: هویت Agent، توکن hash‌شده، Snapshot، Event و Nonce.
- مهاجرت 044: یادداشت‌های اپراتور و برچسب‌های دستگاه.
- API مستقل POST با اعتبارسنجی توکن، پنجره زمانی ۵ دقیقه، Nonce ضدبازپخش، محدودیت ۸ مگابایت و حذف Snapshot تکراری بر اساس SHA-256.
- Agent ویندوزی .NET 10 به‌صورت Windows Service و خروجی self-contained win-x64.
- جمع‌آوری CPU، BIOS، مادربرد، RAM، دیسک فیزیکی و منطقی، کارت شبکه، GPU، مانیتور، چاپگر، Plug-and-Play، سیستم‌عامل و نرم‌افزارهای ثبت‌شده در رجیستری.
- جمع‌آوری اطلاعات Computer Object از AD از طریق LDAP با Negotiate، Signing و Sealing؛ شامل DN، OU، objectGUID، OS، memberOf و اطلاعات RSOP/GPO در صورت وجود.
- صف آفلاین SQLite با WAL و synchronous FULL؛ payload و توکن با DPAPI LocalMachine رمز می‌شوند. ارسال مجدد صف هر پنج دقیقه انجام می‌شود، مستقل از فاصله برداشت روزانه.
- نصب سرویس با PowerShell، ACL محدود به SYSTEM و Administrators، دریافت مخفی توکن و جلوگیری از قرارگرفتن توکن در appsettings یا آرگومان command line.
- صفحه Ticket با دسترسی محدود به مدیران/IT، جستجوی Agent، مشاهده شناسنامه و قطعات، فهرست نرم‌افزارها، OU/GPO و ثبت یادداشت/برچسب با CSRF.
- ابزار CLI برای ایجاد Agent و چرخش/ابطال توکن.
- CI مستقل برای lint و قرارداد PHP و ساخت Windows x64؛ ممیزی آسیب‌پذیری NuGet نیز در مسیر Build قرار دارد.

## نصب روی محیط آزمایشی
1. از پایگاه‌داده نسخه پشتیبان تهیه کنید.
2. migrationهای 043 و 044 را به ترتیب اجرا کنید؛ نصب تازه نیز این ساختار را از schema.sql دریافت می‌کند.
3. از ریشه Ticket یک Agent بسازید:
   php tools/create-hardware-inventory-agent.php --label="نام دستگاه"
4. پروژه را با .NET SDK 10 روی Windows بسازید:
   modules/hardware-inventory/agent/publish-win-x64.ps1
5. خروجی publish/win-x64 را با install.ps1 نصب کنید. AgentId و HTTPS endpoint را بدهید؛ توکن در prompt مخفی پرسیده می‌شود.
6. در Ticket از مسیر صفحه «Inventory مستقل» وضعیت Agent و Snapshot را ببینید.

## پذیرش‌هایی که هنوز باید روی محیط واقعی انجام شوند
- اجرای migrationها روی نسخهٔ واقعی MariaDB/XAMPP و بررسی rollback.
- اجرای publish ویندوزی و نصب/حذف/ارتقای Windows Service روی Windows 10/11 و Windows Server.
- تست LDAP با حساب سرویس واقعی، مجوزهای خواندن Computer Object، دسترسی به OU و تولید RSOP/GPO؛ رفتار بدون Domain و هنگام قطع شبکه.
- تست چرخهٔ آفلاین واقعی: قطع شبکه، جمع‌آوری چند Snapshot، بازگشت شبکه، ارسال صف، پاسخ API و جلوگیری از replay.
- تست فشار و حجم payload، چند Agent هم‌زمان، رشد/پاک‌سازی Nonce و ظرفیت SQLite.
- بررسی مجوزها و دیدپذیری اطلاعات حساس سخت‌افزاری و نرم‌افزاری برای نقش‌های مختلف.
- ساخت بسته MSI امضاشده، ارتقای بی‌وقفه، حذف امن سرویس و سیاست نگهداری داده.
- تعیین قرارداد نهایی اتصال شناسه دستگاه به شناسنامه‌های قدیمی assets؛ در حال حاضر عمداً هیچ sync یا write به جدول قدیمی انجام نمی‌شود.

## نکتهٔ تحویل
وجود سورس و Workflow به‌معنای موفقیت Build یا پذیرش محیط واقعی نیست. فقط نتیجهٔ سبز CI و اجرای موارد پذیرش بالا اجازهٔ اعلام نسخهٔ عملیاتی را می‌دهد.
