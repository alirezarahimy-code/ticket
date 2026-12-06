// Offline Tehran & Alborz Fleet Map UI
// Focused strictly on: viewing org destinations & main roads/landmarks,
// picking origin / waypoints / destination, computing vehicle route + distance/duration,
// sending origin/destination to the request form, and saving destination pins.

const csrf = document.getElementById('fleetMapCsrf')?.value || '';
const canRoute = document.getElementById('fleetMapCanRoute')?.value === '1';
const canPin = document.getElementById('fleetMapCanPin')?.value === '1';
const canCreateReq = document.getElementById('fleetMapCanCreateReq')?.value === '1';
const geoConfigured = document.getElementById('fleetMapGeoConfigured')?.value === '1';
const assetsReady = document.getElementById('fleetMapAssetsReady')?.value === '1';
const fontsReady = document.getElementById('fleetMapFontsReady')?.value === '1';

const destFilterEl = document.getElementById('fleetMapDestFilter');
const destListEl = document.getElementById('fleetMapDestList');
const searchForm = document.getElementById('fleetMapSearchForm');
const queryInput = document.getElementById('fleetMapQuery');
const searchStatus = document.getElementById('fleetMapSearchStatus');
const resultsEl = document.getElementById('fleetMapResults');
const routeStopsEl = document.getElementById('fleetMapRouteStops');
const routeStatus = document.getElementById('fleetMapRouteStatus');
const metricsEl = document.getElementById('fleetMapMetrics');
const distanceEl = document.getElementById('fleetMapDistance');
const durationEl = document.getElementById('fleetMapDuration');
const profileSelect = document.getElementById('fleetMapProfile');
const calcBtn = document.getElementById('fleetMapCalculate');
const swapBtn = document.getElementById('fleetMapSwap');
const clearBtn = document.getElementById('fleetMapClear');
const prefillLink = document.getElementById('fleetMapUseInRequest');
const coordsEl = document.getElementById('fleetMapCoordinates');
const savePinBtn = document.getElementById('fleetMapSavePin');
const pinStatus = document.getElementById('fleetMapPinStatus');
const pinRetryWrap = document.getElementById('fleetMapPinRetryWrap');
const pickHomeMode = document.getElementById('fleetMapPickHome')?.value === '1';
const saveHomePinBtn = document.getElementById('fleetMapSaveHomePin');
const homePinStatus = document.getElementById('fleetMapHomePinStatus');
const useHomeLink = document.getElementById('fleetMapUseHomeLink');

const routeStops = []; // { geo_ref, label, is_org_destination, longitude?, latitude? }
let orgDestinations = [];
let pendingPinCoords = null;
let lastUnpublishedRef = null;
let map = null;
let maplibregl = null;
let selectedMarker = null;
const savedMarkers = [];
const stopMarkers = [];
const resolvedCache = new Map();

function setStatus(el, text, state = '') {
  if (!el) return;
  el.textContent = text;
  if (state) el.dataset.state = state;
  else delete el.dataset.state;
}

function decodePolyline6(encoded) {
  if (typeof encoded !== 'string' || encoded.length === 0) return [];
  const coords = [];
  let index = 0;
  let lat = 0;
  let lng = 0;
  const len = encoded.length;
  while (index < len) {
    let result = 0;
    let shift = 0;
    let byte = 0;
    do {
      if (index >= len) return coords;
      byte = encoded.charCodeAt(index++) - 63;
      result |= (byte & 0x1f) << shift;
      shift += 5;
      if (shift > 35) return coords;
    } while (byte >= 0x20);
    lat += (result & 1) ? ~(result >> 1) : (result >> 1);

    result = 0;
    shift = 0;
    do {
      if (index >= len) return coords;
      byte = encoded.charCodeAt(index++) - 63;
      result |= (byte & 0x1f) << shift;
      shift += 5;
      if (shift > 35) return coords;
    } while (byte >= 0x20);
    lng += (result & 1) ? ~(result >> 1) : (result >> 1);

    const lonDeg = lng / 1e6;
    const latDeg = lat / 1e6;
    if (Number.isFinite(lonDeg) && Number.isFinite(latDeg) && Math.abs(latDeg) <= 90 && Math.abs(lonDeg) <= 180) {
      coords.push([lonDeg, latDeg]);
    }
  }
  return coords;
}

function formatDistanceFa(meters) {
  if (!Number.isFinite(meters) || meters < 0) return '—';
  if (meters < 1000) return `${Math.round(meters)} متر`;
  return `${(meters / 1000).toFixed(1)} کیلومتر`;
}

function formatDurationFa(seconds) {
  if (!Number.isFinite(seconds) || seconds < 0) return '—';
  const mins = Math.max(1, Math.round(seconds / 60));
  if (mins < 60) return `${mins} دقیقه`;
  const h = Math.floor(mins / 60);
  const m = mins % 60;
  return m > 0 ? `${h} ساعت و ${m} دقیقه` : `${h} ساعت`;
}

async function apiJson(url, options = {}) {
  const headers = { ...(options.headers || {}) };
  if (options.method && options.method !== 'GET') {
    headers['Content-Type'] = 'application/json';
    headers['X-CSRF-Token'] = csrf;
  }
  const resp = await fetch(url, { credentials: 'same-origin', ...options, headers });
  let payload = null;
  try { payload = await resp.json(); } catch { payload = null; }
  if (!resp.ok || !payload || payload.ok === false) {
    throw new Error(payload?.error || `خطا در ارتباط با سرور (کد ${resp.status})`);
  }
  return payload;
}

async function resolvePointCoords(geoRef) {
  const key = String(geoRef || '').toLowerCase();
  if (!key || !geoConfigured) return null;
  if (resolvedCache.has(key)) return resolvedCache.get(key);
  try {
    const data = await apiJson('fleet-map-api.php?action=resolve', {
      method: 'POST',
      body: JSON.stringify({ geo_refs: [key] }),
    });
    const item = data?.result?.items?.[0];
    if (item && Number.isFinite(Number(item.longitude)) && Number.isFinite(Number(item.latitude))) {
      const point = { longitude: Number(item.longitude), latitude: Number(item.latitude), label: item.label || '' };
      resolvedCache.set(key, point);
      return point;
    }
  } catch {
    return null;
  }
  return null;
}

function clearRouteLayer() {
  if (!map || !map.getSource('fleet-route')) return;
  map.getSource('fleet-route').setData({ type: 'FeatureCollection', features: [] });
}

function syncStopMarkers() {
  while (stopMarkers.length) {
    const m = stopMarkers.pop();
    try { m.remove(); } catch {}
  }
  if (!map || !maplibregl) return;
  routeStops.forEach((stop, idx) => {
    if (!Number.isFinite(stop.longitude) || !Number.isFinite(stop.latitude)) return;
    const isFirst = idx === 0;
    const isLast = routeStops.length >= 2 && idx === routeStops.length - 1;
    const color = isFirst ? '#16a34a' : (isLast ? '#dc2626' : '#d97706');
    const marker = new maplibregl.Marker({ color })
      .setLngLat([stop.longitude, stop.latitude])
      .setPopup(new maplibregl.Popup({ offset: 18 }).setText(`${isFirst ? 'مبدأ' : (isLast ? 'مقصد' : `توقف ${idx}`)}: ${stop.label}`))
      .addTo(map);
    stopMarkers.push(marker);
  });
}

function updatePrefillLink() {
  if (!prefillLink || !canCreateReq) return;
  if (routeStops.length >= 2 && routeStops[0].is_org_destination && routeStops[routeStops.length - 1].is_org_destination) {
    const origin = routeStops[0];
    const dest = routeStops[routeStops.length - 1];
    const params = new URLSearchParams({
      page: 'new-request',
      origin_geo: origin.geo_ref,
      dest_geo: dest.geo_ref,
    });
    prefillLink.href = `fleet.php?${params.toString()}`;
    prefillLink.hidden = false;
  } else {
    prefillLink.hidden = true;
  }
}

function renderRouteStops() {
  if (!routeStopsEl) return;
  routeStopsEl.replaceChildren();
  routeStops.forEach((stop, idx) => {
    const li = document.createElement('li');
    const info = document.createElement('div');
    const isFirst = idx === 0;
    const isLast = routeStops.length >= 2 && idx === routeStops.length - 1;
    const tag = document.createElement('span');
    tag.className = `fleet-map-stop-tag ${isFirst ? 'origin' : (isLast ? 'dest' : 'wp')}`;
    tag.textContent = isFirst ? 'مبدأ' : (isLast ? 'مقصد' : `توقف ${idx}`);
    const label = document.createElement('span');
    label.textContent = ` ${stop.label}`;
    info.append(tag, label);
    const removeBtn = document.createElement('button');
    removeBtn.type = 'button';
    removeBtn.className = 'button secondary';
    removeBtn.textContent = 'حذف';
    removeBtn.style.padding = '3px 7px';
    removeBtn.style.fontSize = '0.75rem';
    removeBtn.addEventListener('click', () => {
      routeStops.splice(idx, 1);
      clearRouteLayer();
      if (metricsEl) metricsEl.hidden = true;
      renderRouteStops();
    });
    li.append(info, removeBtn);
    routeStopsEl.append(li);
  });
  syncStopMarkers();
  updatePrefillLink();
  if (calcBtn) calcBtn.disabled = !(canRoute && geoConfigured && routeStops.length >= 2);
  if (routeStops.length < 2) {
    setStatus(routeStatus, 'حداقل دو نقطه (مبدأ و مقصد) انتخاب کنید.');
  } else if (!geoConfigured) {
    setStatus(routeStatus, 'مبدأ و مقصد انتخاب شدند. برای محاسبه مسافت و زمان، سرویس نقشه را از تنظیمات فعال کنید.');
  } else {
    setStatus(routeStatus, `${routeStops.length} نقطه آماده محاسبه مسیر است.`);
  }
}

async function addRouteStop(item, mode = 'append') {
  if (routeStops.length >= 12 && mode === 'append') {
    setStatus(routeStatus, 'حداکثر ۱۲ نقطه در یک مسیر مجاز است.', 'error');
    return;
  }
  const ref = String(item.geo_ref || '').toLowerCase();
  const stopObj = {
    geo_ref: ref,
    label: item.label || item.title || ref,
    is_org_destination: Boolean(item.is_org_destination),
    longitude: Number.isFinite(Number(item.longitude)) ? Number(item.longitude) : undefined,
    latitude: Number.isFinite(Number(item.latitude)) ? Number(item.latitude) : undefined,
  };
  if (mode === 'origin') {
    if (routeStops.length === 0) routeStops.push(stopObj);
    else routeStops[0] = stopObj;
  } else if (mode === 'dest') {
    if (routeStops.length === 0) routeStops.push(stopObj);
    else if (routeStops.length === 1) routeStops.push(stopObj);
    else routeStops[routeStops.length - 1] = stopObj;
  } else {
    routeStops.push(stopObj);
  }
  clearRouteLayer();
  if (metricsEl) metricsEl.hidden = true;
  renderRouteStops();

  if (stopObj.longitude === undefined && geoConfigured) {
    const pt = await resolvePointCoords(ref);
    if (pt) {
      stopObj.longitude = pt.longitude;
      stopObj.latitude = pt.latitude;
      syncStopMarkers();
      if (map) map.flyTo({ center: [pt.longitude, pt.latitude], zoom: Math.max(map.getZoom(), 13) });
    }
  } else if (stopObj.longitude !== undefined && map) {
    map.flyTo({ center: [stopObj.longitude, stopObj.latitude], zoom: Math.max(map.getZoom(), 13) });
  }
}

function buildPlaceCard(item) {
  const card = document.createElement('div');
  card.className = 'fleet-map-result';
  const title = document.createElement('strong');
  title.textContent = item.label || item.title || 'مکان';
  if (item.destination_code) {
    const codeBadge = document.createElement('span');
    codeBadge.className = 'fleet-map-badge';
    codeBadge.textContent = item.destination_code;
    title.append(codeBadge);
  }
  if (item.is_restricted) {
    const rBadge = document.createElement('span');
    rBadge.className = 'fleet-map-badge restricted';
    rBadge.textContent = 'محدود';
    title.append(rBadge);
  }
  card.append(title);
  if (item.display_address) {
    const small = document.createElement('small');
    small.textContent = item.display_address;
    card.append(small);
  }
  const actions = document.createElement('div');
  actions.className = 'fleet-map-result-actions';

  const btnOrigin = document.createElement('button');
  btnOrigin.type = 'button';
  btnOrigin.className = 'button secondary';
  btnOrigin.textContent = 'تنظیم مبدأ';
  btnOrigin.addEventListener('click', () => addRouteStop(item, 'origin'));

  const btnDest = document.createElement('button');
  btnDest.type = 'button';
  btnDest.className = 'button';
  btnDest.textContent = 'تنظیم مقصد';
  btnDest.addEventListener('click', () => addRouteStop(item, 'dest'));

  const btnAdd = document.createElement('button');
  btnAdd.type = 'button';
  btnAdd.className = 'button secondary';
  btnAdd.textContent = '+ توقف';
  btnAdd.addEventListener('click', () => addRouteStop(item, 'append'));

  actions.append(btnOrigin, btnDest, btnAdd);
  card.append(actions);
  return card;
}

function renderOrgDestinations(filterText = '') {
  if (!destListEl) return;
  const q = filterText.trim().toLowerCase();
  const filtered = q
    ? orgDestinations.filter((d) =>
        (d.title || '').toLowerCase().includes(q)
        || (d.destination_code || '').toLowerCase().includes(q)
        || (d.display_address || '').toLowerCase().includes(q))
    : orgDestinations;
  destListEl.replaceChildren();
  if (!filtered.length) {
    const p = document.createElement('p');
    p.className = 'fleet-map-help';
    p.textContent = orgDestinations.length ? 'مقصدی با این فیلتر پیدا نشد.' : 'هنوز مقصد سازمانی فعالی ثبت نشده است.';
    destListEl.append(p);
    return;
  }
  filtered.forEach((item) => destListEl.append(buildPlaceCard(item)));
}

async function loadOrgDestinations() {
  if (!destListEl) return;
  try {
    const data = await apiJson('fleet-map-api.php?action=destinations');
    orgDestinations = Array.isArray(data?.result?.items) ? data.result.items : [];
    renderOrgDestinations(destFilterEl?.value || '');
  } catch (err) {
    destListEl.textContent = err.message || 'بارگذاری مقصدهای سازمانی ناموفق بود.';
  }
}

destFilterEl?.addEventListener('input', () => renderOrgDestinations(destFilterEl.value));

searchForm?.addEventListener('submit', async (ev) => {
  ev.preventDefault();
  const q = (queryInput?.value || '').trim();
  if (q.length < 2) {
    setStatus(searchStatus, 'حداقل دو حرف وارد کنید.', 'error');
    return;
  }
  setStatus(searchStatus, 'در حال جست‌وجو...');
  resultsEl?.replaceChildren();
  try {
    const data = await apiJson(`fleet-map-api.php?action=search&q=${encodeURIComponent(q)}&limit=15`);
    const items = Array.isArray(data?.result?.items) ? data.result.items : [];
    if (!items.length) {
      setStatus(searchStatus, 'نتیجه‌ای داخل محدوده تهران و البرز یافت نشد.');
      return;
    }
    const orgSet = new Set(orgDestinations.map((d) => d.geo_ref));
    items.forEach((it) => {
      const normalized = { ...it, is_org_destination: orgSet.has(String(it.geo_ref || '').toLowerCase()) };
      resultsEl?.append(buildPlaceCard(normalized));
    });
    setStatus(searchStatus, `${items.length} نتیجه یافت شد.`, 'ok');
  } catch (err) {
    setStatus(searchStatus, err.message, 'error');
  }
});

calcBtn?.addEventListener('click', async () => {
  if (routeStops.length < 2) {
    setStatus(routeStatus, 'حداقل دو نقطه برای محاسبه مسیر لازم است.', 'error');
    return;
  }
  calcBtn.disabled = true;
  setStatus(routeStatus, 'در حال محاسبه مسیر و زمان...');
  try {
    const data = await apiJson('fleet-map-api.php?action=route', {
      method: 'POST',
      body: JSON.stringify({
        geo_refs: routeStops.map((s) => s.geo_ref),
        profile: profileSelect?.value || 'auto',
      }),
    });
    const res = data.result || {};
    const distM = Number(res.distance_m);
    const durS = Number(res.duration_s);
    if (distanceEl) distanceEl.textContent = formatDistanceFa(distM);
    if (durationEl) durationEl.textContent = formatDurationFa(durS);
    if (metricsEl) metricsEl.hidden = false;

    const features = [];
    const bounds = maplibregl ? new maplibregl.LngLatBounds() : null;
    let hasBounds = false;
    (Array.isArray(res.legs) ? res.legs : []).forEach((leg, i) => {
      if (typeof leg.shape !== 'string' || !leg.shape) return;
      const lineCoords = decodePolyline6(leg.shape);
      if (lineCoords.length < 2) return;
      features.push({
        type: 'Feature',
        properties: { leg: i + 1 },
        geometry: { type: 'LineString', coordinates: lineCoords },
      });
      if (bounds) {
        lineCoords.forEach((c) => { bounds.extend(c); hasBounds = true; });
      }
    });
    if (map && map.getSource('fleet-route')) {
      map.getSource('fleet-route').setData({ type: 'FeatureCollection', features });
      if (hasBounds && bounds) {
        map.fitBounds(bounds, { padding: 48, maxZoom: 15 });
      }
    }
    const suffix = res.privacy_masked
      ? ' (هندسه مسیر به‌دلیل حفظ حریم خصوصی منزل مخفی شده است)'
      : (res.estimated ? ' (تخمین شهری — بدون گراف مسیریابی)' : (res.routing_engine === 'pgrouting' ? ' (مسیریابی بومی PostGIS · بدون ترافیک زنده)' : ' (بدون ترافیک زنده)'));
    setStatus(routeStatus, `مسیر محاسبه شد: ${formatDistanceFa(distM)} · ${formatDurationFa(durS)}${suffix}`, 'ok');
  } catch (err) {
    clearRouteLayer();
    if (metricsEl) metricsEl.hidden = true;
    setStatus(routeStatus, err.message, 'error');
  } finally {
    calcBtn.disabled = !(canRoute && geoConfigured && routeStops.length >= 2);
  }
});

swapBtn?.addEventListener('click', () => {
  if (routeStops.length < 2) return;
  routeStops.reverse();
  clearRouteLayer();
  if (metricsEl) metricsEl.hidden = true;
  renderRouteStops();
});

clearBtn?.addEventListener('click', () => {
  routeStops.length = 0;
  clearRouteLayer();
  if (metricsEl) metricsEl.hidden = true;
  renderRouteStops();
});

function renderRetryPublishButton(geoRef) {
  if (!pinRetryWrap) return;
  pinRetryWrap.replaceChildren();
  if (!geoRef) return;
  const retryBtn = document.createElement('button');
  retryBtn.type = 'button';
  retryBtn.className = 'button secondary';
  retryBtn.textContent = 'تلاش مجدد برای انتشار عمومی نقطه';
  retryBtn.style.marginTop = '6px';
  retryBtn.addEventListener('click', async () => {
    retryBtn.disabled = true;
    setStatus(pinStatus, 'در حال انتشار عمومی نقطه...');
    try {
      await apiJson('fleet-map-api.php?action=republish', {
        method: 'POST',
        body: JSON.stringify({ geo_ref: geoRef }),
      });
      lastUnpublishedRef = null;
      pinRetryWrap.replaceChildren();
      setStatus(pinStatus, 'انتشار عمومی مقصد با موفقیت کامل شد.', 'ok');
    } catch (err) {
      retryBtn.disabled = false;
      setStatus(pinStatus, err.message, 'error');
    }
  });
  pinRetryWrap.append(retryBtn);
}

savePinBtn?.addEventListener('click', async () => {
  if (!canPin || !pendingPinCoords) return;
  const codeEl = document.getElementById('fleetMapPinCode');
  const titleEl = document.getElementById('fleetMapPinTitle');
  const typeEl = document.getElementById('fleetMapPinType');
  const addrEl = document.getElementById('fleetMapPinAddress');
  const notesEl = document.getElementById('fleetMapPinNotes');
  const restEl = document.getElementById('fleetMapPinRestricted');

  savePinBtn.disabled = true;
  pinRetryWrap?.replaceChildren();
  setStatus(pinStatus, 'در حال ثبت مقصد جدید...');
  try {
    const data = await apiJson('fleet-map-api.php?action=pin', {
      method: 'POST',
      body: JSON.stringify({
        destination_code: (codeEl?.value || '')
          .replace(/[۰-۹]/g, (d) => String('۰۱۲۳۴۵۶۷۸۹'.indexOf(d)))
          .replace(/[٠-٩]/g, (d) => String('٠١٢٣٤٥٦٧٨٩'.indexOf(d)))
          .trim()
          .toUpperCase(),
        title: (titleEl?.value || '').trim(),
        destination_type: typeEl?.value || 'other',
        address_snapshot: (addrEl?.value || '').trim(),
        notes: (notesEl?.value || '').trim(),
        is_restricted: Boolean(restEl?.checked),
        latitude: pendingPinCoords.lat,
        longitude: pendingPinCoords.lng,
      }),
    });
    const saved = data.result || {};
    const savedTitle = (titleEl?.value || '').trim();
    // Keep a persistent saved marker on the map so the user sees the recorded destination.
    if (map && maplibregl) {
      const m = new maplibregl.Marker({ color: '#0f766e' })
        .setLngLat([pendingPinCoords.lng, pendingPinCoords.lat])
        .setPopup(new maplibregl.Popup({ offset: 18 }).setText(savedTitle || saved.geo_ref || 'مقصد ثبت‌شده'))
        .addTo(map);
      savedMarkers.push(m);
    }
    if (selectedMarker) { selectedMarker.remove(); selectedMarker = null; }
    pendingPinCoords = null;
    if (coordsEl) coordsEl.textContent = 'مقصد ذخیره شد؛ برای نقطه بعدی روی نقشه کلیک کنید.';
    if (codeEl) codeEl.value = '';
    if (titleEl) titleEl.value = '';
    if (addrEl) addrEl.value = '';
    if (notesEl) notesEl.value = '';
    if (restEl) restEl.checked = false;

    if (saved.published === false && saved.geo_ref) {
      lastUnpublishedRef = saved.geo_ref;
      setStatus(pinStatus, data.warning || 'مقصد ذخیره شد اما انتشار عمومی کامل نشد.', 'error');
      renderRetryPublishButton(lastUnpublishedRef);
    } else {
      setStatus(pinStatus, `مقصد «${savedTitle}» با موفقیت ثبت و منتشر شد.`, 'ok');
    }
    await loadOrgDestinations();
  } catch (err) {
    savePinBtn.disabled = !pendingPinCoords;
    setStatus(pinStatus, err.message, 'error');
  }
});

async function initVectorMap() {
  if (!assetsReady || !geoConfigured) return;
  const canvasEl = document.getElementById('fleetMapCanvas');
  if (!canvasEl) return;
  try {
    const mod = await import('./vendor/maplibre-gl/maplibre-gl.mjs');
    maplibregl = mod.default || mod;
    const workerUrl = new URL('./vendor/maplibre-gl/maplibre-gl-worker.mjs', import.meta.url).href;
    if (typeof maplibregl.setWorkerUrl === 'function') {
      maplibregl.setWorkerUrl(workerUrl);
    } else {
      maplibregl.workerUrl = workerUrl;
    }
    // Use an absolute URL because MapLibre fetches tiles inside a Web Worker;
    // append {z}/{x}/{y} literally after URL resolution so braces are not percent-encoded.
    const tileBase = new URL('fleet-map-api.php', window.location.href);
    tileBase.search = '';
    tileBase.hash = '';
    const tileTemplate = `${tileBase.href}?action=tile&z={z}&x={x}&y={y}`;

    const layers = [
      { id: 'bg', type: 'background', paint: { 'background-color': '#f1f5f9' } },
      {
        id: 'areas-fill',
        type: 'fill',
        source: 'tehran',
        'source-layer': 'areas',
        paint: {
          'fill-color': [
            'case',
            ['==', ['get', 'natural'], 'water'], '#bfdbfe',
            ['in', ['get', 'landuse'], ['literal', ['park', 'forest', 'grass']]], '#bbf7d0',
            ['==', ['get', 'leisure'], 'park'], '#bbf7d0',
            ['has', 'building'], '#cbd5e1',
            '#e2e8f0',
          ],
          'fill-opacity': 0.85,
        },
      },
      {
        id: 'boundaries-line',
        type: 'line',
        source: 'tehran',
        'source-layer': 'boundaries',
        paint: { 'line-color': '#64748b', 'line-width': 1.2, 'line-dasharray': [3, 2] },
      },
      {
        id: 'roads-minor',
        type: 'line',
        source: 'tehran',
        'source-layer': 'roads',
        minzoom: 12,
        paint: { 'line-color': '#ffffff', 'line-width': ['interpolate', ['linear'], ['zoom'], 12, 0.8, 16, 4] },
      },
      {
        id: 'roads-major',
        type: 'line',
        source: 'tehran',
        'source-layer': 'roads',
        filter: ['in', ['get', 'highway'], ['literal', ['motorway', 'trunk', 'primary', 'secondary', 'tertiary']]],
        paint: {
          'line-color': [
            'match', ['get', 'highway'],
            'motorway', '#f97316',
            'trunk', '#fb923c',
            'primary', '#facc15',
            'secondary', '#fde047',
            '#cbd5e1',
          ],
          'line-width': ['interpolate', ['linear'], ['zoom'], 8, 1, 13, 3.5, 16, 7],
        },
      },
      {
        id: 'points-circle',
        type: 'circle',
        source: 'tehran',
        'source-layer': 'points',
        minzoom: 12,
        paint: { 'circle-radius': 3, 'circle-color': '#0f766e', 'circle-stroke-color': '#fff', 'circle-stroke-width': 1 },
      },
    ];

    const style = {
      version: 8,
      sources: {
        tehran: {
          type: 'vector',
          tiles: [tileTemplate],
          minzoom: 7,
          maxzoom: 16,
          bounds: [50.15, 34.85, 53.25, 36.35],
        },
      },
      layers,
    };

    if (fontsReady) {
      // Optional text labels only when local font files exist (never fetches remote glyphs).
      style.sources.tehran.attribution = '© OpenStreetMap contributors';
    }

    canvasEl.replaceChildren();
    map = new maplibregl.Map({
      container: 'fleetMapCanvas',
      style,
      center: [51.389, 35.6892], // Tehran
      zoom: 11,
      minZoom: 7,
      maxZoom: 17,
      maxBounds: [[49.8, 34.6], [53.6, 36.6]],
    });
    map.addControl(new maplibregl.NavigationControl(), 'top-left');

    map.on('load', () => {
      map.addSource('fleet-route', {
        type: 'geojson',
        data: { type: 'FeatureCollection', features: [] },
      });
      map.addLayer({
        id: 'fleet-route-line',
        type: 'line',
        source: 'fleet-route',
        layout: { 'line-join': 'round', 'line-cap': 'round' },
        paint: { 'line-color': '#0284c7', 'line-width': 5, 'line-opacity': 0.9 },
      });
      syncStopMarkers();
    });

    map.on('click', (ev) => {
      const { lng, lat } = ev.lngLat;
      pendingPinCoords = { lng, lat };
      if (coordsEl) coordsEl.textContent = `${lat.toFixed(6)}, ${lng.toFixed(6)}`;
      if (selectedMarker) selectedMarker.remove();
      selectedMarker = new maplibregl.Marker({ color: '#2563eb' })
        .setLngLat([lng, lat])
        .addTo(map);
      if (savePinBtn && canPin) {
        savePinBtn.disabled = false;
        setStatus(pinStatus, 'نقطه انتخاب شد؛ کد و عنوان را وارد کرده و ذخیره کنید.');
      }
      if (saveHomePinBtn && pickHomeMode) {
        saveHomePinBtn.disabled = false;
        setStatus(homePinStatus, 'نقطه محرمانه انتخاب شد؛ برای ثبت و دریافت UUID کلیک کنید.');
      }
    });
  } catch (err) {
    canvasEl.textContent = `بارگذاری موتور نقشه آفلاین ممکن نشد: ${err.message}`;
  }
}

saveHomePinBtn?.addEventListener('click', async () => {
  if (!pendingPinCoords || !pickHomeMode) return;
  const labelEl = document.getElementById('fleetMapHomeLabel');
  const addrEl = document.getElementById('fleetMapHomeAddress');
  saveHomePinBtn.disabled = true;
  if (useHomeLink) useHomeLink.hidden = true;
  setStatus(homePinStatus, 'در حال ثبت محرمانه نقطه منزل...');
  try {
    const data = await apiJson('fleet-map-api.php?action=pin_home', {
      method: 'POST',
      body: JSON.stringify({
        label: (labelEl?.value || '').trim() || 'منزل عضو سرویس مدیران',
        address_snapshot: (addrEl?.value || '').trim(),
        latitude: pendingPinCoords.lat,
        longitude: pendingPinCoords.lng,
      }),
    });
    const ref = data.result?.geo_ref || '';
    if (!ref) throw new Error('شناسه مکانی بازگردانده نشد.');
    pendingPinCoords = null;
    if (selectedMarker) { selectedMarker.remove(); selectedMarker = null; }
    if (coordsEl) coordsEl.textContent = `UUID محرمانه: ${ref}`;
    if (useHomeLink) {
      useHomeLink.href = `fleet.php?page=executive-services&home_geo=${encodeURIComponent(ref)}`;
      useHomeLink.hidden = false;
    }
    setStatus(homePinStatus, `نقطه محرمانه منزل ذخیره شد (در جست‌وجوی عمومی نمایش داده نمی‌شود). شناسه: ${ref}`, 'ok');
  } catch (err) {
    saveHomePinBtn.disabled = !pendingPinCoords;
    setStatus(homePinStatus, err.message, 'error');
  }
});

loadOrgDestinations();
renderRouteStops();
initVectorMap();
