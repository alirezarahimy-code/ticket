(function () {
  'use strict';

  function normDigits(s) {
    return String(s || '').replace(/[۰-۹٠-٩]/g, function (d) {
      var fa = '۰۱۲۳۴۵۶۷۸۹'.indexOf(d);
      if (fa !== -1) return String(fa);
      var ar = '٠١٢٣٤٥٦٧٨٩'.indexOf(d);
      return ar !== -1 ? String(ar) : d;
    });
  }

  function initFleetUi() {
    // 1. Auto-fill Persian origin/destination labels when selecting a saved destination on new-request.
    function syncSelectLabel(selId, inpId) {
      var sel = document.getElementById(selId);
      var inp = document.getElementById(inpId);
      if (!sel || !inp) return;
      var apply = function () {
        var opt = sel.options[sel.selectedIndex];
        if (opt && opt.dataset && opt.dataset.title && (!inp.value || inp.dataset.auto === '1')) {
          inp.value = opt.dataset.title;
          inp.dataset.auto = '1';
        }
      };
      sel.addEventListener('change', apply);
      inp.addEventListener('input', function () {
        inp.dataset.auto = '0';
      });
      apply();
    }

    syncSelectLabel('fOriginGeo', 'fOriginLabel');
    syncSelectLabel('fDestGeo', 'fDestLabel');

    // 2. Auto-submit filter dropdowns (replaces inline onchange blocked by strict CSP).
    document.querySelectorAll('select[data-auto-submit="1"]').forEach(function (sel) {
      sel.addEventListener('change', function () {
        if (sel.form) sel.form.submit();
      });
    });

    // 3. Sync driver's default vehicle_id hidden field on transfer & executive-run forms (CSP-safe).
    document.querySelectorAll('select[data-sync-vehicle="1"]').forEach(function (sel) {
      var applyVehicle = function () {
        var opt = sel.options[sel.selectedIndex];
        var vid = (opt && opt.dataset && opt.dataset.vid) ? opt.dataset.vid : '';
        var target = sel.form ? sel.form.querySelector('input[name="vehicle_id"]') : null;
        if (target) target.value = vid;
      };
      sel.addEventListener('change', applyVehicle);
      applyVehicle();
    });

    // 4. Print trip voucher button (CSP-safe replacement for inline onclick="window.print()").
    document.querySelectorAll('[data-print-btn="1"]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        window.print();
      });
    });

    // 5. Enhance [data-fleet-dt="1"] into paired Jalali calendar picker + HH:MM time selector.
    document.querySelectorAll('input[data-fleet-dt="1"]').forEach(function (orig) {
      if (orig.dataset.fleetDtBound === '1') return;
      orig.dataset.fleetDtBound = '1';

      var isReq = orig.required;
      var raw = normDigits(orig.value).trim();
      var initDate = '';
      var initTime = '';
      var m = raw.match(/^(\d{4}[\/\-]\d{1,2}[\/\-]\d{1,2})[\sT]+(\d{1,2}:\d{2})/);
      if (m) {
        initDate = m[1].replace(/-/g, '/');
        initTime = m[2].length === 4 ? ('0' + m[2]) : m[2];
      } else if (/^\d{4}[\/\-]\d{1,2}[\/\-]\d{1,2}$/.test(raw)) {
        initDate = raw.replace(/-/g, '/');
        initTime = '08:00';
      }

      var pair = document.createElement('div');
      pair.className = 'fleet-dt-pair';

      var pickerWrap = document.createElement('div');
      pickerWrap.className = 'jalali-picker fleet-dt-date-wrap';
      pickerWrap.setAttribute('data-jalali-picker', '');

      var dateInp = document.createElement('input');
      dateInp.type = 'text';
      dateInp.className = 'fleet-dt-date';
      dateInp.value = initDate;
      dateInp.placeholder = '۱۴۰۵/۰۹/۱۵';
      dateInp.autocomplete = 'off';
      dateInp.dir = 'ltr';
      dateInp.required = isReq;
      dateInp.setAttribute('aria-label', 'تاریخ شمسی');
      if (orig.id) {
        dateInp.id = orig.id + '_date';
        var lbl = document.querySelector('label[for="' + orig.id + '"]');
        if (lbl) lbl.setAttribute('for', dateInp.id);
      }

      var trigger = document.createElement('button');
      trigger.type = 'button';
      trigger.className = 'calendar-trigger';
      trigger.setAttribute('aria-label', 'بازکردن تقویم شمسی');
      trigger.textContent = '▦';

      var cal = document.createElement('div');
      cal.className = 'jalali-calendar';
      cal.hidden = true;

      pickerWrap.appendChild(dateInp);
      pickerWrap.appendChild(trigger);
      pickerWrap.appendChild(cal);

      var timeInp = document.createElement('input');
      timeInp.type = 'time';
      timeInp.className = 'fleet-dt-time';
      timeInp.value = initTime;
      timeInp.dir = 'ltr';
      timeInp.required = isReq;
      timeInp.setAttribute('aria-label', 'ساعت');

      pair.appendChild(pickerWrap);
      pair.appendChild(timeInp);

      orig.type = 'hidden';
      orig.required = false;
      orig.parentNode.insertBefore(pair, orig.nextSibling);

      var syncCombined = function () {
        var d = normDigits(dateInp.value).trim().replace(/-/g, '/');
        var t = normDigits(timeInp.value).trim();
        if (d && !t) {
          t = '08:00';
          timeInp.value = t;
        }
        orig.value = (d && t) ? (d + ' ' + t) : '';
      };

      dateInp.addEventListener('input', syncCombined);
      dateInp.addEventListener('change', syncCombined);
      timeInp.addEventListener('input', syncCombined);
      timeInp.addEventListener('change', syncCombined);
      if (orig.form) {
        orig.form.addEventListener('submit', syncCombined);
      }

      if (window.ItsmJalali && typeof window.ItsmJalali.bindPicker === 'function') {
        window.ItsmJalali.bindPicker(pickerWrap);
      }
      syncCombined();
    });

    // 6. Toggle return-at requirement AFTER .fleet-dt-pair exists (supports both new-request & request-detail edit).
    document.querySelectorAll('input[type="checkbox"][name="return_required"]').forEach(function (retCheck) {
      var form = retCheck.form;
      var retInput = form ? form.querySelector('input[name="return_at"]') : null;
      if (!retInput) return;
      var syncRet = function () {
        var on = Boolean(retCheck.checked);
        var wrap = retInput.nextElementSibling;
        if (wrap && wrap.classList && wrap.classList.contains('fleet-dt-pair')) {
          wrap.querySelectorAll('input').forEach(function (sub) {
            sub.required = on;
          });
        } else if (retInput.type !== 'hidden') {
          retInput.required = on;
        }
      };
      retCheck.addEventListener('change', syncRet);
      syncRet();
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initFleetUi);
  } else {
    initFleetUi();
  }
})();
