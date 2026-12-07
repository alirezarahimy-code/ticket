// Offline Tehran & Alborz Fleet Map UI
// Focused strictly on: viewing org destinations & main roads/landmarks,
// picking origin / waypoints / destination, computing vehicle route + distance/duration,
// sending origin/destination to the request form, and saving destination pins.

const csrf = document.getElementById('fleetMapCsrf')?.value || '';
const canRoute = document.getElementById('fleetMapCanRoute')?.value === '1';
const canPin = document.getElementById('fleetMapCanPin')?.value === '1';
const canCreateReq = document.getElementById('fleetMapCanCreateReq')?.value === '1';
const canManageSettings = document.getElementById('fleetMapCanManageSettings')?.value === '1';
const geoConfigured = document.getElementById('fleetMapGeoConfigured')?.value === '1';
const assetsReady = document.getElementById('fleetMapAssetsReady')?.value === '1';
const fontsReady = document.getElementById('fleetMapFontsReady')?.value === '1';
const vazirReady = document.getElementById('fleetMapVazirReady')?.value === '1';
const vazirSemiReady = document.getElementById('fleetMapVazirSemiReady')?.value === '1';
const notoReady = document.getElementById('fleetMapNotoReady')?.value === '1';
let tileCacheVer = document.getElementById('fleetMapTileVer')?.value || 'v1';

const layoutEl = document.getElementById('fleetMapLayout');
const canvasWrapEl = document.getElementById('fleetMapCanvasWrap');
const toggleSidebarBtn = document.getElementById('fleetMapToggleSidebar');
const layersBtn = document.getElementById('fleetMapLayersBtn');
const layersPanel = document.getElementById('fleetMapLayersPanel');
const layersCloseBtn = document.getElementById('fleetMapLayersClose');
const themeBtn = document.getElementById('fleetMapThemeBtn');
const jumpTehranBtn = document.getElementById('fleetMapJumpTehran');
const jumpKarajBtn = document.getElementById('fleetMapJumpKaraj');
const clearCacheBtn = document.getElementById('fleetMapClearCacheBtn');
const cacheStatusEl = document.getElementById('fleetMapCacheStatus');
const zoneBannerEl = document.getElementById('fleetMapZoneBanner');
const coordPillEl = document.getElementById('fleetMapCoordPill');

const destFilterEl = document.getElementById('fleetMapDestFilter');
const destListEl = document.getElementById('fleetMapDestList');
const searchForm = document.getElementById('fleetMapSearchForm');
const queryInput = document.getElementById('fleetMapQuery');
const queryClearBtn = document.getElementById('fleetMapQueryClear');
const searchStatus = document.getElementById('fleetMapSearchStatus');
const resultsEl = document.getElementById('fleetMapResults');
const defaultSearchPrompt = geoConfigured
  ? 'حداقل دو حرف بنویسید تا نتایج به‌صورت زنده در فهرست و با پین مشکی روی نقشه نمایش داده شوند.'
  : 'برای جست‌وجوی OSM، سرویس مکانی باید فعال باشد.';
const routeStopsEl = document.getElementById('fleetMapRouteStops');
const routeStatus = document.getElementById('fleetMapRouteStatus');
const metricsEl = document.getElementById('fleetMapMetrics');
const distanceEl = document.getElementById('fleetMapDistance');
const durationEl = document.getElementById('fleetMapDuration');
const profileSelect = document.getElementById('fleetMapProfile');
const preferenceSelect = document.getElementById('fleetMapPreference');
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

const routeStops = []; // { geo_ref, label, address?, is_org_destination, longitude?, latitude? }
let orgDestinations = [];
let pendingPinCoords = null;
let lastUnpublishedRef = null;
let map = null;
let maplibregl = null;
let selectedMarker = null;
const savedMarkers = [];
const stopMarkers = [];
const searchMarkers = []; // { key, item, marker, pinEl, cardEl }
let activeSearchKey = null;
let searchDebounceTimer = null;
let searchAbortCtrl = null;
let searchSeq = 0;
let reverseAbortCtrl = null;
let reverseSeq = 0;
const resolvedCache = new Map();
let currentRouteGeoJson = { type: 'FeatureCollection', features: [] };
let activePopup = null;
let activePopupKind = ''; // 'search' | 'click' | 'stop' | ''
let lastPillCoords = { lat: 35.6892, lng: 51.3890 };
let zonesGeoJson = null;
let zonesSourceMap = { traffic: 'approx', pollution: 'approx' };

const KIND_LABELS_FA = {
  destination: 'مقصد سازمانی',
  street: 'خیابان / معبر',
  city: 'شهر',
  town: 'شهر / شهرک',
  suburb: 'محله / منطقه',
  quarter: 'محله',
  neighbourhood: 'محله',
  district: 'منطقه',
  square: 'میدان',
  station: 'ایستگاه مترو / قطار',
  subway_entrance: 'ورودی مترو',
  halt: 'ایستگاه',
  tram_stop: 'ایستگاه تراموا',
  bus_station: 'پایانه اتوبوس',
  bus_stop: 'ایستگاه اتوبوس',
  terminal: 'پایانه',
  hospital: 'بیمارستان',
  clinic: 'درمانگاه',
  pharmacy: 'داروخانه',
  doctors: 'مرکز پزشکی',
  university: 'دانشگاه',
  college: 'دانشکده / مرکز آموزش',
  school: 'مدرسه',
  government: 'اداره دولتی',
  ministry: 'وزارتخانه',
  townhall: 'شهرداری',
  courthouse: 'دادگستری / دادگاه',
  embassy: 'سفارتخانه',
  police: 'کلانتری / انتظامی',
  fire_station: 'آتش‌نشانی',
  military: 'مرکز نظامی',
  bank: 'بانک',
  park: 'بوستان / پارک',
  garden: 'باغ',
  stadium: 'ورزشگاه',
  marketplace: 'بازار / میدان میوه',
  fuel: 'جایگاه سوخت',
  parking: 'پارکینگ',
  place_of_worship: 'مکان مذهبی',
  mosque: 'مسجد',
  hotel: 'هتل',
  museum: 'موزه',
  library: 'کتابخانه',
  cinema: 'سینما',
  theatre: 'تئاتر',
  aerodrome: 'فرودگاه',
  office: 'اداری',
  place: 'مکان',
};

function getKindLabelFa(item) {
  if (item?.is_org_destination) return 'مقصد سازمانی';
  const k = String(item?.kind || '').toLowerCase();
  if (k && KIND_LABELS_FA[k]) return KIND_LABELS_FA[k];
  return 'مکان عمومی';
}

function formatPlaceAddress(item) {
  const parts = [];
  const seen = new Set();
  const norm = (s) => String(s || '').replace(/[\u200c\s،,]+/g, '').trim().toLowerCase();
  const labelKey = norm(item?.label || item?.title || '');
  [item?.region_label, item?.display_address].forEach((raw) => {
    const t = String(raw || '').trim();
    if (!t) return;
    t.split(/[،,]+/).forEach((seg) => {
      const s = seg.trim();
      if (!s) return;
      const k = norm(s);
      if (!k || k === labelKey || seen.has(k)) return;
      seen.add(k);
      parts.push(s);
    });
  });
  return parts.join('، ');
}

function formatCoordText(lat, lng) {
  return `${Number(lat).toFixed(5)}, ${Number(lng).toFixed(5)}`;
}

function formatStopForRequest(stop) {
  const base = String(stop?.label || '').trim();
  if (stop?.is_org_destination && base) return base;
  const addr = String(stop?.address || '').trim();
  if (base && addr && !base.includes(addr)) {
    const combined = `${base} — ${addr}`;
    return combined.length > 280 ? combined.slice(0, 280).trim() : combined;
  }
  if (base) return base;
  if (Number.isFinite(stop?.latitude) && Number.isFinite(stop?.longitude)) {
    return `مختصات ${formatCoordText(stop.latitude, stop.longitude)}`;
  }
  return '';
}

function resetRouteMetrics() {
  if (distanceEl) distanceEl.textContent = '—';
  if (durationEl) durationEl.textContent = '—';
  if (metricsEl) metricsEl.hidden = true;
}

function closeActivePopup(onlyKind = '') {
  if (onlyKind && activePopupKind !== onlyKind) return;
  if (activePopup) {
    try { activePopup.remove(); } catch {}
    activePopup = null;
  }
  activePopupKind = '';
}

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
  const km = meters / 1000;
  return `${km < 10 ? km.toFixed(2) : km.toFixed(1)} کیلومتر`;
}

function formatDurationFa(seconds) {
  if (!Number.isFinite(seconds) || seconds < 0) return '—';
  const mins = Math.max(1, Math.round(seconds / 60));
  if (mins < 60) return `حدود ${mins} دقیقه`;
  const h = Math.floor(mins / 60);
  const m = mins % 60;
  return m > 0 ? `حدود ${h} ساعت و ${m} دقیقه` : `حدود ${h} ساعت`;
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
  currentRouteGeoJson = { type: 'FeatureCollection', features: [] };
  if (!map || !map.getSource('fleet-route')) return;
  map.getSource('fleet-route').setData(currentRouteGeoJson);
}

function clearSearchMarkers() {
  while (searchMarkers.length) {
    const entry = searchMarkers.pop();
    try { entry.marker.remove(); } catch {}
  }
  activeSearchKey = null;
  closeActivePopup('search');
}

function clearSearchResults(resetStatusText = true) {
  if (searchDebounceTimer !== null) {
    window.clearTimeout(searchDebounceTimer);
    searchDebounceTimer = null;
  }
  if (searchAbortCtrl) {
    try { searchAbortCtrl.abort(); } catch {}
    searchAbortCtrl = null;
  }
  searchSeq += 1;
  resultsEl?.replaceChildren();
  clearSearchMarkers();
  if (resetStatusText) {
    setStatus(searchStatus, defaultSearchPrompt);
  }
}

function setActiveSearchItem(key, scrollCard = false) {
  activeSearchKey = key || null;
  searchMarkers.forEach((entry) => {
    const on = Boolean(key && entry.key === key);
    entry.pinEl?.classList.toggle('is-active', on);
    entry.cardEl?.classList.toggle('is-active', on);
    if (on && scrollCard && entry.cardEl && resultsEl) {
      const top = entry.cardEl.offsetTop - resultsEl.offsetTop;
      resultsEl.scrollTo({ top: Math.max(0, top - 16), behavior: 'smooth' });
    }
  });
}

function buildPopupActionsRow(getStopPayload, onPicked) {
  if (!(canRoute || canCreateReq) || pickHomeMode) return null;
  const row = document.createElement('div');
  row.className = 'p-actions';

  const makeBtn = (text, cls, mode) => {
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = `p-btn ${cls}`;
    btn.textContent = text;
    btn.addEventListener('click', (ev) => {
      ev.stopPropagation();
      const payload = getStopPayload();
      if (!payload) return;
      const stopObj = addRouteStopSync(payload, mode, { fly: false });
      if (typeof onPicked === 'function') onPicked(stopObj, mode);
    });
    return btn;
  };

  row.append(
    makeBtn('انتخاب مبدأ', 'p-btn-origin', 'origin'),
    makeBtn('انتخاب مقصد', 'p-btn-dest', 'dest'),
    makeBtn('+ توقف', 'p-btn-wp', 'append'),
  );
  return row;
}

function openSearchPinPopup(entry, { fly = false, scrollCard = false } = {}) {
  if (!entry || !map || !maplibregl) return;
  const { item, key } = entry;
  const lat = Number(item.latitude);
  const lng = Number(item.longitude);
  if (!Number.isFinite(lat) || !Number.isFinite(lng)) return;

  setActiveSearchItem(key, scrollCard);

  const wrap = document.createElement('div');
  wrap.className = 'fleet-map-popup';
  const badge = document.createElement('span');
  badge.className = 'p-cat';
  badge.textContent = getKindLabelFa(item);
  const title = document.createElement('strong');
  title.textContent = item.label || item.title || 'مکان';
  wrap.append(badge, title);

  const fullAddr = formatPlaceAddress(item);
  if (fullAddr) {
    const addr = document.createElement('div');
    addr.className = 'p-addr';
    addr.textContent = fullAddr;
    wrap.append(addr);
  }
  const coords = document.createElement('div');
  coords.className = 'p-coords';
  coords.textContent = formatCoordText(lat, lng);
  wrap.append(coords);

  const actions = buildPopupActionsRow(
    () => ({
      geo_ref: item.geo_ref,
      label: item.label || item.title,
      address: fullAddr,
      is_org_destination: Boolean(item.is_org_destination),
      latitude: lat,
      longitude: lng,
    }),
    () => closeActivePopup('search'),
  );
  if (actions) wrap.append(actions);

  closeActivePopup();
  activePopupKind = 'search';
  activePopup = new maplibregl.Popup({ offset: 26, maxWidth: '280px' })
    .setLngLat([lng, lat])
    .setDOMContent(wrap)
    .addTo(map);
  activePopup.on('close', () => {
    if (activePopupKind === 'search') {
      activePopupKind = '';
      setActiveSearchItem(null, false);
    }
  });

  if (fly) {
    map.easeTo({ center: [lng, lat], zoom: Math.max(map.getZoom(), 15), duration: 420 });
  }
}

async function reverseGeocodePoint(lat, lng, signal) {
  if (!geoConfigured) return null;
  const url = `fleet-map-api.php?action=reverse&lat=${encodeURIComponent(lat.toFixed(6))}&lng=${encodeURIComponent(lng.toFixed(6))}`;
  const data = await apiJson(url, signal ? { signal } : {});
  return data?.result || null;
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
    const roleLabel = isFirst ? 'مبدأ' : (isLast ? 'مقصد' : `توقف ${idx}`);
    const marker = new maplibregl.Marker({ color, draggable: !pickHomeMode })
      .setLngLat([stop.longitude, stop.latitude])
      .setPopup(new maplibregl.Popup({ offset: 18 }).setText(`${roleLabel}: ${stop.label}${stop.address ? ` — ${stop.address}` : ''}`))
      .addTo(map);
    if (!pickHomeMode) {
      marker.on('dragend', async () => {
        const ll = marker.getLngLat();
        stop.geo_ref = '';
        stop.is_org_destination = false;
        stop.latitude = Number(ll.lat.toFixed(6));
        stop.longitude = Number(ll.lng.toFixed(6));
        stop.label = formatCoordText(stop.latitude, stop.longitude);
        stop.address = '';
        clearRouteLayer();
        resetRouteMetrics();
        renderRouteStops();
        if (geoConfigured) {
          try {
            const rev = await reverseGeocodePoint(stop.latitude, stop.longitude);
            if (!routeStops.includes(stop)) return;
            if (rev && rev.in_coverage) {
              stop.label = rev.label || stop.label;
              stop.address = rev.display_address || rev.region_label || '';
              renderRouteStops();
            } else if (rev && rev.in_coverage === false) {
              setStatus(routeStatus, 'نقطه جابه‌جاشده خارج از محدوده پوشش تهران و البرز است.', 'error');
            }
          } catch {
            // Keep coordinate label when reverse lookup fails
          }
        }
      });
    }
    stopMarkers.push(marker);
  });
}

function updatePrefillLink() {
  if (!prefillLink || !canCreateReq) return;
  if (routeStops.length >= 2) {
    const origin = routeStops[0];
    const dest = routeStops[routeStops.length - 1];
    const params = new URLSearchParams();
    params.set('page', 'new-request');
    const originText = formatStopForRequest(origin);
    const destText = formatStopForRequest(dest);
    if (originText) params.set('origin_label', originText);
    if (destText) params.set('dest_label', destText);
    if (origin.is_org_destination && origin.geo_ref) params.set('origin_geo', origin.geo_ref);
    if (dest.is_org_destination && dest.geo_ref) params.set('dest_geo', dest.geo_ref);
    if (Number.isFinite(origin.latitude) && Number.isFinite(origin.longitude)) {
      params.set('origin_lat', Number(origin.latitude).toFixed(6));
      params.set('origin_lng', Number(origin.longitude).toFixed(6));
    }
    if (Number.isFinite(dest.latitude) && Number.isFinite(dest.longitude)) {
      params.set('dest_lat', Number(dest.latitude).toFixed(6));
      params.set('dest_lng', Number(dest.longitude).toFixed(6));
    }
    const midStops = routeStops.slice(1, -1).slice(0, 3);
    midStops.forEach((wp) => {
      params.append('wp[]', formatStopForRequest(wp));
      params.append('wp_geo[]', (wp.is_org_destination && wp.geo_ref) ? wp.geo_ref : '');
    });
    prefillLink.href = `fleet.php?${params.toString()}`;
    prefillLink.hidden = false;
  } else {
    prefillLink.href = 'fleet.php?page=new-request';
    prefillLink.hidden = true;
  }
}

function renderRouteStops() {
  if (!routeStopsEl) return;
  routeStopsEl.replaceChildren();
  routeStops.forEach((stop, idx) => {
    const li = document.createElement('li');
    const info = document.createElement('div');
    info.className = 'fleet-map-stop-main';
    const isFirst = idx === 0;
    const isLast = routeStops.length >= 2 && idx === routeStops.length - 1;
    const tag = document.createElement('span');
    tag.className = `fleet-map-stop-tag ${isFirst ? 'origin' : (isLast ? 'dest' : 'wp')}`;
    tag.textContent = isFirst ? 'مبدأ' : (isLast ? 'مقصد' : `توقف ${idx}`);
    const label = document.createElement('span');
    label.textContent = ` ${stop.label}`;
    info.append(tag, label);
    const metaText = stop.address
      || (!stop.geo_ref && Number.isFinite(stop.latitude) && Number.isFinite(stop.longitude)
        ? `نقطه روی نقشه (${formatCoordText(stop.latitude, stop.longitude)})`
        : '');
    if (metaText && metaText !== stop.label) {
      const meta = document.createElement('span');
      meta.className = 'fleet-map-stop-meta';
      meta.textContent = metaText;
      info.append(meta);
    }
    const removeBtn = document.createElement('button');
    removeBtn.type = 'button';
    removeBtn.className = 'button secondary';
    removeBtn.textContent = 'حذف';
    removeBtn.style.padding = '3px 7px';
    removeBtn.style.fontSize = '0.75rem';
    removeBtn.addEventListener('click', () => {
      routeStops.splice(idx, 1);
      clearRouteLayer();
      resetRouteMetrics();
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
    setStatus(routeStatus, `${routeStops.length} نقطه آماده است؛ برای رسم مسیر روی «محاسبه مسیر و زمان» کلیک کنید.`);
  }
}

function addRouteStopSync(item, mode = 'append', { fly = true } = {}) {
  if (routeStops.length >= 12 && mode === 'append') {
    setStatus(routeStatus, 'حداکثر ۱۲ نقطه در یک مسیر مجاز است.', 'error');
    return null;
  }
  const ref = String(item.geo_ref || '').trim().toLowerCase();
  const hasLat = item.latitude !== undefined && item.latitude !== null && item.latitude !== '' && Number.isFinite(Number(item.latitude));
  const hasLng = item.longitude !== undefined && item.longitude !== null && item.longitude !== '' && Number.isFinite(Number(item.longitude));
  const latNum = hasLat ? Number(Number(item.latitude).toFixed(6)) : undefined;
  const lngNum = hasLng ? Number(Number(item.longitude).toFixed(6)) : undefined;
  if (!ref && (latNum === undefined || lngNum === undefined)) {
    setStatus(routeStatus, 'نقطه انتخاب‌شده فاقد شناسه یا مختصات معتبر است.', 'error');
    return null;
  }
  const fallbackLabel = (latNum !== undefined && lngNum !== undefined)
    ? formatCoordText(latNum, lngNum)
    : ref;
  const stopObj = {
    geo_ref: ref,
    label: String(item.label || item.title || fallbackLabel).trim() || fallbackLabel,
    address: String(item.address !== undefined ? item.address : formatPlaceAddress(item)).trim(),
    is_org_destination: Boolean(item.is_org_destination && ref),
    longitude: lngNum,
    latitude: latNum,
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
  resetRouteMetrics();
  renderRouteStops();

  if (stopObj.longitude === undefined && ref && geoConfigured) {
    resolvePointCoords(ref).then((pt) => {
      if (!pt || !routeStops.includes(stopObj)) return;
      stopObj.longitude = pt.longitude;
      stopObj.latitude = pt.latitude;
      syncStopMarkers();
      updatePrefillLink();
      if (fly && map) map.flyTo({ center: [pt.longitude, pt.latitude], zoom: Math.max(map.getZoom(), 13.5) });
    });
  } else if (fly && stopObj.longitude !== undefined && map) {
    map.flyTo({ center: [stopObj.longitude, stopObj.latitude], zoom: Math.max(map.getZoom(), 13.5) });
  }
  return stopObj;
}

async function addRouteStop(item, mode = 'append') {
  return addRouteStopSync(item, mode, { fly: true });
}

function buildPlaceCard(item, { isSearch = false, onFocus = null } = {}) {
  const card = document.createElement('div');
  card.className = isSearch ? 'fleet-map-result is-search-item' : 'fleet-map-result';
  const head = document.createElement('div');
  head.className = 'fleet-map-result-head';
  const title = document.createElement('strong');
  title.textContent = item.label || item.title || 'مکان';
  if (item.destination_code) {
    const codeBadge = document.createElement('span');
    codeBadge.className = 'fleet-map-badge';
    codeBadge.textContent = item.destination_code;
    title.append(codeBadge);
  }
  if (isSearch) {
    const kBadge = document.createElement('span');
    kBadge.className = 'fleet-map-badge kind';
    kBadge.textContent = getKindLabelFa(item);
    title.append(kBadge);
  }
  if (item.is_restricted) {
    const rBadge = document.createElement('span');
    rBadge.className = 'fleet-map-badge restricted';
    rBadge.textContent = 'محدود';
    title.append(rBadge);
  }
  head.append(title);
  const fullAddr = isSearch ? formatPlaceAddress(item) : String(item.display_address || '').trim();
  if (fullAddr) {
    const small = document.createElement('small');
    small.textContent = fullAddr;
    head.append(small);
  }
  if (isSearch && typeof onFocus === 'function') {
    head.title = 'برای نمایش پین مشکی و جزئیات روی نقشه کلیک کنید';
    head.addEventListener('click', () => onFocus());
  }
  card.append(head);

  const actions = document.createElement('div');
  actions.className = 'fleet-map-result-actions';
  const payload = { ...item, address: fullAddr };

  const btnOrigin = document.createElement('button');
  btnOrigin.type = 'button';
  btnOrigin.className = 'button secondary';
  btnOrigin.textContent = 'تنظیم مبدأ';
  btnOrigin.addEventListener('click', (ev) => { ev.stopPropagation(); addRouteStop(payload, 'origin'); });

  const btnDest = document.createElement('button');
  btnDest.type = 'button';
  btnDest.className = 'button';
  btnDest.textContent = 'تنظیم مقصد';
  btnDest.addEventListener('click', (ev) => { ev.stopPropagation(); addRouteStop(payload, 'dest'); });

  const btnAdd = document.createElement('button');
  btnAdd.type = 'button';
  btnAdd.className = 'button secondary';
  btnAdd.textContent = '+ توقف';
  btnAdd.addEventListener('click', (ev) => { ev.stopPropagation(); addRouteStop(payload, 'append'); });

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

function syncQueryClearButton() {
  if (!queryClearBtn || !queryInput) return;
  queryClearBtn.hidden = queryInput.value.length === 0;
}

async function runPlaceSearch(q) {
  if (!geoConfigured) return;
  if (searchAbortCtrl) {
    try { searchAbortCtrl.abort(); } catch {}
  }
  const ctrl = new AbortController();
  searchAbortCtrl = ctrl;
  const mySeq = ++searchSeq;
  setStatus(searchStatus, 'در حال جست‌وجو...');
  try {
    const data = await apiJson(
      `fleet-map-api.php?action=search&q=${encodeURIComponent(q)}&limit=80`,
      { signal: ctrl.signal },
    );
    if (mySeq !== searchSeq) return;
    if ((queryInput?.value || '').trim().length < 2) {
      clearSearchResults(true);
      return;
    }
    const items = Array.isArray(data?.result?.items) ? data.result.items : [];
    const totalMatched = Number(data?.result?.total_matched || items.length);
    resultsEl?.replaceChildren();
    clearSearchMarkers();

    if (!items.length) {
      setStatus(searchStatus, 'نتیجه‌ای داخل محدوده تهران و البرز یافت نشد.');
      return;
    }

    const orgSet = new Set(orgDestinations.map((d) => String(d.geo_ref || '').toLowerCase()));
    const bounds = maplibregl ? new maplibregl.LngLatBounds() : null;
    let pinCount = 0;
    let singleCoord = null;

    items.forEach((it, idx) => {
      const ref = String(it.geo_ref || '').toLowerCase();
      const normalized = { ...it, geo_ref: ref, is_org_destination: orgSet.has(ref) };
      const key = ref || `sr-${idx}`;
      const lat = Number(normalized.latitude);
      const lng = Number(normalized.longitude);
      const hasCoords = Number.isFinite(lat) && Number.isFinite(lng);

      const entry = { key, item: normalized, marker: null, pinEl: null, cardEl: null };
      const card = buildPlaceCard(normalized, {
        isSearch: true,
        onFocus: () => {
          if (entry.marker) {
            openSearchPinPopup(entry, { fly: true, scrollCard: false });
          } else if (ref && geoConfigured) {
            resolvePointCoords(ref).then((pt) => {
              if (!pt || !map) return;
              entry.item.latitude = pt.latitude;
              entry.item.longitude = pt.longitude;
              map.easeTo({ center: [pt.longitude, pt.latitude], zoom: Math.max(map.getZoom(), 15), duration: 420 });
            });
          }
        },
      });
      entry.cardEl = card;
      resultsEl?.append(card);

      if (hasCoords && map && maplibregl) {
        const pinBtn = document.createElement('button');
        pinBtn.type = 'button';
        pinBtn.className = 'fleet-map-search-pin';
        pinBtn.setAttribute('aria-label', normalized.label || 'نتیجه جست‌وجو');
        pinBtn.title = normalized.label || 'نتیجه جست‌وجو';
        const shape = document.createElement('span');
        shape.className = 'fleet-map-search-pin-shape';
        pinBtn.append(shape);
        pinBtn.addEventListener('click', (ev) => {
          ev.stopPropagation();
          openSearchPinPopup(entry, { fly: false, scrollCard: true });
        });
        const marker = new maplibregl.Marker({ element: pinBtn, anchor: 'bottom' })
          .setLngLat([lng, lat])
          .addTo(map);
        entry.marker = marker;
        entry.pinEl = pinBtn;
        searchMarkers.push(entry);
        pinCount += 1;
        singleCoord = [lng, lat];
        if (bounds) bounds.extend([lng, lat]);
      }
    });

    if (map && pinCount === 1 && singleCoord) {
      map.easeTo({ center: singleCoord, zoom: Math.max(map.getZoom(), 15), duration: 420 });
    } else if (map && pinCount >= 2 && bounds) {
      map.fitBounds(bounds, { padding: 64, maxZoom: 15, duration: 500 });
    }

    const totalNote = totalMatched > items.length ? ` (نمایش ${items.length} مورد برتر از ${totalMatched})` : '';
    const pinNote = pinCount > 0 ? ' با پین مشکی روی نقشه نمایش داده شد — برای جزئیات آدرس روی هر پین کلیک کنید.' : ' یافت شد.';
    setStatus(searchStatus, `${items.length} نتیجه${totalNote}${pinNote}`, 'ok');
  } catch (err) {
    if (err?.name === 'AbortError' || mySeq !== searchSeq) return;
    setStatus(searchStatus, err.message, 'error');
  } finally {
    if (searchAbortCtrl === ctrl) searchAbortCtrl = null;
  }
}

function handleQueryTextChange() {
  syncQueryClearButton();
  const q = (queryInput?.value || '').trim();
  if (q.length === 0) {
    clearSearchResults(true);
    return;
  }
  if (q.length < 2) {
    clearSearchResults(false);
    setStatus(searchStatus, 'حداقل دو حرف وارد کنید...');
    return;
  }
  if (!geoConfigured) return;
  if (searchDebounceTimer !== null) window.clearTimeout(searchDebounceTimer);
  searchDebounceTimer = window.setTimeout(() => {
    searchDebounceTimer = null;
    const latest = (queryInput?.value || '').trim();
    if (latest.length >= 2) runPlaceSearch(latest);
  }, 350);
}

queryInput?.addEventListener('input', handleQueryTextChange);
queryInput?.addEventListener('search', handleQueryTextChange);

queryClearBtn?.addEventListener('click', () => {
  if (!queryInput) return;
  queryInput.value = '';
  syncQueryClearButton();
  clearSearchResults(true);
  queryInput.focus();
});

searchForm?.addEventListener('submit', (ev) => {
  ev.preventDefault();
  syncQueryClearButton();
  if (searchDebounceTimer !== null) {
    window.clearTimeout(searchDebounceTimer);
    searchDebounceTimer = null;
  }
  const q = (queryInput?.value || '').trim();
  if (q.length === 0) {
    clearSearchResults(true);
    return;
  }
  if (q.length < 2) {
    clearSearchResults(false);
    setStatus(searchStatus, 'حداقل دو حرف وارد کنید.', 'error');
    return;
  }
  runPlaceSearch(q);
});

calcBtn?.addEventListener('click', async () => {
  if (routeStops.length < 2) {
    setStatus(routeStatus, 'حداقل دو نقطه برای محاسبه مسیر لازم است.', 'error');
    return;
  }
  calcBtn.disabled = true;
  setStatus(routeStatus, 'در حال محاسبه مسیر و زمان...');
  try {
    const allHaveRefs = routeStops.every((s) => Boolean(s.geo_ref));
    const stopsPayload = routeStops.map((s) => (
      s.geo_ref
        ? { geo_ref: s.geo_ref, label: s.label }
        : { latitude: s.latitude, longitude: s.longitude, label: s.label }
    ));
    const reqBody = {
      stops: stopsPayload,
      profile: profileSelect?.value || 'auto',
      preference: preferenceSelect?.value || 'shortest',
    };
    if (allHaveRefs) {
      reqBody.geo_refs = routeStops.map((s) => s.geo_ref);
    }
    const data = await apiJson('fleet-map-api.php?action=route', {
      method: 'POST',
      body: JSON.stringify(reqBody),
    });
    const res = data.result || {};
    const distM = Number(res.distance_m);
    const durS = Number(res.duration_s);
    const isEst = Boolean(res.estimated);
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
        properties: { leg: i + 1, estimated: isEst },
        geometry: { type: 'LineString', coordinates: lineCoords },
      });
      if (bounds) {
        lineCoords.forEach((c) => { bounds.extend(c); hasBounds = true; });
      }
    });
    if (bounds) {
      routeStops.forEach((s) => {
        if (Number.isFinite(s.longitude) && Number.isFinite(s.latitude)) {
          bounds.extend([s.longitude, s.latitude]);
          hasBounds = true;
        }
      });
    }
    currentRouteGeoJson = { type: 'FeatureCollection', features };
    if (map && map.getSource('fleet-route')) {
      map.getSource('fleet-route').setData(currentRouteGeoJson);
      if (hasBounds && bounds) {
        map.fitBounds(bounds, { padding: 54, maxZoom: 15 });
      }
    }
    const prefLabel = (res.route_preference || preferenceSelect?.value) === 'fastest' ? 'سریع‌ترین مسیر' : 'نزدیک‌ترین مسیر';
    let suffix = ' (مسیر خیابانی مجاز · زمان تقریبی بدون ترافیک زنده)';
    if (res.privacy_masked) {
      suffix = ' (هندسه مسیر به‌دلیل حفظ حریم خصوصی منزل مخفی شده است)';
    } else if (isEst) {
      suffix = ' (هشدار: حالت تخمین خطی فعال است — در تنظیمات geo-service مقدار FLEET_GEO_ROUTE_MODE را روی auto بگذارید)';
    } else if (res.routing_engine === 'pgrouting') {
      suffix = ` (${prefLabel} از خیابان‌های مجاز · pgRouting · زمان تقریبی بدون ترافیک زنده)`;
    } else if (res.routing_engine === 'osm_astar') {
      suffix = ` (${prefLabel} از خیابان‌های مجاز · PostGIS · زمان تقریبی بدون ترافیک زنده)`;
    } else if (res.routing_engine === 'valhalla') {
      suffix = ` (${prefLabel} از خیابان‌های مجاز · Valhalla · زمان تقریبی بدون ترافیک زنده)`;
    }
    setStatus(routeStatus, `مسیر محاسبه شد: ${formatDistanceFa(distM)} · ${formatDurationFa(durS)}${suffix}`, isEst ? 'error' : 'ok');
  } catch (err) {
    clearRouteLayer();
    resetRouteMetrics();
    setStatus(routeStatus, err.message, 'error');
  } finally {
    calcBtn.disabled = !(canRoute && geoConfigured && routeStops.length >= 2);
  }
});

const handleRouteOptionChanged = () => {
  if (currentRouteGeoJson.features.length > 0) {
    clearRouteLayer();
    resetRouteMetrics();
    if (routeStops.length >= 2) {
      setStatus(routeStatus, 'تنظیم مسیر تغییر کرد؛ برای محاسبه مجدد روی «محاسبه مسیر و زمان» کلیک کنید.');
    }
  }
};
profileSelect?.addEventListener('change', handleRouteOptionChanged);
preferenceSelect?.addEventListener('change', handleRouteOptionChanged);

swapBtn?.addEventListener('click', () => {
  if (routeStops.length < 2) return;
  routeStops.reverse();
  clearRouteLayer();
  resetRouteMetrics();
  renderRouteStops();
});

clearBtn?.addEventListener('click', () => {
  routeStops.length = 0;
  clearRouteLayer();
  resetRouteMetrics();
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

const LAYER_PREFS_KEY = 'fleet_offline_map_prefs_v1';
const DEFAULT_LAYER_PREFS = {
  districts: true,
  zone_traffic: false,
  zone_pollution: false,
  metro: true,
  transit: true,
  medical: true,
  government: true,
  military: true,
  buildings3d: false,
  night: document.documentElement.getAttribute('data-theme-mode') === 'dark',
  wide: false,
};

function loadLayerPrefs() {
  try {
    const raw = window.localStorage?.getItem(LAYER_PREFS_KEY);
    if (!raw) return { ...DEFAULT_LAYER_PREFS };
    const parsed = JSON.parse(raw);
    if (!parsed || typeof parsed !== 'object') return { ...DEFAULT_LAYER_PREFS };
    return { ...DEFAULT_LAYER_PREFS, ...parsed };
  } catch {
    return { ...DEFAULT_LAYER_PREFS };
  }
}

function saveLayerPrefs(prefs) {
  try {
    window.localStorage?.setItem(LAYER_PREFS_KEY, JSON.stringify(prefs));
  } catch {
    // Ignore private-mode storage errors
  }
}

const layerPrefs = loadLayerPrefs();

// Approximate perimeter fallback ONLY used when PostGIS has not yet imported
// OSM relations 6947428 (limited_traffic_zone) / 6950174 (low_emission_zone).
const FALLBACK_ZONES = {
  pollution: {
    type: 'Feature',
    properties: {
      zone_type: 'pollution',
      label: 'محدوده کنترل آلودگی هوای تهران (تقریبی)',
      source: 'approx',
    },
    geometry: {
      type: 'Polygon',
      coordinates: [[
        [51.3775, 35.7518], [51.3960, 35.7524], [51.4145, 35.7520], [51.4340, 35.7505],
        [51.4545, 35.7478], [51.4570, 35.7290], [51.4565, 35.7095], [51.4548, 35.6900],
        [51.4535, 35.6705], [51.4518, 35.6500], [51.4445, 35.6418], [51.4230, 35.6415],
        [51.3985, 35.6435], [51.3765, 35.6470], [51.3738, 35.6645], [51.3752, 35.6850],
        [51.3762, 35.7065], [51.3758, 35.7285], [51.3775, 35.7518],
      ]],
    },
  },
  traffic: {
    type: 'Feature',
    properties: {
      zone_type: 'traffic',
      label: 'محدوده طرح ترافیک تهران (تقریبی)',
      source: 'approx',
    },
    geometry: {
      type: 'Polygon',
      coordinates: [[
        [51.3878, 35.7202], [51.4045, 35.7210], [51.4215, 35.7212], [51.4368, 35.7202],
        [51.4392, 35.7128], [51.4388, 35.7015], [51.4418, 35.6928], [51.4435, 35.6820],
        [51.4412, 35.6685], [51.4382, 35.6578], [51.4210, 35.6562], [51.4025, 35.6565],
        [51.3885, 35.6585], [51.3882, 35.6740], [51.3886, 35.6915], [51.3882, 35.7068],
        [51.3878, 35.7202],
      ]],
    },
  },
};

function mergeZonesGeoJson(serverFc) {
  const feats = Array.isArray(serverFc?.features) ? serverFc.features : [];
  const hasTraffic = feats.some((f) => f?.properties?.zone_type === 'traffic');
  const hasPollution = feats.some((f) => f?.properties?.zone_type === 'pollution');
  zonesSourceMap = {
    traffic: hasTraffic ? 'osm' : 'approx',
    pollution: hasPollution ? 'osm' : 'approx',
  };
  const out = [];
  if (hasPollution) {
    feats.filter((f) => f?.properties?.zone_type === 'pollution').forEach((f) => out.push(f));
  } else {
    out.push(FALLBACK_ZONES.pollution);
  }
  if (hasTraffic) {
    feats.filter((f) => f?.properties?.zone_type === 'traffic').forEach((f) => out.push(f));
  } else {
    out.push(FALLBACK_ZONES.traffic);
  }
  return { type: 'FeatureCollection', features: out };
}

async function fetchOfficialZones() {
  try {
    const resp = await fetch('fleet-map-api.php?action=zones', { credentials: 'same-origin' });
    if (!resp.ok) return mergeZonesGeoJson(null);
    const data = await resp.json();
    return mergeZonesGeoJson(data?.result || null);
  } catch {
    return mergeZonesGeoJson(null);
  }
}

function registerCanvasIcons(mapInstance) {
  if (typeof document === 'undefined') return;

  function drawBadge(id, bg, border, glyphFn, size = 40) {
    if (mapInstance.hasImage(id)) return;
    const canvas = document.createElement('canvas');
    canvas.width = size;
    canvas.height = size;
    const ctx = canvas.getContext('2d');
    if (!ctx) return;
    const cx = size / 2;
    const cy = size / 2;
    const r = size * 0.4;

    // Subtle drop shadow
    ctx.beginPath();
    ctx.arc(cx, cy + 1.5, r + 1, 0, Math.PI * 2);
    ctx.fillStyle = 'rgba(15, 23, 42, 0.22)';
    ctx.fill();

    // Main circular/pill badge
    ctx.beginPath();
    ctx.arc(cx, cy, r, 0, Math.PI * 2);
    ctx.fillStyle = bg;
    ctx.fill();
    ctx.lineWidth = 2.6;
    ctx.strokeStyle = border;
    ctx.stroke();

    ctx.fillStyle = '#ffffff';
    ctx.strokeStyle = '#ffffff';
    ctx.lineCap = 'round';
    ctx.lineJoin = 'round';
    glyphFn(ctx, cx, cy, r);

    const img = ctx.getImageData(0, 0, size, size);
    mapInstance.addImage(id, { width: size, height: size, data: img.data }, { pixelRatio: 2 });
  }

  // Metro station (rounded M / arch)
  drawBadge('poi-metro', '#0f766e', '#ffffff', (ctx, cx, cy, r) => {
    ctx.font = `bold ${Math.round(r * 1.08)}px sans-serif`;
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    ctx.fillText('M', cx, cy + 0.8);
  }, 44);

  // Metro entrance (smaller teal dot)
  drawBadge('poi-entrance', '#14b8a6', '#ffffff', (ctx, cx, cy, r) => {
    ctx.font = `bold ${Math.round(r * 0.95)}px sans-serif`;
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    ctx.fillText('M', cx, cy + 0.5);
  }, 30);

  // Hospital (bold medical cross)
  drawBadge('poi-hospital', '#e11d48', '#ffffff', (ctx, cx, cy, r) => {
    const w = r * 0.34;
    const l = r * 1.05;
    ctx.fillRect(cx - w / 2, cy - l / 2, w, l);
    ctx.fillRect(cx - l / 2, cy - w / 2, l, w);
  }, 44);

  // Clinic (rose plus)
  drawBadge('poi-clinic', '#f43f5e', '#ffffff', (ctx, cx, cy, r) => {
    const w = r * 0.28;
    const l = r * 0.92;
    ctx.fillRect(cx - w / 2, cy - l / 2, w, l);
    ctx.fillRect(cx - l / 2, cy - w / 2, l, w);
  }, 36);

  // Pharmacy (emerald cross)
  drawBadge('poi-pharmacy', '#059669', '#ffffff', (ctx, cx, cy, r) => {
    const w = r * 0.26;
    const l = r * 0.86;
    ctx.fillRect(cx - w / 2, cy - l / 2, w, l);
    ctx.fillRect(cx - l / 2, cy - w / 2, l, w);
  }, 30);

  // Bus stop (blue front bus silhouette)
  drawBadge('poi-bus', '#2563eb', '#ffffff', (ctx, cx, cy, r) => {
    const bw = r * 0.86;
    const bh = r * 0.94;
    ctx.fillRect(cx - bw / 2, cy - bh / 2, bw, bh * 0.82);
    ctx.fillStyle = '#2563eb';
    ctx.fillRect(cx - bw * 0.36, cy - bh * 0.34, bw * 0.72, bh * 0.34);
    ctx.fillStyle = '#ffffff';
    ctx.fillRect(cx - bw * 0.36, cy + bh * 0.32, bw * 0.2, bh * 0.16);
    ctx.fillRect(cx + bw * 0.16, cy + bh * 0.32, bw * 0.2, bh * 0.16);
  }, 32);

  // Bus terminal (larger indigo-blue badge)
  drawBadge('poi-terminal', '#1d4ed8', '#ffffff', (ctx, cx, cy, r) => {
    const bw = r * 0.92;
    const bh = r * 0.98;
    ctx.fillRect(cx - bw / 2, cy - bh / 2, bw, bh * 0.82);
    ctx.fillStyle = '#1d4ed8';
    ctx.fillRect(cx - bw * 0.36, cy - bh * 0.34, bw * 0.72, bh * 0.36);
    ctx.fillStyle = '#ffffff';
    ctx.fillRect(cx - bw * 0.36, cy + bh * 0.32, bw * 0.22, bh * 0.16);
    ctx.fillRect(cx + bw * 0.14, cy + bh * 0.32, bw * 0.22, bh * 0.16);
  }, 40);

  // Taxi stand (amber T badge)
  drawBadge('poi-taxi', '#d97706', '#ffffff', (ctx, cx, cy, r) => {
    ctx.font = `bold ${Math.round(r * 1.05)}px sans-serif`;
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    ctx.fillText('T', cx, cy + 0.8);
  }, 32);

  // Government / civic building (columns + pediment)
  drawBadge('poi-gov', '#4338ca', '#ffffff', (ctx, cx, cy, r) => {
    ctx.beginPath();
    ctx.moveTo(cx, cy - r * 0.52);
    ctx.lineTo(cx + r * 0.52, cy - r * 0.16);
    ctx.lineTo(cx - r * 0.52, cy - r * 0.16);
    ctx.closePath();
    ctx.fill();
    ctx.fillRect(cx - r * 0.42, cy - r * 0.08, r * 0.16, r * 0.44);
    ctx.fillRect(cx - r * 0.08, cy - r * 0.08, r * 0.16, r * 0.44);
    ctx.fillRect(cx + r * 0.26, cy - r * 0.08, r * 0.16, r * 0.44);
    ctx.fillRect(cx - r * 0.52, cy + r * 0.38, r * 1.04, r * 0.14);
  }, 40);

  // University / education (diamond mortarboard)
  drawBadge('poi-edu', '#6d28d9', '#ffffff', (ctx, cx, cy, r) => {
    ctx.beginPath();
    ctx.moveTo(cx, cy - r * 0.44);
    ctx.lineTo(cx + r * 0.56, cy - r * 0.08);
    ctx.lineTo(cx, cy + r * 0.24);
    ctx.lineTo(cx - r * 0.56, cy - r * 0.08);
    ctx.closePath();
    ctx.fill();
    ctx.fillRect(cx - r * 0.28, cy + r * 0.18, r * 0.56, r * 0.24);
  }, 38);

  // Fire station (orange-red flame/diamond)
  drawBadge('poi-fire', '#ea580c', '#ffffff', (ctx, cx, cy, r) => {
    ctx.beginPath();
    ctx.moveTo(cx, cy - r * 0.52);
    ctx.quadraticCurveTo(cx + r * 0.52, cy + r * 0.06, cx, cy + r * 0.52);
    ctx.quadraticCurveTo(cx - r * 0.52, cy + r * 0.06, cx, cy - r * 0.52);
    ctx.fill();
  }, 36);

  // Post office (sky-blue envelope)
  drawBadge('poi-post', '#0284c7', '#ffffff', (ctx, cx, cy, r) => {
    const w = r * 0.96;
    const h = r * 0.64;
    ctx.lineWidth = 2;
    ctx.strokeRect(cx - w / 2, cy - h / 2, w, h);
    ctx.beginPath();
    ctx.moveTo(cx - w / 2, cy - h / 2);
    ctx.lineTo(cx, cy + h * 0.08);
    ctx.lineTo(cx + w / 2, cy - h / 2);
    ctx.stroke();
  }, 34);

  // Police (deep navy shield)
  drawBadge('poi-police', '#1e3a8a', '#ffffff', (ctx, cx, cy, r) => {
    ctx.beginPath();
    ctx.moveTo(cx, cy - r * 0.52);
    ctx.lineTo(cx + r * 0.44, cy - r * 0.28);
    ctx.lineTo(cx + r * 0.36, cy + r * 0.22);
    ctx.lineTo(cx, cy + r * 0.54);
    ctx.lineTo(cx - r * 0.36, cy + r * 0.22);
    ctx.lineTo(cx - r * 0.44, cy - r * 0.28);
    ctx.closePath();
    ctx.fill();
  }, 40);

  // Military compound (olive-slate 5-point star)
  drawBadge('poi-military', '#4d5b3c', '#ffffff', (ctx, cx, cy, r) => {
    ctx.beginPath();
    const spikes = 5;
    const outer = r * 0.52;
    const inner = r * 0.23;
    for (let i = 0; i < spikes * 2; i += 1) {
      const ang = -Math.PI / 2 + (i * Math.PI) / spikes;
      const rad = i % 2 === 0 ? outer : inner;
      const px = cx + Math.cos(ang) * rad;
      const py = cy + Math.sin(ang) * rad;
      if (i === 0) ctx.moveTo(px, py);
      else ctx.lineTo(px, py);
    }
    ctx.closePath();
    ctx.fill();
  }, 40);

  // One-way subtle arrow chevron for z15+
  if (!mapInstance.hasImage('oneway-arrow')) {
    const c = document.createElement('canvas');
    c.width = 24;
    c.height = 16;
    const ctx = c.getContext('2d');
    if (ctx) {
      ctx.strokeStyle = layerPrefs.night ? 'rgba(203, 213, 225, 0.55)' : 'rgba(71, 85, 105, 0.45)';
      ctx.lineWidth = 2.4;
      ctx.lineCap = 'round';
      ctx.lineJoin = 'round';
      ctx.beginPath();
      ctx.moveTo(5, 8);
      ctx.lineTo(18, 8);
      ctx.moveTo(13, 4);
      ctx.lineTo(18, 8);
      ctx.lineTo(13, 12);
      ctx.stroke();
      const d = ctx.getImageData(0, 0, 24, 16);
      mapInstance.addImage('oneway-arrow', { width: 24, height: 16, data: d.data }, { pixelRatio: 2 });
    }
  }
}

function buildFontFaces() {
  if (!fontsReady) return undefined;
  const reg = vazirReady
    ? new URL('./fonts/Vazirmatn-Regular.woff2', import.meta.url).href
    : (notoReady ? new URL('./fonts/noto-sans-arabic-arabic-400-normal.woff2', import.meta.url).href : '');
  const bold = vazirReady
    ? new URL('./fonts/Vazirmatn-Bold.woff2', import.meta.url).href
    : (notoReady ? new URL('./fonts/noto-sans-arabic-arabic-700-normal.woff2', import.meta.url).href : reg);
  const semi = vazirSemiReady
    ? new URL('./fonts/Vazirmatn-SemiBold.woff2', import.meta.url).href
    : bold;
  if (!reg) return undefined;
  return {
    'Fleet Regular': reg,
    'Fleet SemiBold': semi,
    'Fleet Bold': bold,
  };
}

function getPalette(isNight) {
  if (isNight) {
    return {
      bg: '#121923',
      residential: '#161f2b',
      industrial: '#1a2230',
      cemetery: '#182423',
      aeroway: '#1c2635',
      park: '#172e26',
      sport: '#1b3a30',
      civic: '#1e2136',
      civicLine: '#32375a',
      military: '#25261d',
      militaryLine: '#4c4e36',
      medical: '#2f1923',
      medicalLine: '#632940',
      water: '#102c46',
      waterLine: '#1d476c',
      bldg: '#1e293b',
      bldgMed: '#3b1d2a',
      bldgCivic: '#252a45',
      bldgMil: '#2c2f23',
      bldgLine: '#2b394e',
      bldg3d: '#273549',
      rail: '#475569',
      tunnelFill: '#243041',
      tunnelLine: '#334155',
      pathLine: '#293548',
      minorCase: '#0f172a',
      minorFill: '#263344',
      tertiaryCase: '#0f172a',
      tertiaryFill: '#2f3f54',
      secondaryCase: '#0f172a',
      secondaryFill: '#374a62',
      primaryCase: '#5c4b1e',
      primaryFill: '#8a6f2a',
      trunkCase: '#6e4019',
      trunkFill: '#9e5d24',
      motorwayCase: '#7c3a14',
      motorwayFill: '#b55c24',
      bridgeShadow: 'rgba(0, 0, 0, 0.55)',
      bndProvince: '#64748b',
      bndCity: '#94a3b8',
      bndDistrict: '#818cf8',
      bndZone: '#6366f1',
      txtHalo: '#0f172a',
      txtCity: '#f1f5f9',
      txtSuburb: '#cbd5e1',
      txtHood: '#5eead4',
      txtDistrict: '#a5b4fc',
      txtPark: '#6ee7b7',
      txtWater: '#7dd3fc',
      txtRoadMajor: '#fef3c7',
      txtRoadMid: '#e2e8f0',
      txtRoadMinor: '#cbd5e1',
      txtPoi: '#f1f5f9',
      routeCase: '#0f172a',
      routeFill: '#38bdf8',
    };
  }
  return {
    bg: '#f2f2ee',
    residential: '#ededE8',
    industrial: '#e7e4de',
    cemetery: '#dce6dc',
    aeroway: '#e4e5e8',
    park: '#cdeac6',
    sport: '#bfe4c7',
    civic: '#ebe8f4',
    civicLine: '#d2cae5',
    military: '#eee8da',
    militaryLine: '#c5b798',
    medical: '#fde2e7',
    medicalLine: '#f2bcc7',
    water: '#a8d4f5',
    waterLine: '#84bce8',
    bldg: '#e1dfd9',
    bldgMed: '#f7cfd7',
    bldgCivic: '#dcd7ea',
    bldgMil: '#e0d9c6',
    bldgLine: '#d0cdc4',
    bldg3d: '#dbd8d0',
    rail: '#94a3b8',
    tunnelFill: '#ecebe6',
    tunnelLine: '#c7c4bb',
    pathLine: '#d5d1c7',
    minorCase: '#dad6cc',
    minorFill: '#ffffff',
    tertiaryCase: '#d4cfc4',
    tertiaryFill: '#ffffff',
    secondaryCase: '#cfc9bc',
    secondaryFill: '#ffffff',
    primaryCase: '#dfc773',
    primaryFill: '#fff3bd',
    trunkCase: '#e0a55c',
    trunkFill: '#fbd59e',
    motorwayCase: '#dc934d',
    motorwayFill: '#f7c18c',
    bridgeShadow: 'rgba(15, 23, 42, 0.2)',
    bndProvince: '#64748b',
    bndCity: '#475569',
    bndDistrict: '#4f46e5',
    bndZone: '#818cf8',
    txtHalo: '#ffffff',
    txtCity: '#0f172a',
    txtSuburb: '#334155',
    txtHood: '#0e7490',
    txtDistrict: '#3730a3',
    txtPark: '#166534',
    txtWater: '#0369a1',
    txtRoadMajor: '#5c3818',
    txtRoadMid: '#334155',
    txtRoadMinor: '#475569',
    txtPoi: '#1e293b',
    routeCase: '#ffffff',
    routeFill: '#0284c7',
  };
}

function buildMapStyle(tileTemplate, isNight) {
  const c = getPalette(isNight);
  const fReg = ['Fleet Regular'];
  const fSemi = ['Fleet SemiBold'];
  const fBold = ['Fleet Bold'];
  const vis = (flag) => (flag ? 'visible' : 'none');

  const roadLayers = [
    // Tunnels (subtle dashed beneath surface network)
    {
      id: 'roads-tunnel-line',
      type: 'line',
      source: 'tehran',
      'source-layer': 'roads',
      minzoom: 12,
      filter: ['==', ['get', 'tunnel'], 1],
      layout: { 'line-join': 'round', 'line-cap': 'butt' },
      paint: {
        'line-color': c.tunnelLine,
        'line-width': ['interpolate', ['exponential', 1.5], ['zoom'], 12, 2.2, 14, 5.5, 17, 13],
        'line-dasharray': [2, 1.5],
        'line-opacity': 0.72,
      },
    },
    // Footways / paths / pedestrian
    {
      id: 'roads-path',
      type: 'line',
      source: 'tehran',
      'source-layer': 'roads',
      minzoom: 14,
      filter: ['all', ['!=', ['get', 'tunnel'], 1], ['in', ['get', 'cls'], ['literal', ['path', 'pedestrian', 'construction']]]],
      layout: { 'line-join': 'round', 'line-cap': 'round' },
      paint: {
        'line-color': c.pathLine,
        'line-width': ['interpolate', ['linear'], ['zoom'], 14, 0.8, 17, 2.4],
        'line-dasharray': [2, 1.5],
      },
    },
    // Surface road casings (lowest -> highest)
    {
      id: 'roads-service-case',
      type: 'line',
      source: 'tehran',
      'source-layer': 'roads',
      minzoom: 13.5,
      filter: ['all', ['!=', ['get', 'tunnel'], 1], ['!=', ['get', 'bridge'], 1], ['==', ['get', 'cls'], 'service']],
      layout: { 'line-join': 'round', 'line-cap': 'round' },
      paint: { 'line-color': c.minorCase, 'line-width': ['interpolate', ['exponential', 1.5], ['zoom'], 13.5, 1.4, 15, 3.2, 18, 9] },
    },
    {
      id: 'roads-minor-case',
      type: 'line',
      source: 'tehran',
      'source-layer': 'roads',
      minzoom: 12.2,
      filter: ['all', ['!=', ['get', 'tunnel'], 1], ['!=', ['get', 'bridge'], 1], ['in', ['get', 'cls'], ['literal', ['residential', 'unclassified', 'living_street']]]],
      layout: { 'line-join': 'round', 'line-cap': 'round' },
      paint: { 'line-color': c.minorCase, 'line-width': ['interpolate', ['exponential', 1.5], ['zoom'], 12.2, 1.2, 14, 4.0, 16, 9.5, 18, 18] },
    },
    {
      id: 'roads-tertiary-case',
      type: 'line',
      source: 'tehran',
      'source-layer': 'roads',
      minzoom: 11,
      filter: ['all', ['!=', ['get', 'tunnel'], 1], ['!=', ['get', 'bridge'], 1], ['in', ['get', 'cls'], ['literal', ['tertiary', 'tertiary_link', 'busway']]]],
      layout: { 'line-join': 'round', 'line-cap': 'round' },
      paint: { 'line-color': c.tertiaryCase, 'line-width': ['interpolate', ['exponential', 1.5], ['zoom'], 11, 1.4, 14, 5.4, 16, 12.2, 18, 22] },
    },
    {
      id: 'roads-secondary-case',
      type: 'line',
      source: 'tehran',
      'source-layer': 'roads',
      minzoom: 10,
      filter: ['all', ['!=', ['get', 'tunnel'], 1], ['!=', ['get', 'bridge'], 1], ['in', ['get', 'cls'], ['literal', ['secondary', 'secondary_link']]]],
      layout: { 'line-join': 'round', 'line-cap': 'round' },
      paint: { 'line-color': c.secondaryCase, 'line-width': ['interpolate', ['exponential', 1.5], ['zoom'], 10, 1.5, 13, 4.6, 16, 14, 18, 25] },
    },
    {
      id: 'roads-primary-case',
      type: 'line',
      source: 'tehran',
      'source-layer': 'roads',
      minzoom: 8,
      filter: ['all', ['!=', ['get', 'tunnel'], 1], ['!=', ['get', 'bridge'], 1], ['in', ['get', 'cls'], ['literal', ['primary', 'primary_link']]]],
      layout: { 'line-join': 'round', 'line-cap': 'round' },
      paint: { 'line-color': c.primaryCase, 'line-width': ['interpolate', ['exponential', 1.5], ['zoom'], 8, 1.2, 12, 4.0, 14, 7.6, 16, 16, 18, 28] },
    },
    {
      id: 'roads-link-case',
      type: 'line',
      source: 'tehran',
      'source-layer': 'roads',
      minzoom: 10,
      filter: ['all', ['!=', ['get', 'tunnel'], 1], ['!=', ['get', 'bridge'], 1], ['in', ['get', 'cls'], ['literal', ['trunk_link', 'motorway_link']]]],
      layout: { 'line-join': 'round', 'line-cap': 'round' },
      paint: { 'line-color': c.trunkCase, 'line-width': ['interpolate', ['exponential', 1.5], ['zoom'], 10, 1.2, 13, 3.8, 15, 7.2, 18, 16] },
    },
    {
      id: 'roads-trunk-case',
      type: 'line',
      source: 'tehran',
      'source-layer': 'roads',
      filter: ['all', ['!=', ['get', 'tunnel'], 1], ['!=', ['get', 'bridge'], 1], ['==', ['get', 'cls'], 'trunk']],
      layout: { 'line-join': 'round', 'line-cap': 'round' },
      paint: { 'line-color': c.trunkCase, 'line-width': ['interpolate', ['exponential', 1.5], ['zoom'], 7, 1.4, 11, 4.0, 14, 9.2, 16, 18, 18, 32] },
    },
    {
      id: 'roads-motorway-case',
      type: 'line',
      source: 'tehran',
      'source-layer': 'roads',
      filter: ['all', ['!=', ['get', 'tunnel'], 1], ['!=', ['get', 'bridge'], 1], ['==', ['get', 'cls'], 'motorway']],
      layout: { 'line-join': 'round', 'line-cap': 'round' },
      paint: { 'line-color': c.motorwayCase, 'line-width': ['interpolate', ['exponential', 1.5], ['zoom'], 7, 1.8, 11, 4.8, 14, 10.6, 16, 20.5, 18, 35] },
    },

    // Surface road fills (lowest -> highest for seamless intersections & ramps)
    {
      id: 'roads-service-fill',
      type: 'line',
      source: 'tehran',
      'source-layer': 'roads',
      minzoom: 13.5,
      filter: ['all', ['!=', ['get', 'tunnel'], 1], ['!=', ['get', 'bridge'], 1], ['==', ['get', 'cls'], 'service']],
      layout: { 'line-join': 'round', 'line-cap': 'round' },
      paint: { 'line-color': c.minorFill, 'line-width': ['interpolate', ['exponential', 1.5], ['zoom'], 13.5, 0.7, 15, 2.0, 18, 6.8] },
    },
    {
      id: 'roads-minor-fill',
      type: 'line',
      source: 'tehran',
      'source-layer': 'roads',
      minzoom: 12.2,
      filter: ['all', ['!=', ['get', 'tunnel'], 1], ['!=', ['get', 'bridge'], 1], ['in', ['get', 'cls'], ['literal', ['residential', 'unclassified', 'living_street']]]],
      layout: { 'line-join': 'round', 'line-cap': 'round' },
      paint: { 'line-color': c.minorFill, 'line-width': ['interpolate', ['exponential', 1.5], ['zoom'], 12.2, 0.6, 14, 2.7, 16, 7.6, 18, 15.5] },
    },
    {
      id: 'roads-tertiary-fill',
      type: 'line',
      source: 'tehran',
      'source-layer': 'roads',
      minzoom: 11,
      filter: ['all', ['!=', ['get', 'tunnel'], 1], ['!=', ['get', 'bridge'], 1], ['in', ['get', 'cls'], ['literal', ['tertiary', 'tertiary_link', 'busway']]]],
      layout: { 'line-join': 'round', 'line-cap': 'round' },
      paint: { 'line-color': c.tertiaryFill, 'line-width': ['interpolate', ['exponential', 1.5], ['zoom'], 11, 0.7, 14, 3.8, 16, 10.0, 18, 19.2] },
    },
    {
      id: 'roads-secondary-fill',
      type: 'line',
      source: 'tehran',
      'source-layer': 'roads',
      minzoom: 10,
      filter: ['all', ['!=', ['get', 'tunnel'], 1], ['!=', ['get', 'bridge'], 1], ['in', ['get', 'cls'], ['literal', ['secondary', 'secondary_link']]]],
      layout: { 'line-join': 'round', 'line-cap': 'round' },
      paint: { 'line-color': c.secondaryFill, 'line-width': ['interpolate', ['exponential', 1.5], ['zoom'], 10, 0.8, 13, 3.1, 16, 11.6, 18, 22] },
    },
    {
      id: 'roads-primary-fill',
      type: 'line',
      source: 'tehran',
      'source-layer': 'roads',
      minzoom: 8,
      filter: ['all', ['!=', ['get', 'tunnel'], 1], ['!=', ['get', 'bridge'], 1], ['in', ['get', 'cls'], ['literal', ['primary', 'primary_link']]]],
      layout: { 'line-join': 'round', 'line-cap': 'round' },
      paint: { 'line-color': c.primaryFill, 'line-width': ['interpolate', ['exponential', 1.5], ['zoom'], 8, 0.7, 12, 2.6, 14, 5.6, 16, 13.4, 18, 24.5] },
    },
    {
      id: 'roads-link-fill',
      type: 'line',
      source: 'tehran',
      'source-layer': 'roads',
      minzoom: 10,
      filter: ['all', ['!=', ['get', 'tunnel'], 1], ['!=', ['get', 'bridge'], 1], ['in', ['get', 'cls'], ['literal', ['trunk_link', 'motorway_link']]]],
      layout: { 'line-join': 'round', 'line-cap': 'round' },
      paint: {
        'line-color': ['match', ['get', 'cls'], 'motorway_link', c.motorwayFill, c.trunkFill],
        'line-width': ['interpolate', ['exponential', 1.5], ['zoom'], 10, 0.6, 13, 2.4, 15, 5.4, 18, 13.5],
      },
    },
    {
      id: 'roads-trunk-fill',
      type: 'line',
      source: 'tehran',
      'source-layer': 'roads',
      filter: ['all', ['!=', ['get', 'tunnel'], 1], ['!=', ['get', 'bridge'], 1], ['==', ['get', 'cls'], 'trunk']],
      layout: { 'line-join': 'round', 'line-cap': 'round' },
      paint: { 'line-color': c.trunkFill, 'line-width': ['interpolate', ['exponential', 1.5], ['zoom'], 7, 0.8, 11, 2.6, 14, 7.0, 16, 15.2, 18, 28] },
    },
    {
      id: 'roads-motorway-fill',
      type: 'line',
      source: 'tehran',
      'source-layer': 'roads',
      filter: ['all', ['!=', ['get', 'tunnel'], 1], ['!=', ['get', 'bridge'], 1], ['==', ['get', 'cls'], 'motorway']],
      layout: { 'line-join': 'round', 'line-cap': 'round' },
      paint: { 'line-color': c.motorwayFill, 'line-width': ['interpolate', ['exponential', 1.5], ['zoom'], 7, 1.0, 11, 3.2, 14, 8.2, 16, 17.5, 18, 31] },
    },

    // Bridges & elevated interchanges rendered above surface roads
    {
      id: 'roads-bridge-case',
      type: 'line',
      source: 'tehran',
      'source-layer': 'roads',
      minzoom: 12,
      filter: ['==', ['get', 'bridge'], 1],
      layout: { 'line-join': 'round', 'line-cap': 'butt' },
      paint: {
        'line-color': c.bridgeShadow,
        'line-width': [
          'interpolate', ['exponential', 1.5], ['zoom'],
          12, ['match', ['get', 'cls'], ['motorway', 'trunk'], 5.2, 'primary', 4.2, 2.4],
          15, ['match', ['get', 'cls'], 'motorway', 15, 'trunk', 13, 'primary', 11, ['motorway_link', 'trunk_link'], 8, 6.5],
          18, ['match', ['get', 'cls'], 'motorway', 36, 'trunk', 33, 'primary', 29, 17],
        ],
      },
    },
    {
      id: 'roads-bridge-fill',
      type: 'line',
      source: 'tehran',
      'source-layer': 'roads',
      minzoom: 12,
      filter: ['==', ['get', 'bridge'], 1],
      layout: { 'line-join': 'round', 'line-cap': 'round' },
      paint: {
        'line-color': [
          'match', ['get', 'cls'],
          ['motorway', 'motorway_link'], c.motorwayFill,
          ['trunk', 'trunk_link'], c.trunkFill,
          ['primary', 'primary_link'], c.primaryFill,
          c.minorFill,
        ],
        'line-width': [
          'interpolate', ['exponential', 1.5], ['zoom'],
          12, ['match', ['get', 'cls'], ['motorway', 'trunk'], 3.4, 'primary', 2.6, 1.4],
          15, ['match', ['get', 'cls'], 'motorway', 11.8, 'trunk', 10.2, 'primary', 8.5, ['motorway_link', 'trunk_link'], 5.8, 4.6],
          18, ['match', ['get', 'cls'], 'motorway', 31, 'trunk', 28, 'primary', 24.5, 14],
        ],
      },
    },
    // Subtle one-way chevrons at high zoom
    {
      id: 'roads-oneway',
      type: 'symbol',
      source: 'tehran',
      'source-layer': 'roads',
      minzoom: 15.2,
      filter: ['all', ['==', ['get', 'oneway'], 1], ['in', ['get', 'cls'], ['literal', ['motorway', 'motorway_link', 'trunk', 'trunk_link', 'primary', 'secondary', 'tertiary', 'residential', 'unclassified']]]],
      layout: {
        'symbol-placement': 'line',
        'symbol-spacing': 110,
        'icon-image': 'oneway-arrow',
        'icon-rotation-alignment': 'map',
        'icon-allow-overlap': false,
        'icon-size': 0.85,
      },
    },
  ];

  const baseLayers = [
    { id: 'bg', type: 'background', paint: { 'background-color': c.bg } },
    { id: 'lu-residential', type: 'fill', source: 'tehran', 'source-layer': 'landuse', filter: ['==', ['get', 'kind'], 'residential'], paint: { 'fill-color': c.residential } },
    { id: 'lu-industrial', type: 'fill', source: 'tehran', 'source-layer': 'landuse', filter: ['==', ['get', 'kind'], 'industrial'], paint: { 'fill-color': c.industrial } },
    { id: 'lu-cemetery', type: 'fill', source: 'tehran', 'source-layer': 'landuse', filter: ['==', ['get', 'kind'], 'cemetery'], paint: { 'fill-color': c.cemetery } },
    { id: 'lu-aeroway', type: 'fill', source: 'tehran', 'source-layer': 'landuse', filter: ['==', ['get', 'kind'], 'aeroway'], paint: { 'fill-color': c.aeroway } },
    { id: 'lu-park', type: 'fill', source: 'tehran', 'source-layer': 'landuse', filter: ['==', ['get', 'kind'], 'park'], paint: { 'fill-color': c.park } },
    { id: 'lu-sport', type: 'fill', source: 'tehran', 'source-layer': 'landuse', filter: ['==', ['get', 'kind'], 'sport'], paint: { 'fill-color': c.sport } },
    { id: 'lu-civic', type: 'fill', source: 'tehran', 'source-layer': 'landuse', filter: ['==', ['get', 'kind'], 'civic'], paint: { 'fill-color': c.civic } },
    { id: 'lu-civic-line', type: 'line', source: 'tehran', 'source-layer': 'landuse', minzoom: 12.5, filter: ['==', ['get', 'kind'], 'civic'], paint: { 'line-color': c.civicLine, 'line-width': 0.8 } },
    { id: 'lu-military', type: 'fill', source: 'tehran', 'source-layer': 'landuse', filter: ['==', ['get', 'kind'], 'military'], paint: { 'fill-color': c.military } },
    { id: 'lu-military-line', type: 'line', source: 'tehran', 'source-layer': 'landuse', minzoom: 12, filter: ['==', ['get', 'kind'], 'military'], paint: { 'line-color': c.militaryLine, 'line-width': 1, 'line-dasharray': [3, 2] } },
    { id: 'lu-medical', type: 'fill', source: 'tehran', 'source-layer': 'landuse', filter: ['==', ['get', 'kind'], 'medical'], paint: { 'fill-color': c.medical } },
    { id: 'lu-medical-line', type: 'line', source: 'tehran', 'source-layer': 'landuse', minzoom: 12.5, filter: ['==', ['get', 'kind'], 'medical'], paint: { 'line-color': c.medicalLine, 'line-width': 0.9 } },
    { id: 'lu-water', type: 'fill', source: 'tehran', 'source-layer': 'landuse', filter: ['==', ['get', 'kind'], 'water'], paint: { 'fill-color': c.water } },
    { id: 'lu-water-line', type: 'line', source: 'tehran', 'source-layer': 'landuse', minzoom: 11, filter: ['==', ['get', 'kind'], 'water'], paint: { 'line-color': c.waterLine, 'line-width': 0.8 } },

    // Waterways
    {
      id: 'waterways-line',
      type: 'line',
      source: 'tehran',
      'source-layer': 'waterways',
      minzoom: 10,
      layout: { 'line-join': 'round', 'line-cap': 'round' },
      paint: {
        'line-color': c.water,
        'line-width': ['interpolate', ['linear'], ['zoom'], 10, 0.8, 13, ['match', ['get', 'kind'], 'river', 3.5, 'canal', 2.2, 1.2], 16, ['match', ['get', 'kind'], 'river', 7.5, 'canal', 4.5, 2.2]],
      },
    },

    // Buildings (2D crisp footprints at z13+; optional 3D extrusion at z14+)
    {
      id: 'buildings-fill',
      type: 'fill',
      source: 'tehran',
      'source-layer': 'buildings',
      minzoom: 13,
      paint: {
        'fill-color': ['match', ['get', 'kind'], 'medical', c.bldgMed, 'civic', c.bldgCivic, 'military', c.bldgMil, c.bldg],
        'fill-opacity': ['interpolate', ['linear'], ['zoom'], 13, 0.45, 14, 0.92],
      },
    },
    {
      id: 'buildings-outline',
      type: 'line',
      source: 'tehran',
      'source-layer': 'buildings',
      minzoom: 14.2,
      paint: {
        'line-color': c.bldgLine,
        'line-width': ['interpolate', ['linear'], ['zoom'], 14.2, 0.4, 17, 0.9],
      },
    },
    {
      id: 'buildings-3d',
      type: 'fill-extrusion',
      source: 'tehran',
      'source-layer': 'buildings',
      minzoom: 14,
      layout: { visibility: vis(layerPrefs.buildings3d) },
      paint: {
        'fill-extrusion-color': ['match', ['get', 'kind'], 'medical', c.bldgMed, 'civic', c.bldgCivic, 'military', c.bldgMil, c.bldg3d],
        'fill-extrusion-height': ['interpolate', ['linear'], ['zoom'], 14, 0, 14.8, ['coalesce', ['get', 'height'], 9]],
        'fill-extrusion-base': 0,
        'fill-extrusion-opacity': 0.82,
      },
    },

    // Railways & Tehran Metro lines
    {
      id: 'railways-rail',
      type: 'line',
      source: 'tehran',
      'source-layer': 'railways',
      minzoom: 10,
      filter: ['==', ['get', 'kind'], 'rail'],
      paint: { 'line-color': c.rail, 'line-width': ['interpolate', ['linear'], ['zoom'], 10, 0.8, 14, 2.0], 'line-dasharray': [4, 2] },
    },
    {
      id: 'railways-subway',
      type: 'line',
      source: 'tehran',
      'source-layer': 'railways',
      minzoom: 10,
      filter: ['in', ['get', 'kind'], ['literal', ['subway', 'light_rail', 'tram', 'monorail']]],
      layout: { visibility: vis(layerPrefs.metro), 'line-join': 'round', 'line-cap': 'round' },
      paint: {
        'line-color': ['coalesce', ['get', 'colour'], '#0f766e'],
        'line-width': ['interpolate', ['linear'], ['zoom'], 10, 1.4, 13, 2.6, 16, 3.8],
        'line-opacity': isNight ? 0.82 : 0.72,
        'line-dasharray': [3, 1.5],
      },
    },

    ...roadLayers,

    // Administrative & municipal district boundaries
    {
      id: 'bnd-province',
      type: 'line',
      source: 'tehran',
      'source-layer': 'boundaries',
      filter: ['==', ['get', 'admin_level'], '4'],
      paint: { 'line-color': c.bndProvince, 'line-width': 2.0, 'line-dasharray': [6, 3], 'line-opacity': 0.65 },
    },
    {
      id: 'bnd-city',
      type: 'line',
      source: 'tehran',
      'source-layer': 'boundaries',
      minzoom: 9,
      filter: ['in', ['get', 'admin_level'], ['literal', ['6', '8']]],
      paint: { 'line-color': c.bndCity, 'line-width': ['interpolate', ['linear'], ['zoom'], 9, 1.0, 13, 1.6], 'line-dasharray': [4, 3], 'line-opacity': 0.55 },
    },
    {
      id: 'bnd-district-zone',
      type: 'line',
      source: 'tehran',
      'source-layer': 'boundaries',
      minzoom: 12.2,
      filter: ['==', ['get', 'admin_level'], '10'],
      layout: { visibility: vis(layerPrefs.districts) },
      paint: { 'line-color': c.bndZone, 'line-width': 0.9, 'line-dasharray': [2, 2.5], 'line-opacity': 0.55 },
    },
    {
      id: 'bnd-district',
      type: 'line',
      source: 'tehran',
      'source-layer': 'boundaries',
      minzoom: 9.5,
      filter: ['==', ['get', 'admin_level'], '9'],
      layout: { visibility: vis(layerPrefs.districts) },
      paint: {
        'line-color': c.bndDistrict,
        'line-width': ['interpolate', ['linear'], ['zoom'], 9.5, 1.2, 12, 2.0, 15, 2.8],
        'line-dasharray': [5, 3],
        'line-opacity': 0.82,
      },
    },
  ];

  // Text & POI layers (native RTL Persian shaping + local 2x HiDPI Vazirmatn font-faces)
  const labelLayers = fontsReady ? [
    {
      id: 'park-labels',
      type: 'symbol',
      source: 'tehran',
      'source-layer': 'park_labels',
      minzoom: 12.5,
      layout: {
        'text-field': ['get', 'label'],
        'text-font': fReg,
        'text-size': ['interpolate', ['linear'], ['zoom'], 12.5, 10, 15, 12.5],
        'text-max-width': 8,
      },
      paint: { 'text-color': c.txtPark, 'text-halo-color': c.txtHalo, 'text-halo-width': 1.6 },
    },
    {
      id: 'waterway-labels',
      type: 'symbol',
      source: 'tehran',
      'source-layer': 'waterways',
      minzoom: 13,
      filter: ['has', 'label'],
      layout: {
        'symbol-placement': 'line',
        'text-field': ['get', 'label'],
        'text-font': fReg,
        'text-size': 10.5,
        'symbol-spacing': 320,
      },
      paint: { 'text-color': c.txtWater, 'text-halo-color': c.txtHalo, 'text-halo-width': 1.5 },
    },
    {
      id: 'road-labels-minor',
      type: 'symbol',
      source: 'tehran',
      'source-layer': 'roads',
      minzoom: 13.8,
      filter: ['all', ['has', 'label'], ['in', ['get', 'cls'], ['literal', ['residential', 'unclassified', 'living_street', 'service', 'pedestrian']]]],
      layout: {
        'symbol-placement': 'line',
        'text-field': ['get', 'label'],
        'text-font': fReg,
        'text-size': ['interpolate', ['linear'], ['zoom'], 13.8, 9.5, 16, 11.5, 18, 13],
        'text-max-angle': 38,
        'symbol-spacing': 260,
        'text-padding': 4,
      },
      paint: { 'text-color': c.txtRoadMinor, 'text-halo-color': c.txtHalo, 'text-halo-width': 1.8 },
    },
    {
      id: 'road-labels-mid',
      type: 'symbol',
      source: 'tehran',
      'source-layer': 'roads',
      minzoom: 12.4,
      filter: ['all', ['has', 'label'], ['in', ['get', 'cls'], ['literal', ['secondary', 'tertiary', 'busway']]]],
      layout: {
        'symbol-placement': 'line',
        'text-field': ['get', 'label'],
        'text-font': fReg,
        'text-size': ['interpolate', ['linear'], ['zoom'], 12.4, 10, 15, 12.5, 17, 14],
        'text-max-angle': 35,
        'symbol-spacing': 280,
      },
      paint: { 'text-color': c.txtRoadMid, 'text-halo-color': c.txtHalo, 'text-halo-width': 2.0 },
    },
    {
      id: 'road-labels-major',
      type: 'symbol',
      source: 'tehran',
      'source-layer': 'roads',
      minzoom: 10.8,
      filter: ['all', ['has', 'label'], ['in', ['get', 'cls'], ['literal', ['motorway', 'trunk', 'primary']]]],
      layout: {
        'symbol-placement': 'line',
        'text-field': ['get', 'label'],
        'text-font': fSemi,
        'text-size': ['interpolate', ['linear'], ['zoom'], 10.8, 10.5, 13, 12, 16, 14.2],
        'text-max-angle': 32,
        'symbol-spacing': 290,
      },
      paint: {
        'text-color': ['match', ['get', 'cls'], 'primary', c.txtRoadMid, c.txtRoadMajor],
        'text-halo-color': c.txtHalo,
        'text-halo-width': 2.2,
      },
    },
    {
      id: 'place-labels-hood',
      type: 'symbol',
      source: 'tehran',
      'source-layer': 'place_labels',
      minzoom: 12,
      maxzoom: 16.5,
      filter: ['in', ['get', 'cls'], ['literal', ['neighbourhood', 'quarter', 'square', 'locality', 'hamlet']]],
      layout: {
        'text-field': ['get', 'label'],
        'text-font': fSemi,
        'text-size': ['interpolate', ['linear'], ['zoom'], 12, 10.5, 14, 12.5, 16, 13.5],
        'text-max-width': 8,
        'text-padding': 6,
      },
      paint: { 'text-color': c.txtHood, 'text-halo-color': c.txtHalo, 'text-halo-width': 2.0, 'text-opacity': 0.92 },
    },
    {
      id: 'place-labels-suburb',
      type: 'symbol',
      source: 'tehran',
      'source-layer': 'place_labels',
      minzoom: 10.2,
      maxzoom: 15.2,
      filter: ['in', ['get', 'cls'], ['literal', ['suburb', 'district', 'town', 'village']]],
      layout: {
        'text-field': ['get', 'label'],
        'text-font': fSemi,
        'text-size': ['interpolate', ['linear'], ['zoom'], 10.2, 11, 13, 13.5],
        'text-max-width': 9,
      },
      paint: { 'text-color': c.txtSuburb, 'text-halo-color': c.txtHalo, 'text-halo-width': 2.1 },
    },
    {
      id: 'district-labels',
      type: 'symbol',
      source: 'tehran',
      'source-layer': 'district_labels',
      minzoom: 10,
      maxzoom: 14.6,
      filter: ['==', ['get', 'admin_level'], '9'],
      layout: {
        visibility: vis(layerPrefs.districts),
        'text-field': ['get', 'label'],
        'text-font': fBold,
        'text-size': ['interpolate', ['linear'], ['zoom'], 10, 10.5, 12, 12.5, 14, 13.5],
        'text-max-width': 8,
        'text-padding': 8,
      },
      paint: { 'text-color': c.txtDistrict, 'text-halo-color': c.txtHalo, 'text-halo-width': 2.4 },
    },
    {
      id: 'place-labels-city',
      type: 'symbol',
      source: 'tehran',
      'source-layer': 'place_labels',
      maxzoom: 13.5,
      filter: ['in', ['get', 'cls'], ['literal', ['province', 'state', 'city']]],
      layout: {
        'text-field': ['get', 'label'],
        'text-font': fBold,
        'text-size': ['interpolate', ['linear'], ['zoom'], 7, 13, 10, 17, 13, 19],
        'text-max-width': 10,
      },
      paint: { 'text-color': c.txtCity, 'text-halo-color': c.txtHalo, 'text-halo-width': 2.5 },
    },
  ] : [];

  // 5 strictly curated public POI layers (no shop/supermarket clutter)
  const makePoiLayer = (id, cat, minzoom, iconExpr, iconSizeExpr, textMinZoom, labelColor, flag, extraFilter = null) => {
    const filter = extraFilter ? ['all', ['==', ['get', 'cat'], cat], extraFilter] : ['==', ['get', 'cat'], cat];
    const layout = {
      visibility: vis(flag),
      'icon-image': iconExpr,
      'icon-size': iconSizeExpr,
      'icon-padding': 2,
      'icon-allow-overlap': false,
    };
    const paint = {};
    if (fontsReady) {
      layout['text-field'] = ['step', ['zoom'], '', textMinZoom, ['coalesce', ['get', 'label'], '']];
      layout['text-font'] = fSemi;
      layout['text-size'] = ['interpolate', ['linear'], ['zoom'], textMinZoom, 9.8, 16, 11.4];
      layout['text-variable-anchor'] = ['top', 'bottom', 'left', 'right'];
      layout['text-radial-offset'] = 0.95;
      layout['text-max-width'] = 8;
      layout['text-optional'] = true;
      paint['text-color'] = labelColor;
      paint['text-halo-color'] = c.txtHalo;
      paint['text-halo-width'] = 1.9;
    }
    return {
      id,
      type: 'symbol',
      source: 'tehran',
      'source-layer': 'pois',
      minzoom,
      filter,
      layout,
      paint,
    };
  };

  const poiLayers = [
    makePoiLayer(
      'poi-transit', 'transit', 13,
      ['match', ['get', 'sub'], 'terminal', 'poi-terminal', 'taxi', 'poi-taxi', 'poi-bus'],
      ['interpolate', ['linear'], ['zoom'], 13, 0.72, 16, 0.96],
      14.5, isNight ? '#93c5fd' : '#1d4ed8', layerPrefs.transit
    ),
    makePoiLayer(
      'poi-pharmacy', 'medical', 15,
      'poi-pharmacy',
      ['interpolate', ['linear'], ['zoom'], 15, 0.78, 17, 0.95],
      15.6, isNight ? '#6ee7b7' : '#047857', layerPrefs.medical,
      ['==', ['get', 'sub'], 'pharmacy']
    ),
    makePoiLayer(
      'poi-military', 'military', 12,
      ['match', ['get', 'sub'], 'police', 'poi-police', 'poi-military'],
      ['interpolate', ['linear'], ['zoom'], 12, 0.72, 15, 0.94],
      13.2, isNight ? '#cbd5e1' : '#1e3a8a', layerPrefs.military
    ),
    makePoiLayer(
      'poi-government', 'government', 12,
      ['match', ['get', 'sub'], 'edu', 'poi-edu', 'fire', 'poi-fire', 'post', 'poi-post', 'poi-gov'],
      ['interpolate', ['linear'], ['zoom'], 12, 0.72, 15, 0.94],
      13.2, isNight ? '#c7d2fe' : '#3730a3', layerPrefs.government
    ),
    makePoiLayer(
      'poi-medical', 'medical', 11.5,
      ['match', ['get', 'sub'], 'hospital', 'poi-hospital', 'poi-clinic'],
      ['interpolate', ['linear'], ['zoom'], 11.5, 0.74, 15, 0.98],
      12.8, isNight ? '#fda4af' : '#be123c', layerPrefs.medical,
      ['!=', ['get', 'sub'], 'pharmacy']
    ),
    makePoiLayer(
      'poi-metro', 'metro', 11,
      ['match', ['get', 'sub'], 'entrance', 'poi-entrance', 'poi-metro'],
      ['interpolate', ['linear'], ['zoom'], 11, 0.75, 14, 1.0],
      12.0, isNight ? '#5eead4' : '#0f766e', layerPrefs.metro
    ),
  ];

  const style = {
    version: 8,
    sources: {
      tehran: {
        type: 'vector',
        tiles: [tileTemplate],
        minzoom: 7,
        maxzoom: 14,
        bounds: [50.0, 34.7, 53.4, 36.5],
        attribution: '© OpenStreetMap contributors',
      },
    },
    layers: [...baseLayers, ...labelLayers, ...poiLayers],
  };

  const fontFaces = buildFontFaces();
  if (fontFaces) {
    style['font-faces'] = fontFaces;
  }
  return style;
}

function updateZoneBanner() {
  if (!zoneBannerEl) return;
  const showT = !!layerPrefs.zone_traffic;
  const showP = !!layerPrefs.zone_pollution;
  zoneBannerEl.hidden = !showT && !showP;
  zoneBannerEl.replaceChildren();
  if (!showT && !showP) return;

  if (showT) {
    const r = document.createElement('div');
    r.className = 'z-row';
    const d = document.createElement('i');
    d.className = 'z-dot traffic';
    const s = document.createElement('span');
    const tag = zonesSourceMap.traffic === 'osm' ? 'مرز رسمی OSM' : 'تقریب مرزی';
    s.textContent = `طرح ترافیک (${tag}): شنبه‌تاچهارشنبه ۶:۳۰–۱۸:۰۰ (پنجشنبه و جمعه آزاد)`;
    r.append(d, s);
    zoneBannerEl.appendChild(r);
  }
  if (showP) {
    const r = document.createElement('div');
    r.className = 'z-row';
    const d = document.createElement('i');
    d.className = 'z-dot pollution';
    const s = document.createElement('span');
    const tag = zonesSourceMap.pollution === 'osm' ? 'مرز رسمی OSM' : 'تقریب مرزی';
    s.textContent = `کنترل آلودگی هوا (${tag}): شنبه‌تاچهارشنبه ۶:۳۰–۱۸:۰۰ · پنجشنبه ۶:۳۰–۱۳:۰۰`;
    r.append(d, s);
    zoneBannerEl.appendChild(r);
  }
  const note = document.createElement('div');
  note.className = 'z-note';
  const anyApprox = (showT && zonesSourceMap.traffic !== 'osm') || (showP && zonesSourceMap.pollution !== 'osm');
  note.textContent = anyApprox
    ? 'بزرگراه‌های مرزی خارج از طرح‌اند. پس از اجرای ورود دادهٔ Flex، مرز دقیق شهرداری از OSM بارگذاری می‌شود.'
    : 'معابر و بزرگراه‌های مرزی خارج از محدودهٔ طرح هستند.';
  zoneBannerEl.appendChild(note);
}

function setLayerVis(id, visible) {
  if (!map || !map.getLayer(id)) return;
  map.setLayoutProperty(id, 'visibility', visible ? 'visible' : 'none');
}

function applyLayerVisibility() {
  setLayerVis('bnd-district', layerPrefs.districts);
  setLayerVis('bnd-district-zone', layerPrefs.districts);
  setLayerVis('district-labels', layerPrefs.districts);
  setLayerVis('zone-traffic-fill', layerPrefs.zone_traffic);
  setLayerVis('zone-traffic-line', layerPrefs.zone_traffic);
  setLayerVis('zone-pollution-fill', layerPrefs.zone_pollution);
  setLayerVis('zone-pollution-line', layerPrefs.zone_pollution);
  setLayerVis('railways-subway', layerPrefs.metro);
  setLayerVis('poi-metro', layerPrefs.metro);
  setLayerVis('poi-transit', layerPrefs.transit);
  setLayerVis('poi-medical', layerPrefs.medical);
  setLayerVis('poi-pharmacy', layerPrefs.medical);
  setLayerVis('poi-government', layerPrefs.government);
  setLayerVis('poi-military', layerPrefs.military);
  setLayerVis('buildings-3d', layerPrefs.buildings3d);
  updateZoneBanner();
}

function setupRuntimeOverlays() {
  if (!map) return;
  const c = getPalette(!!layerPrefs.night);
  registerCanvasIcons(map);

  const beforeLabel = map.getLayer('park-labels') ? 'park-labels' : undefined;

  // Seamless Tehran restricted traffic & air pollution control zone overlays
  if (!map.getSource('fleet-zones')) {
    map.addSource('fleet-zones', {
      type: 'geojson',
      data: zonesGeoJson || mergeZonesGeoJson(null),
    });
  } else if (zonesGeoJson) {
    map.getSource('fleet-zones').setData(zonesGeoJson);
  }

  if (!map.getLayer('zone-pollution-fill')) {
    map.addLayer({
      id: 'zone-pollution-fill',
      type: 'fill',
      source: 'fleet-zones',
      filter: ['==', ['get', 'zone_type'], 'pollution'],
      layout: { visibility: layerPrefs.zone_pollution ? 'visible' : 'none' },
      paint: { 'fill-color': '#d97706', 'fill-opacity': layerPrefs.night ? 0.16 : 0.11 },
    }, beforeLabel);
    map.addLayer({
      id: 'zone-pollution-line',
      type: 'line',
      source: 'fleet-zones',
      filter: ['==', ['get', 'zone_type'], 'pollution'],
      layout: { visibility: layerPrefs.zone_pollution ? 'visible' : 'none' },
      paint: { 'line-color': '#d97706', 'line-width': 2.4, 'line-dasharray': [5, 3], 'line-opacity': 0.92 },
    }, beforeLabel);
    map.addLayer({
      id: 'zone-traffic-fill',
      type: 'fill',
      source: 'fleet-zones',
      filter: ['==', ['get', 'zone_type'], 'traffic'],
      layout: { visibility: layerPrefs.zone_traffic ? 'visible' : 'none' },
      paint: { 'fill-color': '#dc2626', 'fill-opacity': layerPrefs.night ? 0.20 : 0.14 },
    }, beforeLabel);
    map.addLayer({
      id: 'zone-traffic-line',
      type: 'line',
      source: 'fleet-zones',
      filter: ['==', ['get', 'zone_type'], 'traffic'],
      layout: { visibility: layerPrefs.zone_traffic ? 'visible' : 'none' },
      paint: { 'line-color': '#dc2626', 'line-width': 2.6, 'line-opacity': 0.95 },
    }, beforeLabel);
  }

  // Active vehicle route overlay with crisp casing
  if (!map.getSource('fleet-route')) {
    map.addSource('fleet-route', {
      type: 'geojson',
      data: currentRouteGeoJson,
    });
  } else {
    map.getSource('fleet-route').setData(currentRouteGeoJson);
  }
  if (!map.getLayer('fleet-route-casing')) {
    map.addLayer({
      id: 'fleet-route-casing',
      type: 'line',
      source: 'fleet-route',
      filter: ['!=', ['get', 'estimated'], true],
      layout: { 'line-join': 'round', 'line-cap': 'round' },
      paint: { 'line-color': c.routeCase, 'line-width': 8.5, 'line-opacity': 0.85 },
    }, beforeLabel);
    map.addLayer({
      id: 'fleet-route-line',
      type: 'line',
      source: 'fleet-route',
      filter: ['!=', ['get', 'estimated'], true],
      layout: { 'line-join': 'round', 'line-cap': 'round' },
      paint: { 'line-color': c.routeFill, 'line-width': 5.2, 'line-opacity': 0.96 },
    }, beforeLabel);
    map.addLayer({
      id: 'fleet-route-line-est',
      type: 'line',
      source: 'fleet-route',
      filter: ['==', ['get', 'estimated'], true],
      layout: { 'line-join': 'round', 'line-cap': 'round' },
      paint: { 'line-color': '#d97706', 'line-width': 3.5, 'line-dasharray': [2.2, 1.8], 'line-opacity': 0.9 },
    }, beforeLabel);
  }

  applyLayerVisibility();
  syncStopMarkers();
}

function getTileTemplate() {
  const tileBase = new URL('fleet-map-api.php', window.location.href);
  tileBase.search = '';
  tileBase.hash = '';
  return `${tileBase.href}?action=tile&v=${encodeURIComponent(tileCacheVer)}&z={z}&x={x}&y={y}`;
}

function updateCoordPill(lat, lng) {
  lastPillCoords = { lat, lng };
  if (!coordPillEl) return;
  const z = map ? Math.round(map.getZoom() * 10) / 10 : 11;
  coordPillEl.textContent = `${lat.toFixed(4)}, ${lng.toFixed(4)} · z${z}`;
}

function syncToolbarState() {
  if (canvasWrapEl) canvasWrapEl.classList.toggle('is-night', !!layerPrefs.night);
  if (themeBtn) {
    themeBtn.textContent = layerPrefs.night ? 'نمای روز' : 'نمای شب';
    themeBtn.classList.toggle('is-active', !!layerPrefs.night);
  }
  if (layoutEl) layoutEl.classList.toggle('is-wide', !!layerPrefs.wide);
  if (toggleSidebarBtn) {
    toggleSidebarBtn.textContent = layerPrefs.wide ? 'نمایش پنل' : 'نمای عریض';
    toggleSidebarBtn.classList.toggle('is-active', !!layerPrefs.wide);
  }
  document.querySelectorAll('[data-layer-toggle]').forEach((cb) => {
    const key = cb.getAttribute('data-layer-toggle');
    if (key && key in layerPrefs) {
      cb.checked = !!layerPrefs[key];
    }
  });
}

const POI_CAT_LABELS_FA = {
  metro: 'ایستگاه مترو',
  transit: 'حمل‌ونقل همگانی',
  medical: 'مرکز درمانی',
  government: 'مکان دولتی / عمومی',
  military: 'مرکز نظامی / انتظامی',
};

function bindToolbarEvents() {
  syncToolbarState();

  toggleSidebarBtn?.addEventListener('click', () => {
    layerPrefs.wide = !layerPrefs.wide;
    saveLayerPrefs(layerPrefs);
    syncToolbarState();
    window.setTimeout(() => map?.resize(), 200);
  });

  layersBtn?.addEventListener('click', () => {
    if (!layersPanel) return;
    const open = layersPanel.hidden;
    layersPanel.hidden = !open;
    layersBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
    layersBtn.classList.toggle('is-active', open);
  });

  layersCloseBtn?.addEventListener('click', () => {
    if (!layersPanel) return;
    layersPanel.hidden = true;
    layersBtn?.setAttribute('aria-expanded', 'false');
    layersBtn?.classList.remove('is-active');
  });

  document.querySelectorAll('[data-layer-toggle]').forEach((cb) => {
    cb.addEventListener('change', () => {
      const key = cb.getAttribute('data-layer-toggle');
      if (!key) return;
      layerPrefs[key] = cb.checked;
      saveLayerPrefs(layerPrefs);
      applyLayerVisibility();
      if (key === 'buildings3d' && map) {
        if (cb.checked) {
          map.easeTo({ pitch: Math.max(map.getPitch(), 45), zoom: Math.max(map.getZoom(), 14.8), duration: 450 });
        } else {
          map.easeTo({ pitch: 0, duration: 350 });
        }
      }
      if ((key === 'zone_traffic' || key === 'zone_pollution') && cb.checked && map && map.getZoom() > 14.5) {
        map.easeTo({ center: [51.414, 35.694], zoom: 11.8, duration: 450 });
      }
    });
  });

  themeBtn?.addEventListener('click', () => {
    layerPrefs.night = !layerPrefs.night;
    saveLayerPrefs(layerPrefs);
    syncToolbarState();
    if (map) {
      map.setStyle(buildMapStyle(getTileTemplate(), !!layerPrefs.night));
    }
  });

  jumpTehranBtn?.addEventListener('click', () => {
    map?.flyTo({ center: [51.3890, 35.6892], zoom: 12, duration: 550 });
  });

  jumpKarajBtn?.addEventListener('click', () => {
    map?.flyTo({ center: [50.9915, 35.8327], zoom: 12.2, duration: 550 });
  });

  coordPillEl?.addEventListener('click', async () => {
    const txt = `${lastPillCoords.lat.toFixed(6)}, ${lastPillCoords.lng.toFixed(6)}`;
    try {
      await navigator.clipboard.writeText(txt);
      const prev = coordPillEl.textContent;
      coordPillEl.textContent = `Copied: ${txt}`;
      window.setTimeout(() => { coordPillEl.textContent = prev; }, 1400);
    } catch {
      if (coordsEl) coordsEl.textContent = txt;
    }
  });

  clearCacheBtn?.addEventListener('click', async () => {
    if (!canManageSettings) return;
    clearCacheBtn.disabled = true;
    if (cacheStatusEl) cacheStatusEl.textContent = 'در حال پاک‌سازی...';
    try {
      const data = await apiJson('fleet-map-api.php?action=clear_tile_cache', {
        method: 'POST',
        body: JSON.stringify({}),
      });
      tileCacheVer = data?.result?.version || `v${Date.now()}`;
      if (cacheStatusEl) cacheStatusEl.textContent = 'کش کاشی‌ها نوسازی شد ✓';
      if (map) {
        zonesGeoJson = await fetchOfficialZones();
        map.setStyle(buildMapStyle(getTileTemplate(), !!layerPrefs.night));
      }
    } catch (err) {
      if (cacheStatusEl) cacheStatusEl.textContent = err.message || 'خطا در پاک‌سازی کش';
    } finally {
      clearCacheBtn.disabled = false;
    }
  });
}

async function initVectorMap() {
  if (!assetsReady || !geoConfigured) return;
  const canvasEl = document.getElementById('fleetMapCanvas');
  if (!canvasEl) return;
  bindToolbarEvents();
  try {
    const mod = await import('./vendor/maplibre-gl/maplibre-gl.mjs');
    maplibregl = mod.default || mod;
    const workerUrl = new URL('./vendor/maplibre-gl/maplibre-gl-worker.mjs', import.meta.url).href;
    if (typeof maplibregl.setWorkerUrl === 'function') {
      maplibregl.setWorkerUrl(workerUrl);
    } else {
      maplibregl.workerUrl = workerUrl;
    }

    const style = buildMapStyle(getTileTemplate(), !!layerPrefs.night);
    canvasEl.replaceChildren();
    map = new maplibregl.Map({
      container: 'fleetMapCanvas',
      style,
      center: [51.3890, 35.6892], // Tehran
      zoom: 11.5,
      minZoom: 7,
      maxZoom: 19,
      maxPitch: 60,
      maxBounds: [[49.8, 34.55], [53.6, 36.65]],
      attributionControl: true,
    });
    map.addControl(new maplibregl.NavigationControl({ visualizePitch: true }), 'top-left');
    if (typeof maplibregl.FullscreenControl === 'function') {
      map.addControl(new maplibregl.FullscreenControl({ container: canvasWrapEl || undefined }), 'top-left');
    }
    if (typeof maplibregl.ScaleControl === 'function') {
      map.addControl(new maplibregl.ScaleControl({ maxWidth: 110, unit: 'metric' }), 'bottom-left');
    }

    map.on('style.load', () => {
      setupRuntimeOverlays();
    });

    map.on('load', async () => {
      updateCoordPill(35.6892, 51.3890);
      zonesGeoJson = await fetchOfficialZones();
      if (map && map.getSource('fleet-zones')) {
        map.getSource('fleet-zones').setData(zonesGeoJson);
      }
      updateZoneBanner();
    });

    map.on('mousemove', (ev) => {
      updateCoordPill(ev.lngLat.lat, ev.lngLat.lng);
      const poiLayerIds = ['poi-metro', 'poi-medical', 'poi-government', 'poi-military', 'poi-transit', 'poi-pharmacy']
        .filter((id) => map.getLayer(id));
      if (poiLayerIds.length > 0) {
        const hits = map.queryRenderedFeatures(ev.point, { layers: poiLayerIds });
        map.getCanvas().style.cursor = hits.length > 0 ? 'pointer' : '';
      }
    });

    map.on('zoomend', () => {
      updateCoordPill(lastPillCoords.lat, lastPillCoords.lng);
    });

    map.on('click', (ev) => {
      // Do not drop a background map pin when clicking an existing search/stop/saved marker.
      if (ev.originalEvent?.target?.closest?.('.maplibregl-marker')) {
        return;
      }
      const poiLayerIds = ['poi-metro', 'poi-medical', 'poi-government', 'poi-military', 'poi-transit', 'poi-pharmacy']
        .filter((id) => map.getLayer(id));
      const poiHits = poiLayerIds.length > 0 ? map.queryRenderedFeatures(ev.point, { layers: poiLayerIds }) : [];

      const lng = Number(ev.lngLat.lng.toFixed(6));
      const lat = Number(ev.lngLat.lat.toFixed(6));
      updateCoordPill(lat, lng);

      pendingPinCoords = { lng, lat };
      if (coordsEl) coordsEl.textContent = `${lat.toFixed(6)}, ${lng.toFixed(6)}`;
      if (selectedMarker) selectedMarker.remove();
      selectedMarker = new maplibregl.Marker({ color: '#0f766e' })
        .setLngLat([lng, lat])
        .addTo(map);
      if (savePinBtn && canPin) {
        savePinBtn.disabled = false;
        setStatus(pinStatus, 'نقطه انتخاب شد؛ کد و عنوان را وارد کرده و ذخیره کنید.');
      }
      if (saveHomePinBtn && pickHomeMode) {
        saveHomePinBtn.disabled = false;
        setStatus(homePinStatus, 'نقطه محرمانه انتخاب شد؛ برای ثبت و دریافت UUID کلیک کنید.');
        return;
      }

      // Build interactive popup with direct origin / destination / waypoint buttons (manual route calculation only)
      const hasPoi = poiHits.length > 0 && poiHits[0]?.properties;
      const poiProps = hasPoi ? poiHits[0].properties : null;
      const poiLabel = poiProps && typeof poiProps.label === 'string' ? poiProps.label.trim() : '';
      const poiCatLabel = poiProps ? (POI_CAT_LABELS_FA[poiProps.cat] || 'مکان عمومی') : 'نقطه انتخاب‌شده روی نقشه';
      const coordLabel = formatCoordText(lat, lng);

      const clickState = {
        label: poiLabel || coordLabel,
        address: '',
        inCoverage: true,
        pickedStop: null,
      };

      const pWrap = document.createElement('div');
      pWrap.className = 'fleet-map-popup';
      const badge = document.createElement('span');
      badge.className = 'p-cat';
      badge.textContent = poiCatLabel;
      const title = document.createElement('strong');
      title.textContent = poiLabel || 'در حال دریافت نشانی نقطه...';
      const addrEl = document.createElement('div');
      addrEl.className = 'p-addr';
      addrEl.textContent = poiLabel ? 'در حال دریافت محله و محدوده...' : '';
      addrEl.hidden = !poiLabel;
      const warnEl = document.createElement('div');
      warnEl.className = 'p-warn';
      warnEl.hidden = true;
      const pCoords = document.createElement('div');
      pCoords.className = 'p-coords';
      pCoords.textContent = coordLabel;
      pWrap.append(badge, title, addrEl, warnEl, pCoords);

      const actionsRow = buildPopupActionsRow(
        () => (clickState.inCoverage ? {
          geo_ref: '',
          label: clickState.label,
          address: clickState.address,
          is_org_destination: false,
          latitude: lat,
          longitude: lng,
        } : null),
        (createdStop) => {
          clickState.pickedStop = createdStop;
          if (selectedMarker) {
            selectedMarker.remove();
            selectedMarker = null;
          }
          closeActivePopup('click');
        },
      );
      if (actionsRow) pWrap.append(actionsRow);

      closeActivePopup();
      activePopupKind = 'click';
      activePopup = new maplibregl.Popup({ offset: 26, maxWidth: '280px' })
        .setLngLat([lng, lat])
        .setDOMContent(pWrap)
        .addTo(map);
      activePopup.on('close', () => {
        if (activePopupKind === 'click') activePopupKind = '';
      });

      if (geoConfigured) {
        if (reverseAbortCtrl) {
          try { reverseAbortCtrl.abort(); } catch {}
        }
        const rCtrl = new AbortController();
        reverseAbortCtrl = rCtrl;
        const rSeq = ++reverseSeq;
        reverseGeocodePoint(lat, lng, rCtrl.signal)
          .then((rev) => {
            if (rSeq !== reverseSeq || !rev) return;
            if (rev.in_coverage === false) {
              clickState.inCoverage = false;
              title.textContent = poiLabel || coordLabel;
              addrEl.hidden = true;
              warnEl.textContent = 'این نقطه خارج از محدوده پوشش تهران و البرز است و قابل مسیریابی نیست.';
              warnEl.hidden = false;
              actionsRow?.querySelectorAll('button').forEach((b) => { b.disabled = true; });
              if (clickState.pickedStop) {
                const rmIdx = routeStops.indexOf(clickState.pickedStop);
                if (rmIdx !== -1) {
                  routeStops.splice(rmIdx, 1);
                  clearRouteLayer();
                  resetRouteMetrics();
                  renderRouteStops();
                  setStatus(routeStatus, 'نقطه انتخاب‌شده خارج از محدوده پوشش تهران و البرز است و حذف شد.', 'error');
                }
              }
              return;
            }
            const revLabel = poiLabel || rev.label || coordLabel;
            const revAddr = formatPlaceAddress({
              label: revLabel,
              region_label: rev.region_label,
              display_address: rev.display_address || (poiLabel && rev.street && rev.street !== poiLabel ? rev.street : ''),
            });
            clickState.label = revLabel;
            clickState.address = revAddr;
            title.textContent = revLabel;
            if (revAddr) {
              addrEl.textContent = revAddr;
              addrEl.hidden = false;
            } else {
              addrEl.hidden = true;
            }
            if (clickState.pickedStop && routeStops.includes(clickState.pickedStop)) {
              clickState.pickedStop.label = revLabel;
              clickState.pickedStop.address = revAddr;
              renderRouteStops();
            }
          })
          .catch((err) => {
            if (err?.name === 'AbortError' || rSeq !== reverseSeq) return;
            title.textContent = poiLabel || coordLabel;
            addrEl.hidden = true;
          })
          .finally(() => {
            if (reverseAbortCtrl === rCtrl) reverseAbortCtrl = null;
          });
      } else {
        title.textContent = poiLabel || coordLabel;
        addrEl.hidden = true;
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
