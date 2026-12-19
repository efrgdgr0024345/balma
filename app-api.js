/**
 * ---------------------------------------------------------------------------------
 * APP-API.JS - CLEAN VERSION 2.0 (No Report Generation)
 * Save/Load projects, address lookup, roads, photos, distance measurements
 * Last updated: 2026-01-29 - ALL REPORT CODE REMOVED
 * ---------------------------------------------------------------------------------
 * ---------------------------------------------------------------------------------
 */

// ============================================================================
// API CONSTANTS
// ============================================================================
// Use same-origin endpoint so API behavior matches deployed code in this repo.
const ADDRESSLOOKUP_API = 'addresslookup.php';
const ROAD_API_BASE = 'https://easyai.com.au/natasha/liveapi/road.php';
let autoTracePending = false;
let autoTraceTimer = null;
let autoTraceDeadline = 0;
let vegTilesPending = 0;

function noteVegTile(phase) {
  if (phase === 'start') vegTilesPending++;
  else vegTilesPending = Math.max(0, vegTilesPending - 1);
  scheduleAutoTrace();
}
window.__vegTileActivity = noteVegTile;

function markAssessmentLive() {
  document.body.classList.add('assessment-live');
  const header = document.querySelector('[data-card="vegEdit"]');
  const card = header?.closest('.card');
  if (card?.classList.contains('collapsed')) header.click();
}

function maybeAutoTraceWhenReady() {
  scheduleAutoTrace();
}

function scheduleAutoTrace() {
  if (!autoTracePending) return;
  if (autoTraceTimer) clearTimeout(autoTraceTimer);
  autoTraceTimer = setTimeout(runAutoTraceIfReady, 800);
}

function runAutoTraceIfReady() {
  if (!autoTracePending || !vegLayer || !mainLotFeature) return;
  const waitingOnTiles = vegTilesPending > 0;
  const waitingOnContext = !(roadsReady && neighborsReady) && Date.now() < autoTraceDeadline;
  if (waitingOnTiles || waitingOnContext) {
    autoTraceTimer = setTimeout(runAutoTraceIfReady, 400);
    return;
  }
  autoTracePending = false;
  log('Auto-running vegetation plots after the red mask is ready.');
  document.getElementById('traceBtn')?.click();
}

// ============================================================================
// ADDRESS LOOKUP API
// ============================================================================
function pickFirst(obj, keys) {
  for (const k of keys) {
    const v = obj?.[k];
    if (v !== undefined && v !== null && String(v).trim() !== '') return v;
  }
  return null;
}

function formatAddressFromBest(best) {
  if (!best || typeof best !== 'object') return { line1: '', sub: '' };

  const line1 =
    pickFirst(best, ['line1','address','address1','formatted','formatted_address','label','name','full','full_address','display','text']) ||
    '';

  const locality =
    pickFirst(best, ['locality','suburb','city','town','place','locality_name']) ||
    '';

  const extra =
    pickFirst(best, ['state','postcode','post_code','zip','lga','lga_name']) ||
    '';

  const sub = [locality, extra].filter(Boolean).join('  •  ');
  return { line1, sub };
}

function normalizeAddressQuery(raw) {
  const value = String(raw || '')
    .replace(/\+/g, ' ')
    .replace(/\s+-\s*$/, '')
    .replace(/[\s,]+/g, ' ')
    .trim();
  return value;
}

async function geocodeAddressQuery(rawAddress) {
  const singleLine = normalizeAddressQuery(rawAddress);
  if (!singleLine) throw new Error('Missing address query');

  const url = `${ADDRESSLOOKUP_API}?${new URLSearchParams({
    action: 'geocode',
    q: singleLine,
    maxLocations: '5'
  }).toString()}`;

  log(`🔎 Geocoding address query (via local proxy) → ${singleLine}`);
  const res = await fetch(url, { method: 'GET', credentials: 'same-origin' });
  if (!res.ok) throw new Error(`HTTP ${res.status}`);

  const j = await res.json();
  if (!j || j.ok !== true) throw new Error(j?.error || 'Geocode API returned ok=false');

  const candidates = Array.isArray(j?.candidates) ? j.candidates : [];
  if (!candidates.length) throw new Error('No address candidates found');

  candidates.sort((a, b) => Number(b?.score || 0) - Number(a?.score || 0));
  const best = candidates[0] || {};
  const x = safeNum(best?.location?.x);
  const y = safeNum(best?.location?.y);
  if (!Number.isFinite(x) || !Number.isFinite(y)) throw new Error('Geocoder returned invalid location');

  return {
    lat: y,
    lng: x,
    score: Number(best?.score || 0),
    address: String(best?.address || best?.attributes?.LongLabel || singleLine)
  };
}

async function autoloadAuditFromAddress(rawAddress) {
  const query = normalizeAddressQuery(rawAddress);
  if (!query) return;

  try {
    const best = await geocodeAddressQuery(query);
    const latEl = document.getElementById('lat');
    const lngEl = document.getElementById('lng');
    if (latEl) latEl.value = best.lat.toFixed(6);
    if (lngEl) lngEl.value = best.lng.toFixed(6);
    reflectGpsField();
    localStorage.setItem('gis_pro_lat', String(best.lat.toFixed(6)));
    localStorage.setItem('gis_pro_lng', String(best.lng.toFixed(6)));

    log(`✅ Address resolved (${Math.round(best.score)}): ${best.address}`);
    startAuditAt(best.lat, best.lng);
  } catch (err) {
    log(`❌ Address autoload failed: ${err?.message || err}`);
  }
}

async function fetchAddressLookup(lat, lng, opts = {}) {
  const qLat = safeNum(lat), qLng = safeNum(lng);
  if (!Number.isFinite(qLat) || !Number.isFinite(qLng)) throw new Error('Invalid lat/lng');

  const polyTol = Number.isFinite(+opts.polyTol) ? +opts.polyTol : 2;
  const polyR   = Number.isFinite(+opts.polyR)   ? +opts.polyR   : 250;
  const geoDist = Number.isFinite(+opts.geoDist) ? +opts.geoDist : 200;
  const geoMax  = Number.isFinite(+opts.geoMax)  ? +opts.geoMax  : 10;
  const debug   = opts.debug ? 1 : 0;

  const url =
    `${ADDRESSLOOKUP_API}?lat=${encodeURIComponent(qLat)}&lng=${encodeURIComponent(qLng)}` +
    `&polyTol=${encodeURIComponent(polyTol)}&polyR=${encodeURIComponent(polyR)}` +
    `&geoDist=${encodeURIComponent(geoDist)}&geoMax=${encodeURIComponent(geoMax)}` +
    `&debug=${encodeURIComponent(debug)}`;

  log(`🏷️ addresslookup.php request → ${url}`);

  const res = await fetch(url, { method: 'GET', mode: 'cors', credentials: 'omit' });
  if (!res.ok) throw new Error(`HTTP ${res.status}`);
  const j = await res.json();
  if (!j || j.ok !== true) throw new Error(j?.error || 'API returned ok=false');
  return j;
}

async function updateAddressFromAPI(lat, lng) {
  setAddressUI('loading', 'Address: (fetching…)', '');
  try {
    const j = await fetchAddressLookup(lat, lng, {
      polyTol: 2,
      polyR: 250,
      geoDist: 200,
      geoMax: 10,
      debug: 0
    });

    const best = j.best || j?.polygon_hits?.best || j?.geocoder?.best || null;
    const { line1, sub } = formatAddressFromBest(best);

    if (line1) {
      setAddressUI('success', line1, sub || '');
      log(`🏠 Address: ${line1}${sub ? ' — ' + sub : ''}`);
    } else {
      setAddressUI('error', 'Address: (not found)', '');
      log('⚠️ addresslookup.php: ok=true but no usable "best" address fields found.');
    }
  } catch (err) {
    setAddressUI('error', 'Address: (lookup failed)', '');
    log(`❌ addresslookup.php failed: ${err?.message || err}`);
  }
}

// ============================================================================
// ROAD PARCELS API
// ============================================================================

function isReportMapMode() {
  if (window.__BAL_REPORT_MAP_ONLY === true) return true;
  const path = (window.location?.pathname || '').toLowerCase();
  const params = new URLSearchParams(window.location?.search || '');
  if (params.get('report_map') === '1') return true;
  return path.endsWith('/map_only.php') && params.has('name');
}

function getSavedIncludedPhotoRefs(manifest) {
  const refs = (manifest?.photos?.photos || [])
    .map(p => p?.reference)
    .filter(ref => typeof ref === 'string' && ref.trim() !== '');
  return new Set(refs);
}

const ROAD_PARCEL_STYLE = {
  color: '#cbd5e1',        // Light slate grey outline
  weight: 2,
  opacity: 0.9,
  fillColor: '#cbd5e1',    // Light slate grey fill
  fillOpacity: 0.20
};

async function fetchRoadParcels(lat, lng, radiusM = 300) {
  const qLat = safeNum(lat), qLng = safeNum(lng);
  if (!Number.isFinite(qLat) || !Number.isFinite(qLng)) throw new Error('Invalid lat/lng');

  const url = `${ROAD_API_BASE}?lat=${encodeURIComponent(qLat)}&lng=${encodeURIComponent(qLng)}&radius_m=${encodeURIComponent(radiusM)}&format=custom`;
  log(`🛣️ road.php request → ${url}`);

  const res = await fetch(url, { method: 'GET', mode: 'cors', credentials: 'omit' });
  if (!res.ok) throw new Error(`HTTP ${res.status}`);
  const j = await res.json();
  if (!j || j.ok !== true) throw new Error(j?.error || 'API returned ok=false');
  if (!Array.isArray(j.roads)) return { input: j.input || {}, roads: [] };
  return { input: j.input || {}, roads: j.roads };
}

function drawRoadParcels(roads = []) {
  let added = 0;
  for (const r of roads) {
    if (!r || !Array.isArray(r.rings_gps)) continue;

    for (const ringSet of r.rings_gps) {
      if (!Array.isArray(ringSet) || ringSet.length < 3) continue;

      const latlngs = ringSet
        .map(pt => Array.isArray(pt) ? [safeNum(pt[0]), safeNum(pt[1])] : [NaN, NaN])
        .filter(ll => Number.isFinite(ll[0]) && Number.isFinite(ll[1]));

      if (latlngs.length < 3) continue;

      const poly = L.polygon(latlngs, ROAD_PARCEL_STYLE);
      poly.feature = poly.feature || { type:'Feature', properties:{} };
      poly.feature.properties = Object.assign({}, (r.properties||{}), poly.feature.properties||{});
      
      // Add tooltip to make road parcels easier to identify
      const roadName = r.properties?.ROAD_NAME || r.properties?.NAME || 'Road Parcel';
      poly.bindTooltip(roadName, {
        permanent: false,
        direction: 'center',
        className: 'road-parcel-tooltip'
      });
      
      // Make sure parcels render below other features
      poly.setStyle({ interactive: true });
      
      poly.addTo(groups.roads);
      added++;
    }
  }
  return added;
}

async function loadRoadParcelsAt(lat, lng, radiusM = 300) {
  setStatus('roads', 'loading');
  try {
    const { input, roads } = await fetchRoadParcels(lat, lng, radiusM);
    roadParcels = roads;  // Store for save/load
    const added = drawRoadParcels(roads);
    roadsReady = true;
    setStatus('roads', 'success');
    log(`✅ road.php: ${added} parcel polygons drawn (radius ${input.radius_m ?? radiusM} m).`);

    log('🔄 Roads loaded, updating spectral exclusions...');
    scheduleSpectralUpdate();
    maybeAutoTraceWhenReady();
  } catch (err) {
    setStatus('roads', 'error');
    roadsReady = false;
    log(`❌ road.php failed: ${err?.message || err}`);
  }
}

// ============================================================================
// PHOTOS API & PROCESSING
// ============================================================================
function normalizePhotoResults(j) {
  const arr =
    (Array.isArray(j?.results) && j.results) ||
    (Array.isArray(j?.photos) && j.photos) ||
    (Array.isArray(j?.data) && j.data) ||
    (Array.isArray(j) && j) ||
    [];
  const out = [];
  for (const it of arr) {
    if (!it) continue;
    const ref = it.reference ?? it.ref ?? it.pano_id ?? it.panoid ?? it.id ?? it.panoId;
    const lat = safeNum(it.lat ?? it.latitude);
    const lng = safeNum(it.lng ?? it.lon ?? it.longitude);
    const heading = safeNum(it.heading ?? it.direction ?? it.angle ?? 0);
    if (!ref || !Number.isFinite(lat) || !Number.isFinite(lng)) continue;
    out.push({ 
      ref: String(ref), 
      lat, 
      lng, 
      heading: Number.isFinite(heading) ? heading : 0,
      raw: it 
    });
  }
  return out;
}

async function fetchPhotos(lat, lng) {
  const qLat = safeNum(lat), qLng = safeNum(lng);
  if (!Number.isFinite(qLat) || !Number.isFinite(qLng)) throw new Error('Invalid lat/lng');

  const url = `${PHOTO_API_BASE}?lat=${encodeURIComponent(qLat)}&lng=${encodeURIComponent(qLng)}`;
  log(`📷 photoapi.php search → ${url}`);

  const res = await fetch(url, { method:'GET', mode:'cors', credentials:'omit' });
  if (!res.ok) throw new Error(`HTTP ${res.status}`);
  const j = await res.json();
  const results = normalizePhotoResults(j);
  return { raw: j, results };
}

function clearPhotos() {
  groups.photos.clearLayers();
  groups.parrows.clearLayers();
  photoAll = [];
  photoMarkers = [];
  lastVegBoundaryLines = null;
  photosReady = false;
  setStatus('photos', '');
  setStatus('parrows', '');
}

function makeArrowIcon(headingDeg) {
  const deg = Math.round(((headingDeg % 360) + 360) % 360);
  const html = `<div class="photo-arrow"><span style="transform:rotate(${deg}deg)">▶</span></div>`;
  return L.divIcon({ className:'', html, iconSize:[18,18], iconAnchor:[9,9] });
}

function photoViewerUrl(ref, headingDeg) {
  const h = Math.round(((headingDeg % 360) + 360) % 360);
  return `${PHOTO_API_BASE}?ref=${encodeURIComponent(ref)}&heading=${encodeURIComponent(h)}`;
}

function indexToLetters(index) {
  let n = Number(index);
  if (!Number.isFinite(n) || n < 0) return 'a';
  let out = '';
  do {
    out = String.fromCharCode(97 + (n % 26)) + out;
    n = Math.floor(n / 26) - 1;
  } while (n >= 0);
  return out;
}

function buildIncludedByPlotMap() {
  const includedByPlot = {};
  groups.photos.eachLayer(marker => {
    const m = photoMarkerMeta.get(marker);
    if (!m?.plotNumber || m.includedInReport === false) return;
    const key = String(m.plotNumber);
    if (!includedByPlot[key]) includedByPlot[key] = [];
    includedByPlot[key].push(m);
  });
  return includedByPlot;
}

function getPhotoDisplayLabel(meta, includedByPlot = null) {
  if (!meta?.plotNumber) return String(meta?.photoNumber || '?');
  if (meta?.includedInReport === false) return `${meta.plotNumber}–`;
  const source = includedByPlot || buildIncludedByPlotMap();
  const rank = getPlotSelectionRank(meta, source);
  if (rank == null) return `${meta.plotNumber}?`;
  return `${meta.plotNumber}${indexToLetters(rank - 1)}`;
}

function attachPhotoMarker(marker, meta, photoNumber) {
  marker.on('click', () => {
    const m = photoMarkerMeta.get(marker) || meta || {};
    const ref = m.ref;
    const heading = Number.isFinite(m.heading) ? m.heading : 0;
    const distM = Number.isFinite(m.distM) ? m.distM : null;
    const num = m.photoNumber || photoNumber || '?';
    const label = getPhotoDisplayLabel(m);
    const plotNum = m.plotNumber || '?';
    const toggleId = String(ref || `${plotNum}-${num}`).replace(/[^a-zA-Z0-9_-]/g, '_');

    const imgUrl = photoViewerUrl(ref, heading);

    const html = `
      <div style="min-width:280px">
        <div style="font-weight:900;margin-bottom:8px;font-size:14px">Photo ${label}</div>
        <div style="font-size:12px;opacity:.9;margin-bottom:8px">
          <b>Plot:</b> ${plotNum} &nbsp; • &nbsp; <b>Heading:</b> ${Math.round(heading)}° &nbsp; • &nbsp; <b>Edge Distance:</b> ${distM==null?'—':fmtM(distM)}
        </div>
        <button type="button" data-photo-toggle="${toggleId}" style="margin:0 0 8px 0;padding:6px 8px;border-radius:6px;border:1px solid #1f2937;background:${m.includedInReport === false ? '#7f1d1d' : '#064e3b'};color:#fff;font-weight:700;cursor:pointer;width:100%">${m.includedInReport === false ? 'Include in report' : 'Exclude from report'}</button>
        <img src="${imgUrl}" style="width:100%;border-radius:10px;border:1px solid rgba(255,255,255,.12)" />
        <div style="font-size:10px;opacity:.65;margin-top:6px;word-break:break-all">
          Reference: ${ref}
        </div>
      </div>
    `;
    marker.bindPopup(html, { maxWidth: 420 }).openPopup();
    marker.once('popupopen', () => {
      const btn = marker.getPopup()?.getElement()?.querySelector(`[data-photo-toggle="${toggleId}"]`);
      if (!btn) return;
      btn.addEventListener('click', () => {
        const liveMeta = photoMarkerMeta.get(marker) || {};
        const currentlyIncluded = liveMeta.includedInReport !== false;
        liveMeta.includedInReport = !currentlyIncluded;
        photoMarkerMeta.set(marker, liveMeta);
        refreshPhotoMarkerStyles();
        marker.closePopup();
        marker.fire('click');
      });
    });
  });

  marker.on('mouseover', (e) => {
    const m = photoMarkerMeta.get(marker) || meta || {};
    const ref = m.ref;
    const heading = Number.isFinite(m.heading) ? m.heading : 0;
    const distM = Number.isFinite(m.distM) ? m.distM : null;
    const num = m.photoNumber || photoNumber || '?';
    const plotNum = m.plotNumber || '?';

    const imgUrl = photoViewerUrl(ref, heading);
    
    // Different display if plot is assigned
    const plotDisplay = m.plotNumber 
      ? `<b style="color:#10b981;font-size:14px">→ PLOT ${plotNum}</b>`
      : `<b style="color:#ef4444">NO PLOT</b>`;

    document.getElementById('photoPreviewInfo').innerHTML = 
      `<b>Photo ${getPhotoDisplayLabel(m)}</b> &nbsp;•&nbsp; ${plotDisplay} &nbsp;•&nbsp; Heading: ${Math.round(heading)}° &nbsp;•&nbsp; Distance: ${distM==null?'—':fmtM(distM)}`;
    
    const imgContainer = document.getElementById('photoPreviewImgContainer');
    imgContainer.innerHTML = '<div class="preview-loading">Loading image...</div>';

    const img = new Image();
    img.onload = () => {
      imgContainer.innerHTML = '';
      imgContainer.appendChild(img);
    };
    img.onerror = () => {
      imgContainer.innerHTML = '<div class="preview-loading">Failed to load image</div>';
    };
    img.src = imgUrl;

    const mRect = map.getContainer().getBoundingClientRect();
    const x = e.originalEvent.clientX - mRect.left;
    const y = e.originalEvent.clientY - mRect.top;
    
    photoHoverPreview.style.left = (x + 20) + 'px';
    photoHoverPreview.style.top = (y + 20) + 'px';
    photoHoverPreview.style.display = 'block';
  });

  marker.on('mouseout', () => {
    photoHoverPreview.style.display = 'none';
  });
}

function getPlotSelectionRank(meta, includedByPlot) {
  if (!meta?.plotNumber || meta?.includedInReport === false) return null;
  const plotKey = String(meta.plotNumber);
  const selected = (includedByPlot[plotKey] || []).slice().sort((a, b) => (a.photoNumber || 0) - (b.photoNumber || 0));
  const idx = selected.findIndex(item => item.ref === meta.ref);
  return idx >= 0 ? (idx + 1) : null;
}

function refreshPhotoMarkerStyles() {
  const includedByPlot = buildIncludedByPlotMap();

  groups.photos.eachLayer(marker => {
    const meta = photoMarkerMeta.get(marker);
    if (!meta?.photoNumber || typeof marker.setIcon !== 'function') return;

    try {
      const isIncluded = meta.includedInReport !== false;
      const rank = getPlotSelectionRank(meta, includedByPlot);
      const isPrimary = isIncluded && rank !== null && rank <= 3;
      const extraClass = isIncluded ? (isPrimary ? 'is-included is-primary' : 'is-included') : 'is-excluded';
      const displayNumber = getPhotoDisplayLabel(meta, includedByPlot);

      marker.setIcon(L.divIcon({
        className: '',
        html: `<div class="photo-marker-label ${extraClass}" title="Photo ${displayNumber}">${displayNumber}</div>`,
        iconSize: [24, 24],
        iconAnchor: [12, 12]
      }));
    } catch (e) {
      console.warn('⚠️ Failed to refresh marker style:', e?.message || e);
    }
  });

  const selectedMap = {};
  Object.keys(includedByPlot).forEach(plotNum => {
    const ordered = includedByPlot[plotNum].slice().sort((a, b) => (a.photoNumber || 0) - (b.photoNumber || 0));
    selectedMap[plotNum] = ordered.map(m => m.photoNumber);
  });
  window.correctPhotosByPlot = selectedMap;
}

function applyPhotoSelectionByPlot() {
  const byPlot = {};
  groups.photos.eachLayer(m => {
    const meta = photoMarkerMeta.get(m);
    if (!meta?.plotNumber) return;
    const key = String(meta.plotNumber);
    if (!byPlot[key]) byPlot[key] = [];
    byPlot[key].push(meta);
  });

  Object.keys(byPlot).forEach(plotNum => {
    const arr = byPlot[plotNum].slice().sort((a, b) => (a.photoNumber || 0) - (b.photoNumber || 0));
    if (arr.length <= 3) {
      arr.forEach(m => { m.includedInReport = true; });
      return;
    }

    // Keep 3 representative photos per plot: first, middle, last.
    const left = arr[0];
    const right = arr[arr.length - 1];
    const mid = arr[Math.floor((arr.length - 1) / 2)];
    const keepRefs = new Set([left.ref, right.ref, mid.ref]);
    arr.forEach(m => {
      m.includedInReport = keepRefs.has(m.ref);
    });
  });

  refreshPhotoMarkerStyles();
}

function plotAllPhotos(results) {
  groups.photos.clearLayers();
  groups.parrows.clearLayers();
  photoMarkers = [];

  for (let i = 0; i < results.length; i++) {
    const p = results[i];
    const ll = L.latLng(p.lat, p.lng);

    const marker = L.circleMarker(ll, {
      radius: 6,
      weight: 2,
      color: '#ffffff',
      opacity: 1,
      fillColor: '#3b82f6',
      fillOpacity: 0.9
    });

    const meta = { 
      ref: p.ref, 
      lat: p.lat, 
      lng: p.lng, 
      heading: NaN, 
      distM: NaN, 
      nearestLatLng: null,
      photoNumber: i + 1
    };
    photoMarkerMeta.set(marker, meta);
    attachPhotoMarker(marker, meta, i + 1);

    marker.addTo(groups.photos);
    photoMarkers.push(marker);
  }
}

async function loadPhotosFromLotBoundary(lotFeature) {
  if (!lotFeature?.geometry) {
    log('⚠️ Photos: no lot feature to buffer from.');
    return;
  }

  setStatus('photos', 'loading');
  
  try {
    const requestedRadiusM = getPhotoSearchRM();
    const outsideCircleAllowanceM = 25;
    const minRadiusFor150mCircleWithAllowanceM = 150 + outsideCircleAllowanceM;
    const effectiveRadiusM = Math.max(requestedRadiusM, minRadiusFor150mCircleWithAllowanceM);
    const searchArea = turf.buffer(lotFeature, effectiveRadiusM, { units: 'meters' });
    const bbox = turf.bbox(searchArea);
    const centerLng = (bbox[0] + bbox[2]) / 2;
    const centerLat = (bbox[1] + bbox[3]) / 2;

    if (effectiveRadiusM > requestedRadiusM) {
      log(`ℹ️ Photo search radius increased from ${requestedRadiusM}m to ${effectiveRadiusM}m to include pins up to ${outsideCircleAllowanceM}m outside the 150m circle.`);
    }
    log(`📷 Photo search area: ${effectiveRadiusM}m buffer from lot boundary (center: ${centerLat.toFixed(6)}, ${centerLng.toFixed(6)})`);
    
    const { results } = await fetchPhotos(centerLat, centerLng);
    
    const filteredResults = results.filter(p => {
      const pt = turf.point([p.lng, p.lat]);
      try {
        return turf.booleanPointInPolygon(pt, searchArea);
      } catch {
        return false;
      }
    });
    
    photoAll = filteredResults;
    plotAllPhotos(filteredResults);
    photosReady = true;
    setStatus('photos', 'success');
    log(`✅ Photos: ${results.length} total found, ${filteredResults.length} within ${effectiveRadiusM}m of lot boundary.`);

    if (lastVegGeo) {
      filterPhotosToVegetation(lastVegGeo);
    }
  } catch (e) {
    photosReady = false;
    setStatus('photos', 'error');
    log(`❌ photoapi.php search failed: ${e?.message || e}`);
  }
}

function buildVegetationBoundaryLines(vegGeo) {
  const lines = [];
  try {
    const feats = (vegGeo?.type === 'FeatureCollection') ? (vegGeo.features || []) : [];
    console.log('');
    console.log('🔧 Building boundary lines for', feats.length, 'vegetation features');
    console.log('━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━');
    
    // CRITICAL CHECK: Verify features have plotNumber BEFORE processing
    console.log('🔍 PRE-CHECK: Do features have plotNumber?');
    feats.forEach((f, i) => {
      const hasPlotNum = f?.properties?.plotNumber;
      console.log(`   Feature ${i}: plotNumber = ${hasPlotNum} ${!hasPlotNum ? '⚠️ MISSING!' : '✓'}`);
    });
    console.log('━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━');
    
    for (let i = 0; i < feats.length; i++) {
      const f = feats[i];
      if (!f?.geometry) continue;
      const t = f.geometry.type;
      if (t !== 'Polygon' && t !== 'MultiPolygon') continue;

      const fromProperties = f.properties?.plotNumber;
      const calculated = i + 1;
      const plotNumber = fromProperties || calculated;
      
      console.log(`Feature ${i}:`);
      console.log(`  - f.properties.plotNumber: ${fromProperties}`);
      console.log(`  - Calculated (i+1): ${calculated}`);
      console.log(`  - Using plotNumber: ${plotNumber}`);
      console.log(`  - Geometry type: ${t}`);
      
      const l = turf.polygonToLine(f);
      let segmentCount = 0;
      turf.flattenEach(l, (lf) => { 
        if (lf?.geometry) {
          // IMPORTANT: Create a NEW properties object to avoid reference sharing
          lf.properties = { 
            ...lf.properties,
            plotNumber: plotNumber 
          };
          lines.push(lf);
          segmentCount++;
        }
      });
      
      console.log(`  - Created ${segmentCount} line segments with plotNumber: ${plotNumber}`);
    }
    
    console.log('━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━');
    console.log(`✅ Total: ${lines.length} boundary line segments created`);
    
    // VERIFY: Check if all segments have the same plotNumber (BUG CHECK)
    const plotNumbers = lines.map(l => l.properties?.plotNumber);
    const uniquePlotNumbers = [...new Set(plotNumbers)];
    console.log(`📊 Unique plot numbers in segments: [${uniquePlotNumbers.join(', ')}]`);
    if (uniquePlotNumbers.length === 1) {
      console.error(`⚠️ WARNING: All ${lines.length} line segments have the SAME plot number: ${uniquePlotNumbers[0]}`);
      console.error(`   This is a BUG - segments should have different plot numbers!`);
    } else {
      console.log(`✅ Line segments correctly distributed across ${uniquePlotNumbers.length} plots`);
    }
    console.log('');
  } catch (e) {
    log(`⚠️ buildVegetationBoundaryLines failed: ${e?.message || e}`);
  }
  return turf.featureCollection(lines);
}

function nearestOnLines(pointFeat, lineFC) {
  let best = { distM: Infinity, nearest: null, sourceLine: null };
  if (!lineFC?.features?.length) return best;

  for (const lf of lineFC.features) {
    if (!lf?.geometry) continue;
    try {
      const np = turf.nearestPointOnLine(lf, pointFeat, { units:'meters' });
      const d = Number(np?.properties?.dist);
      if (Number.isFinite(d) && d < best.distM) {
        // IMPORTANT: Create NEW properties object to avoid reference sharing
        if (lf.properties?.plotNumber) {
          np.properties = { 
            ...np.properties,
            plotNumber: lf.properties.plotNumber 
          };
        }
        best = { distM: d, nearest: np, sourceLine: lf };
      }
    } catch {}
  }
  return best;
}

function buildLotBoundaryLines(lotFeature) {
  const lines = [];
  try {
    if (!lotFeature?.geometry) return turf.featureCollection([]);
    
    const t = lotFeature.geometry.type;
    if (t !== 'Polygon' && t !== 'MultiPolygon') return turf.featureCollection([]);

    const l = turf.polygonToLine(lotFeature);
    turf.flattenEach(l, (lf) => { if (lf?.geometry) lines.push(lf); });
  } catch (e) {
    log(`⚠️ buildLotBoundaryLines failed: ${e?.message || e}`);
  }
  return turf.featureCollection(lines);
}

function addAssessmentRingLabel(bufferFeature, text) {
  try {
    const line = turf.polygonToLine(bufferFeature);
    const flat = [];
    turf.flattenEach(line, (f) => { if (f?.geometry) flat.push(f); });
    if (!flat.length) return;
    flat.sort((a, b) => turf.length(b, { units: 'meters' }) - turf.length(a, { units: 'meters' }));
    const len = turf.length(flat[0], { units: 'meters' });
    const pt = turf.along(flat[0], Math.max(8, len * 0.08), { units: 'meters' });
    const coords = pt?.geometry?.coordinates;
    if (!coords) return;
    L.marker([coords[1], coords[0]], {
      interactive: false,
      icon: L.divIcon({
        className: 'bal-ring-label',
        html: `<span>${text}</span>`,
        iconSize: [52, 18],
        iconAnchor: [26, 9]
      })
    }).addTo(groups.lot);
  } catch (e) {
    log(`⚠️ Could not label ${text}: ${e?.message || e}`);
  }
}

function drawBalRadiusRings(lotFeature) {
  const source = cloneGeo(lotFeature);
  const ring100 = turf.buffer(cloneGeo(source), 100, { units: 'meters' });
  const ring150 = turf.buffer(cloneGeo(source), 150, { units: 'meters' });
  global150m = ring150;
  if (ring100) {
    L.geoJSON(ring100, {
      style: { color: '#f59e0b', weight: 2, dashArray: '2, 6', fillOpacity: 0, interactive: false }
    }).addTo(groups.lot);
    addAssessmentRingLabel(ring100, '100 m');
  }
  if (ring150) {
    L.geoJSON(ring150, {
      style: { color: '#ee5253', weight: 2, dashArray: '6, 5', fillOpacity: 0, interactive: false }
    }).addTo(groups.lot);
    addAssessmentRingLabel(ring150, '150 m');
  }
  return ring150;
}

function drawDistanceMeasurements(vegGeo, lotFeature) {
  groups.measurements.clearLayers();
  
  if (!vegGeo?.features?.length || !lotFeature?.geometry) {
    log('ℹ️ Distance measurements: missing vegetation or lot data.');
    return;
  }

  setStatus('measurements', 'loading');

  try {
    const lotBoundary = buildLotBoundaryLines(lotFeature);

    if (!lotBoundary.features.length) {
      log('⚠️ Distance measurements: could not derive lot boundary.');
      setStatus('measurements', 'error');
      return;
    }

    let measurementCount = 0;

    for (const vegFeature of vegGeo.features) {
      if (!vegFeature?.geometry) continue;
      
      try {
        const vegType = vegFeature.geometry.type;
        if (vegType !== 'Polygon' && vegType !== 'MultiPolygon') continue;

        const vegLine = turf.polygonToLine(vegFeature);
        
        let shortestDist = Infinity;
        let bestFromPoint = null;
        let bestToPoint = null;

        turf.flattenEach(vegLine, (vegLineFeature) => {
          if (!vegLineFeature?.geometry) return;
          
          try {
            const vegLength = turf.length(vegLineFeature, { units: 'meters' });
            const numSamples = Math.min(Math.ceil(vegLength / 5), 30);
            
            for (let i = 0; i <= numSamples; i++) {
              const along = (i / numSamples) * vegLength;
              const vegSamplePoint = turf.along(vegLineFeature, along, { units: 'meters' });
              
              for (const lotLine of lotBoundary.features) {
                if (!lotLine?.geometry) continue;
                
                try {
                  const nearestOnLot = turf.nearestPointOnLine(lotLine, vegSamplePoint, { units: 'meters' });
                  const dist = Number(nearestOnLot?.properties?.dist);
                  
                  if (Number.isFinite(dist) && dist < shortestDist) {
                    shortestDist = dist;
                    bestFromPoint = nearestOnLot.geometry.coordinates;
                    bestToPoint = vegSamplePoint.geometry.coordinates;
                  }
                } catch {}
              }
            }
          } catch {}
        });

        if (Number.isFinite(shortestDist) && bestFromPoint && bestToPoint) {
          const fromLL = L.latLng(bestFromPoint[1], bestFromPoint[0]);
          const toLL = L.latLng(bestToPoint[1], bestToPoint[0]);
          const dx = (toLL.lng - fromLL.lng) * Math.cos(fromLL.lat * Math.PI / 180);
          const dy = toLL.lat - fromLL.lat;
          const deg = Math.atan2(dx, dy) * 180 / Math.PI;
          
          L.polyline([fromLL, toLL], {
            color: '#f59e0b',
            weight: 2,
            opacity: 0.95
          }).addTo(groups.measurements);
          
          L.circleMarker(fromLL, {
            radius: 3,
            weight: 1,
            color: '#ffffff',
            fillColor: '#111827',
            fillOpacity: 1
          }).addTo(groups.measurements);
          
          L.marker(toLL, {
            interactive: false,
            icon: L.divIcon({
              className: 'bal-arrow',
              html: `<span style="transform:rotate(${deg.toFixed(1)}deg)">▲</span>`,
              iconSize: [16, 16],
              iconAnchor: [8, 8]
            })
          }).addTo(groups.measurements);
          
          const midLat = (fromLL.lat + toLL.lat) / 2;
          const midLng = (fromLL.lng + toLL.lng) / 2;
          const distLabel = `${Math.round(shortestDist)} m`;
          
          L.marker([midLat, midLng], {
            interactive: false,
            icon: L.divIcon({
              className: '',
              html: `<div class="distance-label">${distLabel}</div>`,
              iconSize: [46, 18],
              iconAnchor: [23, 9]
            })
          }).addTo(groups.measurements);
          
          measurementCount++;
        }
      } catch (e) {}
    }

    setStatus('measurements', 'success');
    log(`📏 Distance measurements: drew ${measurementCount} lines (one per vegetation plot).`);
    
  } catch (e) {
    setStatus('measurements', 'error');
    log(`❌ Distance measurements failed: ${e?.message || e}`);
  }
}

function filterPhotosToVegetation(vegGeo) {
  lastVegGeo = vegGeo;
  captureGreenPlotBaseline();
  if (mainLotFeature) drawDistanceMeasurements(vegGeo, mainLotFeature);

  if (!photoMarkers.length) {
    log('ℹ️ Photos: none plotted yet to filter.');
    return;
  }
  if (!vegGeo?.features?.length) {
    log('⚠️ Photos: vegetation polygons empty; cannot filter.');
    return;
  }

  setStatus('parrows', 'loading');

  lastVegBoundaryLines = buildVegetationBoundaryLines(vegGeo);
  if (!lastVegBoundaryLines?.features?.length) {
    setStatus('parrows', 'error');
    log('❌ Photos: could not derive vegetation boundary lines.');
    return;
  }

  const maxDistM = getPhotoMaxDistM();
  let kept = 0, dropped = 0, hiddenNotSelected = 0;
  let photoCounter = 1;
  const savedIncludedRefs = window.__BAL_REPORT_INCLUDED_REFS instanceof Set ? window.__BAL_REPORT_INCLUDED_REFS : null;

  groups.parrows.clearLayers();
  groups.photos.clearLayers();

  for (const marker of photoMarkers) {
    const meta = photoMarkerMeta.get(marker);
    if (!meta) continue;

    const pt = turf.point([meta.lng, meta.lat]);
    const best = nearestOnLines(pt, lastVegBoundaryLines);
    const withinVegDistance = Number.isFinite(best.distM) && best.distM <= maxDistM;
    if (!withinVegDistance) {
      dropped++;
      continue;
    }

    const n = best.nearest;
    const nLng = n?.geometry?.coordinates?.[0];
    const nLat = n?.geometry?.coordinates?.[1];

    const heading = (() => {
      try {
        const b = turf.bearing(pt, n);
        return (b + 360) % 360;
      } catch { return 0; }
    })();

    meta.distM = Number.isFinite(best.distM) ? best.distM : NaN;
    meta.heading = heading;
    meta.nearestLatLng = (Number.isFinite(nLat) && Number.isFinite(nLng)) ? L.latLng(nLat, nLng) : null;
    
    // Get plot number from the nearest line segment (which has plotNumber in properties)
    const nearestPlotNumber = best.nearest?.properties?.plotNumber;
    const sourceLinePlot = best.sourceLine?.properties?.plotNumber;
    const resolvedPlotNumber = withinVegDistance ? (nearestPlotNumber || sourceLinePlot || null) : null;
    
    console.log(`━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━`);
    console.log(`📷 Photo #${photoCounter} (ref: ${meta.ref?.substring(0,10)}...)`);
    console.log(`   Distance to boundary: ${Math.round(best.distM)}m`);
    console.log(`   Source line plot number: ${sourceLinePlot}`);
    console.log(`   Nearest point plot number: ${nearestPlotNumber}`);
    console.log(`   Assigned to Plot: ${resolvedPlotNumber || 'NONE'}`);
    
    if (!resolvedPlotNumber) {
      console.warn(`   ⚠️ WARNING: No plot number assigned!`);
      console.warn(`   Source line properties:`, best.sourceLine?.properties);
      console.warn(`   Nearest point properties:`, best.nearest?.properties);
    }
    
    meta.plotNumber = resolvedPlotNumber;
    if (savedIncludedRefs && savedIncludedRefs.size > 0) {
      meta.includedInReport = savedIncludedRefs.has(meta.ref);
    } else if (typeof meta.includedInReport === 'undefined') {
      meta.includedInReport = true;
    }

    if (isReportMapMode() && meta.includedInReport === false) {
      hiddenNotSelected++;
      continue;
    }

    meta.photoNumber = photoCounter;
    photoCounter++;

    console.log(`   meta.plotNumber set to: ${meta.plotNumber}`);
    console.log(`━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━`);
    
    photoMarkerMeta.set(marker, meta);

    const ll = L.latLng(meta.lat, meta.lng);
    let numberedMarker = null;

    try {
      numberedMarker = L.marker(ll, {
        icon: L.divIcon({
          className: '',
          html: `<div class="photo-marker-label">${meta.photoNumber}</div>`,
          iconSize: [24, 24],
          iconAnchor: [12, 12]
        })
      });
    } catch (e) {
      console.warn('⚠️ Failed to create numbered marker icon, using circle fallback:', e?.message || e);
      numberedMarker = L.circleMarker(ll, {
        radius: 7,
        weight: 2,
        color: '#ffffff',
        opacity: 1,
        fillColor: '#3b82f6',
        fillOpacity: 0.9
      });
    }

    photoMarkerMeta.set(numberedMarker, meta);
    attachPhotoMarker(numberedMarker, meta, meta.photoNumber);
    
    // Verify metadata was stored
    const storedMeta = photoMarkerMeta.get(numberedMarker);
    console.log(`✓ Marker metadata stored: Photo #${storedMeta?.photoNumber} → Plot ${storedMeta?.plotNumber}`);
    
    numberedMarker.addTo(groups.photos);

    try {
      const fromLL = L.latLng(meta.lat, meta.lng);
      const toLL = meta.nearestLatLng;

      if (toLL) {
        L.polyline([fromLL, toLL], {
          color: '#60a5fa',
          weight: 2,
          opacity: 0.75,
          dashArray: '6,6'
        }).addTo(groups.parrows);

        L.marker(toLL, { 
          icon: makeArrowIcon(heading), 
          interactive: false 
        }).addTo(groups.parrows);

        if (getPhotoAutoPop()) {
          numberedMarker.openPopup();
        }
      }
    } catch {}

    kept++;
  }

  setStatus('parrows', 'success');
  const hiddenMsg = hiddenNotSelected > 0 ? `, hidden not-selected ${hiddenNotSelected}` : '';
  log(`📌 Photos filtered & numbered: kept ${kept}, removed ${dropped}${hiddenMsg} (max edge dist = ${maxDistM} m).`);
  
  // Debug: Show plot assignments
  console.log('');
  console.log('═══════════════════════════════════════');
  console.log('📷 PHOTO TO PLOT ASSIGNMENTS');
  console.log('═══════════════════════════════════════');
  
  const plotGroups = {};
  groups.photos.eachLayer(m => {
    const meta = photoMarkerMeta.get(m);
    if (!meta) return;
    const plotNum = meta.plotNumber || 'UNASSIGNED';
    if (!plotGroups[plotNum]) plotGroups[plotNum] = [];
    plotGroups[plotNum].push(meta.photoNumber);
  });
  
  Object.keys(plotGroups).sort().forEach(plotNum => {
    const photos = plotGroups[plotNum].sort((a,b) => a-b);
    console.log(`Plot ${plotNum}: Photos [${photos.join(', ')}]`);
  });
  
  // NEW: Save this correct mapping globally for use during save
  window.correctPhotosByPlot = plotGroups;
  console.log('✅ Saved correct photo-to-plot mapping to window.correctPhotosByPlot');

  if (!(savedIncludedRefs && savedIncludedRefs.size > 0)) {
    applyPhotoSelectionByPlot();
  } else {
    refreshPhotoMarkerStyles();
  }
  
  console.log('═══════════════════════════════════════');
  console.log('');
}

document.getElementById('photoMaxDistM').addEventListener('input', () => {
  if (window.__photoDebounce) clearTimeout(window.__photoDebounce);
  window.__photoDebounce = setTimeout(() => {
    if (lastVegGeo && photoMarkers.length) {
      log('🔁 Re-filtering photos (threshold changed)…');
      try { photoHoverPreview.style.display = 'none'; } catch {}
      try { map.closePopup(); } catch {}
      filterPhotosToVegetation(lastVegGeo);
    }
  }, 220);
});

// ============================================================================
// RIGHT-CLICK / PINPOINT
// ============================================================================
let pendingMarker = null;

function setPendingLocation(latlng) {
  if (!latlng) return;
  const lat = Number(latlng.lat).toFixed(6);
  const lng = Number(latlng.lng).toFixed(6);
  document.getElementById('lat').value = lat;
  document.getElementById('lng').value = lng;
  localStorage.setItem('gis_pro_lat', lat);
  localStorage.setItem('gis_pro_lng', lng);
  reflectGpsField();

  if (pendingMarker) {
    map.removeLayer(pendingMarker);
    if (pendingMarker.__ring) map.removeLayer(pendingMarker.__ring);
  }

  pendingMarker = L.circleMarker(latlng, {
    radius: 1.5, 
    weight: 1, 
    color: '#ffffff',
    fillColor: '#f59e0b', 
    fillOpacity: 1, 
    opacity: 1
  }).addTo(map);

  const ring = L.circleMarker(latlng, {
    radius: 4, 
    weight: 1, 
    color: 'rgba(245,158,11,0.5)',
    fillOpacity: 0, 
    opacity: 0.8
  }).addTo(map);

  pendingMarker.__ring = ring;
  log(`📍 Target: ${lat}, ${lng} (right-click set).`);
}

map.on('contextmenu', (e) => { 
  setPendingLocation(e.latlng); 
});

// ============================================================================
// AUDIT INITIALIZATION
// ============================================================================
function startAuditAt(lat, lng) {
  Object.values(groups).forEach(g => g.clearLayers());
  vegLayer = null; 
  global150m = null;
  roadsReady = false; 
  neighborsReady = false;
  autoTracePending = true;
  autoTraceDeadline = Date.now() + 12000;
  markAssessmentLive();
  mainLotFeature = null;
  neighborFeatures = [];
  
  // Reset contour layer so it reloads fresh for new area
  if (contourLayer) {
    map.removeLayer(groups.contours);
    contourLayer = null;
    const checkbox = document.querySelector('.chk-box[data-layer="contours"]');
    if (checkbox) checkbox.checked = false;
  }
  
  hideHover();

  setAddressUI('loading', 'Address: (fetching…)', '');

  ['lot','veg','vblocks','plotLabels','roads','neighbors','photos','parrows','measurements'].forEach(k => setStatus(k, ''));
  setStatus('lot', 'loading');
  setStatus('roads', 'loading');
  setStatus('photos', 'loading');

  lastVegGeo = null;
  lastVegBoundaryLines = null;

  // Re-initialize cadastre layer (persistent)
  initCadastreLayer();
  // Note: Contours load after zoom in the 'lot' event handler

  log(`🚀 Initializing audit at ${lat}, ${lng}...`);

  updateAddressFromAPI(lat, lng);
  loadRoadParcelsAt(lat, lng, 300);

  const es = new EventSource(`stream_worker.php?action=stream&lat=${lat}&lng=${lng}`);
  
  // Debug: log all messages
  es.onmessage = (e) => {
    log(`📨 SSE message (no event type): ${e.data.substring(0, 100)}...`);
  };
  
  es.onerror = (err) => {
    log(`❌ SSE connection error`);
    console.error('EventSource error:', err);
  };

  es.addEventListener('lot', e => {
    log('🔵 LOT EVENT RECEIVED');
    console.log('Lot event data:', e.data);
    try {
      const data = JSON.parse(e.data);
      console.log('Parsed lot data:', data);
      if (data && data.geometry) {
        mainLotFeature = data;

        L.geoJSON(data, {
          style: MAIN_LOT_STYLE_BASE,
          onEachFeature: (f, layer) => attachLotHoverEvents(f, layer, true)
        }).addTo(groups.lot);

        const ring150 = drawBalRadiusRings(data);
        L.geoJSON(turf.mask(cloneGeo(global150m)), { 
          style:{ fillColor:'#000', fillOpacity:0.35, weight:0, interactive:false } 
        }).addTo(groups.mask);

        vegLayer = new L.VegetationMask(imageryUrl, {
          clipPolygon: global150m,
          excludePolygons: null,
          sensitivity: document.getElementById('sensSlider').value,
          minAreaM2: getMinVegPlotAreaM2()  // Use current MIN VEG PLOT setting
        }).addTo(groups.veg);

        // Initial spectral update (might not have roads yet)
        scheduleSpectralUpdate();

        map.fitBounds(L.geoJSON(ring150).getBounds(), { padding: [50, 50] });

        // Load contours AFTER zoom - this ensures they load for the visible area
        setTimeout(() => {
          initContourLayer();
        }, 500); // Small delay to ensure map has finished zooming

        // Force another spectral update after roads should be loaded
        setTimeout(() => {
          log('🔄 Updating spectral exclusions (roads should be loaded now)...');
          updateSpectralExclusionsAndRedraw();
        }, 1000);

        try { log(`📐 Main lot area: ${fmtArea(turf.area(data))}`); } catch {}
        
        loadPhotosFromLotBoundary(data);
      } else {
        log('⚠️ LOT EVENT: No geometry in data. Audit cannot continue to 150m circle/veg until a valid lot is resolved.');
        setStatus('lot', 'error');
        setStatus('veg', '');
        return;
      }
      setStatus('lot', 'success'); 
      setStatus('veg', 'success');
      maybeAutoTraceWhenReady();
    } catch (err) {
      log(`❌ LOT EVENT ERROR: ${err.message}`);
      console.error('Lot event error:', err);
      setStatus('lot', 'error');
    }
  });

  es.addEventListener('roads', e => {
    log('🔵 ROADS EVENT RECEIVED (centerlines)');
    try {
      const data = JSON.parse(e.data);
      if (data?.features) {
        L.geoJSON(data.features, {
          style: f => ({
            color: '#ffffff',
            weight: 2,
            opacity: 0.55,
            dashArray: '6,6',
            lineCap: 'round',
            lineJoin: 'round'
          })
        }).addTo(groups.roads);
        
        log(`   → Added ${data.features.length} road centerline features`);

        if (!document.getElementById('h-roads').classList.contains('error'))
          setStatus('roads', 'success');
      }
    } catch (err) {
      log(`❌ ROADS EVENT ERROR: ${err.message}`);
    }
  });

  es.addEventListener('neighbors', e => {
    log('🔵 NEIGHBORS EVENT RECEIVED');
    try {
      const data = JSON.parse(e.data);
      console.log('Neighbors data:', data);

      if (data?.features) {
      neighborFeatures = data.features;

      L.geoJSON(data.features, {
        style: NEIGHBOR_STYLE_BASE,
        onEachFeature: (f, layer) => attachLotHoverEvents(f, layer, false)
      }).addTo(groups.neighbors);

      const thr = getMinLotAreaM2();
      let small = 0;
      for (const f of data.features) { 
        try { if (turf.area(f) < thr) small++; } catch {} 
      }
      log(`🏘️ Neighbors loaded: ${data.features.length} (under ${Math.round(thr).toLocaleString()} m²: ${small})`);
      }

      setStatus('neighbors', 'success');
      neighborsReady = true;

      log('🔄 Neighbors loaded, updating spectral exclusions...');
      scheduleSpectralUpdate();
      maybeAutoTraceWhenReady();
    } catch (err) {
      log(`❌ NEIGHBORS EVENT ERROR: ${err.message}`);
      console.error('Neighbors event error:', err);
      setStatus('neighbors', 'error');
    }
  });

  es.addEventListener('done', () => { 
    log('✅ Stream complete.'); 
    es.close(); 
  });
}

document.getElementById('analyzeBtn').onclick = () => {
  const lat = parseFloat(document.getElementById('lat').value);
  const lng = parseFloat(document.getElementById('lng').value);
  if (isFinite(lat) && isFinite(lng)) startAuditAt(lat, lng);
};

// ============================================================================
// REPORT GENERATION
// Captures map screenshot and saves all data to projects folder
// ============================================================================

// ============================================================================
// COLLECT MANIFEST DATA
// ============================================================================
// Helper: Collect photo data
function collectPhotoData() {
  if (!photoAll || photoAll.length === 0) {
    return { photos: [], photosByPlot: {}, totalPhotos: 0 };
  }
  
  // Collect ALL photos with their plot assignments
  const allPhotos = [];
  const photosByPlot = {};
  
  console.log('=== COLLECTING PHOTOS ===');
  
  // Get numbered markers (the ones that passed filtering)
  groups.photos.eachLayer(marker => {
    const meta = photoMarkerMeta.get(marker);
    if (!meta) {
      console.warn('⚠️ Marker has no metadata');
      return;
    }
    
    const photoData = {
      photoNumber: meta.photoNumber,
      reference: meta.ref || '',
      imageUrl: meta.ref || '',
      coordinates: { lat: meta.lat, lng: meta.lng },
      heading: meta.heading || 0,
      distanceToVegetation: Math.round(meta.distM || 0),
      plotNumber: meta.plotNumber || null,
      photoLabel: getPhotoDisplayLabel(meta),
      includedInReport: meta.includedInReport !== false
    };

    if (photoData.includedInReport === false) {
      return;
    }
    
    console.log(`📷 Photo ${photoData.photoLabel} (ref: ${photoData.reference.substring(0,10)}...) → Plot ${photoData.plotNumber}`);
    
    allPhotos.push(photoData);
    
    // Group by plot
    if (photoData.plotNumber) {
      const plotKey = String(photoData.plotNumber);  // Ensure string key
      if (!photosByPlot[plotKey]) {
        photosByPlot[plotKey] = [];
        console.log(`   ✓ Created photosByPlot["${plotKey}"] array`);
      }
      photosByPlot[plotKey].push(photoData);
      console.log(`   ✓ Added to photosByPlot["${plotKey}"], now has ${photosByPlot[plotKey].length} photos`);
    } else {
      console.warn(`⚠️ Photo ${photoData.photoNumber} has NO plot number!`);
    }
  });
  
  // Log photo grouping summary
  console.log('=== PHOTOS BY PLOT ===');
  Object.keys(photosByPlot).forEach(plotNum => {
    const photoNums = photosByPlot[plotNum].map(p => p.photoNumber).join(', ');
    console.log(`✅ Plot ${plotNum} has ${photosByPlot[plotNum].length} photos: [${photoNums}]`);
  });
  
  console.log(`Total photos collected: ${allPhotos.length}`);
  console.log(`Plots with photos: ${Object.keys(photosByPlot).length}`);
  console.log(`photosByPlot structure:`, JSON.stringify(Object.keys(photosByPlot).reduce((obj, key) => {
    obj[key] = photosByPlot[key].map(p => p.photoNumber);
    return obj;
  }, {})));
  
  return {
    photos: allPhotos,
    photosByPlot: photosByPlot,  // NEW: Grouped by plot
    totalPhotos: allPhotos.length
  };
}

// Helper: Collect vegetation data
function simplifyFeatureGeometry(feature) {
  if (!feature?.geometry || typeof turf === 'undefined' || typeof turf.simplify !== 'function') return feature;
  try {
    const simplified = turf.simplify(feature, { tolerance: 0.00002, highQuality: false });
    return simplified?.geometry ? simplified : feature;
  } catch {
    return feature;
  }
}

function simplifyVegetation(fc) {
  const feats = (typeof explodeToFeatures === 'function') ? explodeToFeatures(fc) : (fc?.features || []);
  return {
    type: 'FeatureCollection',
    features: feats.map(simplifyFeatureGeometry).filter(f => f?.geometry)
  };
}

function collectVegetationData() {
  if (!lastVegGeo || !lastVegGeo.features || lastVegGeo.features.length === 0) {
    return { plots: [], totalPlots: 0 };
  }
  
  // Get photo data grouped by plot
  const photoData = collectPhotoData();
  const photosByPlot = photoData.photosByPlot || {};
  
  const plots = lastVegGeo.features.map((rawFeature, idx) => {
    const feature = simplifyFeatureGeometry(rawFeature);
    const props = feature.properties || {};
    
    // Count coordinate points
    let coordinateCount = 0;
    if (feature.geometry.type === 'Polygon') {
      coordinateCount = feature.geometry.coordinates[0].length;
    } else if (feature.geometry.type === 'MultiPolygon') {
      feature.geometry.coordinates.forEach(polygon => {
        coordinateCount += polygon[0].length;
      });
    }
    
    const plotNumber = props.plotNumber || (idx + 1);
    
    // Use classification from label (stored in properties by createPlotLabels)
    const classification = props.classification || 'Unknown';
    
    // Calculate separation distance from lot edge
    let separationDistance = props.distanceM || null;
    if (!separationDistance && mainLotFeature && feature.geometry) {
      try {
        const lotFeature = mainLotFeature;
        const vegFeature = feature;
        const distance = turf.distance(
          turf.centroid(lotFeature),
          turf.nearestPointOnLine(turf.polygonToLine(lotFeature), turf.centroid(vegFeature)),
          { units: 'meters' }
        );
        separationDistance = Math.round(distance);
      } catch (e) {
        // Fallback: distance between centroids
        try {
          const distance = turf.distance(
            turf.centroid(mainLotFeature),
            turf.centroid(feature),
            { units: 'meters' }
          );
          separationDistance = Math.round(distance);
        } catch (err) {
          separationDistance = null;
        }
      }
    }
    
    // Use slope from label (stored in properties by createPlotLabels)
    let effectiveSlope = props.slope || null;
    if (!effectiveSlope && props.slopeValue !== null && props.slopeValue !== undefined) {
      const slopeVal = parseFloat(props.slopeValue);
      if (slopeVal <= 5) {
        effectiveSlope = 'Flat 0–5°';
      } else if (slopeVal <= 10) {
        effectiveSlope = 'Upslope >5–10°';
      } else if (slopeVal <= 15) {
        effectiveSlope = 'Upslope >10–15°';
      } else if (slopeVal <= 20) {
        effectiveSlope = 'Upslope >15–20°';
      } else {
        effectiveSlope = 'Upslope >20°';
      }
    }
    
    // Generate description based on classification
    let description = '';
    if (classification.toLowerCase().includes('exclusion') || classification.toLowerCase().includes('low threat')) {
      description = 'Maintained area (managed grass / low fuels) with no continuous classified vegetation within the immediate assessment sector.';
    } else if (classification.toLowerCase().includes('forest')) {
      description = `Dense forest vegetation with canopy height exceeding 19m. Continuous fuel structure observed with significant understory development.`;
    } else if (classification.toLowerCase().includes('woodland')) {
      description = `Woodland vegetation with canopy height 10-19m. Moderate fuel continuity with variable understory density.`;
    } else if (classification.toLowerCase().includes('shrubland')) {
      description = `Shrubland vegetation 2-10m in height. Mixed fuel structure with continuous vegetation coverage.`;
    } else if (classification.toLowerCase().includes('scrub')) {
      description = `Low scrub vegetation 1-2m in height. Moderate fuel load with patchy distribution.`;
    } else if (classification.toLowerCase().includes('grassland')) {
      description = `Grassland vegetation with limited woody fuel. Low overall fuel continuity.`;
    } else {
      description = `${classification} vegetation observed within the assessment area.`;
    }
    
    // Get ALL photos for this plot
    console.log(`🔍 collectVegetationData - Plot ${plotNumber}:`);
    
    // CRITICAL: Use the CORRECT mapping from filterPhotosToVegetation, not the one we build here
    // The mapping in window.correctPhotosByPlot was created during CALCULATE RISK BLOCKS
    // and shows the actual working assignments visible in the UI
    let plotPhotos = [];
    
    if (window.correctPhotosByPlot && window.correctPhotosByPlot[plotNumber]) {
      // Use the CACHED CORRECT mapping from filterPhotosToVegetation
      const correctPhotoNumbers = window.correctPhotosByPlot[plotNumber];
      console.log(`   ✅ Using CACHED correct mapping: [${correctPhotoNumbers.join(', ')}]`);
      
      // Find the photo objects for these numbers
      groups.photos.eachLayer(marker => {
        const meta = photoMarkerMeta.get(marker);
        if (meta && correctPhotoNumbers.includes(meta.photoNumber)) {
          plotPhotos.push({
            ref: meta.ref,
            url: photoViewerUrl(meta.ref, meta.heading || 0),
            heading: meta.heading || 0,
            photoNumber: meta.photoNumber,
            photoLabel: getPhotoDisplayLabel(meta),
            coordinates: { lat: meta.lat, lng: meta.lng },
            distanceToVegetation: Math.round(meta.distM || 0)
          });
        }
      });
      
      console.log(`   ✅ Found ${plotPhotos.length} photo objects for plot ${plotNumber}`);
    } else {
      // FALLBACK: Use the photosByPlot built in collectPhotoData (may be incorrect)
      console.warn(`   ⚠️ No cached mapping found, using photosByPlot fallback`);
      const fallbackPhotos = photosByPlot[String(plotNumber)] || photosByPlot[plotNumber] || [];
      plotPhotos = fallbackPhotos.map(photo => ({
        ref: photo.ref || photo.reference,
        url: photoViewerUrl((photo.ref || photo.reference), photo.heading),
        heading: photo.heading,
        photoNumber: photo.photoNumber,
        photoLabel: photo.photoLabel || null,
        coordinates: photo.coordinates,
        distanceToVegetation: photo.distanceToVegetation
      }));
    }
    
    const photos = plotPhotos.map(photo => ({
      ref: photo.ref || photo.reference,
      url: photoViewerUrl((photo.ref || photo.reference), photo.heading),
      heading: photo.heading,
      photoNumber: photo.photoNumber,
      photoLabel: photo.photoLabel || null,
      coordinates: photo.coordinates,
      distanceToVegetation: photo.distanceToVegetation
    }));
    
    return {
      plotNumber: plotNumber,
      geometry: feature.geometry,  // FULL GEOMETRY - 100% of coordinates
      classification: classification,
      description: description,
      slope: props.slopeValue || null,
      effectiveSlope: effectiveSlope,
      separationDistance: separationDistance ? String(separationDistance) : null,
      photos: photos,  // MULTIPLE PHOTOS per plot
      photoCount: photos.length,
      area: feature.geometry ? turf.area(feature) : null,
      coordinateCount: coordinateCount
    };
  });
  
  const totalCoordinates = plots.reduce((sum, p) => sum + (p.coordinateCount || 0), 0);
  const totalPhotos = plots.reduce((sum, p) => sum + (p.photoCount || 0), 0);
  log(`🌲 Vegetation: ${plots.length} plots with ${totalCoordinates} total coordinate points and ${totalPhotos} photos`);
  
  // Log plot structure for debugging
  console.log('');
  console.log('═══════════════════════════════════════');
  console.log('📊 VEGETATION DATA STRUCTURE');
  console.log('═══════════════════════════════════════');
  plots.forEach(plot => {
    console.log(`Plot ${plot.plotNumber}:`);
    console.log(`  - Classification: ${plot.classification}`);
    console.log(`  - Separation: ${plot.separationDistance}m`);
    console.log(`  - Photos: ${plot.photoCount} photos`);
    if (plot.photos && plot.photos.length > 0) {
      const photoNums = plot.photos.map(p => p.photoNumber).join(', ');
      console.log(`  - Photo numbers: [${photoNums}]`);
      console.log(`  - First photo ref: ${plot.photos[0].ref?.substring(0,15)}...`);
    } else {
      console.log(`  - Photo numbers: []`);
    }
  });
  console.log('═══════════════════════════════════════');
  console.log('');
  
  return {
    plots: plots,
    totalPlots: plots.length
  };
}

// Helper: Collect lot data
function collectLotData() {
  if (!mainLotFeature) {
    return null;
  }
  
  const area = turf.area(mainLotFeature);
  
  // Count coordinate points to verify we're saving the full geometry
  let coordinateCount = 0;
  if (mainLotFeature.geometry.type === 'Polygon') {
    coordinateCount = mainLotFeature.geometry.coordinates[0].length;
  } else if (mainLotFeature.geometry.type === 'MultiPolygon') {
    mainLotFeature.geometry.coordinates.forEach(polygon => {
      coordinateCount += polygon[0].length;
    });
  }
  
  log(`📐 Main lot geometry: ${mainLotFeature.geometry.type} with ${coordinateCount} coordinate points`);
  
  return {
    geometry: mainLotFeature.geometry,  // FULL GEOMETRY - 100% of coordinates
    properties: mainLotFeature.properties || {},
    area: area,
    coordinateCount: coordinateCount
  };
}

function collectManifestData() {
  if (!mainLotFeature) {
    log('⚠️ No lot loaded. Cannot collect manifest data.');
    return null;
  }

  try {
    const projectName = addrText.textContent.replace(/[^a-zA-Z0-9]/g, '_').substring(0, 50) || 
                       `Project_${Date.now()}`;
    
    const photoData = collectPhotoData();
    const vegetationData = collectVegetationData();
    const lotData = collectLotData();

    const manifest = {
      projectName,
      generatedAt: new Date().toISOString(),
      address: addrText.textContent,
      coordinates: {
        lat: parseFloat(document.getElementById('lat').value),
        lng: parseFloat(document.getElementById('lng').value)
      },
      settings: {
        minLotArea: getMinLotAreaM2(),
        minVegPlotArea: getMinVegPlotAreaM2(),
        mergeDistM: getMergeDistM(),
        circleHugM: (typeof getCircleHugM === 'function') ? getCircleHugM() : 4,
        vegSensitivity: document.getElementById('sensSlider').value,
        photoMaxDistM: getPhotoMaxDistM(),
        photoSearchRM: getPhotoSearchRM()
      },
      lot: lotData,
      vegetation: vegetationData,
      photos: photoData,
      // Save ALL raw photos for re-filtering on load
      photoAll: photoAll.map(p => ({
        ref: p.ref,
        lat: p.lat,
        lng: p.lng
      })),
      // Save neighbor lots (limit to nearest 100 to keep file size reasonable)
      neighbors: neighborFeatures.slice(0, 100).map(f => ({
        type: 'Feature',
        geometry: f.geometry,
        properties: f.properties || {}
      })),
      // Save road parcels
      roadParcels: roadParcels
    };

    // Log what we're saving
    log(`📊 Manifest collected:`);
    log(`  - Lot: ${lotData ? '✓' : '✗'}`);
    log(`  - Vegetation plots: ${vegetationData.totalPlots}`);
    log(`  - Photos (filtered): ${photoData.totalPhotos}`);
    log(`  - Photos (all raw): ${photoAll.length}`);
    log(`  - Neighbors: ${manifest.neighbors.length} (limited from ${neighborFeatures.length})`);
    log(`  - Road parcels: ${roadParcels.length}`);
    
    // Warn if critical data is missing
    if (vegetationData.totalPlots === 0) {
      log('⚠️ WARNING: No vegetation plots! Did you click "CALCULATE RISK BLOCKS"?');
    }
    if (photoAll.length === 0) {
      log('⚠️ WARNING: No photos! Did the audit complete?');
    }
    if (neighborFeatures.length === 0) {
      log('⚠️ WARNING: No neighbor lots! Did the audit complete?');
    }

    return manifest;
  } catch (err) {
    log(`❌ Error collecting manifest data: ${err.message}`);
    console.error('Full error:', err);
    return null;
  }
}


// ============================================================================
// MANUAL VEGETATION EDIT → PLOT GEOMETRY HELPERS
// ============================================================================
function strokeBrushPxToMeters(px) {
  if (!map || !Number.isFinite(px) || px <= 0) return 0;
  const size = map.getSize();
  const cx = size.x / 2;
  const cy = size.y / 2;
  const a = map.containerPointToLatLng([cx, cy]);
  const b = map.containerPointToLatLng([cx + px, cy]);
  return map.distance(a, b);
}

function strokeToBufferedPolygonFeature(stroke) {
  const pts = stroke?.points || [];
  if (!pts.length) return null;

  const coords = [];
  for (const p of pts) {
    if (!p) continue;

    // Prefer persisted geographic coordinates captured at draw-time.
    if (Number.isFinite(p.lng) && Number.isFinite(p.lat)) {
      coords.push([p.lng, p.lat]);
      continue;
    }

    // Backward compatibility for older saved strokes.
    if (Number.isFinite(p.x) && Number.isFinite(p.y)) {
      const ll = map.containerPointToLatLng([p.x, p.y]);
      coords.push([ll.lng, ll.lat]);
    }
  }
  if (!coords.length) return null;

  const brushPx = Math.max(1, Number(stroke?.size) || getVegBrushSize() || 1);
  const radiusM = Math.max(0.25, strokeBrushPxToMeters(brushPx / 2));

  try {
    if (coords.length === 1) {
      return turf.buffer(turf.point(coords[0]), radiusM, { units: 'meters', steps: 12 });
    }
    return turf.buffer(turf.lineString(coords), radiusM, { units: 'meters', steps: 12 });
  } catch {
    return null;
  }
}

const GREEN_PLOT_STYLE = { color: '#4ade80', weight: 2, fillColor: '#1b4332', fillOpacity: 0.45 };
let greenPlotUndo = [];
let greenPlotBaseline = null;

function cloneVegCollection(fc) {
  const features = explodeToFeatures(fc || { type: 'FeatureCollection', features: [] });
  return { type: 'FeatureCollection', features };
}

function captureGreenPlotBaseline() {
  greenPlotBaseline = JSON.stringify(cloneVegCollection(lastVegGeo));
  greenPlotUndo = [];
}

function publishGreenPlots(fc) {
  const features = explodeToFeatures(fc).filter((f) => {
    const t = f?.geometry?.type;
    return t === 'Polygon' || t === 'MultiPolygon';
  });
  lastVegGeo = { type: 'FeatureCollection', features };
  groups.vblocks.clearLayers();
  if (features.length) {
    L.geoJSON(lastVegGeo, { style: GREEN_PLOT_STYLE }).addTo(groups.vblocks);
  }
  try {
    const lotCenter = mainLotFeature ? turf.centroid(mainLotFeature) : null;
    const lotCenterLatLng = lotCenter
      ? L.latLng(lotCenter.geometry.coordinates[1], lotCenter.geometry.coordinates[0])
      : null;
    if (lotCenterLatLng && global150m && features.length) createPlotLabels(lastVegGeo, lotCenterLatLng, global150m);
    else groups.plotLabels.clearLayers();
  } catch (e) {
    log(`⚠️ Plot labels were not updated: ${e?.message || e}`);
  }
  if (mainLotFeature) drawDistanceMeasurements(lastVegGeo, mainLotFeature);
  else groups.measurements.clearLayers();
}

function undoGreenPlotEdit() {
  const prev = greenPlotUndo.pop();
  if (!prev) return false;
  publishGreenPlots(JSON.parse(prev));
  log('↶ Undid the last green plot edit.');
  return true;
}

function resetGreenPlotEdits() {
  if (!greenPlotBaseline) return;
  greenPlotUndo = [];
  publishGreenPlots(JSON.parse(greenPlotBaseline));
}

function plotsTouch(a, b) {
  try {
    return turf.booleanIntersects(a, b);
  } catch {
    return false;
  }
}

function limitBrushToAllowedGround(brush) {
  const inside = clipVegetationTo150mBoundary(turf.featureCollection([brush]));
  const insideParts = explodeToFeatures(inside).filter((f) => f?.geometry);
  if (!insideParts.length) return { feature: null, reason: 'outside' };

  const offRoad = cutRoadsOutOfVegetation(turf.featureCollection(insideParts));
  const parts = explodeToFeatures(offRoad).filter((f) => {
    try { return turf.area(f) >= 12; } catch { return false; }
  });
  if (!parts.length) return { feature: null, reason: 'road' };

  let feature = parts[0];
  for (let i = 1; i < parts.length; i++) {
    try {
      const united = turf.union(cloneGeo(feature), cloneGeo(parts[i]));
      if (united?.geometry) feature = united;
    } catch {}
  }
  return { feature, reason: '' };
}

function applyBrushToGreenPlots(stroke) {
  let brush = strokeToBufferedPolygonFeature(stroke);
  if (!brush?.geometry) {
    log('⚠️ That stroke could not be turned into a plot.');
    return;
  }
  if (stroke.mode !== 'erase') {
    const limited = limitBrushToAllowedGround(brush);
    if (!limited.feature) {
      log(limited.reason === 'road'
        ? '🌿 Nothing added. That stroke sits on a road.'
        : '🌿 Nothing added. That stroke is outside the 150 m circle.');
      return;
    }
    brush = limited.feature;
  }
  const before = explodeToFeatures(lastVegGeo);
  greenPlotUndo.push(JSON.stringify(cloneVegCollection(lastVegGeo)));
  if (greenPlotUndo.length > 30) greenPlotUndo.shift();
  if (!greenPlotBaseline) greenPlotBaseline = greenPlotUndo[0];

  let next = [];
  if (stroke.mode === 'erase') {
    for (const feature of before) {
      try {
        const diff = turf.difference(feature, brush);
        if (!diff?.geometry) continue;
        for (const part of explodeToFeatures(diff)) {
          try {
            if (turf.area(part) >= 12) next.push(part);
          } catch {
            next.push(part);
          }
        }
      } catch {
        next.push(feature);
      }
    }
  } else {
    const hit = [];
    const rest = [];
    for (const feature of before) {
      if (plotsTouch(feature, brush)) hit.push(feature);
      else rest.push(feature);
    }
    let merged = brush;
    for (const feature of hit) {
      try {
        const united = turf.union(merged, feature);
        if (united?.geometry) merged = united;
      } catch {}
    }
    next = rest.concat(explodeToFeatures(merged));
  }

  const ruled = applyVegPlacementRules({ type: 'FeatureCollection', features: next });
  next = explodeToFeatures(ruled).filter((f) => {
    const t = f?.geometry?.type;
    if (t !== 'Polygon' && t !== 'MultiPolygon') return false;
    try { return turf.area(f) >= 12; } catch { return false; }
  });

  publishGreenPlots({ type: 'FeatureCollection', features: next });
  const afterCount = next.length;
  if (stroke.mode !== 'erase' && afterCount === before.length + 1) {
    log('🌿 New green plot added, with its distance arrow.');
  } else if (stroke.mode !== 'erase' && afterCount < before.length) {
    const removed = before.length - afterCount;
    log(`🌿 Joined ${removed + 1} plots into one and removed ${removed} distance arrow${removed === 1 ? '' : 's'}.`);
  } else if (stroke.mode === 'erase' && afterCount < before.length) {
    const removed = before.length - afterCount;
    log(`🌿 Removed ${removed} green plot${removed === 1 ? '' : 's'} and ${removed === 1 ? 'its distance arrow' : 'their distance arrows'}.`);
  } else if (stroke.mode === 'erase' && afterCount > before.length) {
    log('🌿 A plot was split, so each piece has its own distance arrow.');
  } else {
    log(stroke.mode === 'erase' ? '🌿 Green plot updated.' : '🌿 Added that area to the green plot and updated its distance arrow.');
  }
}

function applyManualVegEditsToGeo(geoFC) {
  if (!geoFC?.features) return geoFC;

  const edits = (typeof getManualVegEditStrokes === 'function')
    ? getManualVegEditStrokes()
    : { add: [], erase: [] };

  const addStrokes = Array.isArray(edits.add) ? edits.add : [];
  const eraseStrokes = Array.isArray(edits.erase) ? edits.erase : [];
  if (!addStrokes.length && !eraseStrokes.length) return geoFC;

  let working = explodeToFeatures(geoFC);

  // ADD: append buffered brush geometry as additional vegetation features.
  for (const stroke of addStrokes) {
    const f = strokeToBufferedPolygonFeature(stroke);
    if (f?.geometry) working.push(...explodeToFeatures(f));
  }

  // ERASE: subtract buffered brush geometry from all vegetation features.
  if (eraseStrokes.length && working.length) {
    const eraseFeatures = [];
    for (const stroke of eraseStrokes) {
      const ef = strokeToBufferedPolygonFeature(stroke);
      if (ef?.geometry) eraseFeatures.push(...explodeToFeatures(ef));
    }

    if (eraseFeatures.length) {
      let current = working;
      for (const er of eraseFeatures) {
        const next = [];
        for (const vf of current) {
          try {
            const diff = turf.difference(vf, er);
            if (diff?.geometry) next.push(...explodeToFeatures(diff));
          } catch {
            next.push(vf);
          }
        }
        current = next;
        if (!current.length) break;
      }
      working = current;
    }
  }

  return turf.featureCollection(working);
}


function clipOneFeatureToBoundary(feature, boundary) {
  const tryIntersect = (subject) => {
    const inter = turf.intersect(cloneGeo(boundary), cloneGeo(subject));
    if (!inter?.geometry) return [];
    return explodeToFeatures(inter).filter((part) => {
      const t = part?.geometry?.type;
      return t === 'Polygon' || t === 'MultiPolygon';
    });
  };
  try {
    return tryIntersect(feature);
  } catch {
    try {
      const cleaned = turf.buffer(cloneGeo(feature), 0, { units: 'meters' });
      if (cleaned?.geometry) return tryIntersect(cleaned);
    } catch {}
    try {
      if (turf.booleanWithin(cloneGeo(feature), cloneGeo(boundary))) return [cloneGeo(feature)];
    } catch {}
    return null;
  }
}

function clipVegetationTo150mBoundary(geoFC) {
  if (!geoFC?.features) return geoFC;
  if (!global150m?.geometry) {
    log('⚠️ 150m boundary missing; skipping vegetation boundary clip.');
    return geoFC;
  }

  const boundary = cloneGeo(global150m);
  const clipped = [];
  const features = explodeToFeatures(geoFC).filter((f) => {
    const t = f?.geometry?.type;
    return t === 'Polygon' || t === 'MultiPolygon';
  });
  let removed = 0;
  let failed = 0;

  for (const f of features) {
    const parts = clipOneFeatureToBoundary(f, boundary);
    if (parts === null) {
      failed++;
      continue;
    }
    if (!parts.length) removed++;
    else clipped.push(...parts);
  }

  log(`📐 150m clip: kept ${clipped.length}/${features.length} (outside the circle: ${removed}${failed ? `, dropped after clip error: ${failed}` : ''}).`);
  return turf.featureCollection(clipped);
}

function hugVegetationTo150mLine(geoFC) {
  if (!geoFC?.features || !global150m?.geometry) return geoFC;
  const hugM = (typeof getCircleHugM === 'function') ? getCircleHugM() : 4;
  if (!(hugM > 0)) {
    log('📐 150m hug: off.');
    return geoFC;
  }

  const boundary = cloneGeo(global150m);
  let band = null;
  try {
    const inner = turf.buffer(cloneGeo(boundary), -hugM, { units: 'meters' });
    if (inner?.geometry) band = turf.difference(cloneGeo(boundary), cloneGeo(inner));
  } catch {}
  if (!band?.geometry) {
    log(`⚠️ 150m hug skipped: the ${hugM}m strip inside the circle could not be built.`);
    return geoFC;
  }

  let roadCutter = null;
  if (typeof collectRoadParcelFeatures === 'function' && typeof unionPolygons === 'function') {
    const roads = collectRoadParcelFeatures();
    if (roads.length) {
      const roadsU = unionPolygons(roads.map((f) => cloneGeo(f)));
      if (roadsU?.geometry) roadCutter = cloneGeo(roadsU);
    }
  }

  const out = [];
  let extended = 0;
  let checked = 0;
  for (const f of explodeToFeatures(geoFC)) {
    const t = f?.geometry?.type;
    if (t !== 'Polygon' && t !== 'MultiPolygon') {
      out.push(f);
      continue;
    }
    checked++;
    try {
      const reach = turf.buffer(cloneGeo(f), hugM, { units: 'meters' });
      if (!reach?.geometry) throw new Error('reach');
      let touch = turf.intersect(cloneGeo(band), cloneGeo(reach));
      if (!touch?.geometry) throw new Error('apart');

      let pieces = explodeToFeatures(touch);
      if (roadCutter && typeof subtractCutter === 'function') {
        const cleared = [];
        for (const part of pieces) {
          const bits = subtractCutter(part, roadCutter);
          if (bits?.length) cleared.push(...bits);
        }
        pieces = cleared;
      }
      const attached = pieces.filter((part) => {
        try { return turf.booleanIntersects(cloneGeo(part), cloneGeo(f)); }
        catch { return false; }
      });
      if (!attached.length) throw new Error('detached');

      let grown = cloneGeo(f);
      for (const part of attached) {
        const next = turf.union(cloneGeo(grown), cloneGeo(part));
        if (next?.geometry) grown = next;
      }
      const clipped = clipOneFeatureToBoundary(grown, boundary);
      if (!clipped?.length) throw new Error('clip');
      out.push(...clipped);
      extended++;
    } catch {
      out.push(f);
    }
  }

  log(`📐 150m hug: ${extended}/${checked} plots were within ${hugM}m of the circle and now meet that line.`);
  return turf.featureCollection(out);
}

document.getElementById('circleHugM')?.addEventListener('input', () => {
  const hug = getCircleHugM();
  log(hug > 0
    ? `🔄 CIRCLE HUG set to ${hug} m. Click Calculate to apply it.`
    : '🔄 CIRCLE HUG is off. Click Calculate to leave the gaps as they are.');
});

function applyVegPlacementRules(geoFC) {
  let out = geoFC;
  if (typeof cutRoadsOutOfVegetation === 'function') out = cutRoadsOutOfVegetation(out);
  out = clipVegetationTo150mBoundary(out);
  out = hugVegetationTo150mLine(out);
  return out;
}


// ============================================================================
// CALCULATE RISK BLOCKS
// ============================================================================
document.getElementById('traceBtn').onclick = async () => {
  if (!vegLayer) return log('⚠️ Initialize Audit first.');
  setStatus('vblocks', 'loading');

  if (!roadsReady) log('⚠️ Roads not confirmed loaded yet — road cutting may be incomplete.');
  if (!neighborsReady) log('⚠️ Neighbors not confirmed loaded yet — lot-size filtering may be incomplete.');

  const minVegPlotAreaM2 = getMinVegPlotAreaM2();
  const mergeDistM = getMergeDistM();
  const minLotAreaM2 = getMinLotAreaM2();

  const editStats = (typeof getManualVegEditStats === 'function')
    ? getManualVegEditStats()
    : { addStrokeCount: 0, eraseStrokeCount: 0 };
  const hasEdits = (typeof hasManualVegEdits === 'function') ? hasManualVegEdits() : false;

  // Keep tiny painted bridge segments for hulling when manual edits are present.
  // Final min-area filtering still runs later in vector space.
  const exportMinAreaM2 = hasEdits ? 1 : Math.min(minVegPlotAreaM2, 20);
  const payload = vegLayer.exportViewportMask(map, { minAreaM2: exportMinAreaM2 });
  log(`🧮 Hull mask ${Math.round(payload.cssW)}×${Math.round(payload.cssH)} css, dpr ${Number(payload.dpr).toFixed(2)}.`);

  try {
    const res = await fetch('hull_worker.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload)
    });
    const text = await res.text();
    if (!text) throw new Error(`empty response (HTTP ${res.status})`);
    let geo;
    try { geo = JSON.parse(text); }
    catch { throw new Error(text.slice(0, 180)); }
    if (geo.error) throw new Error(geo.error);

    if (!geo?.features) {
      setStatus('vblocks', 'error');
      log('❌ hull_worker.php returned no features.');
      return;
    }

    log(`🧪 Settings: merge=${mergeDistM}m, hug=${(typeof getCircleHugM === 'function') ? getCircleHugM() : 4}m, minLot=${Math.round(minLotAreaM2)}m², minVeg=${Math.round(minVegPlotAreaM2)}m²`);
    if (hasEdits) {
      log(`🖍 Manual veg edits active: add=${editStats.addStrokeCount}, erase=${editStats.eraseStrokeCount} (export minArea set to 1m² for hull extraction).`);
    }

    let outGeo = simplifyVegetation(geo);
    outGeo = mergeNearbyVegetation(outGeo, mergeDistM);
    outGeo = cutSmallLotsOutOfVegetation(outGeo, minLotAreaM2);
    outGeo = applyManualVegEditsToGeo(outGeo);
    outGeo = applyVegPlacementRules(outGeo);
    outGeo = filterByMinPolygonArea(outGeo, minVegPlotAreaM2);

    groups.vblocks.clearLayers();
    L.geoJSON(outGeo, { 
      style: { 
        color: '#4ade80', 
        weight: 2, 
        fillColor: '#1b4332', 
        fillOpacity: 0.45 
      } 
    }).addTo(groups.vblocks);

    setStatus('vblocks', 'success');

    // Create plot labels after risk blocks are displayed
    setStatus('plotLabels', 'loading');
    try {
      const lotCenter = mainLotFeature ? turf.centroid(mainLotFeature) : null;
      const lotCenterLatLng = lotCenter ? L.latLng(lotCenter.geometry.coordinates[1], lotCenter.geometry.coordinates[0]) : null;
      
      if (lotCenterLatLng && global150m) {
        createPlotLabels(outGeo, lotCenterLatLng, global150m);
        setStatus('plotLabels', 'success');
      } else {
        log('⚠️ Cannot create plot labels: missing lot center or 150m boundary');
        setStatus('plotLabels', 'error');
      }
    } catch (e) {
      log(`❌ Plot labels failed: ${e.message}`);
      setStatus('plotLabels', 'error');
    }

    filterPhotosToVegetation(outGeo);

    if (typeof clearVegEdits === 'function') {
      clearVegEdits({ silent: true });
      if (typeof setVegEditMode === 'function') setVegEditMode('off');
      log('🧽 Manual vegetation edit overlays cleared after risk block calculation.');
    }

  } catch (e) {
    setStatus('vblocks', 'error');
    log(`❌ hull_worker.php failed: ${e?.message || e}`);
  }
};


async function saveCurrentProject({ buttonEl = null, silent = false } = {}) {
  const btn = buttonEl;
  const originalText = btn?.textContent || '💾 SAVE';
  
  try {
    // First, log what global variables we have
    log('📊 === SAVE DEBUG ===');
    log(`mainLotFeature: ${mainLotFeature ? '✓ exists' : '✗ NULL'}`);
    log(`lastVegGeo: ${lastVegGeo ? `✓ ${lastVegGeo.features?.length || 0} features` : '✗ NULL'}`);
    log(`photoAll: ${photoAll ? `✓ ${photoAll.length} photos` : '✗ NULL'}`);
    log(`photoMarkers: ${photoMarkers ? `✓ ${photoMarkers.length} markers` : '✗ NULL'}`);
    log(`neighborFeatures: ${neighborFeatures ? `✓ ${neighborFeatures.length} neighbors` : '✗ NULL'}`);
    log(`roadParcels: ${roadParcels ? `✓ ${roadParcels.length} roads` : '✗ NULL'}`);
    
    if (btn) {
      btn.textContent = '💾 Saving...';
      btn.disabled = true;
    }
    
    const manifest = collectManifestData();
    
    if (!manifest) {
      alert('❌ Cannot save - no data!\n\n' + 
            'You must complete these steps FIRST:\n\n' +
            '1. Enter coordinates (or right-click map)\n' +
            '2. Click "BAL AUDIT"\n' +
            '3. Wait for completion\n' +
            '4. Click "CALCULATE RISK BLOCKS"\n' +
            '5. Wait for green polygons\n' +
            '6. THEN click SAVE\n\n' +
            'Check console (F12) for details.');
      if (btn) {
        btn.textContent = originalText;
        btn.disabled = false;
      }
      return;
    }
    
    // Log what we collected
    log('📦 Manifest created:');
    log(`  - lot: ${manifest.lot ? '✓' : '✗'}`);
    log(`  - vegetation.totalPlots: ${manifest.vegetation?.totalPlots || 0}`);
    log(`  - photos.totalPhotos: ${manifest.photos?.totalPhotos || 0}`);
    log(`  - neighbors.length: ${manifest.neighbors?.length || 0}`);
    log(`  - roadParcels.length: ${manifest.roadParcels?.length || 0}`);
    
    // DEBUG: Log the actual manifest keys
    log(`📦 Manifest keys: ${Object.keys(manifest).join(', ')}`);
    log(`📦 Manifest structure check:`);
    log(`  - projectName: ${typeof manifest.projectName} = "${manifest.projectName}"`);
    log(`  - address: ${typeof manifest.address} = "${manifest.address}"`);
    log(`  - coordinates: ${manifest.coordinates ? `lat=${manifest.coordinates.lat}, lng=${manifest.coordinates.lng}` : 'NULL'}`);
    
    // DEBUG: Try to stringify and see size
    let manifestJson;
    try {
      // Use a replacer function to handle circular references
      const seen = new WeakSet();
      const replacer = (key, value) => {
        if (typeof value === 'object' && value !== null) {
          if (seen.has(value)) {
            return '[Circular]';
          }
          seen.add(value);
        }
        return value;
      };
      
      manifestJson = JSON.stringify({ manifest }, replacer);
      log(`📦 JSON size: ${(manifestJson.length / 1024).toFixed(1)} KB`);
      log(`📦 JSON starts with: ${manifestJson.substring(0, 100)}...`);
      
      // Double-check it's not empty
      if (manifestJson === '{}' || manifestJson === '{"manifest":{}}') {
        throw new Error('Manifest serialized to empty object!');
      }
    } catch (err) {
      log(`❌ JSON.stringify error: ${err.message}`);
      console.error('Manifest object:', manifest);
      console.error('Manifest.lot:', manifest.lot);
      console.error('Manifest.vegetation:', manifest.vegetation);
      throw new Error('Cannot serialize manifest: ' + err.message);
    }
    
    const response = await fetch('./save_project.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: manifestJson
    });
    
    if (!response.ok) {
      throw new Error(`HTTP ${response.status}`);
    }
    
    const result = await response.json();
    
    if (result.ok) {
      const versionMsg = result.isUpdate ? ` (v${result.version} - Updated)` : ` (v${result.version} - New)`;
      log(`✅ Project saved: ${result.projectId}${versionMsg}`);
      
      // Store project name for report generation
      window.currentProjectName = result.projectName;
      
      if (btn) btn.textContent = '✓ SAVED';
      
      if (!silent) {
        setTimeout(() => {
          const msg = result.isUpdate 
            ? `Project updated!\n\nID: ${result.projectId}\nVersion: v${result.version}\nLocation: ${result.displayName}\n\nThis is an update to an existing project.`
            : `Project saved!\n\nID: ${result.projectId}\nVersion: v${result.version}\nLocation: ${result.displayName}\n\nYou can now load this project anytime.`;
          alert(msg);
          if (btn) {
            btn.textContent = originalText;
            btn.disabled = false;
          }
        }, 800);
      } else if (btn) {
        btn.textContent = originalText;
        btn.disabled = false;
      }

      return result;
    } else {
      throw new Error(result.error || 'Save failed');
    }
  } catch (err) {
    log(`❌ Save error: ${err.message}`);
    if (!silent) {
      alert(`Failed to save project: ${err.message}`);
    }
    if (btn) {
      btn.textContent = originalText;
      btn.disabled = false;
    }
    throw err;
  }
}

// ============================================================================
// SAVE PROJECT BUTTON
// ============================================================================
document.getElementById('saveProjectBtn')?.addEventListener('click', async function() {
  try {
    await saveCurrentProject({ buttonEl: this, silent: false });
  } catch (_) {
    // Errors handled in saveCurrentProject
  }
});

// ============================================================================
// GENERATE REPORT BUTTON
// ============================================================================
document.getElementById('reportBtn')?.addEventListener('click', async function() {
  const btn = this;
  if (btn.dataset.busy === '1') return;
  const originalText = btn.textContent;
  
  try {
    btn.dataset.busy = '1';
    btn.textContent = '⏳ Generating...';
    btn.disabled = true;
    log('📋 Saving the current map before the report...');

    // Always save first so report matches current map selections/photos
    const saveResult = await saveCurrentProject({ silent: true });
    if (!saveResult?.projectName && !window.currentProjectName) {
      throw new Error('Unable to save the current project before generating report');
    }
    
    log(`📋 Generating report for project: ${window.currentProjectName}`);
    
    // Call generate_report_data.php to create projectdetails.json
    const response = await fetch('./generate_report_data.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        projectName: window.currentProjectName
      })
    });
    
    if (!response.ok) {
      const errorData = await response.json().catch(() => ({}));
      throw new Error(errorData.error || `HTTP ${response.status}`);
    }
    
    const result = await response.json();
    
    if (result.ok && result.reportUrl) {
      log(`✅ Report data generated successfully`);
      btn.textContent = '✓ OPENING...';
      
      // Open report in new tab
      const reportWindow = window.open(result.reportUrl, '_blank');
      
      if (!reportWindow) {
        alert('⚠️ Pop-up blocked!\n\nPlease allow pop-ups for this site to view the report.\n\nReport URL:\n' + result.reportUrl);
      } else {
        setTimeout(() => {
          alert(`📋 Report opened in new tab!\n\nProject: ${result.projectName}\n\nThe report will auto-fill with your project data.\nYou can edit and print from there.`);
        }, 500);
      }
      
      setTimeout(() => {
        btn.textContent = originalText;
        btn.disabled = false;
        btn.dataset.busy = '0';
      }, 1500);
    } else {
      throw new Error(result.error || 'Report generation failed');
    }
  } catch (err) {
    log(`❌ Report generation error: ${err.message}`);
    alert(`Failed to generate report:\n\n${err.message}`);
    btn.textContent = originalText;
    btn.disabled = false;
    btn.dataset.busy = '0';
  }
});

// ============================================================================
// LOAD PROJECT BUTTON
// ============================================================================
document.getElementById('loadProjectBtn').addEventListener('click', async function() {
  const modal = document.getElementById('loadProjectModal');
  const projectList = document.getElementById('projectList');
  
  try {
    // Show modal
    modal.style.display = 'flex';
    projectList.innerHTML = '<div style="text-align:center;padding:20px;color:var(--muted)">Loading projects...</div>';
    
    // Fetch project list
    const response = await fetch('./list_projects.php');
    if (!response.ok) {
      throw new Error(`HTTP ${response.status}`);
    }
    
    const result = await response.json();
    
    if (!result.ok) {
      throw new Error(result.error || 'Failed to load projects');
    }
    
    const projects = result.projects || [];
    
    if (projects.length === 0) {
      projectList.innerHTML = '<div style="text-align:center;padding:20px;color:var(--muted)">No saved projects found.<br><br>Save your current project to see it here.</div>';
      return;
    }
    
    // Display projects
    projectList.innerHTML = '';
    projects.forEach(project => {
      const projectCard = document.createElement('div');
      projectCard.style.cssText = 'background:var(--panel);border:1px solid var(--stroke);border-radius:var(--r10);padding:14px;cursor:pointer;transition:all 0.2s';
      
      const displayName = project.displayName || project.address || 'Unknown Location';
      const versionBadge = project.version ? `<span style="background:var(--blue);color:white;padding:2px 8px;border-radius:4px;font-size:10px;font-weight:700;margin-left:8px">v${project.version}</span>` : '';
      
      projectCard.innerHTML = `
        <div style="font-size:14px;font-weight:700;margin-bottom:4px">
          ${project.id ? `<span style="color:var(--muted);font-size:11px;font-weight:400;">#${project.id}</span> ` : ''}${versionBadge}
        </div>
        <div style="font-size:13px;font-weight:600;margin-bottom:6px;color:var(--text)">${displayName}</div>
        <div style="font-size:11px;color:var(--muted);margin-bottom:6px">
          Saved: ${new Date(project.savedAt).toLocaleString()}
        </div>
        <div style="font-size:11px;color:var(--muted)">
          ${project.vegetationPlots ? `Plots: ${project.vegetationPlots}` : ''} 
          ${project.lotArea ? ` | Area: ${Math.round(project.lotArea)} m²` : ''}
        </div>
      `;
      
      projectCard.addEventListener('mouseenter', () => {
        projectCard.style.borderColor = 'var(--blue)';
        projectCard.style.background = 'var(--card)';
      });
      
      projectCard.addEventListener('mouseleave', () => {
        projectCard.style.borderColor = 'var(--stroke)';
        projectCard.style.background = 'var(--panel)';
      });
      
      projectCard.addEventListener('click', async () => {
        await loadProject(project.name);
        modal.style.display = 'none';
      });
      
      projectList.appendChild(projectCard);
    });
    
  } catch (err) {
    log(`❌ Load projects error: ${err.message}`);
    projectList.innerHTML = `<div style="text-align:center;padding:20px;color:var(--red)">Error loading projects:<br>${err.message}</div>`;
  }
});

document.getElementById('closeLoadModal').addEventListener('click', function() {
  document.getElementById('loadProjectModal').style.display = 'none';
});

// Click outside modal to close
document.getElementById('loadProjectModal').addEventListener('click', function(e) {
  if (e.target === this) {
    this.style.display = 'none';
  }
});

async function loadProject(projectName) {
  try {
    log(`📂 Loading project: ${projectName}`);
    
    const response = await fetch(`./load_project.php?name=${encodeURIComponent(projectName)}`);
    
    // Log the response status
    log(`Response status: ${response.status} ${response.statusText}`);
    
    if (!response.ok) {
      // Try to get error details from response
      let errorMsg = `HTTP ${response.status}`;
      try {
        const errorData = await response.json();
        if (errorData.error) {
          errorMsg = errorData.error;
        }
        log(`Error details: ${JSON.stringify(errorData)}`);
      } catch (e) {
        // Response wasn't JSON
        const text = await response.text();
        log(`Error response: ${text.substring(0, 200)}`);
      }
      throw new Error(errorMsg);
    }
    
    const result = await response.json();
    
    if (!result.ok) {
      throw new Error(result.error || 'Failed to load project');
    }
    
    const manifest = result.manifest;
    
    // Restore address and coordinates
    if (manifest.address) {
      addrText.textContent = manifest.address;
    }
    
    if (manifest.coordinates) {
      if (document.getElementById('lat')) {
        document.getElementById('lat').value = manifest.coordinates.lat;
      }
      if (document.getElementById('lng')) {
        document.getElementById('lng').value = manifest.coordinates.lng;
      }
      reflectGpsField();
      map.setView([manifest.coordinates.lat, manifest.coordinates.lng], 17);
    }
    
    // Restore lot
    if (manifest.lot) {
      log(`📐 Restoring lot with ${manifest.lot.coordinateCount || '?'} coordinate points...`);
      groups.lot.clearLayers();
      groups.mask.clearLayers();
      
      // Main lot boundary (blue dashed)
      const lotLayer = L.geoJSON(manifest.lot.geometry, {
        style: { color: '#1d4ed8', weight: 3, fill: false, dashArray: '8,8' }
      });
      lotLayer.addTo(groups.lot);
      
      // Store in state
      mainLotFeature = { type: 'Feature', geometry: manifest.lot.geometry, properties: manifest.lot.properties || {} };
      
      // Verify geometry was restored completely
      let restoredCoordinates = 0;
      if (mainLotFeature.geometry.type === 'Polygon') {
        restoredCoordinates = mainLotFeature.geometry.coordinates[0].length;
      } else if (mainLotFeature.geometry.type === 'MultiPolygon') {
        mainLotFeature.geometry.coordinates.forEach(polygon => {
          restoredCoordinates += polygon[0].length;
        });
      }
      log(`✅ Lot restored: ${restoredCoordinates} coordinate points (${manifest.lot.area?.toFixed(1) || '?'} m²)`);
      
      // 100 m and 150 m offsets from the lot edge, as used for the BAL assessment.
      drawBalRadiusRings(mainLotFeature);
      L.geoJSON(turf.mask(cloneGeo(global150m)), { 
        style: { fillColor: '#000', fillOpacity: 0.35, weight: 0, interactive: false } 
      }).addTo(groups.mask);
      
      setStatus('lot', 'success');
    }
    
    // Restore neighbor lots
    if (manifest.neighbors && manifest.neighbors.length > 0) {
      log(`🏘️ Restoring ${manifest.neighbors.length} neighbor lots...`);
      groups.neighbors.clearLayers();
      
      neighborFeatures = manifest.neighbors;
      
      // Add each neighbor to the map
      const neighborLayer = L.geoJSON(manifest.neighbors, {
        style: {
          color: '#94a3b8',
          weight: 1,
          fillColor: '#475569',
          fillOpacity: 0.1
        },
        onEachFeature: (f, layer) => attachLotHoverEvents(f, layer, false)
      }).addTo(groups.neighbors);
      
      // Ensure the layer group is on the map
      if (!map.hasLayer(groups.neighbors)) {
        groups.neighbors.addTo(map);
        log('🏘️ Added neighbors layer group to map');
      }
      
      // Log details
      const layerCount = groups.neighbors.getLayers().length;
      log(`✅ ${manifest.neighbors.length} neighbor lots restored (${layerCount} layers on map)`);
      
      neighborsReady = true;
      setStatus('neighbors', 'success');
    } else {
      log('⚠️ No neighbor lots in saved data');
    }
    
    // Ensure CADASTRE layer is visible
    if (!cadastreLayer) {
      log('📍 Loading cadastre layer...');
      initCadastreLayer();
    }
    
    // Ensure CONTOUR layer is visible
    if (!groups.contours.getLayers().length) {
      log('📏 Loading contour layer...');
      initContourLayer();
      groups.contours.addTo(map);
      setStatus('contours', 'success');
    }
    
    // Load roads for this location
    if (manifest.coordinates) {
      if (manifest.roadParcels && manifest.roadParcels.length > 0) {
        // Restore saved road parcels
        log(`🛣️ Restoring ${manifest.roadParcels.length} road parcels...`);
        groups.roads.clearLayers();
        roadParcels = manifest.roadParcels;
        const added = drawRoadParcels(roadParcels);
        roadsReady = true;
        setStatus('roads', 'success');
        log(`✅ ${added} road parcels restored`);
      } else {
        // Fallback: load fresh from API
        log('🛣️ Loading road parcels from API...');
        loadRoadParcelsAt(manifest.coordinates.lat, manifest.coordinates.lng, 300);
      }
    }
    
    window.__BAL_REPORT_INCLUDED_REFS = getSavedIncludedPhotoRefs(manifest);

    // Restore ALL raw photos (before filtering)
    if (manifest.photoAll && manifest.photoAll.length > 0) {
      log(`📷 Restoring ${manifest.photoAll.length} raw photos...`);
      photoAll = manifest.photoAll;
      plotAllPhotos(photoAll);
      photosReady = true;
      setStatus('photos', 'success');
      log(`✅ All photos restored to map (unfiltered)`);
    } else if (manifest.photos && manifest.photos.photos && manifest.photos.photos.length > 0) {
      // Fallback for old saves without photoAll - use filtered photos as raw photos
      log(`📷 Old save format detected - using filtered photos as base`);
      photoAll = manifest.photos.photos.map(p => ({
        ref: p.reference || p.imageUrl || '',
        lat: p.coordinates.lat,
        lng: p.coordinates.lng
      }));
      plotAllPhotos(photoAll);
      photosReady = true;
      setStatus('photos', 'success');
    }
    
    // Restore vegetation plots
    if (manifest.vegetation && manifest.vegetation.plots) {
      log(`🌲 Restoring ${manifest.vegetation.plots.length} vegetation plots...`);
      groups.vblocks.clearLayers();
      groups.plotLabels.clearLayers();
      
      const features = manifest.vegetation.plots.map(plot => ({
        type: 'Feature',
        geometry: plot.geometry,
        properties: { plotNumber: plot.plotNumber, classification: plot.classification }
      }));
      
      const vegGeo = applyVegPlacementRules({ type: 'FeatureCollection', features });
      
      // Count total coordinates restored
      const totalCoordinates = features.reduce((sum, f) => {
        if (f.geometry.type === 'Polygon') {
          return sum + f.geometry.coordinates[0].length;
        } else if (f.geometry.type === 'MultiPolygon') {
          return sum + f.geometry.coordinates.reduce((s, p) => s + p[0].length, 0);
        }
        return sum;
      }, 0);
      
      log(`✅ Vegetation plots restored: ${features.length} plots with ${totalCoordinates} total coordinate points`);
      
      L.geoJSON(vegGeo, {
        style: { color: '#4ade80', weight: 2, fillColor: '#1b4332', fillOpacity: 0.45 }
      }).addTo(groups.vblocks);
      
      // Regenerate labels
      const lotCenter = mainLotFeature ? turf.centroid(mainLotFeature) : null;
      const lotCenterLatLng = lotCenter ? L.latLng(lotCenter.geometry.coordinates[1], lotCenter.geometry.coordinates[0]) : null;
      
      if (lotCenterLatLng && global150m) {
        createPlotLabels(vegGeo, lotCenterLatLng, global150m);
      }
      
      lastVegGeo = vegGeo;
      captureGreenPlotBaseline();
      if (mainLotFeature) drawDistanceMeasurements(vegGeo, mainLotFeature);
      setStatus('vblocks', 'success');
      setStatus('plotLabels', 'success');
      
      // NOW filter photos to vegetation (this will number them and draw arrows)
      if (photoAll.length > 0) {
        log('📌 Filtering photos to vegetation plots...');
        filterPhotosToVegetation(vegGeo);
      }
    }
    
    // Remove old photo restoration code (replaced by photoAll restoration above)
    // Photos are now filtered dynamically based on vegetation
    
    // Restore settings
    if (manifest.settings) {
      try {
        if (document.getElementById('minLotArea')) {
          document.getElementById('minLotArea').value = manifest.settings.minLotArea || 1200;
        }
        if (document.getElementById('minVegPlotArea')) {
          document.getElementById('minVegPlotArea').value = manifest.settings.minVegPlotArea || 300;
        }
        if (document.getElementById('mergeDistM')) {
          document.getElementById('mergeDistM').value = manifest.settings.mergeDistM || 15;
        }
        if (document.getElementById('circleHugM')) {
          const hug = Number(manifest.settings.circleHugM);
          const hugValue = Number.isFinite(hug) ? hug : 4;
          document.getElementById('circleHugM').value = hugValue;
          const hugSlider = document.getElementById('circleHugMSlider');
          if (hugSlider) hugSlider.value = String(hugValue);
        }
        const sensValue = manifest.settings.vegSensitivity || 18;
        if (document.getElementById('sensSlider')) {
          document.getElementById('sensSlider').value = sensValue;
        }
        if (document.getElementById('sensVal')) {
          document.getElementById('sensVal').textContent = sensValue;
        }
        if (document.getElementById('photoMaxDistM')) {
          document.getElementById('photoMaxDistM').value = manifest.settings.photoMaxDistM || 200;
        }
        if (document.getElementById('photoSearchRM')) {
          document.getElementById('photoSearchRM').value = manifest.settings.photoSearchRM || 300;
        }
      } catch (err) {
        log(`⚠️ Some settings could not be restored: ${err.message}`);
      }
    }
    
    // Fit map to 150m buffer (same as original BAL audit)
    if (global150m) {
      const r150Layer = L.geoJSON(global150m);
      map.fitBounds(r150Layer.getBounds(), { padding: [50, 50] });
    }
    
    log(`✅ Project loaded successfully: ${manifest.address}`);
    
    // Store project name for report generation
    window.currentProjectName = projectName;
    
    setTimeout(() => {
      const photoCount = manifest.photoAll ? manifest.photoAll.length : 0;
      const filteredCount = manifest.photos?.displayedPhotos || 0;
      const neighborCount = manifest.neighbors ? manifest.neighbors.length : 0;
      alert(
        `Project loaded!\n\n` +
        `Address: ${manifest.address}\n` +
        `Plots: ${manifest.vegetation?.totalPlots || 0}\n` +
        `Photos: ${filteredCount} displayed (${photoCount} total)\n` +
        `Neighbors: ${neighborCount} lots\n\n` +
        `150m buffer from lot edge restored.\n` +
        `All data restored and photos dynamically connected to vegetation plots.`
      );
    }, 500);
    
  } catch (err) {
    log(`❌ Load project error: ${err.message}`);
    alert(`Failed to load project: ${err.message}`);
  }
}

// ============================================================================
// YOUR PHOTOS (separate from Street View)
// ============================================================================
const sitePhotoMarkers = new Map();
let sitePhotoTimer = null;
let sitePhotoToken = 0;
let sitePhotoWarned = false;

function sitePhotoEsc(value) {
  return String(value ?? '').replace(/[&<>"']/g, ch => ({
    '&': '&', '<': '<', '>': '>', '"': '"', "'": '&#39;'
  }[ch]));
}

function sitePhotoIcon(heading) {
  const known = Number.isFinite(Number(heading));
  const deg = known ? Math.round(((Number(heading) % 360) + 360) % 360) : 0;
  const arrow = known ? `<span class="site-photo-arrow" style="transform:rotate(${deg}deg)">▲</span>` : '';
  return L.divIcon({
    className: 'site-photo-icon',
    html: `<div class="site-photo-pin">${arrow}</div>`,
    iconSize: [22, 22],
    iconAnchor: [11, 11]
  });
}

function sitePhotoPopup(photo) {
  const heading = Number.isFinite(Number(photo.heading)) ? String(Math.round(Number(photo.heading))) : '';
  const where = photo.gpsFromExif ? 'GPS from the photo' : 'Placed on the map';
  const face = photo.headingFromExif ? 'Direction from the photo' : 'Direction can be typed below';
  return `<div class="site-photo-pop">
    <img src="${sitePhotoEsc(photo.url)}" alt="Site photo">
    <div class="site-photo-meta">${sitePhotoEsc(where)}. ${sitePhotoEsc(face)}.<br>${Number(photo.lat).toFixed(5)}, ${Number(photo.lng).toFixed(5)}</div>
    <label>Direction (0–359, 0 is north)
      <input type="number" min="0" max="359" step="1" data-site-heading value="${sitePhotoEsc(heading)}">
    </label>
    <label>Note
      <input type="text" maxlength="240" data-site-note value="${sitePhotoEsc(photo.note || '')}">
    </label>
    <div class="site-photo-actions">
      <button type="button" data-site-save>Save</button>
      <button type="button" data-site-delete>Delete</button>
    </div>
    <div class="site-photo-meta">Drag the gold pin to move it. This is not a Street View photo.</div>
  </div>`;
}

async function sitePhotoSend(body) {
  const res = await fetch('site_photos.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(body)
  });
  const data = await res.json().catch(() => ({}));
  if (!res.ok || !data.ok) throw new Error(data.error || `HTTP ${res.status}`);
  return data;
}

function bindSitePhotoMarker(marker, photo) {
  marker._sitePhoto = photo;
  marker.on('dragstart', () => { marker._siteDragging = true; });
  marker.on('dragend', async () => {
    const ll = marker.getLatLng();
    const current = marker._sitePhoto;
    try {
      const data = await sitePhotoSend({
        action: 'update',
        id: current.id,
        lat: ll.lat,
        lng: ll.lng,
        heading: current.heading,
        note: current.note || ''
      });
      marker._sitePhoto = data.photo;
      log(`📷 Moved your photo ${current.id.slice(0, 6)} to ${ll.lat.toFixed(5)}, ${ll.lng.toFixed(5)}.`);
    } catch (err) {
      marker.setLatLng([current.lat, current.lng]);
      log(`❌ Could not move photo: ${err.message}`);
    } finally {
      marker._siteDragging = false;
    }
  });
  marker.on('popupopen', () => {
    const root = marker.getPopup()?.getElement();
    if (!root) return;
    const saveBtn = root.querySelector('[data-site-save]');
    const deleteBtn = root.querySelector('[data-site-delete]');
    if (saveBtn) saveBtn.onclick = async () => {
      const current = marker._sitePhoto;
      const headingRaw = root.querySelector('[data-site-heading]')?.value ?? '';
      const note = root.querySelector('[data-site-note]')?.value ?? '';
      const heading = headingRaw === '' ? null : Number(headingRaw);
      if (heading !== null && !Number.isFinite(heading)) return;
      const ll = marker.getLatLng();
      try {
        const data = await sitePhotoSend({
          action: 'update',
          id: current.id,
          lat: ll.lat,
          lng: ll.lng,
          heading,
          note
        });
        marker._sitePhoto = data.photo;
        marker.setIcon(sitePhotoIcon(data.photo.heading));
        log(`📷 Updated your photo ${current.id.slice(0, 6)}.`);
      } catch (err) {
        log(`❌ Could not update photo: ${err.message}`);
      }
    };
    if (deleteBtn) deleteBtn.onclick = async () => {
      const current = marker._sitePhoto;
      if (!confirm('Delete this photo from the library?')) return;
      try {
        await sitePhotoSend({ action: 'delete', id: current.id });
        groups.sitePhotos.removeLayer(marker);
        sitePhotoMarkers.delete(current.id);
        log(`📷 Deleted your photo ${current.id.slice(0, 6)}.`);
      } catch (err) {
        log(`❌ Could not delete photo: ${err.message}`);
      }
    };
  });
}

function makeSitePhotoMarker(photo) {
  const marker = L.marker([photo.lat, photo.lng], {
    icon: sitePhotoIcon(photo.heading),
    draggable: true,
    zIndexOffset: 800
  });
  marker.bindPopup(sitePhotoPopup(photo), { maxWidth: 240 });
  bindSitePhotoMarker(marker, photo);
  return marker;
}

async function refreshSitePhotos() {
  if (typeof map === 'undefined' || !groups.sitePhotos || !map.hasLayer(groups.sitePhotos)) return;
  const bounds = map.getBounds();
  const token = ++sitePhotoToken;
  const url = 'site_photos.php?' + new URLSearchParams({
    south: bounds.getSouth(),
    west: bounds.getWest(),
    north: bounds.getNorth(),
    east: bounds.getEast()
  });
  try {
    const res = await fetch(url);
    const data = await res.json();
    if (token !== sitePhotoToken || !data.ok) return;
    const seen = new Set();
    for (const photo of data.photos || []) {
      seen.add(photo.id);
      const existing = sitePhotoMarkers.get(photo.id);
      if (!existing) {
        const marker = makeSitePhotoMarker(photo);
        marker.addTo(groups.sitePhotos);
        sitePhotoMarkers.set(photo.id, marker);
      } else if (!existing._siteDragging) {
        existing._sitePhoto = photo;
        existing.setLatLng([photo.lat, photo.lng]);
        existing.setIcon(sitePhotoIcon(photo.heading));
        if (!existing.isPopupOpen()) existing.setPopupContent(sitePhotoPopup(photo));
      }
    }
    for (const [id, marker] of sitePhotoMarkers) {
      if (seen.has(id) || marker._siteDragging) continue;
      groups.sitePhotos.removeLayer(marker);
      sitePhotoMarkers.delete(id);
    }
  } catch (err) {
    if (!sitePhotoWarned) {
      sitePhotoWarned = true;
      log(`❌ Your photos could not be loaded: ${err.message}`);
    }
  }
}

async function uploadSitePhoto(file, note) {
  const center = map.getCenter();
  const body = new FormData();
  body.append('photo', file);
  body.append('lat', String(center.lat));
  body.append('lng', String(center.lng));
  body.append('note', note);
  const res = await fetch('site_photos.php', { method: 'POST', body });
  const data = await res.json().catch(() => ({}));
  if (!res.ok || !data.ok) throw new Error(data.error || `HTTP ${res.status}`);
  return data.photo;
}

function openSitePhotoPanel() {
  const sidebar = document.getElementById('sidebar');
  const toggle = document.getElementById('sidebarToggle');
  if (sidebar && window.innerWidth <= 768 && !sidebar.classList.contains('open')) {
    toggle?.click();
  }
  const header = document.querySelector('[data-card="sitePhotos"]');
  const card = header?.closest('.card');
  if (card?.classList.contains('collapsed')) header.click();
  setTimeout(() => card?.scrollIntoView({ behavior: 'smooth', block: 'nearest' }), 280);
}

function initSitePhotos() {
  if (typeof map === 'undefined' || !groups.sitePhotos) return;
  map.on('moveend', () => {
    clearTimeout(sitePhotoTimer);
    sitePhotoTimer = setTimeout(refreshSitePhotos, 350);
  });
  refreshSitePhotos();
  document.getElementById('photoLink')?.addEventListener('click', openSitePhotoPanel);

  const input = document.getElementById('sitePhotoInput');
  const status = document.getElementById('sitePhotoStatus');
  document.getElementById('sitePhotoUploadBtn')?.addEventListener('click', () => input?.click());
  document.querySelector('.chk-box[data-layer="sitePhotos"]')?.addEventListener('change', (e) => {
    if (e.target.checked) refreshSitePhotos();
  });
  input?.addEventListener('change', async () => {
    const files = Array.from(input.files || []);
    input.value = '';
    if (!files.length) return;
    const note = document.getElementById('sitePhotoNote')?.value || '';
    let placed = 0;
    for (let i = 0; i < files.length; i++) {
      if (status) status.textContent = `Saving photo ${i + 1} of ${files.length}...`;
      try {
        const photo = await uploadSitePhoto(files[i], note);
        placed++;
        const how = photo.gpsFromExif ? 'GPS from the photo' : 'map centre, because the photo had no GPS';
        const face = Number.isFinite(Number(photo.heading)) ? `, direction ${Math.round(photo.heading)}°` : ', no direction stored';
        log(`📷 Saved your photo at ${how}${face}.`);
        if (photo.gpsFromExif) map.panTo([photo.lat, photo.lng]);
      } catch (err) {
        log(`❌ ${files[i].name}: ${err.message}`);
        if (status) status.textContent = err.message;
      }
    }
    if (status && placed) status.textContent = `Saved ${placed} photo${placed === 1 ? '' : 's'}. Gold pins are yours. Blue pins are still Street View.`;
    refreshSitePhotos();
  });
}

initSitePhotos();

function openAuditCard(name) {
  const sidebar = document.getElementById('sidebar');
  const toggle = document.getElementById('sidebarToggle');
  if (sidebar && window.innerWidth <= 768 && !sidebar.classList.contains('open')) toggle?.click();
  const header = document.querySelector(`[data-card="${name}"]`);
  const card = header?.closest('.card');
  if (card?.classList.contains('collapsed')) header.click();
  setTimeout(() => card?.scrollIntoView({ behavior: 'smooth', block: 'nearest' }), 280);
}

function initGisToolbar() {
  const bar = document.getElementById('gisToolbar');
  if (!bar) return;
  bar.addEventListener('click', (e) => {
    const btn = e.target.closest('[data-tool]');
    if (!btn) return;
    const menu = btn.dataset.menu;
    if (menu) {
      openAuditCard(menu);
      return;
    }
    const tool = btn.dataset.tool;
    const press = (id) => document.getElementById(id)?.click();
    if (tool === 'audit') press('analyzeBtn');
    else if (tool === 'save') press('saveProjectBtn');
    else if (tool === 'load') press('loadProjectBtn');
    else if (tool === 'export') press('reportBtn');
    else if (tool === 'calc') press('traceBtn');
    else if (tool === 'photo') openSitePhotoPanel();
    else if (tool === 'zoom-in' && typeof map !== 'undefined') map.zoomIn();
    else if (tool === 'zoom-out' && typeof map !== 'undefined') map.zoomOut();
    else if (tool === 'layers') openAuditCard('layers');
    else if (tool === 'paint') {
      if (typeof setPlotLabelMoveMode === 'function') setPlotLabelMoveMode(false);
      openAuditCard('vegEdit');
      press('vegPaintBtn');
    }
    else if (tool === 'erase') {
      if (typeof setPlotLabelMoveMode === 'function') setPlotLabelMoveMode(false);
      openAuditCard('vegEdit');
      press('vegEraseBtn');
    }
    else if (tool === 'labels' && typeof setPlotLabelMoveMode === 'function') setPlotLabelMoveMode();
    else if (tool === 'help') location.href = 'help.html';
  });
}

initGisToolbar();

function reflectGpsField() {
  const el = document.getElementById('gpsPaste');
  if (!el || document.activeElement === el) return;
  const lat = document.getElementById('lat')?.value;
  const lng = document.getElementById('lng')?.value;
  if (lat && lng) el.value = `${lat}, ${lng}`;
}

function parseGpsPair(raw) {
  const match = String(raw || '').trim().match(/^(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)$/);
  if (!match) return null;
  const lat = Number(match[1]);
  const lng = Number(match[2]);
  if (!Number.isFinite(lat) || !Number.isFinite(lng)) return null;
  if (Math.abs(lat) > 90 || Math.abs(lng) > 180) return null;
  return { lat, lng };
}

function initGpsPaste() {
  const input = document.getElementById('gpsPaste');
  const button = document.getElementById('gpsGoBtn');
  const wrap = document.querySelector('.gis-gps');
  if (!input) return;

  const commit = (go) => {
    const pair = parseGpsPair(input.value);
    if (!pair) {
      wrap?.classList.toggle('bad', input.value.trim().length > 0);
      return false;
    }
    wrap?.classList.remove('bad');
    const lat = pair.lat.toFixed(6);
    const lng = pair.lng.toFixed(6);
    document.getElementById('lat').value = lat;
    document.getElementById('lng').value = lng;
    localStorage.setItem('gis_pro_lat', lat);
    localStorage.setItem('gis_pro_lng', lng);
    input.value = `${lat}, ${lng}`;
    if (go) startAuditAt(pair.lat, pair.lng);
    return true;
  };

  input.addEventListener('input', () => commit(false));
  input.addEventListener('keydown', (e) => {
    if (e.key === 'Enter') {
      e.preventDefault();
      commit(true);
    }
  });
  input.addEventListener('paste', () => setTimeout(() => commit(true), 0));
  button?.addEventListener('click', () => commit(true));
  reflectGpsField();
}

initGpsPaste();

document.getElementById('updatePlotsBtn')?.addEventListener('click', () => {
  document.getElementById('traceBtn')?.click();
});
document.getElementById('showSettingsBtn')?.addEventListener('click', () => {
  document.body.classList.toggle('show-settings');
});
