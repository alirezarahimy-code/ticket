/* مدیر برنامهٔ غذایی در پنل چاپ فیش. */
(function (global) {
  'use strict';

  var Cal = global.FoodOrderCalendar;
  var canMenu = global.FOOD_TICKET_CAN_MENU === true || global.FOOD_TICKET_CAN_MENU_EDIT === true;
  var canMenuEdit = global.FOOD_TICKET_CAN_MENU_EDIT === true;
  var canInvoiceEdit = global.FOOD_TICKET_CAN_INVOICE_EDIT === true;
  var canInvoiceDelete = global.FOOD_TICKET_CAN_INVOICE_DELETE === true;
  var canClose = canMenuEdit;
  var canReports = !!(global.FOOD_TICKET_VIEWS && global.FOOD_TICKET_VIEWS.reports === true);
  var isPrimary = global.FOOD_TICKET_IS_PRIMARY_ADMIN === true;
  var apiBase = String(global.FOOD_TICKET_API_BASE || '');
  var csrf = String(global.FOOD_TICKET_CSRF || '');
  var root = null;
  var state = {
    mounted: false,
    embeddedMode: '',
    tab: canMenu ? 'calendar' : 'orders',
    year: 1405,
    month: 1,
    mealType: 'lunch',
    selectedDate: '',
    ordersDate: '',
    statisticsFrom: '',
    statisticsTo: '',
    statisticsMode: 'food',
    reportSelectedEmployees: [],
    reportEmployeeResults: [],
    reportEmployeeQuery: '',
    reportEmployeeSearchTimer: null,
    reportEmployeeSearchSeq: 0,
    reportEmployeeResultsLoaded: false,
    reportEmployeeSearchLoading: false,
    statistics: [],
    statisticsLoaded: false,
    statisticsRequestId: 0,
    deliveredReport: [],
    deliveredReportLoaded: false,
    deliveredReportRange: '',
    deliveredReportRequestId: 0,
    deliveredReportLoading: false,
    deliveredReportEmployeeCount: 0,
    deliveredReportGuestCount: 0,
    deliveredReportMealCounts: { lunch: { employee_count: 0, guest_count: 0, total: 0 }, dinner: { employee_count: 0, guest_count: 0, total: 0 } },
    deliveredReportAutoCounts: { lunch: { staff: 0, guest: 0 }, dinner: { staff: 0, guest: 0 } },
    deliveredReportView: 'list',
    deliveredReportOrgView: false,
    ordersOrgView: false,
    deliveredReportDate: '',
    deliveredReportSort: { key: 'row', dir: 'asc' },
    statisticsSelectedSort: { key: 'row', dir: 'asc' },
    statisticsPeopleSort: { key: 'last_name', dir: 'asc' },
    cancelRequestsSort: { key: 'created_at', dir: 'asc' },
    deliveredReportFields: ['row', 'national_code', 'employee_number', 'first_name', 'last_name', 'food_name', 'food_date', 'meal_type', 'punch_time', 'record_type', 'menu_no', 'delivered_at'],
    reconciliation: null,
    reconciliationLoaded: false,
    reconciliationLoading: false,
    reconciliationSaving: false,
    reconciliationRequestId: 0,
    reconciliationFrom: '',
    reconciliationTo: '',
    reconciliationMonth: '',
    reconciliationTab: 'daily',
    reconciliationMealType: 'all',
    reconciliationForm: { food_date: '', meal_type: 'lunch', portion_quantity: '', note: '', edit_reason: '' },
    leftoverModal: null,
    guestActualModal: null,
    invoiceDraft: { invoice_month: '', invoice_date: '', supplier_name: '', invoice_number: '', portion_count: '', amount_irr: '' },
    invoiceUploading: false,
    invoiceEditId: 0,
    invoiceFile: null,
    invoicePriceModal: null,
    invoicePending: null,
    monthData: null,
    catalog: [],
    orders: [],
    ordersLoaded: false,
    ordersSummary: null, statisticsSummary: null, ordersRequestId: 0, groupOrdersRequestId: 0, reportUpdatedAt: '',
    orderReportFields: ['row', 'national_code', 'employee_number', 'first_name', 'last_name', 'food_name', 'food_date', 'reserve_date', 'reserve_time', 'status_label', 'record_type', 'menu_no', 'meal_type'],
    foodGroups: [],
    foodGroupsLoaded: false,
    groupOrders: [],
    groupOrdersGroups: [],
    groupOrdersView: 'list',
    groupOrdersLoaded: false,
    loadingGroupOrders: false,
    groupOrdersDate: '',
    groupOrdersGroupId: '',
    groupOrdersTitle: '',
    ordersSort: { key: 'row', dir: 'asc' },
    ordersView: 'list',
    status: null,
    loading: false,
    loadingOrders: false,
    loadingCancelRequests: false,
    cancelRequests: [],
    guestRequests: [],
    guestRequestsLoaded: false,
    loadingGuestRequests: false,
    guestRequestSearch: '',
    guestEdit: null,
    guestSaving: false,
    guestActionBusyId: 0,
    loadingStatistics: false,
    error: '',
    notice: '',
    pendingImpact: null,
    pendingImpactExpected: 0,
    pendingImpactMessage: '',
    activeRequest: 0,
    bulk: { operation: 'canteen', date: '', mealType: 'lunch', people: [], groups: [], items: [], selectedIds: [], loading: false, previewOpen: false, results: null, cancelCutoff: '09:30' },
    bulkSort: { key: 'last_name', dir: 'asc' },
  };

  function esc(value) {
    return String(value == null ? '' : value).replace(/[&<>"']/g, function (m) {
      return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[m];
    });
  }
  function faDigits(value) { return String(value).replace(/[0-9]/g, function (d) { return '۰۱۲۳۴۵۶۷۸۹'[Number(d)]; }); }
  function asciiDigits(value) {
    return String(value == null ? '' : value).replace(/[۰-۹٠-٩]/g, function (d) {
      var p = '۰۱۲۳۴۵۶۷۸۹'.indexOf(d); return p >= 0 ? String(p) : String('٠١٢٣٤٥٦٧٨٩'.indexOf(d));
    });
  }
  function isoFromJalali(value) {
    var normalized = asciiDigits(value).trim().replace(/[.-]/g, '/');
    var match = normalized.match(/^(\d{4})\/(\d{1,2})\/(\d{1,2})$/);
    if (!match || !Cal) return null;
    try {
      var year = Number(match[1]), month = Number(match[2]), day = Number(match[3]);
      if (month < 1 || month > 12 || day < 1 || day > Cal.monthLength(year, month)) return null;
      return Cal.isoDate(year, month, day);
    } catch (e) { return null; }
  }
  function jalaliFromIso(iso) {
    if (!Cal || !iso) return '';
    try {
      var d = Cal.jalaliDateFromIso(iso);
      return d ? String(d[0]).padStart(4, '0') + '/' + String(d[1]).padStart(2, '0') + '/' + String(d[2]).padStart(2, '0') : '';
    } catch (e) { return ''; }
  }
  function normalizeIsoDate(value) {
    var normalized = asciiDigits(value).trim();
    if (/^\d{4}-\d{2}-\d{2}$/.test(normalized)) {
      try { return Cal && Cal.jalaliDateFromIso(normalized) ? normalized : null; } catch (e) { return null; }
    }
    return isoFromJalali(normalized);
  }
  function jalaliMonthFromIso(iso) {
    if (!Cal || !iso) return null;
    try { var d = Cal.jalaliDateFromIso(iso); return d ? [Number(d[0]), Number(d[1])] : null; } catch (e) { return null; }
  }
  function localTodayIso() {
    var d = new Date();
    return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
  }
  function monthKey() { return String(state.year).padStart(4, '0') + '-' + String(state.month).padStart(2, '0'); }
  function monthTitle() { return Cal.months[state.month - 1] + ' ' + faDigits(state.year); }
  function getDay(iso) { return state.monthData && state.monthData.days ? state.monthData.days[iso] || null : null; }
  function activeOrderCount(day) {
    if (!day || !Array.isArray(day.items)) return 0;
    return day.items.reduce(function (sum, item) { return sum + Number(item.order_count || 0); }, 0);
  }
  function holiday(iso, day) {
    if (day && day.holiday_title) return day.holiday_title;
    var list = global.ITSM_HOLIDAYS || [];
    var jalali = jalaliFromIso(iso);
    for (var i = 0; i < list.length; i++) {
      var item = list[i] || {};
      if (String(item.date || '').slice(0, 10) === iso || String(item.jalali || '').replace(/-/g, '/') === jalali) return item.title || 'تعطیل رسمی';
    }
    return '';
  }
  function isWeekendIso(iso) {
    try {
      var dow = new Date(String(iso).slice(0, 10) + 'T00:00:00Z').getUTCDay();
      return dow === 4 || dow === 5; // پنجشنبه/جمعه (ISO)
    } catch (e) { return false; }
  }
  function holidayOrWeekend(iso, day) {
    var h = holiday(iso, day);
    if (h) return h;
    return isWeekendIso(iso) ? 'پنجشنبه/جمعه' : '';
  }
    function buildUrl(route, params) {
    var query = params ? new URLSearchParams(params).toString() : '';
    var base = apiBase;
    if (!base) base = 'index.php?page=food-ticket&food_api=';
    return base + encodeURIComponent(String(route).replace(/^\/+/, '').replace(/^api\//, '')) + (query ? '&' + query : '');
  }
  async function request(route, params, options) {
    var opts = Object.assign({ method: 'GET', credentials: 'same-origin', headers: {} }, options || {});
    var multipartBody = typeof FormData !== 'undefined' && opts.body instanceof FormData;
    opts.headers = Object.assign(multipartBody ? {} : { 'Content-Type': 'application/json' }, opts.headers || {});
    if (opts.method !== 'GET' && csrf) opts.headers['X-CSRF-Token'] = csrf;
    var response = await fetch(buildUrl(route, params), opts);
    var text = await response.text();
    var payload = {};
    try { payload = text ? JSON.parse(text) : {}; } catch (e) {
      var parseError = new Error(response.ok ? 'پاسخ نامعتبر از سرور دریافت شد.' : ('خطای سرور ' + response.status));
      parseError.status = response.status; throw parseError;
    }
    if (!response.ok) {
      var error = new Error(payload.error || payload.message || ('خطای سرویس ' + response.status));
      error.status = response.status; error.payload = payload; throw error;
    }
    return payload || {};
  }
  function notify(message, bad) {
    state.notice = String(message || '');
    state.error = bad ? state.notice : '';
    if (!bad) state.notice = String(message || '');
    render();
  }

  function navTabs() {
    var tabs = [];
    if (canMenu) tabs.push(['calendar', 'برنامهٔ روزانه']);
    if (canMenu) tabs.push(['catalog', 'بانک غذا']);
    if (canMenu) tabs.push(['bulk', 'عملیات گروهی']);
    if (canMenu) {
      var cancelCount = (state.cancelRequests || []).length;
      var cancelLabel = 'درخواست‌های لغو' + (cancelCount ? (' (' + faDigits(cancelCount) + ')') : '');
      // «سفارش‌های روز» و «آمار سفارش‌ها» به منوی «گزارش‌ها» منتقل شدند.
      tabs.push(['cancel-requests', cancelLabel]);
    }
    return '<div class="fm-tabs" role="tablist">' + tabs.map(function (tab) {
      return '<button class="fm-tab ' + (state.tab === tab[0] ? 'active' : '') + '" type="button" role="tab" aria-selected="' + (state.tab === tab[0] ? 'true' : 'false') + '" data-fm-tab="' + tab[0] + '">' + tab[1] + '</button>';
    }).join('') + '</div>';
  }

  function renderCalendar() {
    if (!state.monthData && state.loading) return '<div class="fm-card fm-spinner">در حال خواندن برنامهٔ ماه…</div>';
    var days = state.monthData && state.monthData.days ? state.monthData.days : {};
    var cells = Cal.monthCells(state.year, state.month);
    var weekdayHeaders = Cal.weekdays.map(function (name) { return '<div class="fo-weekday" role="columnheader">' + esc(name) + '</div>'; }).join('');
    var cellsHtml = cells.map(function (cell) {
      var day = days[cell.iso] || null;
      var holidayName = holiday(cell.iso, day);
      var meals = day && Array.isArray(day.items) ? day.items : [];
      var orderState = day && day.order_status ? day.order_status : '';
      var count = activeOrderCount(day);
      var closedTitle = holidayName || (cell.isWeekend ? 'تعطیل هفتگی' : '');
      var status = closedTitle && count > 0
        ? closedTitle + ' — ' + faDigits(count) + ' سفارش'
        : (holidayName ? 'تعطیل رسمی' : (orderState === 'closed' ? 'سفارش بسته' : orderState === 'open' && meals.some(function (x) { return x.food_active !== false; }) ? 'سفارش باز' : (meals.length ? 'غذا غیرفعال' : 'بدون برنامه')));
      var classes = ['fo-day'];
      var adjacentAttrs = cell.isCurrentMonth ? '' : ' disabled aria-disabled="true" tabindex="-1"';
      if (!cell.isCurrentMonth) classes.push('is-adjacent');
      if (cell.isWeekend) classes.push('is-weekend');
      if (holidayName) classes.push('is-holiday');
      if (cell.iso === (state.status && state.status.today ? state.status.today : '')) classes.push('is-today');
      if (orderState === 'closed') classes.push('is-closed');
      if (count > 0) classes.push('has-order');
      if (state.selectedDate === cell.iso) classes.push('fm-day is-selected');
      var tip = [cell.jalali, status, holidayName, meals.map(function (x) { return x.food_name + (x.food_active === false ? ' (غیرفعال)' : ''); }).join('، '), count ? faDigits(count) + ' سفارش فعال' : ''].filter(Boolean).join(' • ');
      var mealText = meals.map(function (item) { return '<span class="fo-day-meal">' + esc(item.food_name) + (item.food_active === false ? ' · غیرفعال' : '') + '</span>'; }).join('');
      if (count) mealText += '<span class="fo-day-count">' + faDigits(count) + ' سفارش فعال</span>';
      var orderMarker = count ? '<span class="fo-day-order-marker" title="' + faDigits(count) + ' سفارش فعال">✓ ' + faDigits(count) + ' سفارش</span>' : '';
      return '<button class="' + classes.join(' ') + '" type="button" data-fm-day="' + esc(cell.iso) + '" data-fm-current="' + (cell.isCurrentMonth ? '1' : '0') + '" data-has-food="' + (meals.length ? '1' : '0') + '" data-has-order="' + (count ? '1' : '0') + '" data-tooltip="' + esc(tip) + '" aria-label="' + esc(cell.jalali + '، ' + status + (holidayName ? '، ' + holidayName : '') + (meals.length ? '، ' + meals.map(function (x) { return x.food_name; }).join('، ') : '') + (count ? '، ' + faDigits(count) + ' سفارش فعال' : '')) + '"' + adjacentAttrs + '><span class="fo-day-number-row"><span class="fo-day-number">' + faDigits(cell.day) + '</span>' + (holidayName ? '<span class="fo-day-status is-holiday">تعطیل</span>' : '') + '</span><span class="fo-day-status ' + (orderState === 'open' ? 'is-open' : orderState === 'closed' ? 'is-closed' : '') + '">' + esc(status) + '</span>' + orderMarker + '<span class="fo-day-meals">' + mealText + '</span></button>';
    }).join('');
    return '<div class="fm-grid"><div class="fm-card fm-calendar-card"><div class="fm-toolbar"><div><h3>برنامهٔ غذایی — ' + esc(monthTitle()) + '</h3></div><div class="fm-actions"><button class="btn secondary" type="button" data-fm-action="month-prev">ماه قبل</button><button class="btn secondary" type="button" data-fm-action="month-today">امروز</button><button class="btn secondary" type="button" data-fm-action="month-next">ماه بعد</button></div></div><div class="fo-calendar-grid" role="grid" aria-label="تقویم برنامه غذایی">' + weekdayHeaders + cellsHtml + '</div><div class="fo-legend"><span><i class="legend-open"></i> روز باز</span><span><i class="legend-closed"></i> روز بسته</span><span><i class="legend-holiday"></i> تعطیل رسمی / پنجشنبه و جمعه</span><span><i class="legend-order"></i> سفارش ثبت‌شده</span><span><i class="legend-today"></i> امروز</span></div></div>' + renderDayEditor() + '</div>';
  }

  function renderDayEditor() {
    if (!state.selectedDate) return '<div class="fm-card"><div class="fm-empty">یک روز از تقویم انتخاب کنید.</div></div>';
    var iso = state.selectedDate;
    var day = getDay(iso);
    if (!canMenuEdit) {
      var readOnlyFoods = day && Array.isArray(day.items) ? day.items.map(function (item) { return esc(item.food_name || ''); }).join('، ') : '';
      var readOnlyStatus = day && day.order_status === 'closed' ? 'بسته' : (day && day.order_status === 'open' ? 'باز' : 'بدون برنامه');
      var readOnlyCount = activeOrderCount(day);
      var readOnlyCountHtml = readOnlyCount ? '<p><span class="fo-day-order-marker">' + faDigits(readOnlyCount) + ' سفارش فعال</span></p>' : '';
      return '<div class="fm-card"><div class="fm-toolbar"><div><h3>برنامهٔ روز ' + esc(faDigits(jalaliFromIso(iso))) + '</h3><span class="fm-small">وضعیت سفارش: ' + readOnlyStatus + '</span></div></div>' + (readOnlyFoods ? '<p>' + readOnlyFoods + '</p>' : '<div class="fm-empty">برای این روز برنامهٔ غذایی ثبت نشده است.</div>') + readOnlyCountHtml + '</div>';
    }
    var scheduled = day && Array.isArray(day.items) ? day.items : [];
    var scheduledIds = scheduled.map(function (item) { return Number(item.food_id); });
    var title = jalaliFromIso(iso);
    var inactiveSchedule = scheduled.filter(function (item) { return item.food_active === false; });
    var impactPending = Boolean(state.pendingImpact && state.pendingImpact.date === iso);
    var editorLocked = Boolean(state.daySaving || impactPending);
    var lockedMessage = '';
    var choiceHtml = function (food) {
      var included = scheduledIds.indexOf(Number(food.id)) >= 0;
      var inactive = !food.active;
      var label = food.food_name + (inactive ? ' · غیرفعال' : '');
      var disabled = editorLocked || (inactive && !included);
      return '<label class="fm-food-check"><input type="checkbox" name="food_ids" value="' + Number(food.id) + '" ' + (included ? 'checked' : '') + (disabled ? ' disabled' : '') + '><span>' + esc(label) + (inactive && included ? ' (فقط حفظ/حذف از برنامه)' : '') + '</span></label>';
    };
    // دسته‌ها ریشه‌اند: «+» غذاهای دسته را دو ستونه باز می‌کند و «-» جمع می‌کند.
    // بدنه همیشه در فرم می‌ماند (فقط hidden)، پس تیک‌های انتخاب‌شده هنگام جمع/باز شدن گم نمی‌شوند.
    var choices = catalogCategoryNames().map(function (name) {
      var foods = (state.catalog || []).filter(function (food) { return (food.category || 'سایر') === name; });
      if (!foods.length) return '';
      var open = !!dayCatalogOpen[name];
      var picked = foods.filter(function (food) { return scheduledIds.indexOf(Number(food.id)) >= 0; }).length;
      return '<div class="fm-cat-group' + (open ? ' open' : '') + '">'
        + '<button type="button" class="fm-cat-toggle" data-fm-daycat="' + esc(name) + '" aria-expanded="' + (open ? 'true' : 'false') + '">'
        + '<span class="fm-cat-sign" aria-hidden="true">' + (open ? '-' : '+') + '</span>'
        + '<strong>' + esc(name) + '</strong>'
        + '<span class="fm-small">' + faDigits(String(foods.length)) + ' غذا' + (picked ? ' · ' + faDigits(String(picked)) + ' انتخاب‌شده' : '') + '</span></button>'
        + '<div class="fm-cat-items fm-food-checks"' + (open ? '' : ' hidden') + '>' + foods.map(choiceHtml).join('') + '</div></div>';
    }).join('');
    var selectedStatus = day && day.order_status ? day.order_status : 'open';
    var statusControl = canClose
      ? '<fieldset class="fm-field fm-status-choice"><legend>وضعیت سفارش‌گیری</legend><label class="fm-radio"><input type="radio" name="order_status" value="open" ' + (selectedStatus === 'open' ? 'checked' : '') + (editorLocked ? ' disabled' : '') + '>باز</label><label class="fm-radio"><input type="radio" name="order_status" value="closed" ' + (selectedStatus === 'closed' ? 'checked' : '') + (editorLocked ? ' disabled' : '') + '>بسته</label></fieldset>'
      : '<div class="fm-alert">وضعیت روز: ' + esc(selectedStatus === 'closed' ? 'بسته' : 'باز') + ' — برای تغییر وضعیت به دسترسی ویرایش برنامهٔ غذایی نیاز است.</div>';
    var impactButtonsDisabled = state.daySaving ? ' disabled' : '';
    var pending = state.pendingImpact && state.pendingImpact.date === iso ? '<div class="fm-confirm-box"><strong>' + esc(state.pendingImpactMessage || 'این تغییر سفارش فعال را لغو می‌کند.') + '</strong><span>برای انجام تغییر و ثبت لغوها، تأیید کنید. حذف فیزیکی سفارش انجام نمی‌شود.</span><button class="btn danger" type="button" data-fm-action="confirm-impact"' + impactButtonsDisabled + '>تأیید و ادامه</button><button class="btn secondary" type="button" data-fm-action="cancel-impact"' + impactButtonsDisabled + '>بازگشت</button></div>' : '';
    var message = state.dayError ? '<div class="fm-alert error">' + esc(state.dayError) + '</div>' : '';
    var itemsLabel = state.catalog.length ? '<div class="fm-cat-list">' + choices + '</div>' : '<div class="fm-empty">ابتدا از تب «بانک غذا» حداقل یک غذا ثبت کنید.</div>';
    return '<div class="fm-card"><div class="fm-toolbar"><div><h3>ویرایش برنامهٔ ' + esc(faDigits(title)) + '</h3><span class="fm-small">برای هر روز حداکثر سه گزینهٔ غذا می‌توانید ثبت کنید.</span></div>' + '' + '</div>' + (day && day.holiday_title ? '<div class="fm-alert warn">تعطیل رسمی: ' + esc(day.holiday_title) + ' — در صورت تصمیم سازمان، سفارش باز می‌تواند برقرار باشد.</div>' : '') + (lockedMessage ? '<div class="fm-alert warn">' + esc(lockedMessage) + '</div>' : '') + (inactiveSchedule.length ? '<div class="fm-alert warn">این برنامه شامل غذای غیرفعال است. آن را می‌توان برای حفظ سوابق نگه داشت یا پس از تأیید حذف کرد؛ سفارش جدید برای آن غذا ثبت نمی‌شود.</div>' : '') + message + pending + '<form id="fm-day-form" class="fm-day-editor"><div class="fm-field fm-food-selection"><div class="fm-food-selection-head"><strong>غذاهای این روز</strong><span class="fm-small">برای آینده؛ بدون تغییر سفارش‌های گذشته</span></div>' + '<div class="fm-food-search"><input type="search" data-fm-day-search placeholder="جستجوی غذا..." autocomplete="off" aria-label="جستجوی غذا"></div>' + itemsLabel + '</div>' + (canClose ? statusControl : '') + '<label class="fm-field">یادداشت کوتاه<input name="note" maxlength="255" value="' + esc(day && day.note ? day.note : '') + '" placeholder="اختیاری" ' + (editorLocked ? 'disabled' : '') + '></label><div class="fm-actions"><button class="btn primary" type="submit" ' + (editorLocked ? 'disabled' : '') + '>ذخیره برنامه</button><button class="btn secondary" type="button" data-fm-action="reload-month">بازخوانی</button></div></form>' + '</div>';
  }

  var FOOD_CATEGORY_ORDER = ['کبابی', 'خورشتی', 'ساندویچ', 'پلو', 'خوراک', 'رژیمی', 'سایر'];
  var catalogOpen = {};
  var dayCatalogOpen = {};

  function categoryOptions(selected) {
    return FOOD_CATEGORY_ORDER.map(function (name) {
      return '<option value="' + esc(name) + '"' + (name === (selected || 'سایر') ? ' selected' : '') + '>' + esc(name) + '</option>';
    }).join('');
  }

  function catalogCategoryNames() {
    var names = FOOD_CATEGORY_ORDER.slice();
    (state.catalog || []).forEach(function (food) {
      var name = food.category || 'سایر';
      if (names.indexOf(name) < 0) names.push(name);
    });
    return names;
  }

  function foodCardHtml(food) {
    return '<form class="fm-bank-item" data-fm-catalog-edit>'
      + '<input type="hidden" name="id" value="' + Number(food.id) + '">'
      + '<label class="fm-bank-field">نام غذا<input type="text" name="food_name" maxlength="190" value="' + esc(food.food_name) + '" aria-label="نام غذا"></label>'
      + '<label class="fm-bank-field">دسته‌بندی<select name="category" aria-label="دسته‌بندی">' + categoryOptions(food.category) + '</select></label>'
      + '<label class="fm-bank-field">وضعیت<select name="active" aria-label="وضعیت"><option value="1" ' + (food.active ? 'selected' : '') + '>فعال</option><option value="0" ' + (!food.active ? 'selected' : '') + '>غیرفعال</option></select></label>'
      + '<button class="btn secondary" type="submit">ذخیره</button>'
      + '</form>';
  }

  function renderCatalog() {
    var catalog = state.catalog || [];
    var groups = catalogCategoryNames().map(function (name) {
      var foods = catalog.filter(function (food) { return (food.category || 'سایر') === name; });
      var open = !!catalogOpen[name];
      var body = '';
      if (open) {
        body = foods.length
          ? '<div class="fm-bank-grid fm-cat-grid">' + foods.map(foodCardHtml).join('') + '</div>'
          : '<div class="fm-empty">در این دسته غذایی ثبت نشده است.</div>';
      }
      return '<div class="fm-cat-group' + (open ? ' open' : '') + '">'
        + '<button type="button" class="fm-cat-toggle" data-fm-cat="' + esc(name) + '" aria-expanded="' + (open ? 'true' : 'false') + '">'
        + '<span class="fm-cat-sign" aria-hidden="true">' + (open ? '-' : '+') + '</span>'
        + '<strong>' + esc(name) + '</strong>'
        + '<span class="fm-small">' + faDigits(String(foods.length)) + ' غذا</span></button>'
        + body + '</div>';
    }).join('');
    var list = catalog.length ? '<div class="fm-cat-list">' + groups + '</div>' : '<div class="fm-empty">غذایی ثبت نشده است.</div>' + groups;
    var addForm = canMenuEdit ? '<form id="fm-catalog-add" class="fm-catalog-form"><label class="fm-field">نام غذای جدید<input type="text" name="food_name" maxlength="190" required placeholder="مثلاً چلو مرغ"></label><label class="fm-field">دسته‌بندی<select name="category" aria-label="دسته‌بندی غذای جدید">' + categoryOptions('سایر') + '</select></label><button class="btn primary" type="submit">افزودن غذا</button></form>' : '';
    var catalogList = list;
    if (!canMenuEdit) catalogList = catalogList.replace(/<(input|select|button)\b/g, '<$1 disabled');
    return '<div class="fm-card"><div class="fm-toolbar"><div><h3>بانک غذا</h3><span class="fm-small">هر غذا یک بار و با یک نام ثبت می‌شود؛ نام تکراری پذیرفته نمی‌شود. دسته‌بندی‌ها ریشه‌اند: با «+» غذاهای آن دسته (دو ستونه) باز می‌شود و با «-» جمع می‌شود. غیرفعال‌سازی به‌جای حذف فیزیکی انجام می‌شود. غذای استفاده‌شده در تقویم قابل تغییر نام نیست تا سابقهٔ سفارش حفظ شود.</span></div></div>' + addForm + catalogList + '</div>';
  }

  var ORDER_COLUMNS = [
    { key: 'row', label: 'ردیف' },
    { key: 'national_code', label: 'کد ملی' },
    { key: 'employee_number', label: 'کد پرسنلی' },
    { key: 'first_name', label: 'نام' },
    { key: 'last_name', label: 'نام خانوادگی' },
    { key: 'food_name', label: 'نوع غذا' },
    { key: 'food_date', label: 'تاریخ غذا' },
    { key: 'reserve_date', label: 'تاریخ رزرو' },
    { key: 'reserve_time', label: 'ساعت رزرو' },
    { key: 'status_label', label: 'وضعیت سفارش' },
    { key: 'record_type', label: 'نوع ثبت' },
    { key: 'menu_no', label: 'شماره منو' },
    { key: 'meal_type', label: 'وعده' },
    { key: 'report_note', label: 'توضیحات تغییر / جابه‌جایی' },
  ];

  var orderFieldsStorageKey = 'itsm-food-order-report-fields-v1:' + String(global.FOOD_TICKET_USER_ID || 'shared');
  function readSavedOrderReportFields() {
    try {
      var saved = global.localStorage && global.localStorage.getItem(orderFieldsStorageKey);
      var parsed = saved ? JSON.parse(saved) : null;
      if (!Array.isArray(parsed)) return null;
      var allowed = ORDER_COLUMNS.map(function (column) { return column.key; });
      var expanded = [];
      parsed.forEach(function (key) { if (key === 'full_name') { expanded.push('first_name', 'last_name'); return; } expanded.push(key); });
      var fields = expanded.filter(function (key, index) { return allowed.indexOf(key) >= 0 && expanded.indexOf(key) === index; });
      return fields.length ? fields : null;
    } catch (error) { return null; }
  }
  function saveOrderReportFields(fields) {
    try { if (global.localStorage) global.localStorage.setItem(orderFieldsStorageKey, JSON.stringify(fields)); } catch (error) { /* storage may be disabled */ }
  }
  state.orderReportFields = readSavedOrderReportFields() || state.orderReportFields;
  if (state.orderReportFields.indexOf('report_note') < 0) state.orderReportFields.push('report_note');

  function selectedOrderColumns() {
    var selected = Array.isArray(state.orderReportFields) ? state.orderReportFields : [];
    return ORDER_COLUMNS.filter(function (column) { return selected.indexOf(column.key) >= 0; });
  }

  function orderFieldValue(row, key, position) {
    if (key === 'row') return faDigits(position + 1);
    if (key === 'national_code') return faDigits(row.national_code || '—');
    if (key === 'employee_number') return faDigits(row.employee_number || '—');
    if (key === 'first_name') return row.first_name || '—';
    if (key === 'last_name') return row.last_name || '—';
    if (key === 'food_name') return row.food_name || '—';
    if (key === 'food_date') return faDigits(jalaliFromIso(row.food_date) || '—');
    if (key === 'reserve_date') return faDigits(jalaliFromIso(row.reserve_date) || '—');
    if (key === 'reserve_time') return faDigits((row.reserve_time || '').slice(0, 5) || '—');
    if (key === 'status_label') return row.status === 'active' ? 'فعال' : 'لغوشده';
    if (key === 'record_type') return row.is_proxy ? 'نیابتی' : 'شخصی';
    if (key === 'menu_no') return Number(row.menu_no || 0) > 0 ? 'منوی ' + faDigits(row.menu_no) : 'بدون منو';
    if (key === 'meal_type') return row.meal_type === 'dinner' ? 'شام' : 'ناهار';
    if (key === 'report_note') return row.report_note || '—';
    return '—';
  }

  function orderSortValue(row, key, index) {
    if (key === 'row') return index;
    if (key === 'reserve_date' || key === 'reserve_time') return row[key] || '';
    if (key === 'status_label') return row.status === 'active' ? 0 : 1;
    if (key === 'record_type') return row.is_proxy ? 1 : 0;
    if (key === 'first_name') return String(row.first_name || '').trim().toLocaleLowerCase('fa');
    if (key === 'last_name') return String(row.last_name || '').trim().toLocaleLowerCase('fa');
    return row[key] == null ? '' : row[key];
  }

  function sortOrderRows(rows) {
    var key = state.ordersSort.key;
    var dir = state.ordersSort.dir === 'desc' ? -1 : 1;
    var decorated = rows.map(function (row, index) {
      return { row: row, index: index, value: orderSortValue(row, key, index) };
    });
    decorated.sort(function (a, b) {
      var c;
      if (typeof a.value === 'number' && typeof b.value === 'number') c = a.value - b.value;
      else c = String(a.value).localeCompare(String(b.value), 'fa', { numeric: true });
      if (c === 0) c = a.index - b.index;
      return c * dir;
    });
    return decorated.map(function (d) { return d.row; });
  }

  function orderTableHtml(rows) {
    var sorted = sortOrderRows(rows);
    var columns = selectedOrderColumns();
    if (!columns.length) return '<div class="fm-empty">حداقل یک فیلد گزارش را انتخاب کنید.</div>';
    var blocks = columns.length <= 3 ? 3 : (columns.length <= 5 ? 2 : 1);
    var total = sorted.length;
    var head = '';
    for (var b = 0; b < blocks; b++) {
      columns.forEach(function (col, colIndex) {
        var mark = b === 0 && state.ordersSort.key === col.key ? (state.ordersSort.dir === 'desc' ? ' ▼' : ' ▲') : '';
        var blockStart = b > 0 && colIndex === 0 ? ' class="fm-order-block-start"' : '';
        head += '<th' + blockStart + '><button type="button" class="fm-sort-btn" data-fm-sort="' + col.key + '">' + esc(col.label + mark) + '</button></th>';
      });
    }
    var body = [];
    for (var line = 0; line < Math.ceil(total / blocks); line++) {
      var cells = '';
      for (var group = 0; group < blocks; group++) {
        var position = line * blocks + group;
        var row = sorted[position];
        columns.forEach(function (col, colIndex) {
          var blockStart = group > 0 && colIndex === 0 ? ' class="fm-order-block-start"' : '';
          if (!row) { cells += '<td class="fm-order-empty-cell' + (blockStart ? ' fm-order-block-start' : '') + '"></td>'; return; }
          var value = orderFieldValue(row, col.key, position);
          if (col.key === 'status_label') {
            cells += '<td' + blockStart + '><span class="fm-order-state ' + (row.status === 'active' ? '' : 'cancelled') + '">' + esc(value) + '</span></td>';
          } else {
            cells += '<td' + blockStart + '>' + esc(value) + '</td>';
          }
        });
      }
      body.push('<tr>' + cells + '</tr>');
    }
    return '<table class="fm-rows fm-order-report-table' + (blocks > 1 ? ' is-compact agg-blocks-' + blocks : '') + '" data-no-sort><thead><tr>' + head + '</tr></thead><tbody>'
      + (body.join('') || '<tr><td colspan="' + (columns.length * blocks) + '" class="fm-empty">برای این روز سفارشی پیدا نشد.</td></tr>')
      + '</tbody></table>';
  }

  function orderByMenuHtml(rows) {
    var groups = {};
    rows.forEach(function (row) {
      var key = Number(row.menu_no || 0);
      (groups[key] = groups[key] || []).push(row);
    });
    var keys = Object.keys(groups).map(Number).sort(function (a, b) {
      if (a === 0) return 1;
      if (b === 0) return -1;
      return a - b;
    });
    if (!keys.length) return orderTableHtml([]);
    return keys.map(function (key) {
      var list = groups[key];
      var title = key > 0 ? 'منوی ' + faDigits(key) : 'بدون منو';
      var foods = [];
      list.forEach(function (row) { if (row.food_name && foods.indexOf(row.food_name) < 0) foods.push(row.food_name); });
      return '<div class="fm-menu-group"><h4>' + esc(title) + ' — ' + esc(foods.join('، ') || '—')
        + ' <span class="fm-small">(فعال: ' + faDigits(rowSummary(list).active) + '، لغوشده: ' + faDigits(rowSummary(list).cancelled) + '، کل ردیف: ' + faDigits(list.length) + ')</span></h4>' + orderTableHtml(list) + '</div>';
    }).join('');
  }

  var DELIVERED_REPORT_COLUMNS = [
    { key: 'row', label: 'ردیف' },
    { key: 'national_code', label: 'کد ملی' },
    { key: 'employee_number', label: 'کد پرسنلی' },
    { key: 'first_name', label: 'نام' },
    { key: 'last_name', label: 'نام خانوادگی' },
    { key: 'food_name', label: 'غذای فیش / سفارش فعلی' },
    { key: 'food_date', label: 'تاریخ غذا' },
    { key: 'meal_type', label: 'وعده' },
    { key: 'punch_time', label: 'ساعت تردد' },
    { key: 'record_type', label: 'نوع فیش' },
    { key: 'menu_no', label: 'شماره منو' },
    { key: 'delivered_at', label: 'زمان تحویل' },
  ];
  var deliveredFieldsStorageKey = 'itsm-food-printed-delivery-report-fields-v2';
  function readDeliveredReportFields() {
    try {
      var saved = global.localStorage && global.localStorage.getItem(deliveredFieldsStorageKey);
      var parsed = saved ? JSON.parse(saved) : null;
      if (!Array.isArray(parsed)) return null;
      var allowed = DELIVERED_REPORT_COLUMNS.map(function (column) { return column.key; });
      var expanded = [];
      parsed.forEach(function (key) { if (key === 'full_name') { expanded.push('first_name', 'last_name'); return; } expanded.push(key); });
      var fields = expanded.filter(function (key, index) { return allowed.indexOf(key) >= 0 && expanded.indexOf(key) === index; });
      return fields.length ? fields : null;
    } catch (error) { return null; }
  }
  function saveDeliveredReportFields(fields) {
    try { if (global.localStorage) global.localStorage.setItem(deliveredFieldsStorageKey, JSON.stringify(fields)); } catch (error) { /* storage may be disabled */ }
  }
  state.deliveredReportFields = readDeliveredReportFields() || state.deliveredReportFields;

  function deliveredReportFieldValue(row, key, position) {
    if (key === 'row') return faDigits(position + 1);
    if (key === 'national_code') return faDigits(row.national_code || '—');
    if (key === 'employee_number') return faDigits(row.employee_number || '—');
    if (key === 'first_name') return row.first_name || '—';
    if (key === 'last_name') return row.last_name || '—';
    if (key === 'food_name') { var food = row.food_name || '—'; if (row.current_order_state === 'different') return food + ' | سفارش فعلی: ' + (row.current_order_food || '—') + ' (متفاوت)'; if (row.current_order_state === 'cancelled') return food + ' | سفارش فعلی لغو شده'; if (row.current_order_state === 'missing') return food + ' | سفارش فعلی یافت نشد'; if (row.current_order_state === 'unavailable') return food + ' | مقایسه نامشخص'; return food; }
    if (key === 'food_date') return faDigits(jalaliFromIso(row.food_date) || '—');
    if (key === 'meal_type') return row.meal_type === 'dinner' ? 'شام' : 'ناهار';
    if (key === 'punch_time') return faDigits((row.punch_time || '').slice(0, 5) || '—');
    if (key === 'record_type') return row.event_type === 'auto_printed' ? 'چاپ خودکار' : (row.event_type === 'auto_guest' ? 'چاپ خودکار مهمان' : (row.event_type === 'guest' ? 'مهمان' : 'پرسنل'));
    if (key === 'menu_no') return Number(row.menu_no || 0) > 0 ? 'منوی ' + faDigits(row.menu_no) : (row.event_type === 'guest' || row.event_type === 'auto_guest' ? 'مهمان' : 'بدون منو');
    if (key === 'delivered_at') return faDigits(String(row.delivered_at || '—').replace(/-/g, '/').slice(0, 16));
    return '—';
  }
  function selectedDeliveredReportColumns() {
    var selected = Array.isArray(state.deliveredReportFields) ? state.deliveredReportFields : [];
    return DELIVERED_REPORT_COLUMNS.filter(function (column) { return selected.indexOf(column.key) >= 0; });
  }
  function sortDeliveredReportRows(rows) {
    var key = state.deliveredReportSort.key;
    var direction = state.deliveredReportSort.dir === 'desc' ? -1 : 1;
    return rows.map(function (row, index) {
      var value = key === 'row' ? index : key === 'menu_no' ? Number(row.menu_no || 0) : (row[key] || '');
      if (key === 'record_type') value = row.event_type === 'auto_printed' ? 2 : (row.event_type === 'auto_guest' ? 3 : (row.event_type === 'guest' ? 1 : 0));
      return { row: row, index: index, value: value };
    }).sort(function (a, b) {
      var cmp = typeof a.value === 'number' && typeof b.value === 'number'
        ? a.value - b.value : String(a.value).localeCompare(String(b.value), 'fa', { numeric: true });
      return (cmp || a.index - b.index) * direction;
    }).map(function (item) { return item.row; });
  }
  function deliveredReportTableHtml(rows) {
    var sorted = sortDeliveredReportRows(rows);
    var columns = selectedDeliveredReportColumns();
    if (!columns.length) return '<div class="fm-empty">حداقل یک فیلد گزارش را انتخاب کنید.</div>';
    var blocks = columns.length <= 3 ? 3 : (columns.length <= 5 ? 2 : 1);
    var head = '';
    for (var block = 0; block < blocks; block++) {
      columns.forEach(function (column, colIndex) {
        var mark = block === 0 && state.deliveredReportSort.key === column.key ? (state.deliveredReportSort.dir === 'desc' ? ' ▼' : ' ▲') : '';
        var divider = block > 0 && colIndex === 0 ? ' class="fm-order-block-start"' : '';
        head += '<th' + divider + '><button type="button" class="fm-sort-btn" data-fm-delivery-sort="' + column.key + '">' + esc(column.label + mark) + '</button></th>';
      });
    }
    var body = [];
    for (var line = 0; line < Math.ceil(sorted.length / blocks); line++) {
      var cells = '';
      for (var group = 0; group < blocks; group++) {
        var position = line * blocks + group;
        var row = sorted[position];
        columns.forEach(function (column, colIndex) {
          var divider = group > 0 && colIndex === 0 ? ' class="fm-order-block-start"' : '';
          if (!row) { cells += '<td class="fm-order-empty-cell' + (divider ? ' fm-order-block-start' : '') + '"></td>'; return; }
          cells += '<td' + divider + '>' + esc(deliveredReportFieldValue(row, column.key, position)) + '</td>';
        });
      }
      body.push('<tr>' + cells + '</tr>');
    }
    return '<table class="fm-rows fm-order-report-table' + (blocks > 1 ? ' is-compact agg-blocks-' + blocks : '') + '" data-no-sort><thead><tr>' + head + '</tr></thead><tbody>'
      + (body.join('') || '<tr><td colspan="' + (columns.length * blocks) + '" class="fm-empty">در این بازه فیش چاپ‌شده و تحویل‌شده‌ای ثبت نشده است.</td></tr>')
      + '</tbody></table>';
  }
  function deliveredReportByMenuHtml(rows) {
    var groups = {};
    rows.forEach(function (row) {
      var key = (row.meal_type === 'dinner' ? 'dinner' : 'lunch') + '|' + Number(row.menu_no || 0);
      (groups[key] = groups[key] || []).push(row);
    });
    var keys = Object.keys(groups).sort(function (a, b) {
      var aa = a.split('|'), bb = b.split('|');
      if (aa[0] !== bb[0]) return aa[0] === 'lunch' ? -1 : 1;
      var an = Number(aa[1]), bn = Number(bb[1]);
      if (an === 0) return bn === 0 ? 0 : 1;
      if (bn === 0) return -1;
      return an - bn;
    });
    if (!keys.length) return deliveredReportTableHtml([]);
    return keys.map(function (key) {
      var parts = key.split('|'), meal = parts[0], menuNo = Number(parts[1] || 0), list = groups[key];
      var mealLabel = meal === 'dinner' ? 'شام' : 'ناهار';
      var title = mealLabel + ' — ' + (menuNo > 0 ? 'منوی ' + faDigits(menuNo) : (list.every(function (row) { return row.event_type === 'guest' || row.event_type === 'auto_guest'; }) ? 'فیش مهمان' : 'بدون منو'));
      var foods = [];
      list.forEach(function (row) { if (row.food_name && foods.indexOf(row.food_name) < 0) foods.push(row.food_name); });
      return '<div class="fm-menu-group"><h4>' + esc(title) + ' — ' + esc(foods.join('، ') || '—')
        + ' <span class="fm-small">(' + faDigits(list.length) + ' فیش)</span></h4>' + deliveredReportTableHtml(list) + '</div>';
    }).join('');
  }
  /**
   * ۱.۶۳.۴ — غذای تحویلی به‌صورت گروه‌بندی‌شده بر اساس معاونت / بخش.
   * سرگروه فقط سرشاخهٔ سازمانی است و همهٔ افراد آن بخش زیرش می‌آیند.
   */
  var deliveredReportByOrgHtml = function (rows) {
    var org = global.FoodOrgGroups;
    if (!org) {
      return '<div class="fm-alert warn">ماژول گروه‌بندی سازمانی بارگذاری نشد؛ فهرست بدون گروه‌بندی نمایش داده می‌شود.</div>' + deliveredReportTableHtml(rows);
    }
    if (!state.__orgMap) {
      requestOrgMap(function () { safeReportRender(); });
      return '<div class="fm-spinner">در حال دریافت چارت سازمانی…</div>';
    }
    return org.render(state.__orgMap, rows || [], function (list) {
      return deliveredReportTableHtml(list);
    }, { unitLabel: 'فیش', foodKey: 'food_name' });
  };
  /** نگاشت سازمانی را یک‌بار می‌گیرد (endpoint مشترک همهٔ گزارش‌ها). */
  function requestOrgMap(done) {
    if (!global.FoodOrgGroups) return;
    global.FoodOrgGroups.load(function (route) {
      return request(route, {}).catch(function () { return null; });
    }).then(function (map) {
      state.__orgMap = map;
      if (typeof done === 'function') done(map);
    });
  }
  function deliveredReportOrderedRows() {
    var rows = state.deliveredReport || [];
    if (state.deliveredReportView !== 'menu') return sortDeliveredReportRows(rows);
    var groups = {};
    rows.forEach(function (row) {
      var key = (row.meal_type === 'dinner' ? 'dinner' : 'lunch') + '|' + Number(row.menu_no || 0);
      (groups[key] = groups[key] || []).push(row);
    });
    return Object.keys(groups).sort(function (a, b) {
      var aa = a.split('|'), bb = b.split('|');
      if (aa[0] !== bb[0]) return aa[0] === 'lunch' ? -1 : 1;
      var an = Number(aa[1]), bn = Number(bb[1]);
      if (an === 0) return bn === 0 ? 0 : 1;
      if (bn === 0) return -1;
      return an - bn;
    }).reduce(function (all, key) { return all.concat(sortDeliveredReportRows(groups[key])); }, []);
  }
  /** تاریخ تکروز گزارش غذای تحویلی — مستقل از بازهٔ آمار سفارشها. */
  function deliveryDateForReport() {
    return state.deliveredReportDate || state.statisticsFrom || state.selectedDate || (state.status && state.status.today) || localTodayIso();
  }

  function renderPrintedDeliveryReport() {
    var fields = DELIVERED_REPORT_COLUMNS.map(function (column) {
      var checked = state.deliveredReportFields.indexOf(column.key) >= 0 ? ' checked' : '';
      return '<label class="fm-report-field"><input type="checkbox" data-fm-delivery-field="' + column.key + '"' + checked + '><span>' + esc(column.label) + '</span></label>';
    }).join('');
    var viewBar = '<div class="fm-view-switch"><button class="btn ' + (state.deliveredReportView === 'list' ? 'primary' : 'secondary') + '" type="button" data-fm-action="delivered-report-view" data-delivery-view="list">فهرست یکجا</button><button class="btn ' + (state.deliveredReportView === 'menu' ? 'primary' : 'secondary') + '" type="button" data-fm-action="delivered-report-view" data-delivery-view="menu">نمایش بر اساس منو</button><button class="btn ' + (state.deliveredReportView === 'org' ? 'primary' : 'secondary') + '" type="button" data-fm-action="delivered-report-view" data-delivery-view="org">نمایش بر اساس معاونت / بخش</button></div>';
    var singleDate = state.deliveredReportDate || state.statisticsFrom || state.selectedDate || (state.status && state.status.today) || localTodayIso();
    var singleDateLabel = jalaliFromIso(singleDate) || '';
    var deliveryActionsEnabled = state.deliveredReportLoaded && !state.deliveredReportLoading;
    var dateForm = '<form id="fm-delivery-date" class="fm-order-date"><label class="fm-field">تاریخ گزارش<input type="text" name="date" data-jalali inputmode="numeric" autocomplete="off" placeholder="۱۴۰۵/۰۷/۰۱" value="' + esc(faDigits(singleDateLabel)) + '" required></label><button class="btn primary" type="submit">نمایش گزارش</button><button class="btn secondary" type="button" data-fm-action="delivery-today">امروز</button><button class="btn secondary" type="button" data-fm-action="delivered-report-export"' + (deliveryActionsEnabled ? '' : ' disabled') + '>استخراج Excel</button><button class="btn secondary" type="button" data-fm-action="delivered-report-print"' + (deliveryActionsEnabled ? '' : ' disabled') + '>چاپ</button></form>';
    var results = state.deliveredReportLoading
      ? '<div class="fm-spinner">در حال دریافت فهرست فیش‌های تحویل‌شده…</div>'
      : '<div class="fm-delivery-counts"><div><span>پرسنل تحویل‌شده</span><strong>' + faDigits(state.deliveredReportEmployeeCount) + '</strong></div><div><span>فیش مهمان</span><strong>' + faDigits(state.deliveredReportGuestCount) + '</strong></div><div><span>ناهار (پرسنل / مهمان)</span><strong>' + faDigits(state.deliveredReportMealCounts.lunch.employee_count) + ' / ' + faDigits(state.deliveredReportMealCounts.lunch.guest_count) + '</strong></div><div><span>شام (پرسنل / مهمان)</span><strong>' + faDigits(state.deliveredReportMealCounts.dinner.employee_count) + ' / ' + faDigits(state.deliveredReportMealCounts.dinner.guest_count) + '</strong></div></div><div class="fm-small fm-auto-receipt-note">ثبت خودکارِ بدون چاپ فیزیکی (ردیف‌های آن‌ها با برچسب «چاپ خودکار» در فهرست هم آمده‌اند): ناهار پرسنل ' + faDigits(state.deliveredReportAutoCounts.lunch.staff) + '، شام پرسنل ' + faDigits(state.deliveredReportAutoCounts.dinner.staff) + '، ناهار مهمان ' + faDigits(state.deliveredReportAutoCounts.lunch.guest) + '، شام مهمان ' + faDigits(state.deliveredReportAutoCounts.dinner.guest) + '.</div>'
        + viewBar + '<div class="fm-table-wrap fm-delivery-report-results">' + (state.deliveredReportView === 'menu' ? deliveredReportByMenuHtml(state.deliveredReport) : (state.deliveredReportView === 'org' ? deliveredReportByOrgHtml(state.deliveredReport) : deliveredReportTableHtml(state.deliveredReport))) + '</div>';
    var actionsEnabled = state.deliveredReportLoaded && !state.deliveredReportLoading;
    return '<section class="fm-card fm-daily-orders fm-printed-delivery-report"><div class="fm-toolbar"><div><h3>فیش‌های چاپ‌شده و غذای تحویل‌شده</h3><span class="fm-small">تاریخ: ' + esc(faDigits(singleDateLabel || '—')) + ' — فهرست شامل فیش‌های تحویل ثبت‌شده است؛ ردیف‌های «چاپ خودکار» به‌صورت سیستمی و بدون چاپ فیزیکی برای وعده‌های سلف‌بسته (شام و ناهارِ روزهای تعطیل) ثبت می‌شوند. وضعیت تحویل، وضعیت ثبت‌شده در سامانه است و تأیید مستقل دریافت غذا نیست.</span></div></div>'
      + dateForm
      + '<div class="fm-report-fields"><strong>فیلدهای گزارش</strong>' + fields + '</div>'
      + (state.deliveredReportLoaded || state.deliveredReportLoading ? results : '<div class="fm-empty">تاریخ موردنظر را انتخاب کنید و «نمایش گزارش» بزنید.</div>')
      + '</section>';
  }
  async function loadPrintedDeliveryReport(fromDate, toDate) {
    var from = normalizeIsoDate(fromDate || '');
    var to = normalizeIsoDate(toDate || '');
    if (!from || !to || from > to) return;
    var key = from + '|' + to;
    if (state.deliveredReportRange === key && (state.deliveredReportLoaded || state.deliveredReportLoading)) return;
    state.deliveredReportRange = key;
    state.deliveredReportLoaded = false;
    state.deliveredReportLoading = true;
    state.deliveredReport = [];
    var requestId = ++state.deliveredReportRequestId;
    render();
    try {
      var response = await request('food-menu/printed-delivery', { from: from, to: to });
      if (requestId !== state.deliveredReportRequestId) return;
      state.deliveredReport = Array.isArray(response.items) ? response.items : [];
      state.deliveredReportEmployeeCount = Number(response.employee_count || 0);
      state.deliveredReportGuestCount = Number(response.guest_count || 0);
      state.deliveredReportMealCounts = response.meal_counts || { lunch: { employee_count: 0, guest_count: 0, total: 0 }, dinner: { employee_count: 0, guest_count: 0, total: 0 } };
      state.deliveredReportAutoCounts = response.auto_receipt_counts || { lunch: { staff: 0, guest: 0 }, dinner: { staff: 0, guest: 0 } };
      state.deliveredReportLoaded = true; state.reportUpdatedAt = new Date().toISOString();
      state.error = '';
    } catch (error) {
      if (requestId !== state.deliveredReportRequestId) return;
      state.deliveredReport = [];
      state.deliveredReportMealCounts = { lunch: { employee_count: 0, guest_count: 0, total: 0 }, dinner: { employee_count: 0, guest_count: 0, total: 0 } };
      state.deliveredReportAutoCounts = { lunch: { staff: 0, guest: 0 }, dinner: { staff: 0, guest: 0 } };
      state.deliveredReportRange = '';
      state.error = error.message || 'گزارش فیش‌های تحویل‌شده بارگذاری نشد.';
    } finally {
      if (requestId === state.deliveredReportRequestId) {
        state.deliveredReportLoading = false;
        safeReportRender();
      }
    }
  }
  function exportPrintedDeliveryReport() {
    if (!state.deliveredReportLoaded || state.deliveredReportLoading) return;
    var columns = selectedDeliveredReportColumns();
    if (!columns.length) return;
    var rows = deliveredReportOrderedRows().map(function (row, index) {
      return columns.map(function (column) { return deliveredReportFieldValue(row, column.key, index); });
    });
    var exportApi = global.ITSM_LIST_SORT;
    if (exportApi && typeof exportApi.exportXlsx === 'function') {
      exportApi.exportXlsx('فیش‌های چاپ‌شده و تحویل‌شده ' + faDigits(jalaliFromIso(deliveryDateForReport()) || ''), columns.map(function (column) { return column.label; }), rows, 'food-delivered-' + deliveryDateForReport(), null);
      return;
    }
    global.location.href = buildUrl('food-menu/printed-delivery-export', {
      from: deliveryDateForReport(), to: deliveryDateForReport(),
      fields: columns.map(function (column) { return column.key; }).join(','), view: state.deliveredReportView,
    });
  }
  function printPrintedDeliveryReport() {
    if (!state.deliveredReportLoaded || state.deliveredReportLoading) return;
    printScopedReport('.fm-printed-delivery-report .fm-delivery-report-results', 'fm-print-delivered-report');
  }

  function summaryHtml(summary, rowsCount) {
    if (!summary) return '<div class="fm-alert">خلاصهٔ آمار در دسترس نیست.</div>';
    var mismatch = rowsCount != null && Number(summary.total) !== Number(rowsCount);
    var updated = state.reportUpdatedAt ? new Date(state.reportUpdatedAt).toLocaleTimeString('fa-IR') : '—';
    return '<div class="fm-alert' + (mismatch ? ' error' : '') + '">سفارش فعال: <b>' + faDigits(summary.active) + '</b> | لغوشده: <b>' + faDigits(summary.cancelled) + '</b> | مجموع ردیف: <b>' + faDigits(summary.total) + '</b> — وعده: ' + (state.mealType === 'dinner' ? 'شام' : 'ناهار') + ' — دریافت: ' + esc(updated) + (mismatch ? ' | هشدار: تعداد ردیف‌های قابل نمایش با تعداد دیتابیس یکسان نیست؛ پیوند اطلاعات را بررسی کنید.' : '') + '<br><small>وضعیت فعلی سفارش‌ها؛ لغوشده در غذای فعال محاسبه نمی‌شود. فیش مهمان جداست.</small></div>';
  }
  function nameSplit(person) {
    person = person || {};
    var first = String(person.first_name || '').trim();
    var last = String(person.last_name || '').trim();
    if (!first && !last) {
      last = String(person.full_name || '').trim();
    }
    return { first: first, last: last };
  }
  function personSortValue(person, key) {
    if (key === 'row') return 0;
    if (key === 'count') return Number(person.count || 0);
    if (key === 'first_name') return nameSplit(person).first.toLocaleLowerCase('fa');
    if (key === 'last_name') return nameSplit(person).last.toLocaleLowerCase('fa');
    var value = person ? person[key] : '';
    return String(value == null ? '' : value).trim().toLocaleLowerCase('fa');
  }
  function sortByState(stateKey, rows) {
    var sort = state[stateKey] || { key: 'row', dir: 'asc' };
    var dir = sort.dir === 'desc' ? -1 : 1;
    return rows.map(function (row, index) { return { row: row, index: index, value: sort.key === 'row' ? index : personSortValue(row, sort.key) }; })
      .sort(function (a, b) {
        var cmp;
        if (typeof a.value === 'number' && typeof b.value === 'number') cmp = a.value - b.value;
        else cmp = String(a.value).localeCompare(String(b.value), 'fa', { numeric: true });
        return (cmp || a.index - b.index) * dir;
      }).map(function (item) { return item.row; });
  }
  function sortStateToggle(stateKey, key) {
    var current = state[stateKey] || { key: 'row', dir: 'asc' };
    state[stateKey] = current.key === key
      ? { key: key, dir: current.dir === 'asc' ? 'desc' : 'asc' }
      : { key: key, dir: 'asc' };
  }
  function sortStateMark(stateKey, key) {
    var current = state[stateKey] || { key: 'row', dir: 'asc' };
    return current.key === key ? (current.dir === 'desc' ? ' ▼' : ' ▲') : '';
  }
  function rowSummary(rows) {
    var a=0,c=0; (rows||[]).forEach(function(r){if(r.status==='active')a++;else if(r.status==='cancelled')c++;});
    return {active:a,cancelled:c,total:(rows||[]).length};
  }
  function renderOrders() {
    var fallbackDate = state.ordersDate || state.selectedDate || (state.status && state.status.today) || localTodayIso();
    var inputDate = jalaliFromIso(fallbackDate) || '';
    var dateLabel = faDigits(inputDate || '—');
    var actionsEnabled = state.ordersLoaded && !state.loadingOrders;
    var rows = state.orders || [];
    var viewButton = function (view, label) {
      return '<button class="btn ' + (state.ordersView === view ? 'primary' : 'secondary') + '" type="button" data-fm-action="orders-view" data-orders-view="' + view + '">' + label + '</button>';
    };
    var viewBar = '<div class="fm-view-switch">' + viewButton('list', 'فهرست یکجا') + viewButton('menu', 'نمایش بر اساس منو') + viewButton('org', 'نمایش بر اساس معاونت / بخش') + '</div>';
    var body = state.ordersView === 'menu' ? orderByMenuHtml(rows) : (state.ordersView === 'org' ? ordersByOrgHtml(rows) : orderTableHtml(rows));
    var fieldChecks = ORDER_COLUMNS.map(function (col) {
      var checked = state.orderReportFields.indexOf(col.key) >= 0 ? ' checked' : '';
      return '<label class="fm-report-field"><input type="checkbox" data-fm-order-field="' + col.key + '"' + checked + '><span>' + esc(col.label) + '</span></label>';
    }).join('');
    var reportHoliday = holidayOrWeekend(fallbackDate, getDay(fallbackDate));
    var holidayBanner = reportHoliday ? '<div class="fm-alert warn" style="margin:14px 16px 0">«' + esc(reportHoliday) + '» — این تاریخ تعطیل است. سفارش‌های ثبت‌شده در تعطیل مثل روز عادی است و در این فهرست (و خروجی Excel و چاپ) نمایش داده می‌شوند.</div>' : '';
    var daily = '<section class="fm-card fm-daily-orders">' + holidayBanner + '<div class="fm-toolbar"><div><h3>سفارش‌های ' + (state.mealType === 'dinner' ? 'شام' : 'ناهار') + ' — روز انتخاب‌شده</h3><span class="fm-small">تاریخ: ' + esc(dateLabel) + ' — فیلدهای انتخاب‌شده در خروجی و چاپ نمایش داده می‌شوند.</span></div></div><form id="fm-orders-date" class="fm-order-date"><label class="fm-field">تاریخ روز شمسی<input type="text" name="date" data-jalali inputmode="numeric" placeholder="۱۴۰۵/۰۷/۰۱" value="' + esc(faDigits(inputDate)) + '" required></label><button class="btn primary" type="submit">مشاهده</button><button class="btn secondary" type="button" data-fm-action="orders-today">امروز</button><button class="btn secondary" type="button" data-fm-action="orders-export"' + (actionsEnabled ? '' : ' disabled') + '>استخراج Excel</button>' + (state.mealType === 'lunch' ? '<button class="btn secondary" type="button" data-fm-action="orders-print"' + (actionsEnabled ? '' : ' disabled') + '>چاپ</button>' : '') + '</form>'
      + '<div class="fm-report-fields"><strong>فیلدهای گزارش</strong>' + fieldChecks + '</div>'
      + (state.loadingOrders ? '<div class="fm-spinner">در حال بارگذاری سفارش‌ها…</div>' : viewBar + '<div class="fm-table-wrap fm-manager-data-warning">' + (state.ordersLoaded ? summaryHtml(state.ordersSummary, rows.length) : '') + body + '</div>')
      + '</section>';
    return daily + renderGroupOrders();
  }

  /**
   * ۱.۶۳.۴ — سفارش‌های امروز گروه‌بندی‌شده بر اساس معاونت / بخش.
   */
  function ordersByOrgHtml(rows) {
    var org = global.FoodOrgGroups;
    if (!org) {
      return '<div class="fm-alert warn">ماژول گروه‌بندی سازمانی بارگذاری نشد؛ فهرست بدون گروه‌بندی نمایش داده می‌شود.</div>' + orderTableHtml(rows);
    }
    if (!state.__orgMap) {
      requestOrgMap(function () { render(); });
      return '<div class="fm-spinner">در حال دریافت چارت سازمانی…</div>';
    }
    return org.render(state.__orgMap, rows || [], function (list) {
      return orderTableHtml(list);
    }, { unitLabel: 'سفارش', foodKey: 'food_name' });
  }

  function renderGroupOrders() {
    var selectedDate = state.groupOrdersDate || state.ordersDate || state.selectedDate || (state.status && state.status.today) || localTodayIso();
    var dateLabel = jalaliFromIso(selectedDate) || '';
    var groupOptions = '<option value="all"' + (state.groupOrdersGroupId === 'all' ? ' selected' : '') + '>همهٔ گروه‌ها</option>'
      + '<option value=""' + (!state.groupOrdersGroupId ? ' selected' : '') + '>انتخاب گروه غذا</option>'
      + (state.foodGroups || []).map(function (group) {
        return '<option value="' + Number(group.id) + '"' + (String(group.id) === String(state.groupOrdersGroupId) ? ' selected' : '') + '>' + esc(group.title) + '</option>';
      }).join('');
    var title = state.groupOrdersTitle || ((state.foodGroups || []).filter(function (group) { return String(group.id) === String(state.groupOrdersGroupId); })[0] || {}).title || '';
    var tableFor = function (rows) { return state.groupOrdersView === 'menu' ? orderByMenuHtml(rows || []) : orderTableHtml(rows || []); };
    var report;
    if (state.loadingGroupOrders) {
      report = '<div class="fm-spinner">در حال دریافت سفارش‌های گروه…</div>';
    } else if (!state.groupOrdersLoaded) {
      report = '<div class="fm-empty">گروه و روز را انتخاب کنید و «مشاهده» را بزنید.</div>';
    } else if (state.groupOrdersGroupId === 'all') {
      var allGroups = state.groupOrdersGroups || [];
      report = '<div class="fm-group-report-title"><strong>همهٔ گروه‌ها</strong><span>' + esc(faDigits(dateLabel)) + ' — ' + (state.mealType === 'dinner' ? 'شام' : 'ناهار') + '</span></div>' + (allGroups.length ? allGroups.map(function (group) {
        var groupRows = group.items || [];
        return '<section class="fm-group-result"><h4>' + esc(group.title || 'گروه غذا') + ' <span class="fm-small">(فعال: ' + faDigits(rowSummary(groupRows).active) + '، لغوشده: ' + faDigits(rowSummary(groupRows).cancelled) + ')</span></h4>'
          + (groupRows.length ? '<div class="fm-table-wrap fm-manager-data-warning">' + tableFor(groupRows) + '</div>' : '<div class="fm-small fm-group-empty">برای این گروه سفارشی ثبت نشده است.</div>')
          + '</section>';
      }).join('') : '<div class="fm-empty">گروه فعالی برای نمایش وجود ندارد.</div>');
    } else {
      report = '<div class="fm-group-report-title"><strong>' + esc(title) + '</strong><span>' + esc(faDigits(dateLabel)) + ' — ' + (state.mealType === 'dinner' ? 'شام' : 'ناهار') + '</span></div>'
        + '<div class="fm-table-wrap fm-manager-data-warning">' + summaryHtml(rowSummary(state.groupOrders || []), (state.groupOrders || []).length) + tableFor(state.groupOrders || []) + '</div>';
    }
    var viewBar = state.groupOrdersLoaded
      ? '<div class="fm-view-switch" aria-label="نحوهٔ نمایش سفارش‌های گروه">'
        + '<button class="btn ' + (state.groupOrdersView === 'list' ? 'primary' : 'secondary') + '" type="button" data-fm-action="group-orders-view" data-orders-view="list">فهرست یکجا</button>'
        + '<button class="btn ' + (state.groupOrdersView === 'menu' ? 'primary' : 'secondary') + '" type="button" data-fm-action="group-orders-view" data-orders-view="menu">نمایش بر اساس منو</button></div>' : '';
    return '<section class="fm-card fm-group-orders"><div class="fm-toolbar"><div><h3>لیست سفارش گروه‌های غذا</h3><span class="fm-small">سفارش اعضای گروه در تاریخ انتخاب‌شده، با جابه‌جایی روزانهٔ اعضا لحاظ‌شده.</span></div>' + (state.groupOrdersLoaded ? '<button class="btn secondary" type="button" data-fm-action="group-orders-print">چاپ</button>' : '') + '</div><form id="fm-group-orders-form" class="fm-order-date"><label class="fm-field">گروه غذا<select name="group_id" required' + (!state.foodGroupsLoaded || !state.foodGroups.length ? ' disabled' : '') + '>' + groupOptions + '</select></label><label class="fm-field">تاریخ روز شمسی<input type="text" name="date" data-jalali inputmode="numeric" placeholder="۱۴۰۵/۰۷/۰۱" value="' + esc(faDigits(dateLabel)) + '" required></label><button class="btn primary" type="submit"' + (!state.foodGroupsLoaded || !state.foodGroups.length ? ' disabled' : '') + '>مشاهده</button></form>' + (!state.foodGroupsLoaded ? '<div class="fm-small">در حال بارگذاری فهرست گروه‌ها…</div>' : (!state.foodGroups.length ? '<div class="fm-empty">گروهی برای انتخاب وجود ندارد.</div>' : '')) + viewBar + '<div class="fm-group-report-content">' + report + '</div></section>';
  }

  function renderCancelRequests() {
    var rows = state.cancelRequests || [];
    var body;
    if (state.loadingCancelRequests) {
      body = '<div class="fm-spinner">در حال بارگذاری درخواست‌های لغو…</div>';
    } else if (!rows.length) {
      body = '<div class="fm-empty">درخواست لغو بازی برای روزهای بسته‌شده نیست.</div>';
    } else {
      var splitRow = function (nameFirst, nameLast, nameFull) {
        var first = String(nameFirst || '').trim();
        var last = String(nameLast || '').trim();
        if (!first && !last) { first = ''; last = String(nameFull || '').trim(); }
        return { first: first, last: last };
      };
      var cancelRows = rows.map(function (row) {
        var emp = splitRow(row.employee_first_name, row.employee_last_name, row.employee_name);
        var req = splitRow(row.requester_first_name, row.requester_last_name, row.requester_name);
        return Object.assign({}, row, { _empFirst: emp.first, _empLast: emp.last, _reqFirst: req.first, _reqLast: req.last });
      });
      var cancelSort = state.cancelRequestsSort || { key: 'created_at', dir: 'asc' };
      var cancelDir = cancelSort.dir === 'desc' ? -1 : 1;
      var cancelValue = function (row, key) {
        if (key === 'meal_type') return row.meal_type === 'dinner' ? 1 : 0;
        if (key === 'requested_at') return String(row.requested_at || row.created_at || '');
        var value = row[key];
        return key.indexOf('_emp') === 0 || key.indexOf('_req') === 0
          ? String(value == null ? '' : value).trim().toLocaleLowerCase('fa')
          : String(value == null ? '' : value).trim().toLocaleLowerCase('fa');
      };
      cancelRows.sort(function (a, b) {
        var av = cancelValue(a, cancelSort.key); var bv = cancelValue(b, cancelSort.key);
        var cmp = (typeof av === 'number' && typeof bv === 'number') ? av - bv : String(av).localeCompare(String(bv), 'fa', { numeric: true });
        return (cmp || (Number(a.id) - Number(b.id))) * cancelDir;
      });
      var cancelHead = function (key, label) {
        var mark = cancelSort.key === key ? (cancelSort.dir === 'desc' ? ' ▼' : ' ▲') : '';
        return '<th><button type="button" class="fm-sort-btn" data-fm-cancel-sort="' + key + '">' + esc(label + mark) + '</button></th>';
      };
      body = '<div class="fm-table-wrap"><table class="fm-rows"><thead><tr>'
        + cancelHead('food_date', 'تاریخ غذا') + cancelHead('meal_type', 'وعده')
        + cancelHead('_empFirst', 'نام') + cancelHead('_empLast', 'نام خانوادگی')
        + cancelHead('food_name', 'غذا')
        + cancelHead('_reqFirst', 'نام درخواست‌دهنده') + cancelHead('_reqLast', 'نام خانوادگی درخواست‌دهنده')
        + cancelHead('requested_at', 'زمان ثبت درخواست')
        + '<th>عملیات</th></tr></thead><tbody>'
        + cancelRows.map(function (row) {
          return '<tr><td>' + esc(faDigits(row.food_date_jalali || jalaliFromIso(row.food_date) || row.food_date || '')) + '</td><td>' + (row.meal_type === 'dinner' ? 'شام' : 'ناهار') + '</td><td>' + esc(row._empFirst || '—') + '</td><td>' + esc(row._empLast || '—') + '</td><td>' + esc(row.food_name || '—') + '</td><td>' + esc(row._reqFirst || '—') + '</td><td>' + esc(row._reqLast || '—') + '</td><td>' + esc(faDigits(row.requested_at_label || row.requested_at || row.created_at || '—')) + '</td><td>'
            + (canMenuEdit ? '<button class="btn danger" type="button" data-fm-action="cancel-req-approve" data-id="' + Number(row.id) + '">لغو سفارش</button> <button class="btn secondary" type="button" data-fm-action="cancel-req-reject" data-id="' + Number(row.id) + '">رد درخواست</button>' : 'فقط‌خواندنی') + '</td></tr>';
        }).join('') + '</tbody></table></div>';
    }
    return '<section class="fm-card"><div class="fm-toolbar"><div><h3>درخواست لغو روزهای بسته‌شده</h3><span class="fm-small">کاربر وقتی روز سفارش بسته است درخواست می‌فرستد. همین فهرست در داشبورد مدیر پشتیبانی و مدیر اصلی هم هست؛ اعلان در زنگولهٔ سامانه ثبت می‌شود.</span></div><button class="btn secondary" type="button" data-fm-action="cancel-req-reload">تازه‌سازی</button></div>' + body + '</section>';
  }

  function renderStatistics() {
    var fallbackDate = state.selectedDate || (state.status && state.status.today) || localTodayIso();
    var from = jalaliFromIso(state.statisticsFrom || fallbackDate) || '';
    var to = jalaliFromIso(state.statisticsTo || fallbackDate) || '';
    var mode = ['employee', 'selected'].includes(state.statisticsMode) ? state.statisticsMode : 'food';
    var modeTitle = mode === 'selected' ? 'سفارش پرسنل انتخاب‌شده' : (mode === 'employee' ? 'آمار سفارش نفرات' : 'آمار نوع غذا');
    var rangeText = from === to ? faDigits(from) : faDigits(from) + ' تا ' + faDigits(to);
    var actionsEnabled = state.statisticsLoaded && !state.loadingStatistics;
    var result = '';
    if (state.loadingStatistics) {
      result = '<div class="fm-spinner">در حال دریافت گزارش سفارش‌ها…</div>';
    } else if (!state.statisticsLoaded) {
      result = '<div class="fm-empty">برای مشاهده، بازهٔ موردنظر را انتخاب کنید.</div>';
    } else if (mode === 'selected') {
      var selectedRows = state.statistics || [];
      result = selectedRows.length
        ? '<div class="fm-statistics-results fm-selected-orders"><div class="fm-table-wrap"><table class="fm-rows"><thead><tr>'
          + ['row', 'first_name', 'last_name', 'employee_number', 'food_date', 'meal_type', 'food_name', 'reserve_date', 'reserve_time'].map(function (key) {
              var labels = { row: 'ردیف', first_name: 'نام', last_name: 'نام خانوادگی', employee_number: 'شمارهٔ پرسنلی', food_date: 'تاریخ غذا', meal_type: 'وعده', food_name: 'غذا', reserve_date: 'تاریخ ثبت', reserve_time: 'ساعت ثبت' };
              var mark = (state.statisticsSelectedSort || {}).key === key ? (((state.statisticsSelectedSort || {}).dir === 'desc') ? ' ▼' : ' ▲') : '';
              return '<th><button type="button" class="fm-sort-btn" data-fm-selected-sort="' + key + '">' + esc(labels[key] + mark) + '</button></th>';
            }).join('')
          + '</tr></thead><tbody>' + sortByState('statisticsSelectedSort', selectedRows).map(function (order, index) {
          var parts = nameSplit(order);
          return '<tr><td>' + faDigits(index + 1) + '</td><td>' + esc(parts.first || '—') + '</td><td>' + esc(parts.last || '—') + '</td><td>' + esc(faDigits(order.employee_number || '—')) + '</td><td>' + esc(faDigits(jalaliFromIso(order.food_date) || order.food_date || '—')) + '</td><td>' + (order.meal_type === 'dinner' ? 'شام' : 'ناهار') + '</td><td>' + esc(order.food_name || '—') + '</td><td>' + esc(faDigits(jalaliFromIso(order.reserve_date) || order.reserve_date || '—')) + '</td><td>' + esc(faDigits(String(order.reserve_time || '').slice(0, 5))) + '</td></tr>';
        }).join('') + '</tbody></table></div><div class="fm-small">' + faDigits(selectedRows.length) + ' سفارش فعال در بازه</div></div>'
        : '<div class="fm-statistics-results fm-empty">برای پرسنل انتخاب‌شده در این بازه سفارش فعال ثبت نشده است.</div>';
    } else if (mode === 'employee') {
      var people = sortByState('statisticsPeopleSort', state.statistics || []);
      var peopleSortMark = function (key) { return sortStateMark('statisticsPeopleSort', key); };
      var peopleColumns = [];
      var peopleColumnCount = people.length ? Math.min(3, Math.max(1, Math.floor(people.length / 3))) : 0;
      var peoplePerColumn = peopleColumnCount ? Math.floor(people.length / peopleColumnCount) : 0;
      var extraPeopleRows = peopleColumnCount ? people.length % peopleColumnCount : 0;
      var peopleOffset = 0;
      for (var group = 0; group < peopleColumnCount; group++) {
        var start = peopleOffset;
        var columnSize = peoplePerColumn + (group < extraPeopleRows ? 1 : 0);
        var columnRows = people.slice(start, start + columnSize).map(function (person, offset) {
          var parts = nameSplit(person);
          return '<tr><td>' + faDigits(start + offset + 1) + '</td><td>' + esc(parts.first || '—') + '</td><td>' + esc(parts.last || '—') + '</td><td>' + faDigits(Number(person.count || 0)) + '</td></tr>';
        }).join('');
        peopleOffset += columnSize;
        peopleColumns.push('<section class="fm-statistics-people-column"><table class="fm-rows"><thead><tr><th>ردیف</th><th><button type="button" class="fm-sort-btn" data-fm-people-sort="first_name">' + esc('نام' + peopleSortMark('first_name')) + '</button></th><th><button type="button" class="fm-sort-btn" data-fm-people-sort="last_name">' + esc('نام خانوادگی' + peopleSortMark('last_name')) + '</button></th><th><button type="button" class="fm-sort-btn" data-fm-people-sort="count">' + esc('تعداد' + peopleSortMark('count')) + '</button></th></tr></thead><tbody>' + columnRows + '</tbody></table></section>');
      }
      result = people.length
        ? '<div class="fm-statistics-results fm-statistics-results--people"><div class="fm-statistics-people-columns">' + peopleColumns.join('') + '</div></div>'
        : '<div class="fm-statistics-results fm-statistics-results--people fm-empty">در بازهٔ انتخاب‌شده سفارش فعالی ثبت نشده است.</div>';
    } else {
      var days = state.statistics || [];
      var singleDayRange = !!state.statisticsFrom && state.statisticsFrom === state.statisticsTo;
      var dayLayoutClass = singleDayRange ? 'fm-statistics-days--single' : 'fm-statistics-days--multi';
      result = days.length ? '<div class="fm-statistics-results fm-statistics-results--food fm-statistics-days ' + dayLayoutClass + '">' + days.map(function (day) {
        var foods = (day.foods || []).map(function (food) {
          return '<li><span>' + esc(food.food_name || '—') + '</span><strong>' + faDigits(Number(food.count || 0)) + ' عدد</strong></li>';
        }).join('');
        return '<section class="fm-stat-day"><h4>' + esc(day.weekday || '') + ' ' + esc(faDigits(day.food_date_jalali || jalaliFromIso(day.food_date) || '')) + '</h4>'
          + (foods ? '<ul>' + foods + '</ul>' : '<div class="fm-empty">برای این روز سفارشی ثبت نشده است.</div>') + '</section>';
      }).join('') + '</div>' : '<div class="fm-statistics-results fm-statistics-results--food fm-empty">در بازهٔ انتخاب‌شده سفارشی ثبت نشده است.</div>';
    }
    var selected = state.reportSelectedEmployees || [];
    var selectedIds = selected.map(function (person) { return Number(person.id); });
    var picker = '';
    if (mode === 'selected') {
      var matches = state.reportEmployeeResults || [];
      var matchList = matches.length ? '<div class="fm-selected-employee-matches" role="group" aria-label="فهرست پرسنل">' + matches.map(function (person) {
        var id = Number(person.id);
        var checked = selectedIds.indexOf(id) >= 0;
        return '<label class="fm-selected-employee-option"><input type="checkbox" data-stat-employee-checkbox data-employee-id="' + id + '"' + (checked ? ' checked' : '') + '><span>' + esc(person.name || '') + '</span><small>' + esc(faDigits(person.employee_number || '')) + '</small></label>';
      }).join('') + '</div>' : (state.reportEmployeeSearchLoading ? '<div class="fm-small">در حال بارگذاری فهرست پرسنل…</div>' : (state.reportEmployeeQuery.length === 1 ? '<small class="fm-small">برای جست‌وجو دست‌کم دو نویسه وارد کنید.</small>' : (state.reportEmployeeResultsLoaded ? '<small class="fm-small">پرسنلی با این جست‌وجو پیدا نشد.</small>' : '<small class="fm-small">در حال آماده‌سازی فهرست پرسنل…</small>')));
      var tags = selected.map(function (person) {
        return '<span class="fm-selected-employee-tag">' + esc(person.name || '') + (person.employee_number ? ' · ' + esc(faDigits(person.employee_number)) : '') + '<button type="button" aria-label="حذف ' + esc(person.name || '') + '" data-fm-action="statistics-remove-employee" data-employee-id="' + Number(person.id) + '">×</button></span>';
      }).join('');
      picker = '<div class="fm-selected-employee-picker"><label class="fm-field">جست‌وجوی زندهٔ نام یا شمارهٔ پرسنلی<input type="search" data-stat-employee-search autocomplete="off" placeholder="نام یا شمارهٔ پرسنلی را وارد کنید" value="' + esc(state.reportEmployeeQuery || '') + '"></label>' + matchList
        + '<div class="fm-selected-employee-tags">' + (tags || '<span class="fm-small">هنوز پرسنلی انتخاب نشده است.</span>') + '</div><small class="fm-small">برای انتخاب یا برداشتن هر نفر، تیک کنار نام را بزنید؛ فهرست اولیه تا ۵۰۰ نفر است؛ از جست‌وجو برای یافتن سریع استفاده کنید. حداکثر ۱۰۰ نفر قابل انتخاب است.</small></div>';
    }
    return '<section class="fm-card fm-statistics"><div class="fm-toolbar"><div><h3>' + modeTitle + '</h3><span class="fm-small">بازه: ' + esc(rangeText) + '</span></div></div><form id="fm-statistics-date" class="fm-statistics-form"><div class="fm-order-date"><label class="fm-field">از تاریخ شمسی<input type="text" name="from" data-jalali inputmode="numeric" placeholder="۱۴۰۵/۰۷/۰۱" value="' + esc(faDigits(from)) + '" required></label><label class="fm-field">تا تاریخ شمسی<input type="text" name="to" data-jalali inputmode="numeric" placeholder="۱۴۰۵/۰۷/۳۰" value="' + esc(faDigits(to)) + '" required></label><button class="btn primary" type="submit">مشاهده</button><button class="btn secondary" type="button" data-fm-action="statistics-export"' + (actionsEnabled ? '' : ' disabled') + '>خروجی اکسل</button><button class="btn secondary" type="button" data-fm-action="statistics-print"' + (actionsEnabled ? '' : ' disabled') + '>پرینت</button><div class="fm-stats-modes fm-stats-modes-inline" role="radiogroup" aria-label="نوع گزارش"><label class="fm-stats-mode"><input type="radio" name="statistics_mode" value="food"' + (mode === 'food' ? ' checked' : '') + ' required><span>نوع غذا</span></label><label class="fm-stats-mode"><input type="radio" name="statistics_mode" value="employee"' + (mode === 'employee' ? ' checked' : '') + ' required><span>سفارش نفرات</span></label><label class="fm-stats-mode"><input type="radio" name="statistics_mode" value="selected"' + (mode === 'selected' ? ' checked' : '') + ' required><span>سفارش پرسنل انتخابی</span></label></div></div>' + picker + '</form><div class="fm-statistics-content">' + (state.statisticsLoaded ? summaryHtml(state.statisticsSummary, state.statisticsMode === 'selected' ? (state.statistics || []).length + Number(state.statisticsSummary?.cancelled || 0) : null) : '') + result + '</div></section>';
  }

  function normalizeJalaliMonth(value) {
    var raw = asciiDigits(value).trim().replace(/-/g, '/');
    var match = raw.match(/^(\d{4})\/(\d{1,2})$/);
    if (!match || !Cal) return null;
    var year = Number(match[1]), month = Number(match[2]);
    if (year < 1200 || year > 1600 || month < 1 || month > 12) return null;
    return String(year).padStart(4, '0') + '/' + String(month).padStart(2, '0');
  }

  function reconciliationGapCell(item) {
    var gap = item.order_gap;
    if (gap === null || gap === undefined || gap === '') return '<td>—</td>';
    var gapNumber = Number(gap);
    if (!isFinite(gapNumber)) return '<td>—</td>';
    if (gapNumber > 0) return '<td><span class="fm-status warn">کسر سفارش ' + faDigits(gapNumber.toLocaleString('en-US')) + '</span></td>';
    if (gapNumber < 0) return '<td><span class="fm-gap-extra"><b>' + faDigits(Math.abs(gapNumber).toLocaleString('en-US')) + '</b> اضافه سفارش</span></td>';
    return '<td>۰ هم‌سطح</td>';
  }

  function reconciliationRemainingCell(item) {
    var remaining = item.remaining_quantity;
    if (remaining === null || remaining === undefined || remaining === '') return '<td>—</td>';
    var value = Number(remaining);
    if (!isFinite(value)) return '<td>—</td>';
    if (value < 0) return '<td><span class="fm-status warn">' + faDigits(value.toLocaleString('en-US')) + '</span></td>';
    return '<td><b>' + faDigits(value.toLocaleString('en-US')) + '</b></td>';
  }

  function reconciliationLeftoverCell(item) {
    var summary = item.leftover_disposition_summary;
    var people=(item.leftover_allocations||[]).map(function(a){return String(a.employee_name||'')+' × '+faDigits(a.quantity||0);}).join('، ');
    if (!summary && !people) return '<td>—</td>';
    var title = item.leftover_other_note ? ' title="' + esc(item.leftover_other_note) + '"' : '';
    return '<td' + title + '>' + (summary?esc(summary):'—') + (people?'<br><small class="fm-small">دریافت‌کنندگان: '+esc(people)+'</small>':'') + '</td>';
  }

  function reconciliationNumber(value) {
    return value == null || value === '' ? '—' : faDigits(Number(value).toLocaleString('en-US'));
  }

  function reconciliationAmount(value) {
    if (value == null || value === '') return '—';
    return formatInvoiceAmount(value);
  }

  function renderReconciliation() {
    var report = state.reconciliation || {};
    var summary = report.summary || {};
    var monthSummary = report.month_summary || {};
    var month = state.reconciliationMonth || report.month || '';
    var fromIso = state.reconciliationFrom || report.from || '';
    var toIso = state.reconciliationTo || report.to || fromIso;
    var from = jalaliFromIso(fromIso), to = jalaliFromIso(toIso);
    var selectedForm = state.reconciliationForm || {};
    var formDate = selectedForm.food_date || fromIso;
    var formDateIso = normalizeIsoDate(formDate);
    var formDateInput = formDateIso ? jalaliFromIso(formDateIso) : String(formDate || '');
    var formMeal = selectedForm.meal_type === 'dinner' ? 'dinner' : 'lunch';
    var invoiceDraft = state.invoiceDraft || {};
    var invoiceDateIso = normalizeIsoDate(invoiceDraft.invoice_date || '');
    var invoiceDateInput = invoiceDateIso ? jalaliFromIso(invoiceDateIso) : String(invoiceDraft.invoice_date || '');
    var invoiceMonthValue = invoiceDraft.invoice_month || month;
    var invoiceRows = Array.isArray(report.invoice_history) ? report.invoice_history : (Array.isArray(report.invoices) ? report.invoices : []);
    var dailyRows = Array.isArray(report.items) ? report.items : [];
    var difference = monthSummary.invoice_difference;
    var differenceLabel = difference == null
      ? (Number(monthSummary.daily_received_missing_rows || 0) > 0 ? 'ثبت روزانه ناقص است' : 'برای مقایسه، فاکتور و تحویل روزانه لازم است')
      : ('اختلاف فاکتور − تحویل: ' + reconciliationNumber(difference) + ' پرس');
    var differenceClass = difference == null ? 'fm-small' : (Number(difference) === 0 ? 'fm-alert good' : 'fm-alert error');
    var invoiceSummary = '<div class="fm-reconciliation-cards">'
      + '<div class="fm-card fm-reconciliation-stat"><span>پرس طبق فاکتور ماه ' + esc(faDigits(month.replace('/', '/'))) + '</span><strong>' + reconciliationNumber(monthSummary.invoice_portions || 0) + '</strong><small>' + faDigits(monthSummary.invoice_count || 0) + ' فاکتور · ' + reconciliationAmount(monthSummary.invoice_amount_irr || 0) + ' ریال</small></div>'
      + '<div class="fm-card fm-reconciliation-stat"><span>جمع تحویل واقعی روزانه در ماه</span><strong>' + reconciliationNumber(monthSummary.daily_received_portions || 0) + '</strong><small>' + faDigits(monthSummary.daily_received_recorded_rows || 0) + ' ردیف تحویل ثبت‌شده · ' + faDigits(monthSummary.daily_received_missing_rows || 0) + ' ردیف نیازمند ثبت تحویل</small></div>'
      + '<div class="fm-card fm-reconciliation-stat"><span>مقایسهٔ مستقل (جمع نمی‌شوند)</span><strong>' + (difference == null ? '—' : reconciliationNumber(Math.abs(Number(difference)))) + '</strong><small class="' + differenceClass + '">' + esc(differenceLabel) + '</small></div>'
      + '</div>';
    var priceFoods=Array.isArray(report.price_foods)?report.price_foods:[];
    var monthlyPriceTable='<section class="fm-section-gap"><h3>قیمت‌های غذا در ماه '+esc(faDigits(month))+'</h3>'+(priceFoods.length?'<div class="fm-table-wrap"><table class="fm-rows"><thead><tr><th>غذا</th><th>قیمت هر پرس (ریال)</th><th>وضعیت</th></tr></thead><tbody>'+priceFoods.map(function(food){var st=food.price_status==='final'?'قطعی این ماه':(food.price_status==='draft'?'ثبت‌شده، فاکتور نهایی‌نشده':(food.price_status==='estimated'?'برآوردی از ماه قبل':'قیمت ثبت نشده'));return '<tr><td>'+esc(food.food_name||'—')+'</td><td>'+reconciliationAmount(food.price_irr)+'</td><td>'+esc(st)+'</td></tr>';}).join('')+'</tbody></table></div>':'<div class="fm-empty">در این ماه غذای سفارشی برای نمایش قیمت ثبت نشده است.</div>')+'</section>';
    var dailyTable = dailyRows.length ? '<div class="fm-table-wrap"><table class="fm-rows fm-reconciliation-table"><thead><tr>'
      + '<th>تاریخ</th><th>وعده</th><th>کل سفارشات پرسنل</th><th>تقاضای فعال پرسنل</th><th>لغوشدهٔ پرسنل</th><th>درخواست مهمان (نفرات)</th><th>پرس سفارش/تحویل پیمانکار</th><th>توزیع پرسنل</th><th>مهمان توزیع‌شده</th><th>کل توزیع</th><th>پرس باقیمانده</th><th>کسری/اضافهٔ سفارش</th><th>غایبین</th><th>سرنوشت باقیمانده</th><th>وضعیت</th><th>ثبت/ویرایش</th></tr></thead><tbody>'
      + dailyRows.map(function (item) {
        var status = item.status === 'closed' ? 'بسته' : item.status === 'ordered' ? 'سفارش ثبت شد' : 'ثبت نشده';
        var statusClass = item.status === 'closed' ? 'good' : item.status === 'ordered' ? 'warn' : '';
        var rowDate = esc(faDigits(item.date_jalali || jalaliFromIso(item.date) || item.date || '—'));
        return '<tr><td>' + rowDate + '</td><td>' + (item.meal_type === 'dinner' ? 'شام' : 'ناهار') + '</td>'
          + '<td>' + reconciliationNumber(item.total_employee_orders) + '</td><td>' + reconciliationNumber(item.active_employee_orders) + '</td><td>' + reconciliationNumber(item.cancelled_employee_orders) + '</td>'
          + '<td>' + reconciliationNumber(item.active_guest_meals) + '</td>'
          + '<td><b>' + reconciliationNumber(item.received_quantity != null ? item.received_quantity : item.supplier_order_quantity) + '</b></td>'
          + '<td>' + reconciliationNumber(item.employee_served_quantity) + '</td><td>' + reconciliationNumber(item.guest_served_quantity) + (item.guest_actuals_summary ? '<br><small class="fm-small" title="' + esc(item.guest_actuals_summary) + '">واقعی: ' + faDigits(item.guest_actuals_total || 0) + '</small>' : '') + '</td><td>' + reconciliationNumber(item.served_total) + '</td>'
          + reconciliationRemainingCell(item) + reconciliationGapCell(item) + '<td>' + reconciliationNumber(item.absentees) + '</td>'
          + reconciliationLeftoverCell(item)
          + '<td><span class="fm-status ' + statusClass + '">' + status + '</span></td>'
          + '<td>' + (state.reconciliation && state.reconciliation.invoice_finalized ? '<span class="fm-status good">فاکتور نهایی · قفل</span>' : (canMenuEdit ? '<button type="button" class="btn secondary" data-fm-action="reconciliation-select" data-date="' + esc(item.date) + '" data-meal="' + esc(item.meal_type) + '">ثبت/ویرایش</button>' : 'فقط‌خواندنی')) + '</td></tr>';
      }).join('') + '</tbody></table></div>' : '<div class="fm-empty">برای این بازه سفارش یا درخواست مهمان و ثبت تطبیقی پیدا نشد.</div>';
    var formClosedRow = null;
    for (var ci = 0; ci < dailyRows.length; ci++) {
      if (String(dailyRows[ci].date) === String(formDateIso) && String(dailyRows[ci].meal_type) === String(formMeal) && dailyRows[ci].status === 'closed' && state.reconciliation && state.reconciliation.invoice_finalized) { formClosedRow = dailyRows[ci]; break; }
    }
    var dailyForm = canMenuEdit
      ? (formClosedRow
          ? '<section class="fm-card fm-reconciliation-editor"><div class="fm-toolbar"><div><h3>ثبت سفارش و تطبیق روزانه</h3></div></div><div class="fm-alert error" style="margin:0 0 12px">🔒 این روز بسته شده است؛ هرگونه تغییر در روز/وعدهٔ بسته‌شده مسدود است و هیچ‌گونه اصلاحی (حتی با دلیل) پذیرفته نمی‌شود.</div></section>'
          : '<section class="fm-card fm-reconciliation-editor"><div class="fm-toolbar"><div><h3>ثبت سفارش و تطبیق روزانه</h3><span class="fm-small">یک عدد واحد «پرس سفارش/تحویل واقعی» وارد کنید: قبل از تحویل با دکمهٔ «ثبت سفارش پیمانکار» و پس از تحویل با «ثبت تحویل و بستن روز» همان عدد را تأیید/اصلاح کنید. توزیع پرسنل و مهمان توزیع‌شده خودکار از فیش‌ها محاسبه می‌شود و لغوشده‌ها در تقاضای کل نیستند.</span></div></div>'
            + '<form id="fm-reconciliation-form" class="fm-reconciliation-form"><label class="fm-field">تاریخ غذا (شمسی)<input type="text" name="food_date" data-jalali inputmode="numeric" placeholder="۱۴۰۵/۰۷/۰۱" value="' + esc(faDigits(formDateInput)) + '" required></label>'
        + '<label class="fm-field">وعده<select name="meal_type"><option value="lunch"' + (formMeal === 'lunch' ? ' selected' : '') + '>ناهار</option><option value="dinner"' + (formMeal === 'dinner' ? ' selected' : '') + '>شام</option></select></label>'
        + '<label class="fm-field">پرس سفارش/تحویل واقعی از پیمانکار<input type="number" min="0" step="1" name="portion_quantity" value="' + esc(selectedForm.portion_quantity ?? '') + '" inputmode="numeric"></label>'
        + '<p class="fm-small fm-reconciliation-auto-hint">«توزیع پرسنل» و «مهمان توزیع‌شده» به‌طور خودکار از فیش‌های تحویل ثبت‌شده (printed+delivered) محاسبه می‌شود؛ واقعهٔ مهمان = مهمان/چاپ خودکار مهمان. «پرس باقیمانده»، «کسری/اضافهٔ سفارش» و «غایبین» نیز خودکار هستند.</p>'
        + '<label class="fm-field fm-field-wide">یادداشت<textarea name="note" rows="2" maxlength="1000">' + esc(selectedForm.note || '') + '</textarea></label>'
        + '<label class="fm-field fm-field-wide">دلیل اصلاح<input type="text" name="edit_reason" maxlength="500" value="' + esc(selectedForm.edit_reason || '') + '"></label>'
        + '<div class="fm-form-actions"><button class="btn primary" type="submit" data-reconciliation-action="order"' + (state.reconciliationSaving ? ' disabled' : '') + '>ثبت سفارش پیمانکار</button><button class="btn secondary" type="submit" data-reconciliation-action="close"' + (state.reconciliationSaving ? ' disabled' : '') + '>ثبت تحویل و بستن روز</button></div></form></section>')
      : '<div class="fm-alert">برای ثبت یا اصلاح خرید و توزیع، مجوز ویرایش برنامهٔ غذایی لازم است.</div>';
    var invoiceForm = (state.invoiceEditId ? canInvoiceEdit : canMenuEdit)
      ? '<section class="fm-card fm-monthly-invoice"><div class="fm-toolbar"><div><h3>' + (state.invoiceEditId ? 'ویرایش فاکتور ماهانهٔ غذا' : 'ثبت فاکتور ماهانهٔ غذا') + '</h3><span class="fm-small">پرس فاکتور فقط با جمع تحویل واقعی روزانه مقایسه می‌شود و به آن اضافه نمی‌شود. PDF، JPG/PNG یا Excel، حداکثر ۸ مگابایت.</span></div></div>'
        + '<form id="fm-invoice-form" class="fm-reconciliation-form" enctype="multipart/form-data"><label class="fm-field">ماه شمسی فاکتور<input type="text" name="invoice_month" data-jalali-month inputmode="numeric" placeholder="۱۴۰۵/۰۷" value="' + esc(faDigits(invoiceMonthValue)) + '"' + (state.invoiceEditId ? ' readonly' : '') + ' required></label>'
        + '<label class="fm-field">تاریخ فاکتور (شمسی)<input type="text" name="invoice_date" data-jalali inputmode="numeric" placeholder="۱۴۰۵/۰۷/۳۰" value="' + esc(faDigits(invoiceDateInput)) + '" required></label>'
        + '<label class="fm-field">پیمانکار<input type="text" name="supplier_name" maxlength="190" value="' + esc(invoiceDraft.supplier_name || '') + '" required></label><label class="fm-field">شمارهٔ فاکتور<input type="text" name="invoice_number" maxlength="100" value="' + esc(invoiceDraft.invoice_number || '') + '" required></label>'
        + '<label class="fm-field">تعداد پرس فاکتور<input type="number" name="portion_count" min="1" max="1000000" step="1" inputmode="numeric" value="' + esc(invoiceDraft.portion_count || '') + '" required></label><label class="fm-field">مبلغ کل فاکتور با احتساب مالیات (ریال)<input type="text" name="amount_irr" inputmode="numeric" required value="' + esc(formatInvoiceAmount(invoiceDraft.amount_irr)) + '"></label>'
        + '<label class="fm-field fm-field-wide">فایل فاکتور<input type="file" name="file" accept=".pdf,.jpg,.jpeg,.png,.xls,.xlsx,application/pdf,image/jpeg,image/png">' + (state.invoiceFile ? '<small>' + esc(state.invoiceFile.name) + '</small>' : (state.invoiceEditId ? '<small>اگر فایل جدید انتخاب نشود، فایل قبلی حفظ می‌شود.</small>' : '')) + '</label>'
        + '<div class="fm-form-actions"><button class="btn primary" type="submit"' + (state.invoiceUploading ? ' disabled' : '') + '>' + (state.invoiceEditId ? 'ادامهٔ ویرایش فاکتور' : 'ثبت فاکتور و بارگذاری امن') + '</button>' + (state.invoiceEditId ? '<button type="button" class="btn secondary" data-fm-action="invoice-edit-cancel">لغو ویرایش</button>' : '') + '</div></form></section>'
      : '';
    var invoiceTable = invoiceRows.length ? '<div class="fm-table-wrap"><table class="fm-rows"><thead><tr><th>ماه</th><th>تاریخ</th><th>پیمانکار</th><th>شمارهٔ فاکتور</th><th>پرس</th><th>مبلغ (ریال)</th><th>وضعیت</th><th>فایل</th></tr></thead><tbody>'
      + invoiceRows.map(function (invoice) {
        return '<tr><td>' + esc(faDigits(invoice.month_key || (jalaliFromIso(invoice.invoice_month) || invoice.invoice_month || month).slice(0, 7))) + '</td><td>' + esc(faDigits(jalaliFromIso(invoice.invoice_date) || invoice.invoice_date || '—')) + '</td><td>' + esc(invoice.supplier_name || '—') + '</td><td>' + esc(invoice.invoice_number || '—') + '</td><td>' + reconciliationNumber(invoice.portion_count) + '</td><td>' + reconciliationAmount(invoice.amount_irr) + '</td><td>' + (invoice.is_finalized ? 'نهایی‌شده' : 'قدیمی · نهایی‌نشده') + '</td><td><div class="fm-invoice-actions"><a class="btn fm-invoice-download" href="' + esc(buildUrl('food-menu/invoice-file', { id: invoice.id })) + '" target="_blank" rel="noopener">دریافت فاکتور</a>' + (canInvoiceEdit ? ' <button type="button" class="btn fm-invoice-edit" data-fm-action="invoice-edit" data-id="' + Number(invoice.id) + '">ویرایش</button>' : '') + (canInvoiceDelete ? ' <button type="button" class="btn fm-invoice-delete" data-fm-action="invoice-delete" data-id="' + Number(invoice.id) + '">حذف</button>' : '') + '</div></td></tr>';
      }).join('') + '</tbody></table></div>' : '<div class="fm-empty">هیچ فاکتوری ثبت نشده است.</div>';
    var loading = state.reconciliationLoading ? '<div class="fm-spinner">در حال دریافت گزارش تطبیق…</div>' : '';
    var errors = !state.reconciliationLoaded && !state.reconciliationLoading ? '<div class="fm-empty">برای دریافت گزارش، بازهٔ تاریخ و ماه را انتخاب کنید.</div>' : '';
    var invoiceTab = state.reconciliationTab === 'invoice';
    var tabs = '<div class="fm-reconciliation-tabs" role="tablist" aria-label="بخش‌های تطبیق خرید و توزیع">'
      + '<button type="button" role="tab" aria-selected="' + (!invoiceTab) + '" class="fm-reconciliation-tab' + (!invoiceTab ? ' active' : '') + '" data-fm-action="reconciliation-tab" data-tab="daily">تطبیق روزانه</button>'
      + '<button type="button" role="tab" aria-selected="' + invoiceTab + '" class="fm-reconciliation-tab' + (invoiceTab ? ' active' : '') + '" data-fm-action="reconciliation-tab" data-tab="invoice">مبلغ و فاکتور</button></div>';
    var dailyFilter = !invoiceTab ? '<form id="fm-reconciliation-filter" class="fm-order-date"><label class="fm-field">از تاریخ شمسی<input type="text" name="from" data-jalali inputmode="numeric" placeholder="۱۴۰۵/۰۷/۰۱" value="' + esc(faDigits(from)) + '" required></label><label class="fm-field">تا تاریخ شمسی<input type="text" name="to" data-jalali inputmode="numeric" placeholder="۱۴۰۵/۰۷/۳۰" value="' + esc(faDigits(to)) + '" required></label><label class="fm-field">وعده<select name="meal_type"><option value="all"' + (state.reconciliationMealType === 'all' ? ' selected' : '') + '>همه</option><option value="lunch"' + (state.reconciliationMealType === 'lunch' ? ' selected' : '') + '>ناهار</option><option value="dinner"' + (state.reconciliationMealType === 'dinner' ? ' selected' : '') + '>شام</option></select></label><button class="btn primary" type="submit">نمایش گزارش</button></form>' : '';
    var invoiceFilter = invoiceTab ? '<form id="fm-reconciliation-invoice-filter" class="fm-order-date"><label class="fm-field">ماه فاکتور (شمسی)<input type="text" name="month" data-jalali-month inputmode="numeric" placeholder="۱۴۰۵/۰۷" value="' + esc(faDigits(month)) + '" required></label><button class="btn primary" type="submit">نمایش مبلغ و فاکتور</button></form>' : '';
    var dailyContent = '<section class="fm-section-gap"><h3>تطبیق روزانه</h3>' + dailyTable + '</section>' + dailyForm + renderGuestActualModal() + renderLeftoverModal();
    var invoiceContent = '<section class="fm-section-gap"><h3>خلاصهٔ مبلغ و فاکتور ماه ' + esc(faDigits(month)) + '</h3>' + invoiceSummary + invoiceForm + '<div class="fm-alert">«پرس فاکتور ماهانه» و «جمع تحویل روزانه» دو عدد مستقل‌اند؛ فقط اختلافشان گزارش می‌شود و هرگز با هم جمع نمی‌شوند.</div>' + monthlyPriceTable + '</section><section class="fm-section-gap"><h3>فاکتورهای ثبت‌شدهٔ ماه‌های قبل و ماه جاری</h3>' + invoiceTable + '</section>';
    return '<section class="fm-card fm-reconciliation-report"><div class="fm-toolbar"><div><h3>تطبیق سفارش، خرید و توزیع غذا</h3><span class="fm-small">تقاضای کل = سفارش فعال پرسنل + درخواست فعال مهمان (نفرات)؛ لغوشده‌ها جدا هستند و وارد این جمع نمی‌شوند. کسری/اضافهٔ سفارش روی همین تقاضای کل است.</span></div><button class="btn secondary" type="button" data-fm-action="reconciliation-export"' + (!state.reconciliationLoaded || state.reconciliationLoading ? ' disabled' : '') + '>خروجی Excel</button></div>'
      + tabs + dailyFilter + invoiceFilter + loading + errors + (state.reconciliationLoaded ? (invoiceTab ? invoiceContent : dailyContent) : '') + renderInvoicePriceModal() + '</section>';
  }

  function renderInvoicePriceModal() {
    var m=state.invoicePriceModal; if(!m) return '';
    var rows=(m.foods||[]).map(function(food){
      var prior=m.values[food.food_id]; var value=prior!==undefined?prior:(food.price_irr==null?'':formatInvoiceAmount(food.price_irr));
      var status=food.price_status==='final'?'قیمت قطعی همین ماه':(food.price_status==='draft'?'قیمت ثبت‌شدهٔ غیرقطعی':(food.price_status==='estimated'?'پیش‌فرض موقت از ماه قبل':'بدون سابقهٔ قیمت؛ ورود الزامی'));
      var hasMenu = Array.isArray(food.menu_dates) && food.menu_dates.length;
      var dates = (hasMenu ? food.menu_dates : (food.order_dates || [])).map(function(date){return faDigits(String(date).slice(5).replace('-', '/'));}).join(' - ');
      var dateMarkup = dates ? '<span class="fm-price-dates"><span>'+(hasMenu?'روزهای منو:':'روزهای سفارش:')+'</span> <bdi dir="ltr">'+esc(dates)+'</bdi></span>' : '';
      return '<div class="fm-price-row"><div class="fm-price-food"><strong class="fm-price-food-name">'+esc(food.food_name)+'</strong>'+dateMarkup+'</div><input class="fm-price-input" type="text" inputmode="numeric" size="22" name="price_'+Number(food.food_id)+'" value="'+esc(value)+'" aria-label="قیمت ریالی '+esc(food.food_name)+'" required><span class="fm-price-currency">ریال</span><small class="fm-price-state">'+esc(status)+(food.price_status==='estimated'?' · تا نهایی‌شدن فاکتور برآوردی است':'')+'</small></div>';
    }).join('');
    return '<div class="fm-leftover-backdrop" popover="manual" data-fm-action="invoice-price-backdrop"><section class="fm-leftover-modal fm-price-modal" role="dialog" aria-modal="true" aria-labelledby="fm-price-title"><header><h3 id="fm-price-title">قیمت قطعی غذاهای ماه '+esc(faDigits(m.monthLabel))+'</h3><p>هر غذا یک نرخ دارد و برای ناهار و شام یکسان است. مبالغ به ریال‌اند؛ قیمت‌های ماه قبل فقط تا نهایی‌شدن این فاکتور برآوردی هستند.</p></header><form id="fm-invoice-prices-form" class="fm-leftover-modal-body"><div class="fm-reconciliation-form">'+(m.error ? '<p class="fm-alert" role="alert">'+esc(m.error)+'</p>' : '')+(rows||'<p class="fm-empty">برای این ماه غذای دارای سفارش فعال پرسنل وجود ندارد.</p>')+'</div><footer><button type="button" class="btn secondary" data-fm-action="invoice-price-cancel"' +(state.invoiceUploading ? ' disabled' : '')+'>بازگشت</button><button type="submit" class="btn primary"' +(state.invoiceUploading ? ' disabled' : '')+'>' +(state.invoiceEditId ? 'ذخیرهٔ ویرایش و قیمت‌ها' : 'نهایی‌کردن فاکتور و قیمت‌ها')+'</button></footer></form></section></div>';
  }

  function renderGuestActualModal() {
    var m = state.guestActualModal;
    if (!m) return '';
    var dateJalali = faDigits(jalaliFromIso(m.food_date) || m.food_date || '—');
    var mealLabel = m.meal_type === 'dinner' ? 'شام' : 'ناهار';
    var printed = Number(m.printed || 0);
    var hasNoneRow = (m.sections || []).some(function (s) { return String(s.unit_type || '') === 'none' || Number(s.id) === 0; });
    var rows = (m.sections || []).map(function (section) {
      var requested = Number(section.requested || 0);
      var actual = section.actual === null || section.actual === undefined ? '' : Number(section.actual);
      var isNone = String(section.unit_type || '') === 'none' || Number(section.id) === 0;
      // C7: ردیف «بدون جایگاه» دادهٔ تاریخیِ بدون انتساب چارت است و هرگز بازنویسی نمی‌شود؛ پس سبک هشدار جدا دارد.
      var noneMark = isNone ? '<span class="fm-ga-none-mark" role="img" aria-label="هشدار نادقتی چارت" title="این ردیف مربوط به درخواست‌های تاریخیِ بدون بخش در چارت است؛ چارت فعلی انتسابی برایشان ندارد و هرگز بازنویسی نمی‌شود.">⚠</span> ' : '';
      return '<div class="fm-ga-row' + (isNone ? ' fm-ga-row-none' : '') + '">'
        + '<span class="fm-ga-name">' + noneMark + esc(section.name || '—') + '</span>'
        + '<span class="fm-ga-requested">' + (requested > 0 ? faDigits(requested) : '—') + '</span>'
        + '<input type="number" class="fm-ga-input" data-guest-actual-input="' + esc(String(section.id)) + '" min="0" step="1" inputmode="numeric" value="' + esc(actual === '' ? '' : String(actual)) + '" placeholder="۰" aria-label="واقعیِ ' + esc(section.name || '') + '">'
        + '</div>';
    }).join('');
    return '<div class="fm-leftover-backdrop" popover="manual" data-fm-action="guest-actual-backdrop">'
      + '<section class="fm-leftover-modal fm-ga-modal" role="dialog" aria-modal="true" aria-labelledby="fm-ga-title">'
      + '<header><h3 id="fm-ga-title">انتساب مهمان به بخش‌های سازمانی</h3><p>فیش‌های مهمان چاپ‌شدهٔ امروز: <b>' + faDigits(printed) + '</b> · ' + esc(dateJalali) + ' · ' + esc(mealLabel) + '</p></header>'
      + '<div class="fm-leftover-modal-body" id="fm-guest-actual-form">'
      + '<p class="fm-leftover-hint">برای هر بخش، تعداد <b>واقعیِ</b> مهمانان آن را وارد کنید. مجموع باید <b>دقیقاً برابر</b> «' + faDigits(printed) + '» فیش چاپ‌شده باشد — نه بیشتر، نه کمتر. ستون «درخواست‌شده» فقط خواندنی است و از چارت فعلی خوانده می‌شود؛ ردیف «بدون جایگاه» فقط برای درخواست‌های تاریخیِ بدون بخش نمایش داده می‌شود.</p>'
      + '<div class="fm-ga-head"><span>معاونت / بخش</span><span>درخواست‌شده</span><span>واقعی</span></div>'
      + rows
      + (hasNoneRow ? '<div class="fm-ga-none-note">⚠ ردیف «بدون جایگاه» ناشی از داده‌های تاریخیِ بدون انتساب چارت است؛ چارت فعلی نمی‌تواند آن‌ها را به هیچ بخشی وصل کند و این انتساب هرگز بازنویسی نمی‌شود. برای تقسیم این مهمان‌ها بین بخش‌ها از مدیریت تصمیم بگیرید.</div>' : '')
      + '<div class="fm-ga-sum">مجموع واقعی: <b><span id="fm-ga-sum">۰</span></b> از <b>' + faDigits(printed) + '</b></div>'
      + '<div class="fm-leftover-error" id="fm-ga-error" role="alert"></div>'
      + '</div>'
      + '<footer><button type="button" class="btn secondary" data-fm-action="guest-actual-cancel">انصراف</button><button type="button" class="btn primary" data-fm-action="guest-actual-confirm">ثبت و ادامه</button></footer>'
      + '</section></div>';
  }

  function guestActualInlineError(message) {
    var box = root && root.querySelector('#fm-ga-error');
    if (box) { box.textContent = message; box.classList.add('show'); }
    else { state.error = message; }
  }

  function guestActualSumFromDom() {
    var form = root && root.querySelector('#fm-guest-actual-form');
    var inputs = form ? form.querySelectorAll('[data-guest-actual-input]') : [];
    var sum = 0;
    for (var i = 0; i < inputs.length; i++) {
      var raw = asciiDigits(String(inputs[i].value || '').trim());
      var value = raw === '' ? 0 : Number(raw);
      if (isFinite(value) && value > 0) sum += value;
    }
    return sum;
  }

  function guestActualLiveSumListener(event) {
    var target = event.target;
    if (!target || !target.matches || !target.matches('[data-guest-actual-input]')) return;
    var sumEl = root && root.querySelector('#fm-ga-sum');
    if (sumEl) sumEl.textContent = faDigits(guestActualSumFromDom());
    var box = root && root.querySelector('#fm-ga-error');
    if (box) { box.textContent = ''; box.classList.remove('show'); }
  }

  async function proceedToLeftover(body, foodDate, meal, portionQuantity) {
    var fresh = null;
    try {
      fresh = await request('food-menu/reconciliation-remainder', { date: foodDate, meal_type: meal });
    } catch (freshError) {
      state.guestActualModal = null;
      state.error = 'شمارش تازهٔ باقیمانده از سرور دریافت نشد؛ بستن روز امکان‌پذیر نیست. دوباره تلاش کنید.';
      render();
      return;
    }
    if (fresh && fresh.month_finalized) {
      state.guestActualModal = null;
      state.error = 'این روز بسته شده است؛ هرگونه تغییر در روز/وعدهٔ بسته‌شده مسدود است.';
      render();
      return;
    }
    var servedTotal = Number((fresh && fresh.served_total) || 0);
    var remaining = Number(portionQuantity) - servedTotal;
    if (isFinite(remaining) && remaining >= 1) {
      state.leftoverModal = { food_date: foodDate, meal_type: meal, remaining: remaining, body: body, people: [], peopleLoading: false, peopleLoaded: false, staffEnabled: false, selectedEmployees: {}, peopleQuery: '' };
      render();
      return;
    }
    await postReconciliation(body);
  }

  async function confirmGuestActualModal() {
    var m = state.guestActualModal;
    if (!m || state.reconciliationSaving) return;
    var form = root && root.querySelector('#fm-guest-actual-form');
    var inputs = form ? form.querySelectorAll('[data-guest-actual-input]') : [];
    var actuals = [];
    var sum = 0;
    for (var i = 0; i < inputs.length; i++) {
      var raw = String(inputs[i].value || '').trim();
      var id = Number(inputs[i].getAttribute('data-guest-actual-input') || 0);
      var value = raw === '' ? 0 : Number(asciiDigits(raw));
      if (!isFinite(value) || value < 0 || Math.floor(value) !== value) {
        guestActualInlineError('تعداد واقعی هر بخش باید عددی صحیح و نامنفی باشد.');
        return;
      }
      actuals.push({ root_unit_id: id, actual_count: value });
      sum += value;
    }
    if (sum !== Number(m.printed || 0)) {
      guestActualInlineError('مجموع واقعی‌ها (' + faDigits(sum) + ' پرس) باید دقیقاً برابر فیش‌های مهمان چاپ‌شده (' + faDigits(Number(m.printed || 0)) + ' پرس) باشد.');
      return;
    }
    state.reconciliationSaving = true;
    try {
      await request('food-menu/guest-actuals', null, { method: 'POST', body: JSON.stringify({ food_date: m.food_date, meal_type: m.meal_type, actuals: actuals }) });
    } catch (gaError) {
      state.reconciliationSaving = false;
      guestActualInlineError((gaError && gaError.message) ? gaError.message : 'ثبت انتساب مهمان انجام نشد؛ دوباره تلاش کنید.');
      return;
    }
    state.reconciliationSaving = false;
    var body = m.body;
    var foodDate = m.food_date;
    var meal = m.meal_type;
    var portionQuantity = String(body.portion_quantity || '');
    state.guestActualModal = null;
    await proceedToLeftover(body, foodDate, meal, portionQuantity);
  }

  function leftoverSelectedTotal(selected) {
    return Object.keys(selected||{}).reduce(function(sum,id){var q=Number(asciiDigits(selected[id]));return sum+(Number.isFinite(q)&&q>0?q:0);},0);
  }

  function renderLeftoverModal() {
    var m=state.leftoverModal; if(!m)return '';
    var remaining=Math.max(0,Number(m.remaining||0));
    var dateJalali=faDigits(jalaliFromIso(m.food_date)||m.food_date||'—');
    var mealLabel=m.meal_type==='dinner'?'شام':'ناهار';
    var selected=m.selectedEmployees||{}; var staffEnabled=!!m.staffEnabled; var otherCounts=m.otherCounts||{};
    function row(key,title){var saved=otherCounts[key]||{};return '<div class="fm-leftover-row"><label class="fm-leftover-check"><input type="checkbox" name="opt_'+key+'" data-leftover-opt="'+key+'"'+(saved.checked?' checked':'')+'><b>'+esc(title)+'</b></label><input type="number" class="fm-leftover-count" data-leftover-count="'+key+'" min="1" step="1" inputmode="numeric" placeholder="تعداد" value="'+esc(saved.value||'')+'"'+(saved.checked?'':' disabled')+'></div>';}
    var peopleContent='';
    if(staffEnabled){
      if(m.peopleLoading) peopleContent='<div class="fm-small">در حال دریافت فهرست پرسنل…</div>';
      else if(m.peopleLoaded&&m.people&&m.people.length) peopleContent=m.people.map(function(person){var id=Number(person.id),checked=Object.prototype.hasOwnProperty.call(selected,String(id)),employeeNumber=String(person.employee_number||'').trim(),personLabel=String(person.name||'').trim()||('کاربر '+id),identityLabel=employeeNumber?'کد پرسنلی '+faDigits(employeeNumber):'شناسه حساب '+faDigits(id);return '<div class="fm-leftover-person" data-leftover-person-row><label><input type="checkbox" data-leftover-person-id="'+id+'"'+(checked?' checked':'')+'><span class="fm-leftover-person-label">'+esc(personLabel)+' <small>· '+esc(identityLabel)+'</small></span></label><input type="number" min="1" step="1" inputmode="numeric" value="'+esc(checked?asciiDigits(selected[String(id)]):'1')+'" data-leftover-person-qty="'+id+'"'+(checked?'':' disabled')+'></div>';}).join('');
      else peopleContent='<div class="fm-empty">فهرست پرسنل در دسترس نیست.</div>';
    }
    return '<div class="fm-leftover-backdrop" popover="manual" data-fm-action="leftover-backdrop"><section class="fm-leftover-modal" role="dialog" aria-modal="true" aria-labelledby="fm-leftover-title"><header><h3 id="fm-leftover-title">تعیین تکلیف غذای باقیمانده</h3><p>مانده: <b>'+faDigits(remaining)+'</b> پرس · '+esc(dateJalali)+' · '+esc(mealLabel)+'</p></header><div class="fm-leftover-modal-body" id="fm-leftover-form"><p class="fm-leftover-hint">مجموع تعدادهای تخصیص‌یافته باید دقیقاً برابر مانده باشد.</p><div class="fm-leftover-row fm-leftover-staff"><label class="fm-leftover-check"><input type="checkbox" name="opt_staff" data-leftover-opt="staff"'+(staffEnabled?' checked':'')+'><b>توزیع بین پرسنل</b></label><strong>تعداد انتخاب‌شده: <span data-leftover-staff-total>'+faDigits(leftoverSelectedTotal(selected))+'</span></strong></div><div class="fm-leftover-people"'+(staffEnabled?'':' hidden')+'><label class="fm-field">جستجوی پرسنل<input type="search" data-leftover-people-search placeholder="نام یا کد پرسنلی" autocomplete="off" value="'+esc(m.peopleQuery||'')+'"></label><div class="fm-leftover-people-list">'+peopleContent+'</div></div>'+row('waste','دورریز (ضایعات)')+row('keep','نگه‌داری برای وعدهٔ بعد')+row('other','سایر')+'<label class="fm-leftover-note">یادداشت سایر (اختیاری)<textarea name="leftover_other_note" rows="2" maxlength="500">'+esc(m.otherNote||'')+'</textarea></label><div class="fm-leftover-error" id="fm-leftover-error" role="alert"></div></div><footer><button type="button" class="btn secondary" data-fm-action="leftover-cancel">انصراف</button><button type="button" class="btn primary" data-fm-action="leftover-confirm">ثبت نهایی</button></footer></section></div>';
  }

  function leftoverLiveInput(event) {
    var target=event.target;if(!target||!target.matches)return;
    var m=state.leftoverModal;if(!m)return;
    if(target.matches('[data-leftover-person-qty]')){var id=String(target.getAttribute('data-leftover-person-qty'));if(m.selectedEmployees&&Object.prototype.hasOwnProperty.call(m.selectedEmployees,id))m.selectedEmployees[id]=String(asciiDigits(target.value||''));var total=root.querySelector('[data-leftover-staff-total]');if(total)total.textContent=faDigits(leftoverSelectedTotal(m.selectedEmployees));}
    if(target.matches('[data-leftover-count]')){m.otherCounts=m.otherCounts||{};var key=target.getAttribute('data-leftover-count');m.otherCounts[key]=m.otherCounts[key]||{};m.otherCounts[key].value=String(target.value||'');}
    if(target.matches('[data-leftover-people-search]')){m.peopleQuery=String(target.value||'');var q=m.peopleQuery.toLocaleLowerCase().trim();root.querySelectorAll('[data-leftover-person-row]').forEach(function(row){row.hidden=!!q&&row.textContent.toLocaleLowerCase().indexOf(q)<0;});}
  }

  function leftoverInlineError(message) {
    var box = root && root.querySelector('#fm-leftover-error');
    if (box) { box.textContent = message; box.classList.add('show'); }
    else { state.error = message; }
  }

  function loadLeftoverPeople() {
    var m=state.leftoverModal;if(!m||m.peopleLoading||m.peopleLoaded)return;
    m.peopleLoading=true;render();
    request('food-menu/reconciliation-employees',{}).then(function(result){if(state.leftoverModal!==m)return;m.people=result.items||[];m.peopleLoaded=true;m.peopleLoading=false;render();}).catch(function(){if(state.leftoverModal!==m)return;m.people=[];m.peopleLoaded=true;m.peopleLoading=false;render();});
  }

  function saveLeftoverDraftFromDom(form) {
    var m=state.leftoverModal;if(!m||!form)return [];
    m.selectedEmployees={};
    form.querySelectorAll('[data-leftover-person-id]:checked').forEach(function(check){var id=String(check.getAttribute('data-leftover-person-id'));var qty=form.querySelector('[data-leftover-person-qty="'+id+'"]');m.selectedEmployees[id]=String(asciiDigits(qty&&qty.value||'1'));});
    var note=form.querySelector('[name="leftover_other_note"]');m.otherNote=String(note&&note.value||'');
    m.otherCounts={};['waste','keep','other'].forEach(function(key){var opt=form.querySelector('[data-leftover-opt="'+key+'"]'),count=form.querySelector('[data-leftover-count="'+key+'"]');m.otherCounts[key]={checked:!!(opt&&opt.checked),value:String(count&&count.value||'')};});
    return Object.keys(m.selectedEmployees).map(function(id){return {employee_id:Number(id),quantity:Number(asciiDigits(m.selectedEmployees[id]))};});
  }

  async function confirmLeftoverModal() {
    var m = state.leftoverModal;
    if (!m || state.reconciliationSaving) return;
    var fresh = null;
    try {
      fresh = await request('food-menu/reconciliation-remainder', { date: m.food_date, meal_type: m.meal_type });
    } catch (freshError) {
      var box = root && root.querySelector('#fm-leftover-error');
      if (box) { box.textContent = 'شمارش تازهٔ باقیمانده از سرور دریافت نشد؛ بستن روز امکان‌پذیر نیست.'; box.classList.add('show'); }
      else { state.error = 'شمارش تازهٔ باقیمانده از سرور دریافت نشد.'; }
      return;
    }
    if (fresh && fresh.month_finalized) {
      state.leftoverModal = null;
      state.error = 'این روز بسته شده است؛ هرگونه تغییر در روز/وعدهٔ بسته‌شده مسدود است.';
      render();
      return;
    }
    var servedNow = Number((fresh && fresh.served_total) || 0);
    var portionNow = Number((m.body && m.body.portion_quantity));
    var liveRemaining = isFinite(portionNow) ? portionNow - servedNow : (fresh && fresh.remaining_quantity !== null && fresh.remaining_quantity !== undefined ? Number(fresh.remaining_quantity) : NaN);
    if (!isFinite(liveRemaining)) {
      var box2 = root && root.querySelector('#fm-leftover-error');
      if (box2) { box2.textContent = 'شمارش باقیمانده از سرور در دسترس نیست؛ بستن روز امکان‌پذیر نیست.'; box2.classList.add('show'); }
      return;
    }
    if (Math.round(liveRemaining) !== Math.round(Number(m.remaining || 0))) {
      saveLeftoverDraftFromDom(root && root.querySelector('#fm-leftover-form'));
      m.remaining = liveRemaining;
      render();
      var box3 = root && root.querySelector('#fm-leftover-error');
      var msg = 'شمارش تغییر کرد؛ باقیماندهٔ تازه: ' + faDigits(liveRemaining) + ' پرس. لطفاً دوباره بررسی و تأیید کنید.';
      if (box3) { box3.textContent = msg; box3.classList.add('show'); }
      else { state.error = msg; }
      return;
    }
    var form = root && root.querySelector('#fm-leftover-form');
    if (!form) { leftoverInlineError('فرم تعیین تکلیف پیدا نشد؛ روز را دوباره بارگذاری کنید.'); return; }
    var allocationsDraft=saveLeftoverDraftFromDom(form);
    m.staffEnabled=!!(form.querySelector('[data-leftover-opt="staff"]')&&form.querySelector('[data-leftover-opt="staff"]').checked);
    var remaining = Math.max(0, Number(m.remaining || 0));
    var labels = { staff: 'توزیع بین پرسنل همین شرکت', waste: 'دورریز (ضایعات)', keep: 'نگه‌داری برای وعدهٔ بعد', other: 'سایر' };
    var counts = { staff: 0, waste: 0, keep: 0, other: 0 };
    var sum = 0;
    for (var key in labels) {
      var box = form.querySelector('[data-leftover-opt="' + key + '"]');
      if (!box || !box.checked) continue;
      if (key === 'staff') {
        var selectedTotal=leftoverSelectedTotal(m.selectedEmployees);
        var invalidStaff=Object.keys(m.selectedEmployees||{}).some(function(id){var v=Number(asciiDigits(m.selectedEmployees[id]));return !Number.isInteger(v)||v<1;});
        if(invalidStaff){leftoverInlineError('تعداد هر پرسنل باید عدد صحیح و حداقل ۱ باشد.');return;}
        if(selectedTotal<1){leftoverInlineError('برای توزیع بین پرسنل، دست‌کم یک نفر را انتخاب کنید.');return;}
        counts.staff=selectedTotal; sum+=selectedTotal; continue;
      }
      var input = form.querySelector('[data-leftover-count="' + key + '"]');
      var raw = asciiDigits(input && input.value ? input.value : '').replace(/[,٬، ]/g, '').trim();
      if (raw === '' || !/^\d+$/.test(raw) || Number(raw) < 1) { leftoverInlineError('برای «' + labels[key] + '» تعداد معتبر (حداقل ۱) وارد کنید.'); return; }
      counts[key] = Number(raw); sum += counts[key];
    }
    if (sum === 0) { leftoverInlineError('حداقل یک گزینه را تیک بزنید و تعداد را وارد کنید.'); return; }
    if (sum !== remaining) { leftoverInlineError('مجموع تعیین تکلیف (' + faDigits(sum) + ' پرس) باید دقیقاً برابر با ماندهٔ امروز (' + faDigits(remaining) + ' پرس) باشد.'); return; }
    var allocations=allocationsDraft; var allocationTotal=leftoverSelectedTotal(m.selectedEmployees);
    if(counts.staff>0 && allocationTotal!==counts.staff){leftoverInlineError('مجموع تعداد افراد انتخاب‌شده ('+faDigits(allocationTotal)+') باید برابر مقدار توزیع بین پرسنل باشد.');return;}
    if(counts.staff===0 && allocationTotal>0){leftoverInlineError('برای تخصیص پرسنل، گزینهٔ توزیع بین پرسنل را انتخاب کنید.');return;}
    var otherNote = String((form.querySelector('[name="leftover_other_note"]') || {}).value || '').trim();
    var merged = {
      food_date: m.body.food_date, meal_type: m.body.meal_type, action: m.body.action,
      portion_quantity: m.body.portion_quantity,
      note: m.body.note, edit_reason: m.body.edit_reason,
      leftover_staff_quantity: counts.staff, leftover_waste_quantity: counts.waste,
      leftover_keep_quantity: counts.keep, leftover_other_quantity: counts.other,
      leftover_other_note: otherNote,
      leftover_allocations: allocations,
    };
    var confirmButton = root.querySelector('[data-fm-action="leftover-confirm"]');
    if (confirmButton) { confirmButton.disabled = true; confirmButton.textContent = 'در حال ثبت…'; }
    state.reconciliationSaving = true;
    submitReconciliationBody(merged, form.querySelector('#fm-leftover-error')).finally(function () {
      state.reconciliationSaving = false;
      if (state.leftoverModal && confirmButton && confirmButton.isConnected) {
        confirmButton.disabled = false;
        confirmButton.textContent = 'ثبت نهایی';
      }
    });
  }

  async function submitReconciliationBody(body, inlineErrorEl) {
    try {
      var result = await request('food-menu/reconciliation-save', null, { method: 'POST', body: JSON.stringify(body) });
      state.notice = result.message || 'تطبیق روز ثبت شد.';
      state.leftoverModal = null;
      await loadReconciliation(state.reconciliationFrom, state.reconciliationTo, state.reconciliationMealType, state.reconciliationMonth);
      return true;
    } catch (error) {
      var message = (error && error.message) || 'ثبت تطبیق روز انجام نشد.';
      if (inlineErrorEl) { inlineErrorEl.textContent = message; inlineErrorEl.classList.add('show'); } else { state.error = message; }
      safeReportRender();
      return false;
    }
  }

  async function postReconciliation(body) {
    state.reconciliationSaving = true;
    state.error = ''; state.notice = '';
    render();
    await submitReconciliationBody(body, null);
    state.reconciliationSaving = false;
    safeReportRender();
  }

  async function loadReconciliation(fromValue, toValue, mealValue, monthValue) {
    if (!canReports) return;
    var from = normalizeIsoDate(fromValue || state.reconciliationFrom);
    var to = normalizeIsoDate(toValue || state.reconciliationTo || from);
    var meal = String(mealValue || state.reconciliationMealType || 'all');
    var month = normalizeJalaliMonth(monthValue || state.reconciliationMonth);
    if ((fromValue || state.reconciliationFrom) && !from) { state.error = 'تاریخ شروع گزارش را بررسی کنید.'; safeReportRender(); return; }
    if ((toValue || state.reconciliationTo) && !to) { state.error = 'تاریخ پایان گزارش را بررسی کنید.'; safeReportRender(); return; }
    if (from && to && from > to) { state.error = 'تاریخ پایان باید برابر یا پس از شروع باشد.'; safeReportRender(); return; }
    if ((monthValue || state.reconciliationMonth) && !month) { state.error = 'ماه شمسی را به‌شکل سال/ماه وارد کنید.'; safeReportRender(); return; }
    if (!['all', 'lunch', 'dinner'].includes(meal)) meal = 'all';
    var params = { meal_type: meal };
    if (from) params.from = from;
    if (to) params.to = to;
    if (month) params.month = month;
    var requestId = ++state.reconciliationRequestId;
    state.reconciliationLoading = true;
    if (!state.reconciliationLoaded) render();
    try {
      var result = await request('food-menu/reconciliation', params);
      if (requestId !== state.reconciliationRequestId) return;
      state.reconciliation = result;
      state.reconciliationFrom = result.from || from || '';
      state.reconciliationTo = result.to || to || state.reconciliationFrom;
      state.reconciliationMonth = result.month || month || '';
      state.reconciliationMealType = result.meal_type || meal;
      if (!state.reconciliationForm.food_date) state.reconciliationForm.food_date = state.reconciliationFrom;
      state.reconciliationLoaded = true;
      state.error = '';
    } catch (error) {
      if (requestId !== state.reconciliationRequestId) return;
      state.reconciliationLoaded = false;
      state.error = error.message || 'گزارش تطبیق بارگذاری نشد.';
    } finally {
      if (requestId === state.reconciliationRequestId) {
        state.reconciliationLoading = false;
        safeReportRender();
      }
    }
  }

  function downloadReconciliation() {
    if (!canReports || !state.reconciliationLoaded) return;
    var params = { from: state.reconciliationFrom, to: state.reconciliationTo, meal_type: state.reconciliationMealType || 'all', month: state.reconciliationMonth || '' };
    global.location.href = buildUrl('food-menu/reconciliation-export', params);
  }

  function selectReconciliationRow(date, mealType) {
    var item = ((state.reconciliation && state.reconciliation.items) || []).find(function (row) {
      return String(row.date) === String(date) && String(row.meal_type) === String(mealType);
    });
    state.reconciliationForm = {
      food_date: String(date || ''),
      meal_type: mealType === 'dinner' ? 'dinner' : 'lunch',
      portion_quantity: item ? String(item.received_quantity != null ? item.received_quantity : (item.supplier_order_quantity != null ? item.supplier_order_quantity : '')) : '',
      note: item ? String(item.note || '') : '',
      edit_reason: '',
    };
    state.error = '';
    state.notice = '';
    render();
    var editor = root && root.querySelector('.fm-reconciliation-editor');
    if (editor && editor.scrollIntoView) editor.scrollIntoView({ behavior: 'smooth', block: 'center' });
  }

  async function saveReconciliationForm(form, action) {
    if (!canMenuEdit || state.reconciliationSaving) return;
    var values = new FormData(form);
    var rawDate = String(values.get('food_date') || '');
    var foodDate = normalizeIsoDate(rawDate);
    var meal = String(values.get('meal_type') || 'lunch') === 'dinner' ? 'dinner' : 'lunch';
    var portionQuantity = asciiDigits(values.get('portion_quantity') || '').trim();
    state.reconciliationForm = {
      food_date: foodDate || rawDate, meal_type: meal, portion_quantity: portionQuantity,
      note: String(values.get('note') || ''), edit_reason: String(values.get('edit_reason') || ''),
    };
    if (!foodDate) { state.error = 'تاریخ غذا را به‌درستی انتخاب کنید.'; render(); return; }
    if (action === 'order' && portionQuantity === '') { state.error = 'تعداد پرس سفارش/تحویل واقعی پیمانکار را وارد کنید.'; render(); return; }
    if (action === 'close' && portionQuantity === '') {
      state.error = 'برای بستن روز، «پرس سفارش/تحویل واقعی» را وارد کنید؛ در صورت صفر بودن، عدد ۰ بنویسید.'; render(); return;
    }
    state.reconciliationForm.food_date = foodDate;
    var body = {
      food_date: foodDate, meal_type: meal, action: action,
      portion_quantity: portionQuantity,
      note: state.reconciliationForm.note, edit_reason: state.reconciliationForm.edit_reason,
    };
    state.error = ''; state.notice = '';
    if (action === 'close') {
      var guestsReport = null;
      try {
        guestsReport = await request('food-menu/guest-actuals', { date: foodDate, meal_type: meal });
      } catch (gaError) {
        state.error = 'انتساب مهمان از سرور دریافت نشد؛ بستن روز امکان‌پذیر نیست. دوباره تلاش کنید.';
        render();
        return;
      }
      if (guestsReport && guestsReport.month_finalized) {
        state.error = 'این روز بسته شده است؛ هرگونه تغییر در روز/وعدهٔ بسته‌شده مسدود است.';
        render();
        return;
      }
      if (guestsReport && Number(guestsReport.printed || 0) > 0) {
        state.guestActualModal = {
          food_date: foodDate,
          meal_type: meal,
          printed: Number(guestsReport.printed || 0),
          sections: guestsReport.sections || [],
          body: body,
        };
        render();
        return;
      }
      await proceedToLeftover(body, foodDate, meal, portionQuantity);
      return;
    }
    await postReconciliation(body);
  }

  function formatInvoiceAmount(value) {
    var digits = asciiDigits(value).replace(/[٬, ]/g, '');
    return /^\d+$/.test(digits) ? faDigits(digits.replace(/\B(?=(\d{3})+(?!\d))/g, '٬')) : String(value == null ? '' : value);
  }

  function groupInvoiceInput(input) {
    var value = input.value;
    var pos = input.selectionStart;
    var tail = pos === null ? 0 : asciiDigits(value.slice(pos)).replace(/\D/g, '').length;
    var grouped = formatInvoiceAmount(value);
    if (value === grouped) return;
    input.value = grouped;
    var caret = grouped.length;
    while (caret > 0 && tail > 0) {
      if (/[۰-۹]/.test(grouped[--caret])) tail--;
    }
    if (pos !== null) input.setSelectionRange(caret, caret);
  }

  async function deleteReconciliationInvoice(id) {
    if (!canInvoiceDelete || state.invoiceUploading || !id) return;
    if (!global.confirm('فاکتور و قیمت‌های وابسته به آن حذف می‌شوند. حذف این فاکتور را تأیید می‌کنید؟')) return;
    state.invoiceUploading = true;
    state.error = ''; state.notice = '';
    try {
      var result = await request('food-menu/invoice-delete', null, {method:'POST',body:JSON.stringify({invoice_id:id})});
      if (state.invoiceEditId === id) {
        state.invoiceEditId = 0; state.invoiceDraft = {}; state.invoiceFile = null; state.invoicePending = null; state.invoicePriceModal = null;
      }
      state.notice = result.message;
      await loadReconciliation(state.reconciliationFrom,state.reconciliationTo,state.reconciliationMealType,state.reconciliationMonth);
    } catch (error) { state.error = error.message || 'حذف فاکتور انجام نشد.'; }
    finally { state.invoiceUploading = false; render(); }
  }

  function invoicePriceDigits(value) {
    var digits = asciiDigits(String(value || '')).trim();
    if (!/^(?:[0-9]+|[0-9]{1,3}(?:[٬, ][0-9]{3})+)$/.test(digits)) return '';
    return digits.replace(/[٬, ]/g, '').replace(/^0+/, '');
  }

  async function uploadReconciliationInvoice(form, priceList) {
    if (!(state.invoiceEditId ? canInvoiceEdit : canMenuEdit) || state.invoiceUploading) return;
    if (!priceList) {
      var initial = new FormData(form);
      var file = form.elements.file.files[0] || state.invoiceFile;
      var editId = state.invoiceEditId;
      var rawMonth = asciiDigits(initial.get('invoice_month')).trim();
      var legacyMonth = editId && /^(?:19[0-9]{2}|20[0-9]{2}|21[0-9]{2}|2200)-(?:0[1-9]|1[0-2])$/.test(rawMonth);
      var month = legacyMonth ? rawMonth : normalizeJalaliMonth(rawMonth);
      var date = normalizeIsoDate(initial.get('invoice_date'));
      var amount = invoicePriceDigits(initial.get('amount_irr'));
      state.invoiceDraft = Object.fromEntries(['invoice_month','invoice_date','supplier_name','invoice_number','portion_count','amount_irr'].map(function(key){return [key, String(initial.get(key)||'')];}));
      state.invoiceFile = file;
      if (!month || !date || (legacyMonth ? date.slice(0,7) : normalizeJalaliMonth((jalaliFromIso(date)||'').slice(0,7))) !== month || !amount || amount.length > 15 || !state.invoiceDraft.supplier_name.trim() || !state.invoiceDraft.invoice_number.trim()) {
        state.error = 'تاریخ فاکتور باید در ماه انتخابی باشد و مبلغ ریالی مثبت و اطلاعات فاکتور کامل باشند.'; render(); return;
      }
      state.invoiceUploading = true;
      state.error = ''; state.notice = '';
      render();
      try {
        var report = await request('food-menu/reconciliation', { month: month });
        if ((legacyMonth ? report.month : normalizeJalaliMonth(report.month)) !== month) throw new Error('فهرست غذاهای ماه انتخابی دریافت نشد.');
        if (!editId && (report.invoices || []).length) {
          throw new Error('برای این ماه فاکتور ثبت شده است؛ برای اصلاح، از گزینهٔ «ویرایش» در فهرست فاکتورها استفاده کنید.');
        }
        if (!file && !editId) throw new Error('فایل فاکتور را انتخاب کنید.');
        var values = state.invoicePending && state.invoicePending.month === month && state.invoicePending.editId === editId ? state.invoicePending.values : {};
        state.invoicePending = {month:month, editId:editId, form:Object.assign({},state.invoiceDraft,{invoice_month:month,invoice_date:date,amount_irr:amount}), file:file, values:values};
        state.invoicePriceModal = {monthLabel:month, foods:report.price_foods || [], values:values, error:''};
      } catch (error) {
        state.error = error.message || 'دریافت اطلاعات فاکتور ناموفق بود.';
      } finally { state.invoiceUploading = false; render(); }
      return;
    }
    var pending = state.invoicePending;
    if (!pending) return;
    var data = new FormData();
    Object.keys(pending.form).forEach(function(k){data.set(k,pending.form[k]);});
    if (pending.file) data.set('file',pending.file);
    if (pending.editId) data.set('invoice_id', String(pending.editId));
    data.set('prices_json', JSON.stringify(priceList));
    state.invoiceUploading = true;
    state.invoicePriceModal.error = '';
    render();
    try {
      var result = await request('food-menu/invoice-upload', null, {method:'POST',body:data});
      state.notice = result.message || 'فاکتور ماهانه ثبت شد.';
      state.invoiceDraft = {invoice_month:normalizeJalaliMonth(pending.month)||''};
      state.invoiceEditId = 0; state.invoiceFile = null;
      state.invoicePending = null; state.invoicePriceModal = null;
      await loadReconciliation(state.reconciliationFrom,state.reconciliationTo,state.reconciliationMealType,normalizeJalaliMonth(pending.month)||undefined);
    } catch (error) {
      if (state.invoicePriceModal) state.invoicePriceModal.error = error.message || 'ذخیرهٔ فاکتور انجام نشد.';
      else state.error = 'فاکتور ذخیره شد، اما تازه‌سازی گزارش انجام نشد.';
    } finally { state.invoiceUploading = false; render(); }
  }

  function bulkOperationTitle(operation) {
    return operation === 'order' ? 'ثبت یا تغییر سفارش' : operation === 'cancel' ? 'لغو سفارش' : 'تغییر سلف';
  }

  function bulkSelectedPeople() {
    var selected = new Set((state.bulk.selectedIds || []).map(Number));
    return (state.bulk.people || []).filter(function (person) { return selected.has(Number(person.id)); });
  }

  function bulkTargetValue() {
    return String(state.bulk.target || '');
  }

  function bulkCanSelect(person) {
    var bulk = state.bulk;
    if (!canMenuEdit || !bulk.snapshot) return false;
    var pastWindowAllowed = Boolean(bulk.snapshot.is_past && bulk.snapshot.late_order_window_open && ['order', 'cancel'].includes(bulk.operation));
    if (bulk.snapshot.is_past && !pastWindowAllowed) return false;
    if (bulk.operation === 'order') return Boolean(bulk.snapshot.has_calendar && (bulk.items || []).length && Number(bulk.target || 0) > 0);
    if (bulk.operation === 'cancel') return Boolean(person.order && person.order.status === 'active');
    var group = (bulk.groups || []).filter(function (item) { return Number(item.id) === Number(bulk.target || 0); })[0];
    if (!group || group.locked || (person.visit && person.visit.locked)) return false;
    var targetId = Number(group.id);
    var homeId = Number((person.home_group && person.home_group.group_id) || 0);
    var visitId = Number((person.visit && person.visit.group_id) || 0);
    if (person.visit && visitId === targetId) return false;
    if (homeId && targetId === homeId) return Boolean(person.visit && visitId !== homeId);
    if (homeId && person.home_group.locked) return false;
    return true;
  }

  async function saveCancelCutoff() {
    if (!canMenuEdit) { state.error = 'برای ثبت مهلت لغو، مجوز ویرایش «برنامه غذایی» لازم است.'; render(); return; }
    var raw = asciiDigits(String((root && root.querySelector('[data-cancel-cutoff]') && root.querySelector('[data-cancel-cutoff]').value) || state.bulk.cancelCutoff || '')).trim();
    var match = raw.match(/^([01]?\d|2[0-3])[:.]([0-5]?\d)$/);
    if (!match) { state.error = 'ساعت را به فرمت ۲۴ ساعتهٔ HH:MM وارد کنید؛ مثلاً 09:30'; render(); return; }
    var cutoff = String(match[1]).padStart(2, '0') + ':' + String(match[2]).padStart(2, '0');
    try {
      var result = await request('food-menu/cancel-request-cutoff', null, { method: 'POST', body: JSON.stringify({ same_day_cutoff: cutoff }) });
      state.bulk.cancelCutoff = String((result && result.cancel_request_same_day_cutoff) || cutoff);
      state.error = '';
      state.notice = 'مهلت درخواست لغو برای امروز به ساعت ' + faDigits(state.bulk.cancelCutoff) + ' تغییر کرد.';
    } catch (error) {
      state.error = error.message || 'ثبت مهلت لغو انجام نشد.';
    }
    render();
  }

  function loadBulkSnapshot(date, mealType) {
    if (!canMenu || state.bulk.operation === 'guest') return;
    var bulk = state.bulk;
    var iso = normalizeIsoDate(date || bulk.date || state.selectedDate || (state.status && state.status.today) || localTodayIso());
    if (!iso) { state.error = 'تاریخ را از تقویم شمسی به‌درستی انتخاب کنید.'; render(); return; }
    bulk.date = iso;
    bulk.mealType = mealType === 'dinner' ? 'dinner' : 'lunch';
    bulk.loading = true;
    bulk.selectedIds = [];
    state.error = ''; state.notice = '';
    render();
    request('food-menu/bulk-snapshot', { date: iso, meal_type: bulk.mealType })
      .then(function (snapshot) {
        bulk.snapshot = snapshot;
        bulk.cancelCutoff = String((snapshot && snapshot.cancel_request_same_day_cutoff) || '09:30');
        bulk.people = Array.isArray(snapshot.people) ? snapshot.people : [];
        bulk.groups = Array.isArray(snapshot.groups) ? snapshot.groups : [];
        bulk.items = Array.isArray(snapshot.items) ? snapshot.items : [];
        var targetExists = bulk.operation === 'order'
          ? bulk.items.some(function (item) { return String(item.item_id) === String(bulk.target); })
          : bulk.groups.some(function (group) { return String(group.id) === String(bulk.target); });
        if (!bulk.target || !targetExists) {
          bulk.target = bulk.operation === 'order' ? String((bulk.items[0] || {}).item_id || '') : String((bulk.groups[0] || {}).id || '');
        }
      })
      .catch(function (error) { bulk.snapshot = null; bulk.people = []; bulk.groups = []; bulk.items = []; state.error = error.message || 'فهرست عملیات گروهی بارگذاری نشد.'; })
      .then(function () { bulk.loading = false; render(); });
  }

  function bulkTargetOptions() {
    var bulk = state.bulk;
    if (bulk.operation === 'order') {
      return (bulk.items || []).map(function (item) {
        return '<option value="' + Number(item.item_id) + '"' + (String(bulk.target) === String(item.item_id) ? ' selected' : '') + '>' + esc(item.food_name) + '</option>';
      }).join('') || '<option value="">برای این تاریخ غذایی ثبت نشده</option>';
    }
    if (bulk.operation === 'canteen') {
      return (bulk.groups || []).map(function (group) {
        return '<option value="' + Number(group.id) + '"' + (String(bulk.target) === String(group.id) ? ' selected' : '') + '>' + esc(group.title) + (group.locked ? ' — فیش چاپ شده/قفل' : '') + '</option>';
      }).join('') || '<option value="">سلف فعالی پیدا نشد</option>';
    }
    return '';
  }

  function bulkPersonStatus(person) {
    var bulk = state.bulk;
    var pastWindowAllowed = Boolean(bulk.snapshot && bulk.snapshot.is_past && bulk.snapshot.late_order_window_open && ['order', 'cancel'].includes(bulk.operation));
    if (bulk.snapshot && bulk.snapshot.is_past && !pastWindowAllowed) return '<span class="fm-bulk-state blocked">تاریخ گذشته؛ مهلت اضطراری فعال نیست</span>';
    if (bulk.operation === 'order') {
      if (!bulk.snapshot || !bulk.snapshot.has_calendar) return '<span class="fm-bulk-state blocked">برنامهٔ این روز ثبت نشده</span>';
      if (!bulk.items.length) return '<span class="fm-bulk-state blocked">غذای فعالی ندارد</span>';
      if (bulk.snapshot.is_past && pastWindowAllowed) return '<span class="fm-bulk-state override">مهلت اضطراری فعال · ثبت مجاز</span>';
      if (bulk.snapshot.order_status === 'closed') return '<span class="fm-bulk-state override">سفارش بسته · اقدام مدیر مجاز</span>';
      return '<span class="fm-bulk-state ok">' + (person.order && person.order.status === 'active' ? 'قابل تغییر' : person.order ? 'قابل ثبت مجدد' : 'آمادهٔ ثبت') + '</span>';
    }
    if (bulk.operation === 'cancel') {
      if (!person.order || person.order.status !== 'active') return '<span class="fm-bulk-state blocked">سفارش فعالی ندارد</span>';
      return '<span class="fm-bulk-state ' + (pastWindowAllowed ? 'override' : 'ok') + '">' + (pastWindowAllowed ? 'مهلت اضطراری فعال · لغو مجاز' : (bulk.snapshot && bulk.snapshot.order_status === 'closed' ? 'بسته · لغو مدیر مجاز' : 'قابل لغو')) + '</span>';
    }
    if (person.visit && person.visit.locked) return '<span class="fm-bulk-state blocked">فیش سلف فعلی چاپ شده</span>';
    var group = (bulk.groups || []).filter(function (item) { return Number(item.id) === Number(bulk.target || 0); })[0];
    if (!group) return '<span class="fm-bulk-state blocked">سلف مقصد را انتخاب کنید</span>';
    if (group.locked) return '<span class="fm-bulk-state blocked">فیش گروه مقصد چاپ شده</span>';
    var targetId = Number(group.id);
    var homeId = Number((person.home_group && person.home_group.group_id) || 0);
    var visitId = Number((person.visit && person.visit.group_id) || 0);
    if (person.visit && visitId === targetId) return '<span class="fm-bulk-state blocked">این سلف برای همان روز از قبل ثبت شده است</span>';
    if (person.home_group && homeId === targetId) {
      if (person.home_group.locked) return '<span class="fm-bulk-state blocked">فیش گروه دائمی چاپ شده</span>';
      return person.visit && visitId !== homeId
        ? '<span class="fm-bulk-state ok">بازگشت موقت به گروه دائمی «' + esc(person.home_group.title) + '»</span>'
        : '<span class="fm-bulk-state blocked">همین گروه دائمی؛ انتقالی لازم نیست</span>';
    }
    if (person.home_group && person.home_group.locked) return '<span class="fm-bulk-state blocked">فیش گروه دائمی مبدأ چاپ شده</span>';
    if (person.home_group) {
      var from = person.visit ? person.visit.title : person.home_group.title + ' (دائمی)';
      return '<span class="fm-bulk-state ok">انتقال موقت از «' + esc(from) + '»؛ عضویت دائمی حفظ می‌شود</span>';
    }
    if (person.visit) return '<span class="fm-bulk-state ok">قابل تغییر روزانه از «' + esc(person.visit.title) + '»</span>';
    return '<span class="fm-bulk-state ok">قابل ثبت برای این روز</span>';
  }

  function renderBulkResults() {
    var results = state.bulk.results;
    if (!results || !Array.isArray(results.items)) return '';
    return '<section class="fm-card fm-bulk-results"><div class="fm-toolbar"><div><h3>نتیجهٔ عملیات</h3><span class="fm-small">' + faDigits(results.succeeded || 0) + ' موفق · ' + faDigits(results.failed || 0) + ' ناموفق/ردشده</span></div><button class="btn secondary" type="button" data-fm-action="bulk-clear-results">بستن نتایج</button></div><div class="fm-table-wrap"><table class="fm-rows"><thead><tr><th>پرسنل</th><th>وضعیت</th><th>توضیح</th></tr></thead><tbody>' + results.items.map(function (item) { return '<tr><td>' + esc(item.name || '—') + '</td><td><span class="fm-bulk-state ' + (item.ok ? 'ok' : 'blocked') + '">' + (item.ok ? 'انجام شد' : 'انجام نشد') + '</span></td><td>' + esc(item.message || '') + '</td></tr>'; }).join('') + '</tbody></table></div></section>';
  }

  function renderBulkModal() {
    var bulk = state.bulk;
    if (!bulk.previewOpen) return '';
    var selected = bulkSelectedPeople();
    var targetLabel = bulk.operation === 'cancel' ? (bulk.reason || '—') : ((bulk.operation === 'order' ? bulk.items : bulk.groups).filter(function (item) { return String(item.item_id || item.id) === String(bulk.target); })[0] || {}).food_name || ((bulk.groups || []).filter(function (item) { return String(item.id) === String(bulk.target); })[0] || {}).title || '—';
    return '<div class="fm-bulk-backdrop" data-fm-action="bulk-backdrop"><section class="fm-bulk-modal" role="dialog" aria-modal="true" aria-labelledby="fm-bulk-modal-title"><header><h3 id="fm-bulk-modal-title">بازبینی عملیات گروهی</h3><p>' + esc(bulkOperationTitle(bulk.operation)) + ' · ' + esc(faDigits(jalaliFromIso(bulk.date) || bulk.date)) + ' · ' + esc(bulk.mealType === 'dinner' ? 'شام' : 'ناهار') + '</p></header><div class="fm-bulk-modal-body"><div class="fm-bulk-summary"><div><b>' + faDigits(selected.length) + '</b><small>پرسنل انتخاب‌شده</small></div><div><b>' + esc(targetLabel) + '</b><small>' + (bulk.operation === 'cancel' ? 'دلیل لغو' : 'مقصد عملیات') + '</small></div></div><p>سفارش روزِ بسته‌شده در این مسیر مجاز است. تاریخ گذشته فقط در مهلت اضطراری همان روز و وعده برای ثبت/لغو سفارش قابل اقدام است؛ تغییر سلف و مورد قفل‌شده قابل تغییر نیست. پس از تأیید، نتیجهٔ هر نفر جداگانه نمایش داده می‌شود.</p></div><footer><button type="button" class="btn secondary" data-fm-action="bulk-back">بازگشت</button><button type="button" class="btn primary" data-fm-action="bulk-confirm">تأیید و اجرا</button></footer></section></div>';
  }

  function renderBulkOperations() {
    var bulk = state.bulk;
    var availableModes = [];
    if (canMenu) availableModes.push(['canteen', 'تغییر سلف'], ['order', 'ثبت یا تغییر سفارش'], ['cancel', 'لغو سفارش'], ['guest', 'مدیریت درخواست مهمان']);
    var operationTabs = availableModes.map(function (item) {
      return '<button type="button" class="fm-bulk-mode ' + (bulk.operation === item[0] ? 'active' : '') + '" role="tab" aria-selected="' + (bulk.operation === item[0] ? 'true' : 'false') + '" data-fm-action="bulk-mode" data-mode="' + item[0] + '">' + item[1] + '</button>';
    }).join('');
    var sectionHead = '<div class="fm-toolbar"><div><h3>عملیات گروهی غذا</h3><span class="fm-small">مدیریت گروهی سفارش‌ها و درخواست‌های غذای مهمان.</span></div><span class="fm-bulk-admin-tag">مجوزهای برنامهٔ غذایی</span></div><div class="fm-bulk-operation-tabs" role="tablist">' + operationTabs + '</div>';
    if (bulk.operation === 'guest' && canMenu) return '<section class="fm-card fm-bulk-page">' + sectionHead + renderGuestRequestManager() + '</section>';
    if (!bulk.snapshot && bulk.loading) return '<section class="fm-card fm-bulk-page">' + sectionHead + '<div class="fm-spinner">در حال بارگذاری فهرست پرسنل و سفارش‌های روز…</div></section>';
    var snapshot = bulk.snapshot;
    if (!snapshot) return '<section class="fm-card fm-bulk-page">' + sectionHead + '<div class="fm-empty">برای مشاهدهٔ عملیات گروهی، تاریخ و وعده را انتخاب کنید.</div></section>';
    var cutoffBlock = bulk.operation === 'cancel'
      ? '<label class="fm-field fm-cancel-cutoff">مهلت درخواست لغو امروز<span class="fm-cancel-cutoff-row"><input type="text" name="cancel_cutoff" data-cancel-cutoff size="7" maxlength="5" inputmode="numeric" autocomplete="off" dir="ltr" placeholder="09:30" value="' + esc(state.bulk.cancelCutoff || '09:30') + '" aria-label="مهلت درخواست لغو امروز (۲۴ ساعته)"><button type="button" class="btn secondary" data-fm-action="cancel-cutoff-save"' + (canMenuEdit ? '' : ' disabled') + '>ذخیره مهلت</button></span></label>'
      : '';
    var targetBlock = bulk.operation === 'cancel'
      ? cutoffBlock + '<label class="fm-field fm-bulk-reason">دلیل لغو<input type="text" name="reason" data-bulk-reason maxlength="300" placeholder="مثلاً: درخواست مدیر واحد یا اصلاح ثبت اشتباه" value="' + esc(bulk.reason || '') + '"></label>'
      : '<label class="fm-field">' + (bulk.operation === 'order' ? 'غذای انتخابی' : 'سلف مقصد') + '<select name="target" data-bulk-target>' + bulkTargetOptions() + '</select><small>' + (bulk.operation === 'order' ? 'برای افراد انتخاب‌شده ثبت می‌شود؛ اگر سفارش قبلی داشته باشند، تغییر می‌کند.' : 'برای عضو دائم، انتخاب سلف دیگر انتقال موقت همان روز است و عضویت ثابت را تغییر نمی‌دهد؛ انتخاب گروه دائمی، انتقال را برمی‌گرداند.') + '</small></label>';
    var rows = (bulk.people || []).filter(function (person) {
      var query = String(bulk.search || '').trim().toLocaleLowerCase();
      return !query || [person.name, person.employee_number, person.department, person.username].join(' ').toLocaleLowerCase().indexOf(query) >= 0;
    });
    var bulkSort = state.bulkSort || { key: 'last_name', dir: 'asc' };
    var bulkDir = bulkSort.dir === 'desc' ? -1 : 1;
    var bulkValue = function (person, key) {
      if (key === 'department') return String(person.department == null ? '' : person.department).trim().toLocaleLowerCase('fa');
      if (key === 'name') { var p = nameSplit(person); return (p.last + ' ' + p.first).toLocaleLowerCase('fa'); }
      if (key === 'first_name') return nameSplit(person).first.toLocaleLowerCase('fa');
      if (key === 'last_name') return nameSplit(person).last.toLocaleLowerCase('fa');
      if (key === 'employee_number') return String(person.employee_number == null ? '' : person.employee_number);
      return String(person[key] == null ? '' : person[key]);
    };
    var sortedPeople = rows.map(function (person, index) { return { person: person, index: index, value: bulkValue(person, bulkSort.key) }; })
      .sort(function (a, b) {
        var cmp = String(a.value).localeCompare(String(b.value), 'fa', { numeric: true });
        return (cmp || a.index - b.index) * bulkDir;
      }).map(function (item) { return item.person; });
    var bulkHead = function (key, label) {
      var mark = bulkSort.key === key ? (bulkSort.dir === 'desc' ? ' ▼' : ' ▲') : '';
      return '<th><button type="button" class="fm-sort-btn" data-fm-bulk-sort="' + key + '">' + esc(label + mark) + '</button></th>';
    };
    var peopleRows = sortedPeople.map(function (person) {
      var eligible = bulkCanSelect(person);
      var selected = (bulk.selectedIds || []).indexOf(Number(person.id)) >= 0;
      var parts = nameSplit(person);
      var current = bulk.operation === 'canteen' ? (person.visit ? person.visit.title + (person.home_group ? ' (انتقال موقت)' : ' (روزانه)') : person.home_group ? person.home_group.title + ' (دائم)' : '—') : (person.order ? person.order.food_name + (person.order.status === 'active' ? '' : ' (لغوشده)') : 'بدون سفارش');
      return '<tr' + (eligible ? '' : ' class="fm-bulk-row-blocked"') + '><td><input type="checkbox" class="fm-bulk-check" data-bulk-person="' + Number(person.id) + '"' + (selected ? ' checked' : '') + (eligible ? '' : ' disabled') + ' aria-label="انتخاب ' + esc(person.name) + '"></td><td>' + esc(parts.first || '—') + '</td><td><strong>' + esc(parts.last || '—') + '</strong></td><td><small class="fm-bulk-secondary">' + esc(person.department || 'واحد ثبت نشده') + '</small></td><td>' + esc(faDigits(person.employee_number || '—')) + '</td><td>' + esc(current) + '</td><td>' + bulkPersonStatus(person) + '</td></tr>';
    }).join('') || '<tr><td colspan="7" class="fm-empty">پرسنلی با این جست‌وجو پیدا نشد.</td></tr>';
    var isPast = Boolean(snapshot.is_past);
    var pastOperationAllowed = Boolean(isPast && snapshot.late_order_window_open && ['order', 'cancel'].includes(bulk.operation));
    var isPastBlocked = isPast && !pastOperationAllowed;
    var isClosed = snapshot.order_status === 'closed';
    var topStatus = !snapshot.has_calendar
      ? '<div class="fm-alert warn">برای این تاریخ برنامهٔ غذایی ثبت نشده است؛ ثبت یا لغو سفارش ممکن نیست. تغییر سلف روزانه را می‌توان با انتخاب سلف انجام داد.</div>'
      : (isClosed ? '<div class="fm-alert good">سفارش این روز بسته شده است؛ در این تب مدیر مجاز است سفارش را ثبت/تغییر/لغو کند.</div>' : '');
    if (isPastBlocked) topStatus += '<div class="fm-alert warn">این تاریخ گذشته است و مهلت اضطراری فعال ندارد؛ عملیات سفارش/لغو ممکن نیست.</div>';
    else if (isPast && pastOperationAllowed) topStatus += '<div class="fm-alert good">مهلت اضطراری همین تاریخ و وعده فعال است؛ ثبت یا لغو گروهی سفارش تا پایان مهلت مجاز است. تغییر سلف برای تاریخ گذشته مجاز نیست.</div>';
    var previewDisabled = (!canMenuEdit || !bulk.selectedIds.length || isPastBlocked || (bulk.operation === 'cancel' && !String(bulk.reason || '').trim())) ? ' disabled' : '';
    return '<section class="fm-card fm-bulk-page">' + sectionHead
      + topStatus
      + (!canMenuEdit ? '<div class="fm-alert warn" role="status">حالت مشاهده: برای اجرای عملیات گروهی، مجوز ویرایش «برنامه غذایی» لازم است.</div>' : '')
      + '<form id="fm-bulk-date-form" class="fm-bulk-controls"><label class="fm-field fm-field-sm">تاریخ غذا<input class="fm-input-sm" type="text" name="date" data-jalali inputmode="numeric" autocomplete="off" placeholder="۱۴۰۵/۰۷/۰۱" value="' + esc(faDigits(jalaliFromIso(bulk.date) || bulk.date)) + '" required></label><label class="fm-field fm-field-sm">وعدهٔ غذایی<select class="fm-input-sm" name="meal_type"><option value="lunch"' + (bulk.mealType === 'lunch' ? ' selected' : '') + '>ناهار</option><option value="dinner"' + (bulk.mealType === 'dinner' ? ' selected' : '') + '>شام</option></select></label>' + targetBlock + '<button class="btn secondary" type="submit"' + (bulk.loading ? ' disabled' : '') + '>بارگذاری فهرست روز</button></form>'
      + '<div class="fm-bulk-people-head"><div><strong>پرسنل</strong><small>' + faDigits(rows.length) + ' نفر در فهرست · ' + faDigits(bulk.selectedIds.length) + ' نفر انتخاب‌شده</small></div><div class="fm-bulk-tools"><input type="search" data-bulk-search placeholder="جست‌وجوی نام، شماره یا واحد" value="' + esc(bulk.search || '') + '"><button type="button" class="btn secondary" data-fm-action="bulk-select-all"' + (canMenuEdit ? '' : ' disabled') + '>انتخاب واجدان شرایط</button><button type="button" class="btn secondary" data-fm-action="bulk-clear-selection">پاک‌کردن انتخاب</button><button type="button" class="btn primary" data-fm-action="bulk-preview"' + previewDisabled + '>پیش‌نمایش و بررسی</button></div></div>'
      + '<div class="fm-table-wrap"><table class="fm-rows fm-bulk-table"><thead><tr><th></th>' + bulkHead('first_name', 'نام') + bulkHead('last_name', 'نام خانوادگی') + bulkHead('department', 'واحد') + bulkHead('employee_number', 'شمارهٔ پرسنلی') + '<th>' + (bulk.operation === 'canteen' ? 'سلف فعلی' : 'سفارش فعلی') + '</th><th>وضعیت عملیات</th></tr></thead><tbody>' + peopleRows + '</tbody></table></div>'
      + '<div class="fm-bulk-footer"><span>انتخاب‌شده: <b>' + faDigits(bulk.selectedIds.length) + '</b> نفر</span></div>'
      + renderBulkResults() + renderBulkModal() + '</section>';
  }

  function bulkTogglePerson(id, checked) {
    if (!canMenuEdit) return;
    var selected = new Set((state.bulk.selectedIds || []).map(Number));
    if (checked && selected.size >= 100 && !selected.has(Number(id))) { state.error = 'در هر نوبت حداکثر ۱۰۰ نفر قابل انتخاب است.'; render(); return; }
    if (checked) selected.add(Number(id)); else selected.delete(Number(id));
    state.error = '';
    state.bulk.selectedIds = Array.from(selected);
    state.bulk.previewOpen = false;
    render();
  }

  function bulkSelectEligible() {
    if (!canMenuEdit) return;
    var eligible = (state.bulk.people || []).filter(bulkCanSelect).map(function (person) { return Number(person.id); });
    state.bulk.selectedIds = eligible.slice(0, 100);
    state.error = eligible.length > 100 ? 'برای هر نوبت فقط ۱۰۰ نفر انتخاب شد؛ برای بقیه، عملیات را در نوبت بعدی اجرا کنید.' : '';
    render();
  }

  async function submitBulkOperation() {
    if (!canMenuEdit) return;
    var bulk = state.bulk;
    var ids = (bulk.selectedIds || []).map(Number).filter(function (id) { return id > 0; });
    if (!ids.length) { state.error = 'حداقل یک نفر را انتخاب کنید.'; render(); return; }
    var payload = { operation: bulk.operation, date: bulk.date, meal_type: bulk.mealType, employee_ids: ids };
    if (bulk.operation === 'order') payload.item_id = Number(bulk.target || 0);
    if (bulk.operation === 'canteen') payload.group_id = Number(bulk.target || 0);
    if (bulk.operation === 'cancel') payload.reason = String(bulk.reason || '').trim();
    bulk.submitting = true; bulk.previewOpen = false; state.error = ''; render();
    try {
      bulk.results = await request('food-menu/bulk-apply', null, { method: 'POST', body: JSON.stringify(payload) });
      state.notice = bulk.results.message || 'عملیات گروهی انجام شد.';
      await loadBulkSnapshot(bulk.date, bulk.mealType);
      bulk.selectedIds = [];
    } catch (error) {
      state.error = error.message || 'عملیات گروهی انجام نشد.';
    } finally {
      bulk.submitting = false;
      render();
    }
  }

  function mealTypeSwitch() {
    if (!['calendar', 'orders', 'statistics'].includes(state.tab)) return '';
    return '<div class="fm-meal-switch" role="group" aria-label="وعدهٔ غذایی" style="display:flex;gap:8px;margin:0 0 12px"><button class="btn ' + (state.mealType === 'lunch' ? 'primary' : 'secondary') + '" type="button" data-fm-action="meal-type" data-meal-type="lunch">ناهار</button><button class="btn ' + (state.mealType === 'dinner' ? 'primary' : 'secondary') + '" type="button" data-fm-action="meal-type" data-meal-type="dinner">شام</button></div>';
  }

  /** پنل مربوط به تبهای reportها را (بدون منوی برنامهٔ غذایی) برمیگرداند. */
  function embeddedPanel() {
    if (state.embeddedMode === 'delivered') return '<div class="fm-embedded-head"><h2>غذای تحویلی</h2><span class="fm-small">فیشهای چاپشده و غذای تحویلشده</span></div>' + renderPrintedDeliveryReport();
    if (state.embeddedMode === 'statistics') return '<div class="fm-embedded-head"><h2>آمار سفارشها</h2><span class="fm-small">گزارش نوع غذا و آمار سفارشات</span></div>' + renderStatistics();
    if (state.embeddedMode === 'todayorders') return '<div class="fm-embedded-head"><h2>سفارشهای امروز</h2><span class="fm-small">فهرست سفارشهای ثبتشده روز</span></div>' + renderOrders();
    if (state.embeddedMode === 'reconciliation') return '<div class="fm-embedded-head"><h2>تطبیق خرید و توزیع غذا</h2><span class="fm-small">مقایسهٔ سفارش فعال، خرید پیمانکار، تحویل روزانه و فاکتور ماهانه</span></div>' + renderReconciliation();
    return '';
  }
  /** لود دیتای مخصوص پنل جاسازیشده. */
  function loadEmbedded() {
    if (!state.embeddedMode) return Promise.resolve();
    var from = state.statisticsFrom || state.selectedDate;
    var to = state.statisticsTo || state.selectedDate;
    if (state.embeddedMode === 'todayorders') {
      return Promise.all([
        loadOrders(state.ordersDate || state.selectedDate),
        loadFoodGroups()
      ]);
    }
    if (state.embeddedMode === 'delivered') { var d = deliveryDateForReport(); return loadPrintedDeliveryReport(d, d); }
    if (state.embeddedMode === 'reconciliation') return loadReconciliation();
    return loadStatistics(from, to, state.statisticsMode || 'food');
  }

  // ─── حفظ فوکوس و کرسر هنگام بازترسیم ─────────────────────────────
  // render() کل ریشه را با innerHTML بازمی‌سازد؛ بدون این ترمیم، ورودی جست‌وجوی
  // زنده (مثلاً «جزئیات سفارش پرسنل انتخابی») با هر تایپ فوکوس خود را از دست
  // می‌داد و کاربر مجبور بود دوباره با ماوس کلیک کند. حالا جای عنصر فعال،
  // موقعیت کرسر و اسکرول صفحه پس از بازترسیم ترمیم می‌شود.
  function renderFocusKeyOf(el) {
    if (el.id) { try { return '#' + CSS.escape(el.id); } catch (e) { return '#' + el.id; } }
    if (el.hasAttribute && el.hasAttribute('data-stat-employee-search')) return '[data-stat-employee-search]';
    var tag = el.tagName ? el.tagName.toLowerCase() : '';
    var name = el.getAttribute && el.getAttribute('name');
    if (tag && name) { try { return tag + '[name="' + CSS.escape(name) + '"]'; } catch (e) { return tag + '[name="' + name + '"]'; } }
    return null;
  }
  function captureRenderFocus() {
    try {
      var el = document.activeElement;
      if (!root || !el || !root.contains(el)) return null;
      if (!el.matches || !el.matches('input,select,textarea')) return null;
      var key = renderFocusKeyOf(el);
      if (!key) return null;
      var sel = null;
      try { if (typeof el.selectionStart === 'number' && el.selectionStart !== null) sel = { start: el.selectionStart, end: el.selectionEnd }; } catch (e) { /* inputهایی مثل number/time پشتیبانی نمی‌کنند */ }
      return { key: key, sel: sel, scrollY: window.scrollY || (document.documentElement && document.documentElement.scrollTop) || 0 };
    } catch (e) { return null; }
  }
  function restoreRenderFocus(snap) {
    if (!snap) return;
    try {
      var el = root && root.querySelector ? root.querySelector(snap.key) : null;
      if (el) {
        try { el.focus({ preventScroll: true }); } catch (e) { el.focus(); }
        if (snap.sel && typeof el.setSelectionRange === 'function') {
          try { el.setSelectionRange(snap.sel.start, snap.sel.end); } catch (e) { /* ignore */ }
        }
      }
      if (typeof snap.scrollY === 'number' && window.scrollTo) window.scrollTo(0, snap.scrollY);
    } catch (e) { /* بهترین تلاش؛ در بدترین حالت رفتار قبلی */ }
  }
  function render() {
    if (!root || !root.isConnected) root = document.getElementById('food-menu-root');
    if (!root) return;
    if (!canMenu && !canClose && !canEmergency && !canManageGuestRequests && !(canReports && state.embeddedMode)) {
      root.innerHTML = '<div class="fm-alert error">مجوز برنامهٔ غذایی یا عملیات گروهی برای این حساب تعریف نشده است.</div>';
      return;
    }
    if (!Cal) {
      root.innerHTML = '<div class="fm-alert error">تقویم شمسی سامانه بارگذاری نشد. صفحه را تازه‌سازی کنید.</div>';
      return;
    }
    var panel = state.embeddedMode ? embeddedPanel() : (state.tab === 'calendar' && (canMenu || canClose) ? renderCalendar() : state.tab === 'catalog' && canMenu ? renderCatalog() : state.tab === 'orders' && canReports ? renderOrders() : state.tab === 'cancel-requests' && canMenu ? renderCancelRequests() : state.tab === 'statistics' && canReports ? renderStatistics() : state.tab === 'bulk' && canMenu ? renderBulkOperations() : '<div class="fm-card fm-empty">این بخش با مجوزهای فعلی در دسترس نیست.</div>');
    var notices = (state.error ? '<div class="fm-alert error">' + esc(state.error) + '</div>' : '') + (state.notice && !state.error ? '<div class="fm-alert good">' + esc(state.notice) + '</div>' : '');
    var renderFocusSnap = captureRenderFocus();
    root.innerHTML = state.embeddedMode ? ('<div class="fm-embedded-report' + (state.embeddedMode === 'reconciliation' ? ' fm-embedded-reconciliation' : '') + '">' + notices + panel + '</div>') : ('<div class="fm-intro"><div><h2>برنامه غذایی</h2></div></div>' + notices + navTabs() + mealTypeSwitch() + panel);
    showFoodModals();
    if (global.ItsmJalali && typeof global.ItsmJalali.enhanceAll === 'function') global.ItsmJalali.enhanceAll(root);
    restoreRenderFocus(renderFocusSnap);
  }

  function showFoodModals() {
    if (!root || !root.querySelectorAll) return;
    root.querySelectorAll('.fm-leftover-backdrop[popover="manual"]').forEach(function (modal) {
      try {
        if (typeof modal.showPopover === 'function' && !modal.matches(':popover-open')) modal.showPopover();
      } catch (e) { /* z-index fallback remains for browsers without top-layer popover support */ }
    });
  }

  async function loadStatus() {
    if (!canMenu) return null;
    try {
      state.status = await request('food-menu/status');
      if (!state.selectedDate && state.status.today) state.selectedDate = state.status.today;
      return state.status;
    } catch (e) {
      state.status = null;
      state.error = e.message || 'وضعیت سفارش بارگذاری نشد.';
      return null;
    }
  }
  async function loadCatalog() {
    if (!canMenu) return;
    try {
      var result = await request('food-menu/catalog');
      state.catalog = Array.isArray(result.items) ? result.items : [];
    } catch (e) { state.catalog = []; state.error = e.message || 'بانک غذا بارگذاری نشد.'; }
  }
  async function loadMonth() {
    if (!canMenu) return;
    state.loading = true;
    try {
      state.monthData = await request('food-menu/month', { month: monthKey(), meal_type: state.mealType });
    } catch (e) { state.error = e.message || 'تقویم بارگذاری نشد.'; state.monthData = null; }
    finally { state.loading = false; render(); }
  }
  async function loadOrders(date) {
    if (!canReports) return;
    var selected = normalizeIsoDate(date || state.ordersDate || state.selectedDate);
    if (!selected) return;
    var requestId = ++state.ordersRequestId;
    var selectedMeal = state.mealType;
    state.ordersDate = selected;
    state.selectedDate = selected;
    state.ordersLoaded = false;
    state.loadingOrders = true;
    render();
    try {
      var result = await request('food-menu/orders', { date: selected, meal_type: selectedMeal });
      if (requestId !== state.ordersRequestId) return;
      state.orders = Array.isArray(result.items) ? result.items : [];
      state.ordersSummary = result.summary || null; state.reportUpdatedAt = new Date().toISOString();
      state.ordersLoaded = true;
      state.error = '';
    } catch (e) { if (requestId !== state.ordersRequestId) return; state.orders = []; state.ordersSummary = null; state.ordersLoaded = false; state.error = e.message || 'سفارش‌های روز بارگذاری نشد.'; }
    finally { if (requestId === state.ordersRequestId) { state.loadingOrders = false; safeReportRender(); } }
  }

  async function loadFoodGroups() {
    if (!canReports) {
      state.foodGroups = [];
      state.foodGroupsLoaded = true;
      render();
      return;
    }
    state.foodGroupsLoaded = false;
    try {
      var result = await request('food-menu/groups');
      state.foodGroups = Array.isArray(result.items) ? result.items : [];
      state.foodGroupsLoaded = true;
      if (!state.groupOrdersGroupId && state.foodGroups.length) state.groupOrdersGroupId = String(state.foodGroups[0].id);
    } catch (e) {
      state.foodGroups = [];
      state.foodGroupsLoaded = true;
      state.error = e.message || 'فهرست گروه‌های غذا بارگذاری نشد.';
    }
    safeReportRender();
  }

  async function loadGroupOrders(groupId, date) {
    if (!canReports) return;
    var selectedGroup = String(groupId || state.groupOrdersGroupId || '');
    var selectedDate = normalizeIsoDate(date || state.groupOrdersDate || state.ordersDate || state.selectedDate);
    if (!selectedGroup || !selectedDate) return;
    var requestId = ++state.groupOrdersRequestId;
    var selectedMeal = state.mealType;
    state.groupOrdersGroupId = selectedGroup;
    state.groupOrdersDate = selectedDate;
    state.groupOrdersLoaded = false;
    state.loadingGroupOrders = true;
    render();
    try {
      var result = await request('food-menu/group-orders', { group_id: selectedGroup, date: selectedDate, meal_type: selectedMeal });
      if (requestId !== state.groupOrdersRequestId) return;
      state.groupOrders = Array.isArray(result.items) ? result.items : [];
      state.groupOrdersTitle = result.group && result.group.title ? result.group.title : '';
      state.groupOrdersGroups = Array.isArray(result.groups) ? result.groups : [];
      state.groupOrdersLoaded = true; state.reportUpdatedAt = new Date().toISOString();
      state.error = '';
    } catch (e) {
      if (requestId !== state.groupOrdersRequestId) return;
      state.groupOrders = [];
      state.groupOrdersGroups = [];
      state.groupOrdersLoaded = false;
      state.error = e.message || 'سفارش‌های گروه بارگذاری نشد.';
    } finally {
      if (requestId === state.groupOrdersRequestId) { state.loadingGroupOrders = false; safeReportRender(); }
    }
  }

  async function loadCancelRequests() {
    if (!canMenu) return;
    state.loadingCancelRequests = true;
    render();
    try {
      var result = await request('food-menu/cancel-requests');
      state.cancelRequests = Array.isArray(result.items) ? result.items : [];
      state.error = '';
    } catch (e) {
      state.cancelRequests = [];
      state.error = e.message || 'درخواست‌های لغو بارگذاری نشد.';
    } finally {
      state.loadingCancelRequests = false;
      render();
    }
  }

  async function loadGuestRequests() {
    if (!canMenu) return;
    state.loadingGuestRequests = true;
    state.error = '';
    render();
    try {
      var result = await request('food-menu/guest-requests');
      state.guestRequests = Array.isArray(result.items) ? result.items : [];
      state.guestRequestsLoaded = true;
    } catch (e) {
      state.guestRequests = [];
      state.guestRequestsLoaded = false;
      state.error = e.message || 'درخواست‌های غذای مهمان بارگذاری نشد.';
    } finally {
      state.loadingGuestRequests = false;
      render();
    }
  }

  function beginGuestEdit(id) {
    var row = (state.guestRequests || []).find(function (item) { return Number(item.id) === Number(id); });
    if (!row || !row.can_edit) return;
    state.guestEdit = {
      id: Number(row.id),
      request_date: row.request_jalali || '',
      organization: row.organization || '',
      guest_count: String(row.guest_count || ''),
      requester_name: row.requester_name || '',
      note: row.note || ''
    };
    state.error = '';
    render();
    var form = root && root.querySelector('#fm-guest-edit-form');
    if (form) form.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }

  function cancelGuestEdit() {
    state.guestEdit = null;
    state.error = '';
    render();
  }

  async function saveGuestEdit(form) {
    var data = new FormData(form);
    var body = {
      id: Number((state.guestEdit || {}).id || 0),
      request_date: normalizeIsoDate(data.get('request_date')) || '',
      organization: String(data.get('organization') || '').trim(),
      guest_count: String(data.get('guest_count') || '').trim(),
      requester_name: String(data.get('requester_name') || '').trim(),
      note: String(data.get('note') || '').trim()
    };
    if (!body.id || !body.request_date || body.organization.length < 2 || !body.guest_count || body.requester_name.length < 2) {
      state.error = 'تاریخ، سازمان، تعداد و نام درخواست‌دهنده را درست وارد کنید.';
      render();
      return;
    }
    state.guestEdit = Object.assign({}, state.guestEdit, body);
    state.guestSaving = true;
    state.error = '';
    render();
    try {
      var result = await request('food-menu/guest-request-update', null, { method: 'POST', body: JSON.stringify(body) });
      state.guestEdit = null;
      state.notice = result.message || 'درخواست مهمان ویرایش شد.';
      await loadGuestRequests();
    } catch (e) {
      state.error = e.message || 'ویرایش درخواست مهمان انجام نشد.';
    } finally {
      state.guestSaving = false;
      render();
    }
  }

  async function guestRequestAction(id, actionName) {
    var row = (state.guestRequests || []).find(function (item) { return Number(item.id) === Number(id); });
    if (!row) return;
    if (actionName === 'cancel' && !row.can_cancel) return;
    if (actionName === 'delete' && !row.can_delete) return;
    var prompt = actionName === 'cancel'
      ? 'درخواست فعال غذای مهمان لغو شود؟'
      : 'درخواست مهمان تاریخ ' + String(row.request_jalali || row.request_date || '') + '، ' + String(row.organization || '') + ' به‌طور کامل حذف شود؟ این کار قابل بازگشت نیست.';
    if (!global.confirm(prompt)) return;
    state.guestActionBusyId = Number(id);
    state.error = '';
    render();
    try {
      var result = await request('food-menu/guest-request-' + actionName, null, { method: 'POST', body: JSON.stringify({ id: Number(id) }) });
      state.notice = result.message || (actionName === 'cancel' ? 'درخواست مهمان لغو شد.' : 'درخواست مهمان حذف شد.');
      await loadGuestRequests();
    } catch (e) {
      state.error = e.message || 'عملیات روی درخواست مهمان انجام نشد.';
    } finally {
      state.guestActionBusyId = 0;
      render();
    }
  }

  function renderGuestRequestManager() {
    if (state.loadingGuestRequests && !state.guestRequestsLoaded) return '<div class="fm-card fm-spinner">در حال بارگذاری همهٔ درخواست‌های مهمان…</div>';
    var query = String(state.guestRequestSearch || '').trim().toLocaleLowerCase('fa');
    var rows = (state.guestRequests || []).filter(function (item) {
      if (!query) return true;
      return [item.request_jalali, item.organization, item.deputy_name, item.requester_name, item.created_by_name, item.status, item.guest_count]
        .join(' ').toLocaleLowerCase('fa').replace(/[يى]/g, 'ی').replace(/ك/g, 'ک').indexOf(query.replace(/[يى]/g, 'ی').replace(/ك/g, 'ک')) >= 0;
    });
    var allSummary = rowSummary(rows);
    var lunchSummary = rowSummary(rows.filter(function (item) { return item.meal_type !== 'dinner'; }));
    var dinnerSummary = rowSummary(rows.filter(function (item) { return item.meal_type === 'dinner'; }));
    var activeGuests = rows.filter(function (item) { return item.status === 'active'; }).reduce(function (sum, item) { return sum + Number(item.guest_count || 0); }, 0);
    var guestRequestSummary = '<div class="fm-small fm-guest-request-summary">ناهار: فعال ' + faDigits(lunchSummary.active) + '، لغوشده ' + faDigits(lunchSummary.cancelled) + '، مجموع ' + faDigits(lunchSummary.total) + ' · شام: فعال ' + faDigits(dinnerSummary.active) + '، لغوشده ' + faDigits(dinnerSummary.cancelled) + '، مجموع ' + faDigits(dinnerSummary.total) + ' · کل این فهرست: فعال ' + faDigits(allSummary.active) + '، لغوشده ' + faDigits(allSummary.cancelled) + '، مجموع ' + faDigits(allSummary.total) + ' ردیف · مهمان‌های درخواست فعال: ' + faDigits(activeGuests);
    var edit = state.guestEdit;
    var editForm = edit ? '<form id="fm-guest-edit-form" class="fm-bulk-controls"><label class="fm-field">تاریخ شمسی<input type="text" name="request_date" data-jalali inputmode="numeric" value="' + esc(faDigits(edit.request_date || '')) + '" required></label><label class="fm-field">سازمان / شرکت<input type="text" name="organization" maxlength="190" value="' + esc(edit.organization || '') + '" required></label><label class="fm-field">تعداد مهمان<input type="text" name="guest_count" inputmode="numeric" maxlength="3" value="' + esc(faDigits(edit.guest_count || '')) + '" required></label><label class="fm-field">نام درخواست‌دهنده<input type="text" name="requester_name" maxlength="150" value="' + esc(edit.requester_name || '') + '" required></label><label class="fm-field">یادداشت<input type="text" name="note" maxlength="500" value="' + esc(edit.note || '') + '"></label><button class="btn primary" type="submit"' + (state.guestSaving ? ' disabled' : '') + '>' + (state.guestSaving ? 'در حال ذخیره…' : 'ذخیرهٔ ویرایش') + '</button><button class="btn secondary" type="button" data-fm-action="guest-edit-cancel"' + (state.guestSaving ? ' disabled' : '') + '>انصراف</button></form>' : '';
    var tableRows = rows.map(function (item) {
      var actions = [];
      if (item.can_edit) actions.push('<button class="btn secondary" type="button" data-fm-action="guest-edit" data-id="' + Number(item.id) + '">ویرایش</button>');
      if (item.can_cancel) actions.push('<button class="btn secondary" type="button" data-fm-action="guest-cancel" data-id="' + Number(item.id) + '"' + (state.guestActionBusyId === Number(item.id) ? ' disabled' : '') + '>لغو</button>');
      if (item.can_delete) actions.push('<button class="btn danger" type="button" data-fm-action="guest-delete" data-id="' + Number(item.id) + '"' + (state.guestActionBusyId === Number(item.id) ? ' disabled' : '') + '>حذف</button>');
      var status = item.status === 'cancelled' ? 'لغوشده' : 'فعال';
      return '<tr><td>' + esc(faDigits(item.request_jalali || '—')) + '</td><td>' + (item.meal_type === 'dinner' ? 'شام' : 'ناهار') + '</td><td>' + esc(item.deputy_name || '—') + '</td><td>' + esc(item.organization || '—') + '</td><td>' + esc(faDigits(item.guest_count || 0)) + '</td><td>' + esc(item.requester_name || '—') + '</td><td>' + esc(item.created_by_name || '—') + '</td><td>' + status + '</td><td>' + (actions.join(' ') || '<span class="fm-small">—</span>') + '</td></tr>';
    }).join('') || '<tr><td colspan="9" class="fm-empty">' + (state.guestRequests.length ? 'با این جست‌وجو درخواستی پیدا نشد.' : 'درخواستی برای نمایش وجود ندارد.') + '</td></tr>';
    return '<section class="fm-card fm-guest-request-manager"><div class="fm-toolbar"><div><h3>مدیریت درخواست‌های غذای مهمان</h3><span class="fm-small">همهٔ درخواست‌ها، شامل سوابق گذشته؛ ویرایش/لغو طبق مهلت، حذف سوابق گذشته برای مدیر مجاز.</span></div><button class="btn secondary" type="button" data-fm-action="guest-reload"' + (state.loadingGuestRequests ? ' disabled' : '') + '>به‌روزرسانی</button></div>' + editForm + guestRequestSummary + '</div><div class="fm-bulk-tools"><input type="search" data-guest-request-search placeholder="جست‌وجوی تاریخ، سازمان، مدیر یا درخواست‌دهنده" value="' + esc(state.guestRequestSearch || '') + '"><span class="fm-small">' + faDigits(rows.length) + ' از ' + faDigits((state.guestRequests || []).length) + ' درخواست</span></div><div class="fm-table-wrap"><table class="fm-rows"><thead><tr><th>تاریخ</th><th>وعده</th><th>معاونت / بخش</th><th>سازمان / شرکت</th><th>تعداد</th><th>درخواست‌دهنده</th><th>مدیر ثبت‌کننده</th><th>وضعیت</th><th>عملیات</th></tr></thead><tbody>' + tableRows + '</tbody></table></div></section>';
  }

  async function decideCancelRequest(id, decision) {
    if (!id) return;
    var ok = decision === 'approve'
      ? window.confirm('سفارش این روز لغو شود؟ رکورد برای سوابق می‌ماند.')
      : window.confirm('این درخواست لغو رد شود؟');
    if (!ok) return;
    try {
      var result = await request('food-menu/cancel-request-decide', null, { method: 'POST', body: JSON.stringify({ id: Number(id), decision: decision }) });
      notify(result.message || (decision === 'approve' ? 'سفارش لغو شد.' : 'درخواست رد شد.'));
      await loadCancelRequests();
    } catch (e) {
      notify(e.message || 'عملیات انجام نشد.', true);
    }
  }

  async function loadStatistics(fromDate, toDate, mode) {
    if (!canReports) return;
    var from = normalizeIsoDate(fromDate || state.statisticsFrom || state.selectedDate);
    var to = normalizeIsoDate(toDate || state.statisticsTo || from);
    var selectedMode = String(mode || state.statisticsMode || 'food');
    if (!from || !to || from > to || !['food', 'employee', 'selected'].includes(selectedMode)) return;
    loadPrintedDeliveryReport(deliveryDateForReport(), deliveryDateForReport());
    var selectedIds = (state.reportSelectedEmployees || []).map(function (person) { return Number(person.id); }).filter(function (id) { return id > 0; });
    if (selectedMode === 'selected' && !selectedIds.length) {
      state.statisticsFrom = from; state.statisticsTo = to; state.statisticsMode = selectedMode;
      state.statistics = []; state.statisticsLoaded = false; state.loadingStatistics = false; state.statisticsRequestId++;
      render(); return;
    }
    state.statisticsFrom = from;
    state.statisticsTo = to;
    state.statisticsMode = selectedMode;
    state.statistics = [];
    state.statisticsLoaded = false;
    state.loadingStatistics = true;
    var requestId = ++state.statisticsRequestId;
    render();
    try {
      var query = { from: from, to: to, mode: selectedMode, meal_type: state.mealType };
      if (selectedMode === 'selected') query.employee_ids = selectedIds.join(',');
      var result = await request('food-menu/statistics', query);
      if (requestId !== state.statisticsRequestId) return;
      state.statistics = Array.isArray(result.items) ? result.items : [];
      state.statisticsSummary = result.summary || null; state.reportUpdatedAt = new Date().toISOString();
      state.statisticsLoaded = true;
      state.error = '';
    } catch (e) {
      if (requestId !== state.statisticsRequestId) return;
      state.statistics = [];
      state.error = e.message || 'آمار سفارش‌ها بارگذاری نشد.';
    } finally {
      if (requestId === state.statisticsRequestId) {
        state.loadingStatistics = false;
        safeReportRender();
      }
    }
  }
  async function searchSelectedReportEmployees(query) {
    var q = String(query || '').trim();
    var requestId = ++state.reportEmployeeSearchSeq;
    state.reportEmployeeQuery = q;
    if (q.length === 1) {
      state.reportEmployeeResults = [];
      state.reportEmployeeResultsLoaded = true;
      state.reportEmployeeSearchLoading = false;
      render();
      return;
    }
    state.reportEmployeeSearchLoading = true;
    try {
      var result = await request('food-menu/employee-search', { q: q });
      if (requestId !== state.reportEmployeeSearchSeq) return;
      state.reportEmployeeResults = Array.isArray(result.items) ? result.items : [];
      state.reportEmployeeResultsLoaded = true;
      state.error = '';
    } catch (error) {
      if (requestId !== state.reportEmployeeSearchSeq) return;
      state.reportEmployeeResults = [];
      state.reportEmployeeResultsLoaded = true;
      state.error = error.message || 'فهرست پرسنل بارگذاری نشد.';
    } finally {
      if (requestId === state.reportEmployeeSearchSeq) state.reportEmployeeSearchLoading = false;
    }
    render();
  }
  async function refreshAll() {
    state.error = ''; state.notice = '';
    await loadStatus();
    if (!state.selectedDate) state.selectedDate = (state.status && state.status.today) || localTodayIso();
    if (!state.ordersDate) state.ordersDate = state.selectedDate;
    if (!state.statisticsFrom) state.statisticsFrom = state.selectedDate;
    if (!state.statisticsTo) state.statisticsTo = state.selectedDate;
    var initialMonth = jalaliMonthFromIso(state.selectedDate);
    if (initialMonth && !state.monthData) { state.year = initialMonth[0]; state.month = initialMonth[1]; }
    var jobs = [];
    if (canMenu) jobs.push(loadCatalog());
    if (canMenu) jobs.push(loadMonth());
    if (state.embeddedMode) jobs.push(loadEmbedded());
    else {
      if (canReports && state.tab === 'orders') jobs.push(loadOrders(state.ordersDate || state.selectedDate));
      if (canMenu && state.tab === 'cancel-requests') jobs.push(loadCancelRequests());
      if (canReports && state.tab === 'statistics') jobs.push(loadFoodGroups());
    }
    await Promise.all(jobs);
    render();
    if (canReports && state.tab === 'statistics' && state.statisticsMode === 'selected' && !state.reportEmployeeResultsLoaded && !state.reportEmployeeSearchLoading) searchSelectedReportEmployees('');
    if (canMenu && state.tab === 'bulk') {
      if (state.bulk.operation === 'guest' && !state.guestRequestsLoaded && !state.loadingGuestRequests) loadGuestRequests();
      else if (state.bulk.operation !== 'guest' && !state.bulk.snapshot && !state.bulk.loading) loadBulkSnapshot(state.bulk.date || state.selectedDate, state.bulk.mealType || state.mealType);
    }
  }

  async function saveDay(confirmed, expectedImpact) {
    if (!canMenuEdit || state.daySaving) return;
    var form = root.querySelector('#fm-day-form');
    if (!form) return;
    var body;
    if (confirmed && state.pendingImpact) {
      // Confirmation applies to the exact plan shown in the impact warning;
      // do not rebuild it from disabled/possibly edited form controls.
      body = Object.assign({}, state.pendingImpact);
      body.confirm_impact = true;
      body.expected_impact = Number(expectedImpact || 0);
    } else {
      var formData = new FormData(form);
      var foodIds = orderedDayFoodIds(form, state.selectedDate);
      var statusField = form.querySelector('[name="order_status"]:checked');
      body = {
        date: state.selectedDate,
        meal_type: state.mealType,
        food_ids: foodIds,
        order_status: statusField && !statusField.disabled ? String(statusField.value || '') : '',
        note: String(formData.get('note') || '').trim(),
      };
      if (confirmed) { body.confirm_impact = true; body.expected_impact = Number(expectedImpact || 0); }
    }
    state.daySaving = true;
    state.dayError = ''; state.pendingImpact = null; state.pendingImpactExpected = 0; state.pendingImpactMessage = '';
    var button = form.querySelector('[type="submit"]'); if (button) button.disabled = true;
    Array.from(form.querySelectorAll('input,select,textarea,button')).forEach(function (control) { control.disabled = true; });
    root.querySelectorAll('[data-fm-action="confirm-impact"],[data-fm-action="cancel-impact"]').forEach(function (control) { control.disabled = true; });
    try {
      var result = await request('food-menu/day', null, { method: 'POST', body: JSON.stringify(body) });
      state.notice = result.message || 'برنامهٔ روز ذخیره شد.'; state.error = ''; state.dayError = '';
      await loadMonth();
      if (canReports && state.tab === 'orders') await loadOrders(state.ordersDate || state.selectedDate);
    } catch (e) {
      if (e.payload && e.payload.confirmation_required) {
        state.pendingImpact = body;
        state.pendingImpactExpected = Number(e.payload.affected_orders || 0);
        state.pendingImpactMessage = e.payload.message || 'این تغییر سفارش‌های فعال را لغو می‌کند.';
      } else {
        state.dayError = e.message || 'ذخیرهٔ برنامه انجام نشد.';
      }
    } finally { state.daySaving = false; render(); }
  }

  async function saveCatalog(form) {
    if (!canMenuEdit) return;
    var isNew = form.id === 'fm-catalog-add';
    var data = new FormData(form);
    var body = { id: Number(data.get('id') || 0), food_name: String(data.get('food_name') || '').trim(), category: String(data.get('category') || 'سایر'), active: String(data.get('active') || '1') === '1' };
    var saved = false;
    try {
      var result = await request('food-menu/catalog', null, { method: 'POST', body: JSON.stringify(body) });
      state.catalog = Array.isArray(result.items) ? result.items : [];
      state.notice = result.message || 'بانک غذا ذخیره شد.'; state.error = '';
      saved = true;
    } catch (e) { state.error = e.message || 'ذخیرهٔ غذا ناموفق بود.'; }
    render();
    if (isNew) {
      // Keep the new-food box active: cleared after a successful add, text kept on error.
      var input = global.document.querySelector('#fm-catalog-add input[name="food_name"]');
      if (input) {
        if (saved) input.value = '';
        else input.value = String(data.get('food_name') || '');
        input.focus();
      }
    }
  }


  // ترتیب خروجی همان ترتیب نمایش است: در نمای منو، گروه‌ها به ترتیب منو و در هر گروه طبق سرستون مرتب‌شده
  function orderExportRows() {
    var rows = state.orders || [];
    if (state.ordersView !== 'menu') return sortOrderRows(rows);
    var groups = {};
    rows.forEach(function (row) {
      var key = Number(row.menu_no || 0);
      (groups[key] = groups[key] || []).push(row);
    });
    var keys = Object.keys(groups).map(Number).sort(function (a, b) {
      if (a === 0) return 1;
      if (b === 0) return -1;
      return a - b;
    });
    var out = [];
    keys.forEach(function (key) {
      out = out.concat(sortOrderRows(groups[key]).map(function (row) { return { row: row, menu: key }; }));
    });
    return out;
  }

  function downloadOrdersCsv() {
    var columns = selectedOrderColumns();
    var items = orderExportRows();
    var headers = columns.map(function (col) { return col.label; });
    var rows = items.map(function (item, index) {
      var row = item.row !== undefined ? item.row : item;
      return columns.map(function (col) { return orderFieldValue(row, col.key, index); });
    });
    var filename = 'orders-' + (state.ordersDate || 'day');
    var api = global.ITSM_LIST_SORT;
    if (api && api.exportXlsx) {
      api.exportXlsx('فهرست سفارش‌های ' + (state.mealType === 'dinner' ? 'شام' : 'ناهار') + ' ' + faDigits(jalaliFromIso(state.ordersDate) || '') + ' | فعال: ' + (state.ordersSummary?.active ?? 'نامشخص') + ' | لغوشده: ' + (state.ordersSummary?.cancelled ?? 'نامشخص') + ' | کل ردیف: ' + (state.ordersSummary?.total ?? 'نامشخص') + ' | دریافت: ' + (state.reportUpdatedAt || 'نامشخص'), headers, rows, filename, null);
    } else {
      global.location.href = buildUrl('food-menu/orders-export', { date: state.ordersDate, meal_type: state.mealType, fields: columns.map(function (col) { return col.key; }).join(',') });
    }
  }

  function downloadOrders() {
    if (!canReports || (state.tab !== 'orders' && state.embeddedMode !== 'todayorders') || !state.ordersLoaded || state.loadingOrders || !state.ordersDate) return;
    downloadOrdersCsv();
  }

  function printScopedReport(selector, bodyClass) {
    var doc = global.document;
    var target = (root && root.querySelector(selector)) || (doc && doc.querySelector(selector));
    if (!doc || !doc.body || !target || typeof global.print !== 'function') return;
    var printHost = doc.createElement('div');
    printHost.className = 'fm-print-host';
    var printList = target.cloneNode(true);
    printList.classList.add('fm-print-list');
    printHost.appendChild(printList);
    doc.body.appendChild(printHost);
    doc.body.classList.add(bodyClass);
    var cleaned = false;
    var cleanupTimer = null;
    function cleanup() {
      if (cleaned) return;
      cleaned = true;
      doc.body.classList.remove(bodyClass);
      if (printHost.parentNode) printHost.parentNode.removeChild(printHost);
      if (cleanupTimer !== null && typeof global.clearTimeout === 'function') global.clearTimeout(cleanupTimer);
      if (typeof global.removeEventListener === 'function') global.removeEventListener('afterprint', cleanup);
    }
    global.addEventListener('afterprint', cleanup, { once: true });
    try {
      global.print();
    } catch (error) {
      cleanup();
      throw error;
    }
    if (!cleaned) cleanupTimer = global.setTimeout(cleanup, 30000);
  }

  function printOrders() {
    if (!canReports || (state.tab !== 'orders' && state.embeddedMode !== 'todayorders') || state.mealType !== 'lunch' || !state.ordersLoaded || state.loadingOrders) return;
    printScopedReport('.fm-daily-orders .fm-table-wrap', 'fm-print-orders');
  }

  function downloadStatistics() {
    if (!canReports || !state.statisticsLoaded || !state.statisticsFrom || !state.statisticsTo) return;
    var params = { from: state.statisticsFrom, to: state.statisticsTo, mode: state.statisticsMode || 'food', meal_type: state.mealType };
    if (params.mode === 'selected') params.employee_ids = (state.reportSelectedEmployees || []).map(function (person) { return Number(person.id); }).filter(function (id) { return id > 0; }).join(',');
    global.location.href = buildUrl('food-menu/export', params);
  }

  function printStatistics() {
    if (!state.statisticsLoaded) return;
    printScopedReport('.fm-statistics .fm-statistics-content', 'fm-print-statistics');
  }

  function selectDay(iso, currentMonth) {
    if (!currentMonth) return;
    state.selectedDate = iso;
    state.dayError = '';
    state.pendingImpact = null; state.pendingImpactExpected = 0; state.pendingImpactMessage = '';
    state.error = '';
    render();
  }
  function changeMonth(year, month, selectedIso) {
    state.year = Number(year); state.month = Number(month);
    state.selectedDate = selectedIso || Cal.isoDate(state.year, state.month, 1);
    state.error = ''; state.pendingImpact = null; state.pendingImpactExpected = 0; state.pendingImpactMessage = '';
    loadMonth();
  }
  function switchTab(tab) {
    if ((tab === 'calendar' && !canMenu) || (tab === 'catalog' && !canMenu)) return;
    if ((tab === 'orders' || tab === 'statistics') && !canReports) return;
    if (tab === 'cancel-requests' && !canMenu) return;
    if (tab === 'bulk' && !canMenu) return;
    state.tab = tab; state.error = ''; state.notice = ''; render();
    if (tab === 'cancel-requests') {
      loadCancelRequests();
    }
    if (tab === 'orders') {
      var defaultOrderDate = state.ordersDate || state.selectedDate || (state.status && state.status.today) || localTodayIso();
      loadOrders(defaultOrderDate);
    }
    if (tab === 'statistics' && !state.statisticsLoaded) {
      loadStatistics(state.statisticsFrom || state.selectedDate, state.statisticsTo || state.selectedDate, state.statisticsMode || 'food');
    }
    if (tab === 'statistics' && state.statisticsMode === 'selected' && !state.reportEmployeeResultsLoaded && !state.reportEmployeeSearchLoading) searchSelectedReportEmployees('');
    if (tab === 'calendar' && !state.monthData && canMenu) loadMonth();
    if (tab === 'catalog' && !state.catalog.length && canMenu) loadCatalog().then(render);
    if (tab === 'bulk') {
      if (state.bulk.operation === 'guest') loadGuestRequests();
      else {
        var bulkDate = state.bulk.date || state.selectedDate || (state.status && state.status.today) || localTodayIso();
        loadBulkSnapshot(bulkDate, state.bulk.mealType || state.mealType);
      }
    }
  }

  // ---- سفارش اضطراری (فقط food.emergency) ----
  // ترتیب: ۱) انتخاب کاربر ۲) وارد کردن کد ملی و تطبیق با همان کاربر ۳) ثبت / تغییر سفارش یا لغو سفارش.
  var canEmergency = global.FOOD_TICKET_CAN_EMERGENCY === true;
  var canManageGuestRequests = global.FOOD_TICKET_CAN_GUEST_REQUEST_MANAGE === true;
  if (canEmergency && !canMenu) state.tab = 'bulk';
  if (canManageGuestRequests && !canEmergency && !canMenu) {
    state.tab = 'bulk';
    state.bulk.operation = 'guest';
  }
  function emergencyEnsurePeople() {
    var em = state.emergency = state.emergency || {};
    if (em.people || em.peopleLoading) return;
    em.peopleLoading = true;
    request('food-menu/emergency/people', null).then(function (payload) {
      em.people = payload.items || [];
    }).catch(function (error) {
      em.people = [];
      em.error = error.message || 'فهرست کاربران بارگذاری نشد.';
    }).then(function () {
      em.peopleLoading = false;
      render();
    });
  }
  function emergencyPanel() {
    if (!canEmergency || state.tab !== 'calendar') return '';
    emergencyEnsurePeople();
    var iso = state.selectedDate;
    var day = getDay(iso);
    var em = state.emergency || {};
    var items = day && Array.isArray(day.items) ? day.items.filter(function (item) { return item.item_id && item.food_active !== false; }) : [];
    var status = day && day.order_status === 'closed' ? 'بسته' : 'باز';
    var head = '<div class="fm-card fm-emergency"><div class="fm-toolbar"><div><h3>سفارش اضطراری</h3><span class="fm-small">برای روز ' + esc(faDigits(jalaliFromIso(iso))) + ' (وضعیت: ' + esc(status) + ')؛ ابتدا کاربر را انتخاب کنید، سپس کد ملی او را برای تأیید وارد کنید.</span></div></div>';
    var msgs = (em.error ? '<div class="fm-alert error">' + esc(em.error) + '</div>' : '') + (em.notice && !em.error ? '<div class="fm-alert good">' + esc(em.notice) + '</div>' : '');
    if (!day) {
      return head + msgs + '<div class="fm-empty">برای این روز برنامهٔ غذایی ثبت نشده است.</div></div>';
    }
    if (!em.person) {
      var people = em.people || [];
      var options = '<option value="">— یک کاربر را انتخاب کنید —</option>' + people.map(function (p) {
        return '<option value="' + Number(p.id) + '"' + (Number(em.pickedId) === Number(p.id) ? ' selected' : '') + '>' + esc(p.name) + ' (' + esc(p.username) + ')</option>';
      }).join('');
      var pick = '<div class="fm-emergency-step"><label class="fm-field">۱. کاربر' + (em.peopleLoading ? ' (در حال بارگذاری…)' : '') + '<select name="emergency_person">' + options + '</select></label>'
        + '<button type="button" class="fm-btn" data-em-action="pick"' + (em.peopleLoading ? ' disabled' : '') + '>انتخاب کاربر</button></div>';
      var verify = em.pickedId
        ? '<div class="fm-emergency-step"><label class="fm-field">۲. کد ملی ' + esc(em.pickedName || '') + '<input type="text" name="emergency_nc" inputmode="numeric" maxlength="10" value="' + esc(em.nc || '') + '" autocomplete="off"></label>'
          + '<button type="button" class="fm-btn" data-em-action="verify">تأیید کد ملی</button></div>'
        : '';
      return head + msgs + pick + verify + '</div>';
    }
    var select = items.length
      ? '<select name="emergency_item">' + items.map(function (item) { return '<option value="' + Number(item.item_id) + '">' + esc(item.food_name || '') + '</option>'; }).join('') + '</select>'
      : '<div class="fm-empty">غذایی برای این روز تعریف نشده است.</div>';
    var orders = em.orders || [];
    var hasActive = orders.some(function (order) { return order.status === 'active'; });
    var orderList = orders.length
      ? '<ul class="fm-emergency-orders">' + orders.map(function (order) {
          return '<li>' + esc(order.food_name || '') + ' <span class="fm-small">(' + esc(order.status === 'active' ? 'فعال' : (order.status === 'cancelled' ? 'لغو شده' : order.status)) + ')</span> '
            + (order.status === 'active' ? '<button type="button" class="fm-btn secondary" data-em-action="cancel" data-order-id="' + Number(order.id) + '">لغو سفارش</button>' : '') + '</li>';
        }).join('') + '</ul>'
      : '<div class="fm-small">سفارشی برای این فرد در این روز ثبت نشده است.</div>';
    return head + msgs
      + '<div class="fm-alert good">فرد: ' + esc(em.person.name) + ' (' + esc(em.person.username) + ') — کد ملی تأیید شد.</div>'
      + '<div class="fm-emergency-step"><label class="fm-field">غذا' + select + '</label>'
      + (items.length ? '<button type="button" class="fm-btn" data-em-action="order">' + (hasActive ? 'تغییر سفارش' : 'ثبت سفارش') + '</button>' : '')
      + '<button type="button" class="fm-btn secondary" data-em-action="reset">تغییر کاربر</button></div>'
      + '<h4>سفارش‌های این فرد در این روز</h4>' + orderList + '</div>';
  }
  async function emergencyLoadOrders() {
    var em = state.emergency;
    if (!em || !em.person) return;
    var payload = await request('food-menu/emergency/orders', { date: state.selectedDate, employee_id: em.person.id, meal_type: state.mealType });
    em.orders = payload.items || [];
  }
  function daySearchInput(event) {
    var leftoverSearch=event.target.closest&&event.target.closest('[data-leftover-people-search]');
    if(leftoverSearch){var query=String(leftoverSearch.value||'').toLowerCase();(root.querySelectorAll('[data-leftover-person-row]')||[]).forEach(function(row){row.hidden=row.textContent.toLowerCase().indexOf(query)<0;});return;}
    var reportEmployeeSearch = event.target.closest && event.target.closest('[data-stat-employee-search]');
    if (reportEmployeeSearch) {
      state.reportEmployeeQuery = String(reportEmployeeSearch.value || '');
      if (state.reportEmployeeSearchTimer) global.clearTimeout(state.reportEmployeeSearchTimer);
      state.reportEmployeeSearchTimer = global.setTimeout(function () { searchSelectedReportEmployees(state.reportEmployeeQuery); }, 300);
      return;
    }
    var bulkSearch = event.target.closest && event.target.closest('[data-bulk-search]');
    if (bulkSearch) { var cursor = bulkSearch.selectionStart || 0; state.bulk.search = String(bulkSearch.value || ''); render(); var nextSearch = root && root.querySelector('[data-bulk-search]'); if (nextSearch) { nextSearch.focus(); try { nextSearch.setSelectionRange(cursor, cursor); } catch (e) {} } return; }
    var guestSearch = event.target.closest && event.target.closest('[data-guest-request-search]');
    if (guestSearch) { var guestCursor = guestSearch.selectionStart || 0; state.guestRequestSearch = String(guestSearch.value || ''); render(); var nextGuestSearch = root && root.querySelector('[data-guest-request-search]'); if (nextGuestSearch) { nextGuestSearch.focus(); try { nextGuestSearch.setSelectionRange(guestCursor, guestCursor); } catch (e) {} } return; }
    var bulkReason = event.target.closest && event.target.closest('[data-bulk-reason]');
    if (bulkReason) {
      state.bulk.reason = String(bulkReason.value || '').trim();
      var preview = root && root.querySelector('[data-fm-action="bulk-preview"]');
      var snapshot = state.bulk.snapshot;
      var pastWindowAllowed = Boolean(snapshot && snapshot.is_past && snapshot.late_order_window_open && ['order', 'cancel'].includes(state.bulk.operation));
      var pastBlocked = Boolean(snapshot && snapshot.is_past && !pastWindowAllowed);
      if (preview) preview.disabled = !state.bulk.selectedIds.length || pastBlocked || (state.bulk.operation === 'cancel' && !state.bulk.reason);
      return;
    }
    var input = event.target.closest && event.target.closest('[data-fm-day-search]');
    if (!input) return;
    var q = String(input.value || '').trim().replace(/ي/g, 'ی').replace(/ك/g, 'ک').toLowerCase();
    var editor = input.closest('.fm-food-selection') || root;
    editor.querySelectorAll('.fm-cat-group').forEach(function (group) {
      var visible = 0;
      group.querySelectorAll('.fm-food-check').forEach(function (label) {
        var text = String(label.textContent || '').replace(/ي/g, 'ی').replace(/ك/g, 'ک').toLowerCase();
        var match = !q || text.indexOf(q) !== -1;
        label.style.display = match ? '' : 'none';
        if (match) visible++;
      });
      group.style.display = visible || !q ? '' : 'none';
      if (q && visible) {
        group.classList.add('open');
        var items = group.querySelector('.fm-cat-items');
        if (items) items.hidden = false;
        var sign = group.querySelector('.fm-cat-sign');
        if (sign) sign.textContent = '-';
      }
    });
  }

  async function emergencyClick(event) {
    var button = event.target.closest('[data-em-action]');
    if (!button || !canEmergency) return;
    event.preventDefault();
    var em = state.emergency = state.emergency || {};
    var action = button.dataset.emAction;
    em.error = ''; em.notice = '';
    try {
      if (action === 'pick') {
        var picked = String((root.querySelector('[name="emergency_person"]') || {}).value || '');
        if (!picked) throw new Error('ابتدا یک کاربر را انتخاب کنید.');
        var person = (em.people || []).filter(function (p) { return Number(p.id) === Number(picked); })[0];
        em.pickedId = Number(picked);
        em.pickedName = person ? person.name : '';
        em.nc = ''; em.person = null; em.orders = [];
      } else if (action === 'verify') {
        var nc = String((root.querySelector('[name="emergency_nc"]') || {}).value || '').trim();
        em.nc = nc;
        var found = await request('food-menu/emergency/lookup', null, { method: 'POST', body: JSON.stringify({ employee_id: em.pickedId, national_code: nc }) });
        em.person = found.person;
        await emergencyLoadOrders();
      } else if (action === 'reset') {
        state.emergency = { people: em.people };
      } else if (action === 'order') {
        var select = root.querySelector('[name="emergency_item"]');
        var result = await request('food-menu/emergency/order', null, { method: 'POST', body: JSON.stringify({ food_date: state.selectedDate, employee_id: em.person.id, national_code: em.nc, calendar_item_id: Number(select && select.value), meal_type: state.mealType, emergency: true }) });
        em.notice = result.message || 'سفارش اضطراری ثبت شد.';
        await emergencyLoadOrders();
      } else if (action === 'cancel') {
        var cancelled = await request('food-menu/emergency/cancel', null, { method: 'POST', body: JSON.stringify({ order_id: Number(button.dataset.orderId), employee_id: em.person.id, national_code: em.nc }) });
        em.notice = cancelled.message || 'سفارش لغو شد.';
        await emergencyLoadOrders();
      }
      if (typeof refreshAll === 'function') refreshAll();
    } catch (error) {
      em.error = error.message || 'عملیات انجام نشد.';
    }
    render();
  }

  function eventClick(event) {
    var dayCat = event.target.closest('[data-fm-daycat]');
    if (dayCat) {
      var group = dayCat.parentNode;
      var body = group.querySelector('.fm-cat-items');
      var willOpen = body.hidden;
      body.hidden = !willOpen;
      group.classList.toggle('open', willOpen);
      dayCat.querySelector('.fm-cat-sign').textContent = willOpen ? '-' : '+';
      dayCat.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
      dayCatalogOpen[dayCat.dataset.fmDaycat] = willOpen;
      return;
    }
    var catToggle = event.target.closest('[data-fm-cat]');
    if (catToggle) { var catName = catToggle.dataset.fmCat; catalogOpen[catName] = !catalogOpen[catName]; render(); return; }
    var tab = event.target.closest('[data-fm-tab]');
    if (tab) { switchTab(tab.dataset.fmTab); return; }
    var deliveredSortBtn = event.target.closest('[data-fm-delivery-sort]');
    if (deliveredSortBtn) {
      var deliveredSortKey = deliveredSortBtn.dataset.fmDeliverySort;
      if (state.deliveredReportSort.key === deliveredSortKey) state.deliveredReportSort.dir = state.deliveredReportSort.dir === 'asc' ? 'desc' : 'asc';
      else state.deliveredReportSort = { key: deliveredSortKey, dir: 'asc' };
      render();
      return;
    }
    var sortBtn = event.target.closest('[data-fm-sort]');
    if (sortBtn) {
      var sortKey = sortBtn.dataset.fmSort;
      state.ordersSortTouched = true;
      if (state.ordersSort.key === sortKey) state.ordersSort.dir = state.ordersSort.dir === 'asc' ? 'desc' : 'asc';
      else state.ordersSort = { key: sortKey, dir: 'asc' };
      render();
      return;
    }
    var selectedSortBtn = event.target.closest('[data-fm-selected-sort]');
    if (selectedSortBtn) { sortStateToggle('statisticsSelectedSort', selectedSortBtn.dataset.fmSelectedSort); render(); return; }
    var peopleSortBtn = event.target.closest('[data-fm-people-sort]');
    if (peopleSortBtn) { sortStateToggle('statisticsPeopleSort', peopleSortBtn.dataset.fmPeopleSort); render(); return; }
    var cancelSortBtn = event.target.closest('[data-fm-cancel-sort]');
    if (cancelSortBtn) { sortStateToggle('cancelRequestsSort', cancelSortBtn.dataset.fmCancelSort); render(); return; }
    var bulkSortBtn = event.target.closest('[data-fm-bulk-sort]');
    if (bulkSortBtn) { sortStateToggle('bulkSort', bulkSortBtn.dataset.fmBulkSort); render(); return; }
    var action = event.target.closest('[data-fm-action]');
    if (action) {
      var act = action.dataset.fmAction;
      if (act === 'cancel-cutoff-save') { saveCancelCutoff(); return; }
      if (act === 'statistics-add-employee') {
        var employeeId = Number(action.dataset.employeeId || 0);
        var person = (state.reportEmployeeResults || []).filter(function (item) { return Number(item.id) === employeeId; })[0];
        if (person && employeeId > 0 && !(state.reportSelectedEmployees || []).some(function (item) { return Number(item.id) === employeeId; })) {
          if (state.reportSelectedEmployees.length >= 100) { notify('حداکثر ۱۰۰ پرسنل قابل انتخاب است.', true); return; }
          state.reportSelectedEmployees.push(person);
          state.reportEmployeeResults = state.reportEmployeeResults.filter(function (item) { return Number(item.id) !== employeeId; });
          if (state.statisticsFrom && state.statisticsTo && state.statisticsMode === 'selected') loadStatistics(state.statisticsFrom, state.statisticsTo, 'selected');
          else render();
        }
        return;
      }
      if (act === 'statistics-remove-employee') {
        var removeId = Number(action.dataset.employeeId || 0);
        state.reportSelectedEmployees = state.reportSelectedEmployees.filter(function (item) { return Number(item.id) !== removeId; });
        if (state.statisticsFrom && state.statisticsTo && state.statisticsMode === 'selected' && state.reportSelectedEmployees.length) loadStatistics(state.statisticsFrom, state.statisticsTo, 'selected');
        else { state.statisticsLoaded = false; state.statistics = []; render(); }
        return;
      }
      if (act === 'bulk-mode') {
        var requestedBulkMode = String(action.dataset.mode || '');
        if (!canMenu || !['order', 'cancel', 'canteen', 'guest'].includes(requestedBulkMode)) return;
        var nextBulkMode = ['order', 'cancel', 'canteen', 'guest'].includes(requestedBulkMode) ? requestedBulkMode : 'canteen';
        state.bulk.operation = nextBulkMode;
        state.bulk.selectedIds = [];
        state.bulk.previewOpen = false;
        state.bulk.results = null;
        state.error = '';
        if (nextBulkMode !== 'guest') state.bulk.target = nextBulkMode === 'order' ? String((state.bulk.items[0] || {}).item_id || '') : String((state.bulk.groups[0] || {}).id || '');
        render();
        if (nextBulkMode === 'guest') loadGuestRequests();
        else if (!state.bulk.snapshot || !state.bulk.people.length) loadBulkSnapshot(state.bulk.date || state.selectedDate, state.bulk.mealType || state.mealType);
        return;
      }
      if (act === 'guest-reload') { loadGuestRequests(); return; }
      if (act === 'guest-edit') { beginGuestEdit(Number(action.dataset.id || 0)); return; }
      if (act === 'guest-edit-cancel') { cancelGuestEdit(); return; }
      if (act === 'guest-cancel') { guestRequestAction(Number(action.dataset.id || 0), 'cancel'); return; }
      if (act === 'guest-delete') { guestRequestAction(Number(action.dataset.id || 0), 'delete'); return; }
      if (act === 'bulk-select-all') { bulkSelectEligible(); return; }
      if (act === 'bulk-clear-selection') { state.bulk.selectedIds = []; render(); return; }
      if (act === 'bulk-preview') { var reasonInput = root.querySelector('[data-bulk-reason]'); if (reasonInput) state.bulk.reason = String(reasonInput.value || '').trim(); if (state.bulk.selectedIds.length > 100) { state.error = 'در هر نوبت حداکثر ۱۰۰ نفر قابل انتخاب است.'; render(); return; } if (state.bulk.operation === 'cancel' && !state.bulk.reason) { state.error = 'برای لغو گروهی دلیل را وارد کنید.'; render(); return; } state.error = ''; state.bulk.previewOpen = true; render(); return; }
      if (act === 'bulk-back' || act === 'bulk-backdrop') { if (act === 'bulk-backdrop' && event.target !== action) return; state.bulk.previewOpen = false; render(); return; }
      if (act === 'bulk-confirm') { submitBulkOperation(); return; }
      if (act === 'bulk-clear-results') { state.bulk.results = null; state.notice = ''; render(); return; }
      if (act === 'meal-type') {
        var nextMeal = action.dataset.mealType === 'dinner' ? 'dinner' : 'lunch';
        if (nextMeal !== state.mealType) { state.mealType = nextMeal; state.pendingImpact = null; state.dayPick = null; state.monthData = state.tab === 'calendar' ? null : state.monthData; state.ordersLoaded = false; state.statisticsLoaded = false; if (state.tab === 'calendar') loadMonth(); else if (state.tab === 'orders') { loadOrders(state.ordersDate || state.selectedDate); if (state.groupOrdersLoaded && state.groupOrdersGroupId) loadGroupOrders(state.groupOrdersGroupId, state.groupOrdersDate || state.ordersDate); } else if (state.tab === 'statistics' && state.statisticsFrom && state.statisticsTo) loadStatistics(state.statisticsFrom, state.statisticsTo, state.statisticsMode); else render(); }
      }
      if (act === 'month-prev') { var p = Cal.shiftMonth(state.year, state.month, -1); changeMonth(p[0], p[1]); }
      if (act === 'month-next') { var n = Cal.shiftMonth(state.year, state.month, 1); changeMonth(n[0], n[1]); }
      if (act === 'month-today') {
        if (state.status && state.status.today) { var td = jalaliMonthFromIso(state.status.today); if (td) changeMonth(td[0], td[1], state.status.today); }
        else { var today = new Date(); var j = global.FoodOrderCalendar.jalaliDateFromIso(localTodayIso()); changeMonth(j[0], j[1], Cal.isoDate(j[0], j[1], j[2])); }
      }
      if (act === 'reload-month') loadMonth();
      if (act === 'show-orders') {
        state.ordersDate = state.selectedDate;
        if (global.document) global.document.dispatchEvent(new Event('food-open-report'));
      }
      if (act === 'confirm-impact') saveDay(true, state.pendingImpactExpected);
      if (act === 'cancel-impact') { state.pendingImpact = null; state.pendingImpactExpected = 0; state.pendingImpactMessage = ''; render(); }
      if (act === 'orders-view') {
        var ov2 = action.dataset.ordersView;
        state.ordersView = ov2 === 'menu' ? 'menu' : (ov2 === 'org' ? 'org' : 'list');
        state.ordersSortTouched = state.ordersSortTouched || state.ordersView === 'menu';
        if (state.ordersView === 'org' && !state.__orgMap) requestOrgMap(function () { render(); });
        render();
        return;
      }
      if (act === 'group-orders-view') { state.groupOrdersView = action.dataset.ordersView === 'menu' ? 'menu' : 'list'; render(); }
      if (act === 'orders-export') downloadOrders();
      if (act === 'orders-print') printOrders();
      if (act === 'group-orders-print') printScopedReport('.fm-group-orders .fm-group-report-content', 'fm-print-group-orders');
      if (act === 'statistics-export') downloadStatistics();
      if (act === 'statistics-print') printStatistics();
      if (act === 'delivery-today') {
        state.deliveredReportDate = (state.status && state.status.today) || localTodayIso();
        state.deliveredReportRange = '';
        loadPrintedDeliveryReport(state.deliveredReportDate, state.deliveredReportDate);
      }
      if (act === 'delivered-report-view') {
        var dv = action.dataset.deliveryView;
        state.deliveredReportView = dv === 'menu' ? 'menu' : (dv === 'org' ? 'org' : 'list');
        if (state.deliveredReportView === 'org' && !state.__orgMap) requestOrgMap(function () { render(); });
        render();
      }
      if (act === 'delivered-report-export') exportPrintedDeliveryReport();
      if (act === 'delivered-report-print') printPrintedDeliveryReport();
      if (act === 'invoice-price-backdrop') return;
      if (act === 'invoice-price-cancel') { if (!state.invoiceUploading) { state.invoicePriceModal=null; render(); } return; }
      if (act === 'invoice-delete') { deleteReconciliationInvoice(Number(action.dataset.id)); return; }
      if (act === 'invoice-edit' || act === 'invoice-edit-cancel') {
        if (!canInvoiceEdit || state.invoiceUploading) return;
        var row = act === 'invoice-edit' && ((state.reconciliation && state.reconciliation.invoice_history) || []).find(function(item){return Number(item.id) === Number(action.dataset.id);});
        state.invoiceEditId = row ? Number(row.id) : 0;
        state.invoiceDraft = row ? Object.assign({},row,{invoice_month:row.month_key || (jalaliFromIso(row.invoice_month)||'').slice(0,7)}) : {};
        state.invoiceFile = null; state.invoicePending = null; state.error = ''; state.notice = '';
        render();
        var editForm = root.querySelector('#fm-invoice-form');
        if (editForm && row) { editForm.scrollIntoView({block:'nearest'}); editForm.elements.invoice_date.focus({preventScroll:true}); }
        return;
      }
            if (act === 'leftover-cancel' || act === 'leftover-backdrop') { if (act === 'leftover-backdrop' && event.target !== action) return; state.leftoverModal = null; state.error = ''; render(); return; }
      if (act === 'guest-actual-cancel' || act === 'guest-actual-backdrop') { if (act === 'guest-actual-backdrop' && event.target !== action) return; state.guestActualModal = null; state.error = ''; render(); return; }
      if (act === 'guest-actual-confirm') { confirmGuestActualModal(); return; }
      if (act === 'leftover-confirm') { confirmLeftoverModal(); return; }
      if (act === 'reconciliation-tab') { state.reconciliationTab = action.dataset.tab === 'invoice' ? 'invoice' : 'daily'; state.error = ''; render(); return; }
      if (act === 'reconciliation-export') downloadReconciliation();
      if (act === 'reconciliation-select') selectReconciliationRow(action.dataset.date || '', action.dataset.meal || 'lunch');
      if (act === 'reconciliation-reset') {
        state.reconciliationForm = { food_date: state.reconciliationFrom || '', meal_type: 'lunch', portion_quantity: '', note: '', edit_reason: '' };
        state.error = ''; render();
      }
      if (act === 'cancel-req-reload') loadCancelRequests();
      if (act === 'cancel-req-approve') decideCancelRequest(Number(action.dataset.id || 0), 'approve');
      if (act === 'cancel-req-reject') decideCancelRequest(Number(action.dataset.id || 0), 'reject');
      if (act === 'orders-today') {
        var todayIso = state.status && state.status.today ? state.status.today : localTodayIso();
        state.selectedDate = todayIso; state.ordersDate = todayIso;
        loadOrders(todayIso);
      }
      return;
    }
    var day = event.target.closest('[data-fm-day]');
    if (day) selectDay(day.dataset.fmDay, day.dataset.fmCurrent === '1');
  }

  // ترتیب منو = ترتیب تیک زدن غذاها در روز. اولین غذای تیک‌خورده منوی ۱ است، و همین ترتیب ذخیره می‌شود.
  function dayPickFor(iso) {
    if (!state.dayPick || state.dayPick.date !== iso) {
      var day = getDay(iso);
      var saved = day && Array.isArray(day.items) ? day.items.map(function (item) { return Number(item.food_id); }) : [];
      state.dayPick = { date: iso, ids: saved };
    }
    return state.dayPick;
  }

  function trackDayPick(input) {
    var pick = dayPickFor(state.selectedDate);
    var id = Number(input.value);
    pick.ids = pick.ids.filter(function (x) { return x !== id; });
    if (input.checked) pick.ids.push(id);
  }

  function orderedDayFoodIds(form, iso) {
    var checked = Array.from(form.querySelectorAll('input[name="food_ids"]:checked')).map(function (input) { return Number(input.value); });
    var ordered = [];
    dayPickFor(iso).ids.forEach(function (id) { if (checked.indexOf(id) >= 0 && ordered.indexOf(id) < 0) ordered.push(id); });
    checked.forEach(function (id) { if (ordered.indexOf(id) < 0) ordered.push(id); });
    return ordered;
  }

  function eventChange(event) {
    var input = event.target;
    if(input&&input.matches&&input.matches('[data-leftover-person-id]')){
      var m=state.leftoverModal,eid=String(input.getAttribute('data-leftover-person-id')),qty=root.querySelector('[data-leftover-person-qty="'+eid+'"]');
      if(m){m.selectedEmployees=m.selectedEmployees||{};m.staffEnabled=true;if(input.checked)m.selectedEmployees[eid]=String(qty&&qty.value||'1');else delete m.selectedEmployees[eid];}
      if(qty)qty.disabled=!input.checked;
      var staffOpt=root.querySelector('[data-leftover-opt="staff"]');if(staffOpt)staffOpt.checked=!!(m&&m.staffEnabled);
      var peopleBox=root.querySelector('.fm-leftover-people');if(peopleBox)peopleBox.hidden=!(m&&m.staffEnabled);
      var total=root.querySelector('[data-leftover-staff-total]');if(total)total.textContent=faDigits(leftoverSelectedTotal(m&&m.selectedEmployees));
      return;
    }
    if (input && input.matches && input.matches('[data-leftover-opt]')) {
      var leftoverKey = input.dataset.leftoverOpt || '';
      if(leftoverKey==='staff'){var lm=state.leftoverModal;if(lm){lm.staffEnabled=input.checked;if(!input.checked){lm.selectedEmployees={};root.querySelectorAll('[data-leftover-person-id]').forEach(function(personCheck){personCheck.checked=false;var qty=root.querySelector('[data-leftover-person-qty="'+personCheck.getAttribute('data-leftover-person-id')+'"]');if(qty)qty.disabled=true;});}if(input.checked&&!lm.peopleLoaded&&!lm.peopleLoading){saveLeftoverDraftFromDom(root.querySelector('#fm-leftover-form'));loadLeftoverPeople();}}var peopleBox=root.querySelector('.fm-leftover-people');if(peopleBox)peopleBox.hidden=!input.checked;var total=root.querySelector('[data-leftover-staff-total]');if(total)total.textContent=faDigits(leftoverSelectedTotal(lm&&lm.selectedEmployees));return;}
      var leftoverTarget = root && root.querySelector('[data-leftover-count="' + leftoverKey + '"]');
      if (leftoverTarget) {
        leftoverTarget.disabled = !input.checked;
        if (!input.checked) leftoverTarget.value = '';
        else leftoverTarget.focus();
      }
      var leftoverErrorBox = root && root.querySelector('#fm-leftover-error');
      if (leftoverErrorBox) { leftoverErrorBox.textContent = ''; leftoverErrorBox.classList.remove('show'); }
      return;
    }
    if (input && input.matches && input.matches('.fm-bulk-check')) { bulkTogglePerson(Number(input.dataset.bulkPerson || 0), input.checked); return; }
    if (input && input.matches && input.matches('[data-bulk-target]')) { state.bulk.target = String(input.value || ''); state.bulk.selectedIds = (state.bulk.people || []).filter(function (person) { return state.bulk.selectedIds.indexOf(Number(person.id)) >= 0 && bulkCanSelect(person); }).map(function (person) { return Number(person.id); }); render(); return; }
    if (input && input.matches && input.matches('[data-bulk-reason]')) { state.bulk.reason = String(input.value || '').trim(); return; }
    if (input && input.matches && input.matches('[data-cancel-cutoff]')) { state.bulk.cancelCutoff = String(input.value || '').trim(); return; }
    if (input && input.matches && input.matches('[data-fm-delivery-field]')) {
      var deliveredFields = Array.from(root.querySelectorAll('[data-fm-delivery-field]:checked')).map(function (item) { return item.dataset.fmDeliveryField; });
      if (!deliveredFields.length) { input.checked = true; notify('برای گزارش حداقل یک فیلد باید انتخاب شود.', true); return; }
      state.deliveredReportFields = deliveredFields;
      saveDeliveredReportFields(deliveredFields);
      render();
      return;
    }
    if (input && input.matches && input.matches('[data-fm-order-field]')) {
      var fields = Array.from(root.querySelectorAll('[data-fm-order-field]:checked')).map(function (item) { return item.dataset.fmOrderField; });
      if (!fields.length) { input.checked = true; notify('برای گزارش حداقل یک فیلد باید انتخاب شود.', true); return; }
      state.orderReportFields = fields;
      saveOrderReportFields(fields);
      render();
      return;
    }
    if (input && input.name === 'food_ids') { trackDayPick(input); return; }
    if (input && input.matches && input.matches('[data-stat-employee-checkbox]')) {
      var employeeId = Number(input.dataset.employeeId || 0);
      var person = (state.reportEmployeeResults || []).find(function (item) { return Number(item.id) === employeeId; });
      var selectedPeople = state.reportSelectedEmployees || [];
      var selectedIndex = selectedPeople.findIndex(function (item) { return Number(item.id) === employeeId; });
      if (input.checked && selectedIndex < 0) {
        if (selectedPeople.length >= 100) { input.checked = false; notify('حداکثر ۱۰۰ پرسنل قابل انتخاب است.', true); return; }
        if (person) selectedPeople.push(person);
      } else if (!input.checked && selectedIndex >= 0) selectedPeople.splice(selectedIndex, 1);
      state.reportSelectedEmployees = selectedPeople;
      state.statisticsLoaded = false; state.statistics = [];
      render();
      return;
    }
    if (!input || input.name !== 'statistics_mode') return;
    var selectedMode = ['employee', 'selected'].includes(input.value) ? input.value : 'food';
    var form = input.form;
    var formData = form ? new FormData(form) : null;
    var fromDate = formData ? normalizeIsoDate(formData.get('from')) : state.statisticsFrom;
    var toDate = formData ? normalizeIsoDate(formData.get('to')) : state.statisticsTo;
    state.statisticsMode = selectedMode;
    if (fromDate) state.statisticsFrom = fromDate;
    if (toDate) state.statisticsTo = toDate;
    state.error = '';
    if (fromDate && toDate && fromDate <= toDate && (selectedMode !== 'selected' || (state.reportSelectedEmployees || []).length)) {
      loadStatistics(fromDate, toDate, selectedMode);
    } else {
      state.statisticsRequestId++;
      state.statistics = [];
      state.statisticsLoaded = false;
      state.loadingStatistics = false;
      render();
    }
    if (selectedMode === 'selected' && !state.reportEmployeeResultsLoaded && !state.reportEmployeeSearchLoading) searchSelectedReportEmployees('');
  }

  function eventSubmit(event) {
    var form = event.target;
    if (form.id === 'fm-guest-edit-form') {
      event.preventDefault();
      saveGuestEdit(form);
      return;
    }
    if (form.id === 'fm-bulk-date-form') {
      event.preventDefault();
      var bulkData = new FormData(form);
      var bulkDate = normalizeIsoDate(bulkData.get('date'));
      var bulkMeal = String(bulkData.get('meal_type') || 'lunch') === 'dinner' ? 'dinner' : 'lunch';
      if (!bulkDate) { state.error = 'تاریخ غذا را از تقویم شمسی به‌درستی انتخاب کنید.'; render(); return; }
      if (state.bulk.operation === 'cancel') state.bulk.reason = String(bulkData.get('reason') || '').trim();
      else state.bulk.target = String(bulkData.get('target') || state.bulk.target || '');
      loadBulkSnapshot(bulkDate, bulkMeal); return;
    }
    if (form.id === 'fm-day-form') {
      event.preventDefault(); saveDay(false); return;
    }
    if (form.id === 'fm-catalog-add') {
      event.preventDefault(); saveCatalog(form); return;
    }
    if (form.matches('[data-fm-catalog-edit]')) {
      event.preventDefault(); saveCatalog(form); return;
    }
    if (form.id === 'fm-reconciliation-filter') {
      event.preventDefault();
      var recFilter = new FormData(form);
      var recFrom = normalizeIsoDate(recFilter.get('from'));
      var recTo = normalizeIsoDate(recFilter.get('to'));
      var recMeal = String(recFilter.get('meal_type') || 'all');
      if (!recFrom || !recTo) { state.error = 'بازهٔ تاریخ شمسی را به‌درستی وارد کنید.'; render(); return; }
      if (recFrom > recTo) { state.error = 'تاریخ پایان باید برابر یا پس از شروع باشد.'; render(); return; }
      state.reconciliationFrom = recFrom; state.reconciliationTo = recTo;
      state.reconciliationMealType = ['all', 'lunch', 'dinner'].includes(recMeal) ? recMeal : 'all';
      state.reconciliationTab = 'daily';
      loadReconciliation(recFrom, recTo, state.reconciliationMealType, state.reconciliationMonth); return;
    }
    if (form.id === 'fm-reconciliation-invoice-filter') {
      event.preventDefault();
      var invoiceMonth = normalizeJalaliMonth(new FormData(form).get('month'));
      if (!invoiceMonth) { state.error = 'ماه شمسی را به‌شکل سال/ماه وارد کنید.'; render(); return; }
      state.reconciliationMonth = invoiceMonth; state.reconciliationTab = 'invoice';
      loadReconciliation(state.reconciliationFrom, state.reconciliationTo, state.reconciliationMealType, invoiceMonth); return;
    }
    if (form.id === 'fm-reconciliation-form') {
      event.preventDefault();
      var recAction = event.submitter && event.submitter.dataset.reconciliationAction === 'close' ? 'close' : 'order';
      saveReconciliationForm(form, recAction); return;
    }
    if (form.id === 'fm-invoice-prices-form') {
      event.preventDefault();
      var modal = state.invoicePriceModal;
      if (!modal || state.invoiceUploading) return;
      var entries = [], missing = false;
      modal.foods.forEach(function(food){
        var input = form.elements['price_'+food.food_id];
        var raw = input ? input.value : '';
        modal.values[food.food_id] = raw;
        var digits = invoicePriceDigits(raw);
        if (!digits || digits.length > 12) { missing = true; return; }
        entries.push({food_id:Number(food.food_id),price_irr:digits});
      });
      if (missing) { modal.error='قیمت ریالی همهٔ غذاها باید عدد صحیح مثبت و حداکثر ۱۲ رقم باشد.'; render(); return; }
      uploadReconciliationInvoice(form,entries);
      return;
    }
    if (form.id === 'fm-invoice-form') { event.preventDefault(); uploadReconciliationInvoice(form); return; }
    if (form.id === 'fm-delivery-date') {
      event.preventDefault();
      var picked = normalizeIsoDate(new FormData(form).get('date'));
      if (!picked) { state.error = 'تاریخ معتبری انتخاب کنید.'; render(); return; }
      state.deliveredReportDate = picked;
      state.deliveredReportRange = '';
      state.error = '';
      loadPrintedDeliveryReport(picked, picked);
      return;
    }
    if (form.id === 'fm-orders-date') {
      event.preventDefault();
      var orderDate = normalizeIsoDate(new FormData(form).get('date'));
      if (!orderDate) { state.error = 'تاریخ روز را به‌درستی انتخاب کنید.'; render(); return; }
      state.error = ''; state.selectedDate = orderDate; state.ordersDate = orderDate; loadOrders(orderDate); return;
    }
    if (form.id === 'fm-group-orders-form') {
      event.preventDefault();
      var groupForm = new FormData(form);
      var groupDate = normalizeIsoDate(groupForm.get('date'));
      var groupId = String(groupForm.get('group_id') || '');
      if (!groupDate || !groupId) { state.error = 'گروه غذا و تاریخ روز را به‌درستی انتخاب کنید.'; render(); return; }
      state.error = '';
      loadGroupOrders(groupId, groupDate);
      return;
    }
    if (form.id === 'fm-statistics-date') {
      event.preventDefault();
      var statisticsForm = new FormData(form);
      var fromDate = normalizeIsoDate(statisticsForm.get('from'));
      var toDate = normalizeIsoDate(statisticsForm.get('to'));
      var statisticsMode = String(statisticsForm.get('statistics_mode') || state.statisticsMode || 'food');
      if (!['food', 'employee', 'selected'].includes(statisticsMode)) { state.error = 'نوع گزارش را انتخاب کنید.'; render(); return; }
      if (statisticsMode === 'selected' && !(state.reportSelectedEmployees || []).length) { state.error = 'برای گزارش، دست‌کم یک پرسنل را از فهرست انتخاب کنید.'; render(); return; }
      if (!fromDate || !toDate) { state.error = 'تاریخ شروع و پایان را به‌درستی انتخاب کنید.'; render(); return; }
      if (fromDate > toDate) { state.error = 'تاریخ پایان باید برابر یا پس از تاریخ شروع باشد.'; render(); return; }
      var spanDays = (Date.parse(toDate + 'T00:00:00Z') - Date.parse(fromDate + 'T00:00:00Z')) / 86400000;
      if (spanDays > 366) { state.error = 'بازهٔ آمار حداکثر یک سال است.'; render(); return; }
      state.error = ''; state.statisticsFrom = fromDate; state.statisticsTo = toDate; state.statisticsMode = statisticsMode; loadStatistics(fromDate, toDate, statisticsMode); return;
    }
  }

  function mount() {
    var nextRoot = document.getElementById('food-menu-root');
    if (root !== nextRoot) reportDraft = false;
    root = nextRoot;
    if (!root) return;
    state.embeddedMode = String(root.dataset.fmMode || '');
    if (root.dataset.fmMounted === '1') {
      // تب عوض شده؛ دیتای پنل جدید را لود کن، ولی لیسنرها را دوباره وصل نکن.
      if (state.embeddedMode) loadEmbedded();
      render();
      return;
    }
    root.dataset.fmMounted = '1';
    root.addEventListener('click', function(e){if(e.target.closest('button')){reportDraft=false;reportRenderPending=false;}}, true);
    root.addEventListener('click', emergencyClick);
    root.addEventListener('click', eventClick);
    root.addEventListener('change', eventChange);
    function rememberInvoiceInput(e) {
      var input = e.target;
      if (!input || !input.form) return;
      if (input.form.id === 'fm-invoice-prices-form' && state.invoicePriceModal && /^price_[0-9]+$/.test(input.name)) {
        groupInvoiceInput(input);
        state.invoicePriceModal.values[input.name.slice(6)] = input.value;
      }
      if (input.form.id !== 'fm-invoice-form' || !input.name) return;
      if (input.name === 'file') state.invoiceFile = input.files[0] || null;
      else {
        if (input.name === 'amount_irr') groupInvoiceInput(input);
        state.invoiceDraft[input.name] = input.value;
      }
    }
    root.addEventListener('input', rememberInvoiceInput);
    root.addEventListener('change', rememberInvoiceInput);
    root.addEventListener('input', guestActualLiveSumListener);
    root.addEventListener('input', leftoverLiveInput);
    root.addEventListener('input', daySearchInput);
    root.addEventListener('input', function(e){if(e.target && e.target.closest('#fm-orders-date,#fm-group-orders-form,#fm-statistics-date,#fm-delivery-date,#fm-reconciliation-filter,#fm-reconciliation-form,#fm-invoice-form')) reportDraft=true;});
    root.addEventListener('focusout', function(){setTimeout(function(){if(reportRenderPending&&!reportDraft&&!reportInputFocused()){reportRenderPending=false;render();}},0);});
    root.addEventListener('submit', function(){reportDraft=false;reportRenderPending=false;});
    root.addEventListener('submit', eventSubmit);
    var current = state.selectedDate ? jalaliMonthFromIso(state.selectedDate) : null;
    if (current) { state.year = current[0]; state.month = current[1]; }
    render();
    refreshAll();
  }

  var reportDraft = false, reportRenderPending = false;
  function reportInputFocused() { var el = document.activeElement; return !!(root && el && root.contains(el) && el.matches('input,select,textarea')); }
  function safeReportRender() { if (reportDraft || reportInputFocused()) { reportRenderPending = true; return; } reportRenderPending = false; render(); }
  // گزارش‌ها دیگر خودکار رفرش نمی‌شوند؛ کاربر با دکمهٔ «نمایش گزارش» تازه می‌کند (درخواست مالک).
  global.FoodMenuUI = {
    html: function (mode) {
      var attr = mode ? ' data-fm-mode="' + String(mode).replace(/[^a-z]/g, '') + '"' : '';
      return '<div id="food-menu-root"' + attr + '><div class="fm-card fm-spinner">در حال آمادهسازی…</div></div>';
    },
    mount: mount,
  };
  if (typeof document !== 'undefined') document.dispatchEvent(new Event('food-menu-ready'));
  if (typeof module !== 'undefined' && module.exports) module.exports = global.FoodMenuUI;
})(typeof window !== 'undefined' ? window : globalThis);
