/**
 * Fleet Management UI behaviors (external script — 100% compatible with strict CSP).
 * Handles:
 *  - Optional saved-place quick-picker <-> manual text input sync
 *  - Paired Jalali calendar date picker + HH:MM time selector for [data-fleet-dt="1"]
 *  - Round-trip checkbox toggling return-at requirement & visual state
 *  - Internal page sub-tabs ([data-fleet-tab])
 *  - Drawer jump buttons ([data-open-drawer])
 *  - Auto-submit filter dropdowns ([data-auto-submit="1"])
 *  - Driver default vehicle sync on transfer / executive run forms ([data-sync-vehicle="1"])
 *  - Printable trip voucher button ([data-print-btn="1"])
 */
(function () {
  'use strict';

  function normDigits(val) {
    return String(val || '')
      .replace(/[۰-۹]/g, function (d) { return String('۰۱۲۳۴۵۶۷۸۹'.indexOf(d)); })
      .replace(/[٠-٩]/g, function (d) { return String('٠١٢٣٤٥٦٧٨٩'.indexOf(d)); });
  }

  function ready(fn) {
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', fn, { once: true });
    } else {
      fn();
    }
  }

  ready(function () {
    // 1. Optional saved-place quick-picker <-> manual text sync (origin, destination, waypoints, edit form).
    document.querySelectorAll('select[data-place-target]').forEach(function (sel) {
      var targetId = sel.getAttribute('data-place-target');
      var inp = targetId ? document.getElementById(targetId) : null;
      if (!inp) return;
      var applyFromSelect = function (overwriteIfManual) {
        var opt = sel.options[sel.selectedIndex];
        var title = (opt && opt.dataset && opt.dataset.title) ? opt.dataset.title : '';
        if (sel.value && title) {
          if (overwriteIfManual || inp.value.trim() === '' || inp.dataset.autoFilled === '1') {
            inp.value = title;
            inp.dataset.autoFilled = '1';
          }
        } else if (overwriteIfManual && inp.dataset.autoFilled === '1') {
          inp.value = '';
          inp.dataset.autoFilled = '0';
        }
      };
      sel.addEventListener('change', function () { applyFromSelect(true); });
      inp.addEventListener('input', function () {
        var opt = sel.options[sel.selectedIndex];
        var title = (opt && opt.dataset && opt.dataset.title) ? opt.dataset.title : '';
        if (sel.value && inp.value.trim() !== title) {
          inp.dataset.autoFilled = '0';
        }
      });
      if (sel.value && inp.value.trim() === '') {
        applyFromSelect(false);
      }
    });

    // 2. Auto-submit filter dropdowns (replaces inline onchange blocked by strict CSP).
    document.querySelectorAll('select[data-auto-submit="1"]').forEach(function (sel) {
      sel.addEventListener('change', function () {
        if (sel.form) sel.form.submit();
      });
    });

    // 3. Sync driver's default vehicle_id hidden field on transfer & executive-run forms.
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

    // 4. Print trip voucher button (CSP-safe replacement for inline onclick).
    document.querySelectorAll('[data-print-btn="1"]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        window.print();
      });
    });

    // 4b. Copy-to-clipboard buttons (e.g. offline drop folder path in settings).
    document.querySelectorAll('[data-copy-text]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var text = btn.getAttribute('data-copy-text') || '';
        if (!text) return;
        var orig = btn.textContent;
        var showDone = function () {
          btn.textContent = 'کپی شد ✓';
          window.setTimeout(function () { btn.textContent = orig; }, 1800);
        };
        if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
          navigator.clipboard.writeText(text).then(showDone, function () {
            window.prompt('مسیر پوشه را کپی کنید:', text);
          });
        } else {
          window.prompt('مسیر پوشه را کپی کنید:', text);
        }
      });
    });

    // 4c. Long-running offline installer submit button feedback (prevents double-submit).
    document.querySelectorAll('form[data-busy-form="1"]').forEach(function (form) {
      form.addEventListener('submit', function () {
        var btn = form.querySelector('button[type="submit"][data-busy-text]');
        if (!btn || btn.dataset.submitted === '1') return;
        btn.dataset.submitted = '1';
        btn.disabled = true;
        btn.textContent = btn.getAttribute('data-busy-text') || 'در حال اجرا...';
      });
    });

    // 5. Header buttons that open & scroll to a collapsible drawer (<details>).
    document.querySelectorAll('[data-open-drawer]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var id = btn.getAttribute('data-open-drawer');
        var el = id ? document.getElementById(id) : null;
        if (!el) return;
        el.open = true;
        el.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        var firstInput = el.querySelector('input:not([type="hidden"]), select, textarea');
        if (firstInput) firstInput.focus({ preventScroll: true });
      });
    });

    // 6. Lightweight internal sub-tabs ([data-fleet-tabs]).
    document.querySelectorAll('[data-fleet-tabs]').forEach(function (bar) {
      var buttons = bar.querySelectorAll('[data-fleet-tab]');
      if (!buttons.length) return;
      var activate = function (tabName) {
        buttons.forEach(function (b) {
          var isOn = b.getAttribute('data-fleet-tab') === tabName;
          b.classList.toggle('active', isOn);
          b.setAttribute('aria-selected', isOn ? 'true' : 'false');
        });
        document.querySelectorAll('[data-fleet-panel]').forEach(function (p) {
          p.hidden = p.getAttribute('data-fleet-panel') !== tabName;
        });
      };
      buttons.forEach(function (b) {
        b.addEventListener('click', function () {
          activate(b.getAttribute('data-fleet-tab'));
        });
      });
    });

    // 7. Enhance [data-fleet-dt="1"] into paired Jalali calendar picker + HH:MM time selector.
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

    // 8. Toggle return-at requirement & visual dim state AFTER .fleet-dt-pair exists.
    document.querySelectorAll('input[type="checkbox"][name="return_required"]').forEach(function (retCheck) {
      var form = retCheck.form;
      var retInput = form ? form.querySelector('input[name="return_at"]') : null;
      if (!retInput) return;
      var retBox = retInput.closest('.fleet-return-box');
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
        if (retBox) {
          retBox.classList.toggle('is-disabled', !on);
        }
      };
      retCheck.addEventListener('change', syncRet);
      syncRet();
    });
  });
})();
