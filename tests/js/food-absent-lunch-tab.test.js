// قرارداد استقرار نسخهٔ نهایی ۱٫۶۳٫۳ — اجرا: node tests/js/food-absent-lunch-tab.test.js
'use strict';
const fs = require('fs'), path = require('path'), assert = require('assert');
const root = path.resolve(__dirname, '../..');
const read = f => fs.readFileSync(path.join(root, f), 'utf8');
const html = read('food-ticket-web/index.html');
const php = read('food-ticket.php');
const guide = read('help-guide.php');
const bot = read('chatbot.php');
// فقط استایل/ماژول تزریقشدهٔ ۱٫۶۳٫۳ ملاک است؛ خود پنل نمودارها و برچسب «وعده» دیگری هم دارد.
const cssStart = html.indexOf('/* ۱٫۶۳٫۳');
const injected = html.slice(cssStart, html.indexOf('</style>', cssStart));
const moduleCode = [...html.matchAll(/<script>([\s\S]*?)<\/script>/g)].map(m => m[1]).find(x => x.includes('window.AbsentLunchReport=')) || '';
const bundle = injected + moduleCode;
const A = (c, m) => assert(c, m);

A(html.includes("['absent-lunch','غایبین ناهار']"), 'تب تازه در REPORT_TABS');
A(html.includes("['reconciliation','تطبیق خرید و توزیع'],['absent-lunch','غایبین ناهار'],['absence-excuses','موجه‌کردن غیبت غذا']]"), 'آرایهٔ REPORT_TABS معتبر است');
A(html.includes("tab==='absent-lunch')body=window.AbsentLunchReport?window.AbsentLunchReport.html()"), 'reportView محتوای تب را رندر میکند');
A(html.includes('window.AbsentLunchReport.load(false)'), 'render لودر تب را صدا میزند');
A(!html.includes('option value="absent"'), 'گزینهٔ قدیمی نوع گزارش حذف شده');
A(!html.includes("['absent-report','غایبین ناهار']"), 'نمای مستقل اضافه نشده');
A(html.includes("state.reportTab='absent-lunch'"), 'حالت ذخیرهشدهٔ قدیمی هدایت میشود');
A(html.includes("PANEL_VERSION='1.37.62'") && php.includes("FOOD_TICKET_PANEL_VERSION = '1.37.62'"), 'نسخههای پنل هماهنگاند');
A(bundle.includes('window.AbsentLunchReport={html:html,load:load'), 'ماژول تب تعریف شده');
A(bundle.includes('function mapped(items)'), 'نگاشت بکاند');
A(!bundle.includes('window.FoodOrgGroups.groupOf(map,r)'), 'گروهبندی معاونت');
A(bundle.includes('if(active())load(false)'), 'استارتاپ امن');

// صفحهها جدا: ۵ چیپ فقط در گزارشگیری
A(html.includes('alr-classic-chips'), 'پنج چیپ داخل فرم گزارشگیری');
A((html.match(/data-classic-chip=/g) || []).length >= 5, 'پنج چیپ آمار');
A(html.includes('alr-chips'), 'چیپهای صفحهٔ غایبین');

// سه تب و فیلدها
A(['فهرست یکجا','بر اساس واحد سازمانی','تفکیک و جزئیات'].every(t => bundle.includes(t)), 'نام سه زیرنما');
A(bundle.includes("detail:['row','pc','first','last','dep','food','jal','status','amount','priceState']"), 'فیلدهای تفکیک و جزئیات');
A(bundle.includes("flat:['row','pc','first','last','dep','count','amountTotal','status']"), 'فهرست یکجا بدون تاریخ غیبت و با مجموع مبلغ');
A(bundle.includes("dept:['row','pc','first','last','dep','count','amountTotal','status']"), 'تب معاونت بدون تاریخ غیبت و با مجموع مبلغ');
A(bundle.includes("key:'amountTotal',label:'مجموع مبلغ (ریال)'"), 'فیلد مجموع مبلغ برای هر پرسنل');
A(bundle.includes('u.amountTotal=rial(u.amountValue)'), 'جمع مبالغ هر پرسنل در بازه');
A(bundle.includes('u.amountValue+=r.amountValue'), 'تجمیع قیمت روزهای غیبت');
A(!bundle.includes("label:'وعده'"), 'ستون وعده حذف شده');
A(bundle.includes("label:'نوع غذا'"), 'نوع غذا = نام غذای سفارش');
A(bundle.includes('alr-group-head h4 b'), 'N نفر · M وعده بولد چسبیده');

// چارت + تیکها
A(bundle.includes('data-alr-all'), 'تیک «همه واحدهای سازمانی»');
A(bundle.includes('data-alr-dep-check='), 'تیک کنار نام هر معاونت');
A(bundle.includes('data-alr-dep-toggle='), 'کلیک روی نام/legend');
A(bundle.includes('function syncIndeterminate('), 'حالت میانی indeterminate');
A(bundle.includes('function rerender('), 'رندر بعد از تغییر تیکها');
A(bundle.includes('.alr-row.off{opacity:.38}'), 'معاونتهای انتخابنشده کمرنگ');
A(bundle.includes('شروع بازه: ') && bundle.includes('پایان بازه: '), 'محور صریح شروع ← پایان بازه');
A(bundle.includes('alr-mean') && bundle.includes('alr-grid'), 'grid و میانگین خطچین');
A(!bundle.includes('<svg'), 'چارت SVG کشیده نیست');

// چاپ خالص
A(bundle.includes('body.printing-absent-lunch>*:not(#alrPrint){display:none!important}'), 'چاپ محدود به کلاس غایبین');
A(!bundle.includes('body>*:not(#alrPrint)'), 'قانون چاپ سراسری حذف شده');
A(bundle.includes('data-no-sort'), 'جدول غایبین از مرتب‌ساز عمومی DOM مستثنا است');
A(bundle.includes("'afterprint'"), 'پاک‌سازی کلاس بعد از چاپ');
A(bundle.includes('<h1>گزارش غایبین ناهار</h1>'), 'عنوان گزارش');
A(bundle.includes('beforeprint'), 'beforeprint فقط محتوا را تازه میکند');

// XLSX و بکاند
A(bundle.includes('export_view_xlsx'), 'XLSX واقعی');
A(bundle.includes('width:100%!important') && bundle.includes('table-layout:fixed'), 'لیست تمامعرض');
A(bundle.includes('function percents('), 'ستونها خودکار');
A(guide.includes('تفکیک و جزئیات') && guide.includes('همه معاونتها'), 'راهنما بهروز');
A(bot.includes("'food_absent_lunch_report'") && bot.includes("'رفتن به گزارش غایبین ناهار'"), 'چتبات بهروز');
A(php.includes('SELECT id FROM users WHERE employee_number = ?') && php.includes("'declared_absent'"), 'بکاند unchanged');
A(php.includes("COALESCE(meal_type, 'lunch') = 'lunch'"), 'بکاند فقط ناهار');
console.log('food-absent-lunch-tab (final 1.63.3): OK');
