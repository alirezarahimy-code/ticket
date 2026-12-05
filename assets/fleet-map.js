import { Map, NavigationControl, Marker, LngLatBounds } from './vendor/maplibre-gl/maplibre-gl.mjs';

const $ = (id) => document.getElementById(id);
const csrf = $('fleetMapCsrf')?.value || '';
const canRoute = $('fleetMapCanRoute')?.value === '1';
const canPin = $('fleetMapCanPin')?.value === '1';
let selectedPin = null;
const status = (id, message, error = false) => {
  const node = $(id);
  if (!node) return;
  node.textContent = message;
  node.classList.toggle('is-error', error);
};
const api = async (url, options = {}) => {
  const headers = new Headers(options.headers || {});
  if (options.body) {
    headers.set('Content-Type', 'application/json');
    headers.set('X-CSRF-Token', csrf);
  }
  const response = await fetch(url, { credentials: 'same-origin', cache: 'no-store', ...options, headers });
  const type = response.headers.get('content-type') || '';
  if (!response.ok) {
    let message = 'درخواست نقشه ناموفق بود.';
    if (type.includes('application/json')) {
      const body = await response.json().catch(() => ({}));
      message = body.error || message;
    }
    throw new Error(message);
  }
  if (!type.includes('application/json')) throw new Error('پاسخ سرویس نقشه قالب معتبر ندارد.');
  return response.json();
};

const fontsReady = $('fleetMapFontsReady')?.value === '1';
const fontFaces = {
  'Noto Sans Arabic': [
    { url: new URL('assets/fonts/noto-sans-arabic-arabic-400-normal.woff2', document.baseURI).href,
      'unicode-range': ['U+0600-06FF', 'U+0750-077F', 'U+08A0-08FF', 'U+FB50-FDFF', 'U+FE70-FEFF'] },
    { url: new URL('assets/fonts/noto-sans-arabic-latin-400-normal.woff2', document.baseURI).href,
      'unicode-range': ['U+0000-00FF', 'U+0100-024F'] }
  ],
  'Noto Sans Arabic Bold': [
    { url: new URL('assets/fonts/noto-sans-arabic-arabic-700-normal.woff2', document.baseURI).href,
      'unicode-range': ['U+0600-06FF', 'U+0750-077F', 'U+08A0-08FF', 'U+FB50-FDFF', 'U+FE70-FEFF'] },
    { url: new URL('assets/fonts/noto-sans-arabic-latin-700-normal.woff2', document.baseURI).href,
      'unicode-range': ['U+0000-00FF', 'U+0100-024F'] }
  ]
};
const mapStyle = {
  version: 8,
  sources: {
    fleet: {
      type: 'vector',
      tiles: ['fleet-map-api.php?action=tile&z={z}&x={x}&y={y}'],
      minzoom: 0,
      maxzoom: 18,
      attribution: '© OpenStreetMap contributors'
    }
  },
  layers: [
    { id: 'background', type: 'background', paint: { 'background-color': '#edf1ee' } },
    { id: 'landuse', type: 'fill', source: 'fleet', 'source-layer': 'areas',
      filter: ['any', ['has', 'landuse'], ['has', 'leisure'], ['has', 'natural']],
      paint: { 'fill-color': '#cbd8c5', 'fill-opacity': 0.48 } },
    { id: 'buildings', type: 'fill', source: 'fleet', 'source-layer': 'areas',
      filter: ['has', 'building'],
      paint: { 'fill-color': '#c7cbd0', 'fill-opacity': 0.62, 'fill-outline-color': '#aeb6bf' } },
    { id: 'admin-boundaries', type: 'line', source: 'fleet', 'source-layer': 'boundaries',
      minzoom: 4,
      paint: {
        'line-color': ['match', ['get', 'admin_level'], '4', '#8795a7', '6', '#aab4c1', '8', '#c4cbd3', '#aab4c1'],
        'line-width': ['interpolate', ['linear'], ['zoom'], 4, ['match', ['get', 'admin_level'], '4', 1.1, '6', 0.55, '8', 0.35, 0.5], 12, ['match', ['get', 'admin_level'], '4', 1.8, '6', 1.0, '8', 0.65, 0.8]],
        'line-opacity': 0.62,
        'line-dasharray': [2, 2]
      } },
    { id: 'roads-minor', type: 'line', source: 'fleet', 'source-layer': 'roads',
      paint: { 'line-color': '#ffffff', 'line-width': ['interpolate', ['linear'], ['zoom'], 8, 0.35, 14, 1.6, 18, 4] } },
    { id: 'roads-major', type: 'line', source: 'fleet', 'source-layer': 'roads',
      filter: ['in', ['get', 'highway'], ['literal', ['motorway','trunk','primary','secondary','tertiary']]],
      paint: { 'line-color': '#e5a84c', 'line-width': ['interpolate', ['linear'], ['zoom'], 6, 0.7, 11, 1.8, 16, 4.5] } },
    { id: 'places', type: 'circle', source: 'fleet', 'source-layer': 'points',
      minzoom: 11,
      paint: { 'circle-radius': ['interpolate', ['linear'], ['zoom'], 11, 2, 16, 5],
        'circle-color': '#b45309', 'circle-stroke-color': '#fff', 'circle-stroke-width': 1 } }
  ]
};
if (fontsReady) {
  mapStyle['font-faces'] = fontFaces;
  mapStyle.layers.push(
    { id: 'boundary-labels', type: 'symbol', source: 'fleet', 'source-layer': 'boundaries',
      minzoom: 5, filter: ['==', ['get', 'admin_level'], '4'],
      layout: { 'symbol-placement': 'line', 'text-field': ['coalesce', ['get', 'name_fa'], ['get', 'name']],
        'text-font': ['Noto Sans Arabic Bold'], 'text-size': 12, 'text-max-angle': 30,
        'text-allow-overlap': false },
      paint: { 'text-color': '#526174', 'text-halo-color': '#edf1ee', 'text-halo-width': 1.4 } },
    { id: 'road-labels', type: 'symbol', source: 'fleet', 'source-layer': 'roads',
      minzoom: 12, filter: ['any', ['has', 'name'], ['has', 'name_fa']],
      layout: { 'symbol-placement': 'line', 'text-field': ['coalesce', ['get', 'name_fa'], ['get', 'name']],
        'text-font': ['Noto Sans Arabic'], 'text-size': ['interpolate', ['linear'], ['zoom'], 12, 9, 17, 13],
        'text-max-angle': 30, 'text-allow-overlap': false },
      paint: { 'text-color': '#475569', 'text-halo-color': '#ffffff', 'text-halo-width': 1.1 } },
    { id: 'place-labels', type: 'symbol', source: 'fleet', 'source-layer': 'points',
      minzoom: 13, filter: ['any', ['has', 'name'], ['has', 'name_fa']],
      layout: { 'text-field': ['coalesce', ['get', 'name_fa'], ['get', 'name']],
        'text-font': ['Noto Sans Arabic'], 'text-size': 11, 'text-offset': [0, 1.1],
        'text-anchor': 'top', 'text-allow-overlap': false },
      paint: { 'text-color': '#713f12', 'text-halo-color': '#ffffff', 'text-halo-width': 1.2 } }
  );
}
const map = new Map({
  container: 'fleetMapCanvas',
  center: [51.3890, 35.6892],
  zoom: 10,
  minZoom: 5,
  maxZoom: 18,
  attributionControl: true,
  style: mapStyle
});
map.addControl(new NavigationControl(), 'top-left');

const selected = [];
const selectedMarkers = new Map();
const searchMarkers = new Map();
let temporaryMarker = null;

function drawStops() {
  const list = $('fleetMapRouteStops');
  list.replaceChildren();
  selected.forEach((item, index) => {
    const li = document.createElement('li');
    const label = document.createElement('span');
    label.textContent = (index + 1) + '. ' + item.label;
    const remove = document.createElement('button');
    remove.type = 'button';
    remove.textContent = 'حذف';
    remove.setAttribute('aria-label', 'حذف ' + item.label);
    remove.addEventListener('click', () => {
      selected.splice(index, 1);
      if (!selected.some((stop) => stop.geo_ref === item.geo_ref)) {
        const marker = selectedMarkers.get(item.geo_ref);
        if (marker) marker.remove();
        selectedMarkers.delete(item.geo_ref);
      }
      drawStops();
    });
    li.append(label, remove);
    list.append(li);
  });
}

function decodePolyline6(encoded) {
  let index = 0, lat = 0, lon = 0;
  const coordinates = [];
  const read = () => {
    let result = 0, shift = 0, byte;
    do {
      if (index >= encoded.length) throw new Error('هندسه مسیر ناقص است.');
      byte = encoded.charCodeAt(index++) - 63;
      result |= (byte & 0x1f) << shift;
      shift += 5;
    } while (byte >= 0x20);
    return (result & 1) ? ~(result >> 1) : (result >> 1);
  };
  while (index < encoded.length) {
    lat += read();
    lon += read();
    coordinates.push([lon / 1e6, lat / 1e6]);
  }
  if (coordinates.length < 2) throw new Error('هندسه مسیر معتبر نیست.');
  return coordinates;
}

async function locate(item, addToRoute = false) {
  const response = await api('fleet-map-api.php?action=resolve', {
    method: 'POST',
    body: JSON.stringify({ geo_refs: [item.geo_ref] })
  });
  const point = response.result?.items?.[0];
  if (!point) throw new Error('مختصات مکان پیدا نشد.');
  const lngLat = [Number(point.longitude), Number(point.latitude)];
  if (!lngLat.every(Number.isFinite)) throw new Error('مختصات مکان معتبر نیست.');
  map.flyTo({ center: lngLat, zoom: Math.max(map.getZoom(), 15), essential: true });
  const old = searchMarkers.get(item.geo_ref);
  if (old) old.remove();
  const marker = new Marker({ color: '#b45309' }).setLngLat(lngLat).addTo(map);
  searchMarkers.set(item.geo_ref, marker);
  if (addToRoute && canRoute) {
    if (selected.length >= 12) throw new Error('حداکثر ۱۲ توقف در هر مسیر مجاز است.');
    selected.push({ geo_ref: item.geo_ref, label: item.label });
    if (!selectedMarkers.has(item.geo_ref)) {
      selectedMarkers.set(item.geo_ref, new Marker({ color: '#2563eb' }).setLngLat(lngLat).addTo(map));
    }
    drawStops();
  }
}

function renderResults(items) {
  const root = $('fleetMapResults');
  root.replaceChildren();
  if (!items.length) {
    const empty = document.createElement('p');
    empty.className = 'fleet-map-help';
    empty.textContent = 'مکانی با این عبارت پیدا نشد.';
    root.append(empty);
    return;
  }
  for (const item of items) {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'fleet-map-result';
    const title = document.createElement('strong');
    title.textContent = item.label;
    const detail = document.createElement('small');
    detail.textContent = item.display_address || item.kind || 'مکان نقشه';
    const action = document.createElement('small');
    action.textContent = canRoute ? 'انتخاب برای نمایش یا افزودن به مسیر' : 'برای نمایش روی نقشه انتخاب کنید';
    button.append(title, detail, action);
    button.addEventListener('click', async () => {
      try {
        await locate(item, false);
        if (canRoute) {
          const add = document.createElement('button');
          add.type = 'button';
          add.className = 'fleet-map-result';
          add.textContent = 'افزودن «' + item.label + '» به مسیر';
          add.addEventListener('click', async () => {
            try { await locate(item, true); status('fleetMapRouteStatus', 'نقطه به مسیر افزوده شد.'); }
            catch (error) { status('fleetMapRouteStatus', error.message, true); }
          });
          button.after(add);
        }
        status('fleetMapSearchStatus', 'مکان روی نقشه مشخص شد.');
      } catch (error) { status('fleetMapSearchStatus', error.message, true); }
    });
    root.append(button);
  }
}

$('fleetMapSearchForm').addEventListener('submit', async (event) => {
  event.preventDefault();
  const query = $('fleetMapQuery').value.trim();
  if (!query) { status('fleetMapSearchStatus', 'عبارت جست‌وجو را وارد کنید.', true); return; }
  status('fleetMapSearchStatus', 'در حال جست‌وجو…');
  try {
    const response = await api('fleet-map-api.php?action=search&q=' + encodeURIComponent(query) + '&limit=20');
    renderResults(response.result?.items || []);
    status('fleetMapSearchStatus', (response.result?.items?.length || 0) + ' نتیجه پیدا شد.');
  } catch (error) { status('fleetMapSearchStatus', error.message, true); }
});

$('fleetMapCalculate').addEventListener('click', async () => {
  if (!canRoute) return;
  if (selected.length < 2) { status('fleetMapRouteStatus', 'برای محاسبه مسیر حداقل دو نقطه انتخاب کنید.', true); return; }
  status('fleetMapRouteStatus', 'در حال محاسبه مسیر خودرو…');
  try {
    const response = await api('fleet-map-api.php?action=route', {
      method: 'POST',
      body: JSON.stringify({ geo_refs: selected.map((x) => x.geo_ref), profile: $('fleetMapProfile').value })
    });
    const result = response.result;
    if (!result || !Array.isArray(result.legs) || result.legs.length !== selected.length - 1) {
      throw new Error('پاسخ موتور مسیریابی کامل نیست.');
    }
    const coordinates = [];
    for (const leg of result.legs) coordinates.push(...decodePolyline6(leg.shape).filter((point, i) => coordinates.length === 0 || i > 0));
    const data = { type: 'Feature', properties: {}, geometry: { type: 'LineString', coordinates } };
    if (!map.isStyleLoaded()) await new Promise((resolve) => map.once('load', resolve));
    const source = map.getSource('fleet-route');
    if (source) source.setData(data);
    else {
      map.addSource('fleet-route', { type: 'geojson', data });
      map.addLayer({ id: 'fleet-route-line', type: 'line', source: 'fleet-route',
        layout: { 'line-cap': 'round', 'line-join': 'round' },
        paint: { 'line-color': '#2563eb', 'line-width': 5, 'line-opacity': 0.88 } });
    }
    const bounds = coordinates.reduce((b, point) => b.extend(point), new LngLatBounds(coordinates[0], coordinates[0]));
    map.fitBounds(bounds, { padding: 70, maxZoom: 15 });
    const km = (Number(result.distance_m) / 1000).toFixed(1);
    const minutes = Math.round(Number(result.duration_s) / 60);
    status('fleetMapRouteStatus', 'مسیر معتبر محاسبه شد: ' + km + ' کیلومتر، حدود ' + minutes + ' دقیقه. ترافیک زنده لحاظ نشده است.');
  } catch (error) { status('fleetMapRouteStatus', error.message, true); }
});

$('fleetMapClear').addEventListener('click', () => {
  selected.splice(0, selected.length);
  for (const marker of selectedMarkers.values()) marker.remove();
  selectedMarkers.clear();
  drawStops();
  const source = map.getSource('fleet-route');
  if (source) source.setData({ type: 'FeatureCollection', features: [] });
  status('fleetMapRouteStatus', 'فهرست مسیر پاک شد.');
});

map.on('click', (event) => {
  const { lng, lat } = event.lngLat;
  selectedPin = { longitude: lng, latitude: lat };
  if (temporaryMarker) temporaryMarker.remove();
  temporaryMarker = new Marker({ color: canPin ? '#0f766e' : '#64748b' }).setLngLat([lng, lat]).addTo(map);
  $('fleetMapCoordinates').textContent = 'lon ' + lng.toFixed(6) + ' · lat ' + lat.toFixed(6) + (canPin ? ' — آماده ثبت مقصد' : ' — موقت، ذخیره‌نشده');
  const saveButton = $('fleetMapSavePin');
  if (saveButton) saveButton.disabled = false;
  if ($('fleetMapPinStatus')) status('fleetMapPinStatus', canPin ? 'نقطه انتخاب شد؛ اطلاعات مقصد را تکمیل و ثبت کنید.' : 'این نقطه فقط برای مشاهده انتخاب شده است.');
});

if (canPin && $('fleetMapSavePin')) {
  $('fleetMapSavePin').addEventListener('click', async () => {
    if (!selectedPin) { status('fleetMapPinStatus', 'ابتدا روی نقشه نقطه‌ای انتخاب کنید.', true); return; }
    const payload = {
      latitude: selectedPin.latitude,
      longitude: selectedPin.longitude,
      destination_code: $('fleetMapPinCode').value.trim(),
      title: $('fleetMapPinTitle').value.trim(),
      destination_type: $('fleetMapPinType').value,
      address_snapshot: $('fleetMapPinAddress').value.trim(),
      notes: $('fleetMapPinNotes').value.trim(),
      is_restricted: $('fleetMapPinRestricted').checked ? 1 : 0
    };
    if (!payload.destination_code || !payload.title) { status('fleetMapPinStatus', 'کد و عنوان مقصد الزامی است.', true); return; }
    const button = $('fleetMapSavePin');
    button.disabled = true;
    status('fleetMapPinStatus', 'در حال بررسی پوشش و ثبت مقصد…');
    try {
      const response = await api('fleet-map-api.php?action=pin', { method: 'POST', body: JSON.stringify(payload) });
      const result = response.result || {};
      if (!result.geo_ref || !result.destination_id) throw new Error('پاسخ ثبت مقصد کامل نیست.');
      status('fleetMapPinStatus', result.published
        ? 'مقصد ثبت و برای جست‌وجو منتشر شد. شناسه: ' + result.destination_id
        : (response.warning || 'مقصد ثبت شد اما انتشار نقطه کامل نشد.'));
      if (!result.published) {
        const retry = document.createElement('button');
        retry.type = 'button';
        retry.className = 'button secondary';
        retry.textContent = 'تلاش دوباره برای انتشار مقصد';
        retry.addEventListener('click', async () => {
          retry.disabled = true;
          try {
            await api('fleet-map-api.php?action=republish', { method: 'POST', body: JSON.stringify({ geo_ref: result.geo_ref }) });
            status('fleetMapPinStatus', 'انتشار مقصد با موفقیت انجام شد. شناسه: ' + result.destination_id);
            retry.remove();
          } catch (error) {
            status('fleetMapPinStatus', error.message, true);
            retry.disabled = false;
          }
        });
        $('fleetMapPinStatus').append(document.createTextNode(' '), retry);
      }
      $('fleetMapPinCode').value = '';
      $('fleetMapPinTitle').value = '';
      $('fleetMapPinAddress').value = '';
      $('fleetMapPinNotes').value = '';
      $('fleetMapPinRestricted').checked = false;
      selectedPin = null;
      $('fleetMapCoordinates').textContent = 'مقصد ثبت شد؛ نشانگر روی نقشه باقی ماند.';
    } catch (error) {
      status('fleetMapPinStatus', error.message, true);
      button.disabled = false;
    }
  });
}
map.on('error', (event) => {
  const message = event?.error?.message || '';
  if (message) status('fleetMapSearchStatus', 'خطای بارگذاری نقشه: ' + message, true);
});
