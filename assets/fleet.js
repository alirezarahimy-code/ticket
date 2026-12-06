(function () {
  'use strict';

  // Auto-fill Persian origin/destination labels when selecting a saved destination on new-request.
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

  // Auto-submit filter dropdowns (replaces inline onchange blocked by strict CSP).
  document.querySelectorAll('select[data-auto-submit="1"]').forEach(function (sel) {
    sel.addEventListener('change', function () {
      if (sel.form) sel.form.submit();
    });
  });

  // Sync driver's default vehicle_id hidden field on transfer & executive-run forms (CSP-safe).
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
})();
