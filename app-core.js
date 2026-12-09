/**
 * ---------------------------------------------------------------------------------
 * APP-CORE.JS
 * State management, utilities, UI helpers, persistence, crosshair tracking
 * ---------------------------------------------------------------------------------
 */

// ============================================================================
// LOGGING & DEBUG
// ============================================================================
const log = m => {
  const b = document.getElementById('debugBox');
  b.innerHTML += `> ${m}<br>`;
  b.scrollTop = b.scrollHeight;
};

// ============================================================================
// GLOBAL STATE
// ============================================================================
let mainLotFeature = null;       // GeoJSON Feature (main lot)
let neighborFeatures = [];       // array of GeoJSON Features (neighbors)
let roadParcels = [];            // array of road parcel data from road.php
let global150m = null;           // 150m buffer around main lot
let vegLayer = null;             // Vegetation tile layer
let roadsReady = false;
let neighborsReady = false;
let cadastreLayer = null;

// Manual exclusions (user-clicked lots) - fast "no red" toggles
const manualExcluded = new Set();          // keys
const manualExcludedFeatures = new Map();  // key -> GeoJSON Feature

// Photos state
const PHOTO_API_BASE = 'photoapi.php';
let photoAll = [];                 // raw results from API
let photoMarkers = [];             // array of Leaflet layers
let photoMarkerMeta = new WeakMap(); // marker -> meta
let lastVegGeo = null;             // last vegetation geojson
let lastVegBoundaryLines = null;   // FeatureCollection of LineStrings
let photosReady = false;

// Debounce expensive redraws
let __spectralTimer = null;

// ============================================================================
// MANUAL VEGETATION EDIT STATE
// Viewport-based brush edits for mask add/erase
// ============================================================================
let vegEditMode = 'off'; // off | paint | erase
let vegAddStrokes = [];
let vegEraseStrokes = [];
let vegCurrentStroke = null;
let vegEditCanvas = null;
let vegEditCtx = null;
let vegEditCursor = null;
let vegEditIsDrawing = false;
let vegEditIsInited = false;
let vegEditMapInteractionsLocked = false;
const VEG_EDIT_OVERLAY_ALPHA_DEFAULT = 0.3;
const VEG_EDIT_PREVIEW_ALPHA_BOOST = 1.25;

// ============================================================================
// UTILITY FUNCTIONS
// ============================================================================
function safeNum(v) {
  const n = Number(v);
  return Number.isFinite(n) ? n : NaN;
}

function parseNumberFromTextbox(id, fallback) {
  const raw = (document.getElementById(id)?.value || '').trim().replace(/,/g,'');
  const n = Number(raw);
  return Number.isFinite(n) && n > 0 ? n : fallback;
}

function getMinLotAreaM2() { return parseNumberFromTextbox('minLotArea', 1200); }
function getMinVegPlotAreaM2() { return parseNumberFromTextbox('minVegPlotArea', 300); }
function getMergeDistM() { return parseNumberFromTextbox('mergeDistM', 15); }
function getPhotoMaxDistM() { return parseNumberFromTextbox('photoMaxDistM', 200); }
function getPhotoSearchRM() { return parseNumberFromTextbox('photoSearchRM', 300); }
function getPhotoAutoPop() { return (String(document.getElementById('photoAutoPop')?.value||'0').trim() === '1'); }
function getVegBrushSize() { return parseNumberFromTextbox('vegBrushSize', 14); }

function fmtArea(m2) {
  if (!isFinite(m2) || m2 <= 0) return '—';
  if (m2 >= 10000) return (m2/10000).toFixed(2) + ' ha';
  return Math.round(m2).toLocaleString() + ' m²';
}

function fmtM(m) {
  if (!Number.isFinite(m)) return '—';
  if (m < 1000) return `${Math.round(m)} m`;
  return `${(m/1000).toFixed(2)} km`;
}

function setStatus(id, state) {
  const el = document.getElementById('h-'+id);
  if (el) el.className = 'layer-heading ' + state;
}

// ============================================================================
// PERSISTENCE
// ============================================================================
function persistBox(id, key, getter) {
  const el = document.getElementById(id);
  if (!el) return;
  el.addEventListener('input', () => localStorage.setItem(key, String(getter())));
}

window.addEventListener('DOMContentLoaded', () => {
  const savedLat = localStorage.getItem('gis_pro_lat');
  const savedLng = localStorage.getItem('gis_pro_lng');
  if (savedLat) document.getElementById('lat').value = savedLat;
  if (savedLng) document.getElementById('lng').value = savedLng;
  if (typeof reflectGpsField === 'function') reflectGpsField();

  const savedMinLot = localStorage.getItem('gis_pro_min_lot_area_m2');
  if (savedMinLot) document.getElementById('minLotArea').value = savedMinLot;

  const savedMinVeg = localStorage.getItem('gis_pro_min_veg_plot_area_m2');
  if (savedMinVeg) document.getElementById('minVegPlotArea').value = savedMinVeg;

  const savedMerge = localStorage.getItem('gis_pro_merge_dist_m');
  if (savedMerge) document.getElementById('mergeDistM').value = savedMerge;

  const savedPhotoMax = localStorage.getItem('gis_pro_photo_max_dist_m');
  if (savedPhotoMax) document.getElementById('photoMaxDistM').value = savedPhotoMax;

  const savedPhotoR = localStorage.getItem('gis_pro_photo_search_r_m');
  if (savedPhotoR) document.getElementById('photoSearchRM').value = savedPhotoR;

  const savedPhotoAuto = localStorage.getItem('gis_pro_photo_auto_pop');
  if (savedPhotoAuto) document.getElementById('photoAutoPop').value = savedPhotoAuto;

  const savedSens = localStorage.getItem('gis_pro_veg_sensitivity');
  if (savedSens) {
    const sens = document.getElementById('sensSlider');
    const sensVal = document.getElementById('sensVal');
    if (sens) sens.value = savedSens;
    if (sensVal) sensVal.textContent = savedSens;
  }

  const savedBrush = localStorage.getItem('gis_pro_veg_brush');
  if (savedBrush && document.getElementById('vegBrushSize')) {
    document.getElementById('vegBrushSize').value = savedBrush;
  }
  const savedOpacity = localStorage.getItem('gis_pro_veg_opacity');
  if (savedOpacity && document.getElementById('vegOverlayOpacity')) {
    document.getElementById('vegOverlayOpacity').value = savedOpacity;
  }
  const savedGroupMin = localStorage.getItem('gis_pro_veg_group_min');
  if (savedGroupMin && document.getElementById('vegGroupMin')) {
    document.getElementById('vegGroupMin').value = savedGroupMin;
  }

  [
    ['minLotArea', 'minLotAreaSlider'],
    ['minVegPlotArea', 'minVegPlotAreaSlider'],
    ['mergeDistM', 'mergeDistMSlider'],
    ['photoMaxDistM', 'photoMaxDistMSlider'],
    ['photoSearchRM', 'photoSearchRMSlider'],
    ['photoAutoPop', 'photoAutoPopSlider'],
    ['vegGroupMin', 'vegGroupMinSlider'],
  ].forEach(([inputId, sliderId]) => {
    const input = document.getElementById(inputId);
    const slider = document.getElementById(sliderId);
    if (input && slider && input.value !== '') slider.value = String(input.value);
  });

  const savedLayers = localStorage.getItem('gis_pro_layers');
  if (savedLayers) {
    try {
      const state = JSON.parse(savedLayers);
      document.querySelectorAll('.chk-box[data-layer]').forEach((chk) => {
        const id = chk.getAttribute('data-layer');
        if (!state || !Object.prototype.hasOwnProperty.call(state, id)) return;
        chk.checked = !!state[id];
        chk.dispatchEvent(new Event('change'));
      });
    } catch {}
  }

  if (typeof updateVegBrushLabel === 'function') updateVegBrushLabel();
  if (typeof updateVegOverlayOpacityLabel === 'function') updateVegOverlayOpacityLabel();

  log("Loaded previous coordinates + settings from storage.");
});

persistBox('minLotArea', 'gis_pro_min_lot_area_m2', getMinLotAreaM2);
persistBox('minVegPlotArea', 'gis_pro_min_veg_plot_area_m2', getMinVegPlotAreaM2);
persistBox('mergeDistM', 'gis_pro_merge_dist_m', getMergeDistM);
persistBox('photoMaxDistM', 'gis_pro_photo_max_dist_m', getPhotoMaxDistM);
persistBox('photoSearchRM', 'gis_pro_photo_search_r_m', getPhotoSearchRM);
persistBox('photoAutoPop', 'gis_pro_photo_auto_pop', () => (document.getElementById('photoAutoPop')?.value || '0').trim());
persistBox('vegGroupMin', 'gis_pro_veg_group_min', () => document.getElementById('vegGroupMin')?.value || '200');

// ============================================================================
// HOVER BOX HELPERS
// ============================================================================
const hoverBox = document.getElementById('hoverBox');
const hbTitle  = document.getElementById('hbTitle');
const hbSub    = document.getElementById('hbSub');
const hbBadge  = document.getElementById('hbBadge');

function showHover(x, y, title, sub, badgeText='') {
  hoverBox.style.left = x + 'px';
  hoverBox.style.top  = y + 'px';
  hbTitle.textContent = title || '';
  hbSub.textContent   = sub || '';
  if (badgeText) {
    hbBadge.style.display='inline-block';
    hbBadge.textContent = badgeText;
  } else {
    hbBadge.style.display='none';
    hbBadge.textContent='';
  }
  hoverBox.style.display = 'block';
}

function hideHover() {
  hoverBox.style.display = 'none';
}

function buildLotPropsSummary(props = {}) {
  const keysPreferred = [
    'LOT', 'LOT_NUMBER', 'LOT_NO',
    'PLAN', 'DP', 'PLAN_NO', 'PLAN_NUMBER',
    'PI', 'PARCEL_ID', 'PARCELID',
    'LOCALITY', 'SUBURB', 'LGA', 'LGA_NAME'
  ];
  const parts = [];
  const pick = (k) => (props?.[k] ?? props?.[k.toLowerCase()] ?? props?.[k.toUpperCase()]);
  for (const k of keysPreferred) {
    const v = pick(k);
    if (v !== undefined && v !== null && String(v).trim() !== '') {
      const s = String(v).trim();
      parts.push(`${k}: ${s.length > 32 ? (s.slice(0,32)+'…') : s}`);
    }
    if (parts.length >= 4) break;
  }
  return parts.join('  •  ');
}

// ============================================================================
// PHOTO HOVER PREVIEW
// ============================================================================
const photoHoverPreview = document.createElement('div');
photoHoverPreview.id = 'photoHoverPreview';
photoHoverPreview.innerHTML = `
  <div class="preview-header">Street Photo Preview</div>
  <div class="preview-info" id="photoPreviewInfo"></div>
  <div id="photoPreviewImgContainer"></div>
`;
document.body.appendChild(photoHoverPreview);

// ============================================================================
// ADDRESS BAR
// ============================================================================
const addrText = document.getElementById('addrText');
const addrSub  = document.getElementById('addrSub');
const addrPill = document.getElementById('addrPill');

function setAddressUI(state, mainText, subText='') {
  addrText.textContent = mainText || '';
  addrSub.textContent  = subText || '';
  addrPill.style.background =
    (state === 'loading') ? '#ecc94b' :
    (state === 'success') ? '#48bb78' :
    (state === 'error')   ? '#f87171' : '#64748b';
}

// ============================================================================
// CROSSHAIR TRACKING
// ============================================================================
const crossV = document.getElementById('crosshairV');
const crossH = document.getElementById('crosshairH');
const crossDot = document.getElementById('crosshairDot');

function updateCrosshairFromClientXY(clientX, clientY) {
  const mRect = map.getContainer().getBoundingClientRect();
  const x = clientX - mRect.left;
  const y = clientY - mRect.top;
  if (x < 0 || y < 0 || x > mRect.width || y > mRect.height) {
    crossV.style.left = '-9999px';
    crossH.style.top = '-9999px';
    crossDot.style.left = '-9999px';
    crossDot.style.top = '-9999px';
    return;
  }
  crossV.style.left = x + 'px';
  crossH.style.top  = y + 'px';
  crossDot.style.left = x + 'px';
  crossDot.style.top  = y + 'px';
}

// Will be called after map is initialized
function initCrosshairTracking() {
  map.getContainer().addEventListener('mousemove', (ev) => {
    updateCrosshairFromClientXY(ev.clientX, ev.clientY);
  });
  map.getContainer().addEventListener('mouseleave', () => {
    crossV.style.left = '-9999px';
    crossH.style.top = '-9999px';
    crossDot.style.left = '-9999px';
    crossDot.style.top = '-9999px';
  });
}

// ============================================================================
// MANUAL LOT EXCLUSION
// ============================================================================
function keyForFeature(feature, isMain=false) {
  const p = feature?.properties || {};
  const id =
    p.PARCEL_ID ?? p.PARCELID ?? p.PI ?? p.OBJECTID ?? p.objectid ?? p.id ??
    (isMain ? 'main' : null);

  if (id != null) return `${isMain?'M':'N'}:${String(id)}`;

  try {
    const b = turf.bbox(feature);
    return `${isMain?'M':'N'}:bbox:${b.map(x=>Number(x).toFixed(6)).join(',')}`;
  } catch {
    return `${isMain?'M':'N'}:bbox:na`;
  }
}

function normalizePolyFeature(feature) {
  if (!feature?.geometry) return null;
  const t = feature.geometry.type;
  if (t === 'Polygon' || t === 'MultiPolygon') return feature;
  return null;
}

function excludeLotFeature(feature, isMain=false) {
  const nf = normalizePolyFeature(feature);
  if (!nf) return;

  const k = keyForFeature(nf, isMain);

  if (manualExcluded.has(k)) {
    manualExcluded.delete(k);
    manualExcludedFeatures.delete(k);
    log(`🟦 Red restored for lot ${k} (manual exclusion removed).`);
    scheduleSpectralUpdate();
    return;
  }

  manualExcluded.add(k);
  manualExcludedFeatures.set(k, nf);
  log(`⬛ Removed red for lot ${k} (manual exclusion ON).`);
  scheduleSpectralUpdate();
}

// ============================================================================
// SPECTRAL UPDATE SCHEDULING
// ============================================================================
function scheduleSpectralUpdate() {
  if (__spectralTimer) clearTimeout(__spectralTimer);
  __spectralTimer = setTimeout(() => {
    __spectralTimer = null;
    updateSpectralExclusionsAndRedraw();
  }, 120);
}

// ============================================================================
// MANUAL VEGETATION EDIT HELPERS
// ============================================================================
function hasManualVegEdits() {
  return vegAddStrokes.length > 0 || vegEraseStrokes.length > 0;
}

function getManualVegEditStats() {
  return {
    addStrokeCount: vegAddStrokes.length,
    eraseStrokeCount: vegEraseStrokes.length
  };
}

function getVegOverlayOpacity() {
  const slider = document.getElementById('vegOverlayOpacity');
  const parsed = Number.parseFloat(slider?.value);
  if (Number.isFinite(parsed)) return Math.min(0.8, Math.max(0.1, parsed / 100));
  return VEG_EDIT_OVERLAY_ALPHA_DEFAULT;
}

function updateVegOverlayOpacityLabel() {
  const label = document.getElementById('vegOverlayOpacityLabel');
  if (!label) return;
  const percent = Math.round(getVegOverlayOpacity() * 100);
  label.textContent = `OVERLAY OPACITY: ${percent}%`;
}

function updateVegEditStatus() {
  const el = document.getElementById('vegEditStatus');
  if (!el) return;

  const addCount = vegAddStrokes.length;
  const eraseCount = vegEraseStrokes.length;

  if (vegEditMode === 'paint') {
    el.innerHTML = `Mode: <b style="color:#ef4444">ADD VEGETATION</b> • Add strokes: ${addCount} • Erase strokes: ${eraseCount}`;
  } else if (vegEditMode === 'erase') {
    el.innerHTML = `Mode: <b style="color:#60a5fa">ERASE VEGETATION</b> • Add strokes: ${addCount} • Erase strokes: ${eraseCount}`;
  } else {
    el.innerHTML = `Edit mode off. • Add strokes: ${addCount} • Erase strokes: ${eraseCount}`;
  }
}

function updateVegBrushLabel() {
  const label = document.getElementById('vegBrushSizeLabel');
  if (label) label.textContent = `BRUSH SIZE: ${getVegBrushSize()}`;
}

function updateVegEditButtonsUI() {
  const paintBtn = document.getElementById('vegPaintBtn');
  const eraseBtn = document.getElementById('vegEraseBtn');
  const offBtn = document.getElementById('vegEditOffBtn');

  const resetBtn = (btn) => {
    if (!btn) return;
    btn.style.boxShadow = '';
    btn.style.outline = '';
    btn.style.borderColor = '';
    btn.style.background = '';
  };

  resetBtn(paintBtn);
  resetBtn(eraseBtn);
  resetBtn(offBtn);

  paintBtn?.classList.toggle('is-on', vegEditMode === 'paint');
  eraseBtn?.classList.toggle('is-on', vegEditMode === 'erase');
  offBtn?.classList.toggle('is-on', vegEditMode === 'off');
}

function lockMapForVegEdit() {
  if (vegEditMapInteractionsLocked) return;
  vegEditMapInteractionsLocked = true;
  try { map.dragging.disable(); } catch {}
  try { map.doubleClickZoom.disable(); } catch {}
  try { map.boxZoom.disable(); } catch {}
  try { map.keyboard.disable(); } catch {}
  try { map.scrollWheelZoom.disable(); } catch {}
  try { map.touchZoom.disable(); } catch {}
}

function unlockMapForVegEdit() {
  if (!vegEditMapInteractionsLocked) return;
  vegEditMapInteractionsLocked = false;
  try { map.dragging.enable(); } catch {}
  try { map.doubleClickZoom.enable(); } catch {}
  try { map.boxZoom.enable(); } catch {}
  try { map.keyboard.enable(); } catch {}
  try { map.scrollWheelZoom.disable(); } catch {} // preserve original behavior
  try { map.touchZoom.disable(); } catch {}       // preserve original behavior
}

function setVegEditMode(mode) {
  vegEditMode = (mode === 'paint' || mode === 'erase') ? mode : 'off';

  if (!vegEditCanvas) {
    updateVegEditButtonsUI();
    updateVegEditStatus();
    return;
  }

  if (vegEditMode === 'off') {
    vegEditCanvas.style.pointerEvents = 'none';
    vegEditCanvas.style.cursor = 'default';
    if (vegEditCursor) vegEditCursor.style.display = 'none';
    unlockMapForVegEdit();
  } else {
    vegEditCanvas.style.pointerEvents = 'auto';
    vegEditCanvas.style.cursor = 'crosshair';
    lockMapForVegEdit();
  }

  updateVegEditButtonsUI();
  updateVegEditStatus();
}

function clearVegEdits(options = {}) {
  vegAddStrokes = [];
  vegEraseStrokes = [];
  vegCurrentStroke = null;
  vegEditIsDrawing = false;
  redrawVegEditCanvas();
  updateVegEditStatus();
  if (!options.silent) log('🧽 Cleared manual vegetation edits.');
}

function undoVegEdit() {
  if (vegCurrentStroke) {
    vegCurrentStroke = null;
    vegEditIsDrawing = false;
  }

  if (vegEditMode === 'erase') {
    if (vegEraseStrokes.length) {
      vegEraseStrokes.pop();
      redrawVegEditCanvas();
      updateVegEditStatus();
      log('↶ Undid last erase stroke.');
      return;
    }
    if (vegAddStrokes.length) {
      vegAddStrokes.pop();
      redrawVegEditCanvas();
      updateVegEditStatus();
      log('↶ Undid last add stroke.');
      return;
    }
  } else {
    if (vegAddStrokes.length) {
      vegAddStrokes.pop();
      redrawVegEditCanvas();
      updateVegEditStatus();
      log('↶ Undid last add stroke.');
      return;
    }
    if (vegEraseStrokes.length) {
      vegEraseStrokes.pop();
      redrawVegEditCanvas();
      updateVegEditStatus();
      log('↶ Undid last erase stroke.');
      return;
    }
  }

  log('ℹ️ No vegetation edit strokes to undo.');
}

function syncVegEditCanvasSize() {
  if (!vegEditCanvas || !vegEditCtx) return;
  const rect = vegEditCanvas.getBoundingClientRect();
  const dpr = window.devicePixelRatio || 1;
  const targetW = Math.max(1, Math.round(rect.width * dpr));
  const targetH = Math.max(1, Math.round(rect.height * dpr));

  if (vegEditCanvas.width !== targetW || vegEditCanvas.height !== targetH) {
    vegEditCanvas.width = targetW;
    vegEditCanvas.height = targetH;
  }

  vegEditCtx.setTransform(dpr, 0, 0, dpr, 0, 0);
  redrawVegEditCanvas();
}

function drawStrokeToContext(ctx, stroke, style) {
  const pts = stroke?.points || [];
  if (!pts.length) return;

  ctx.save();
  ctx.lineCap = 'round';
  ctx.lineJoin = 'round';
  ctx.lineWidth = Math.max(1, stroke.size || 1);
  ctx.strokeStyle = style.strokeStyle;
  ctx.fillStyle = style.fillStyle || style.strokeStyle;
  ctx.globalAlpha = Number.isFinite(style.alpha) ? style.alpha : 1;

  if (pts.length === 1) {
    ctx.beginPath();
    ctx.arc(pts[0].x, pts[0].y, Math.max(1, (stroke.size || 1) / 2), 0, Math.PI * 2);
    ctx.fill();
    ctx.restore();
    return;
  }

  ctx.beginPath();
  ctx.moveTo(pts[0].x, pts[0].y);
  for (let i = 1; i < pts.length; i++) {
    ctx.lineTo(pts[i].x, pts[i].y);
  }
  ctx.stroke();
  ctx.restore();
}

function redrawVegEditCanvas() {
  if (!vegEditCanvas || !vegEditCtx) return;

  const rect = vegEditCanvas.getBoundingClientRect();
  vegEditCtx.clearRect(0, 0, rect.width, rect.height);

  const overlayAlpha = getVegOverlayOpacity();

  for (const stroke of vegAddStrokes) {
    drawStrokeToContext(vegEditCtx, stroke, {
      strokeStyle: 'rgba(239, 68, 68, 1)',
      fillStyle: 'rgba(239, 68, 68, 1)',
      alpha: overlayAlpha
    });
  }

  for (const stroke of vegEraseStrokes) {
    drawStrokeToContext(vegEditCtx, stroke, {
      strokeStyle: 'rgba(96, 165, 250, 1)',
      fillStyle: 'rgba(96, 165, 250, 1)',
      alpha: overlayAlpha
    });
  }

  if (vegCurrentStroke) {
    const previewAlpha = Math.min(1, overlayAlpha * VEG_EDIT_PREVIEW_ALPHA_BOOST);
    const previewStyle = vegCurrentStroke.mode === 'erase'
      ? { strokeStyle: 'rgba(125, 211, 252, 1)', fillStyle: 'rgba(125, 211, 252, 1)', alpha: previewAlpha }
      : { strokeStyle: 'rgba(248, 113, 113, 1)', fillStyle: 'rgba(248, 113, 113, 1)', alpha: previewAlpha };
    drawStrokeToContext(vegEditCtx, vegCurrentStroke, previewStyle);
  }
}

function clientPointToVegCanvasPoint(clientX, clientY) {
  if (!vegEditCanvas) return null;
  const rect = vegEditCanvas.getBoundingClientRect();
  const x = clientX - rect.left;
  const y = clientY - rect.top;
  if (x < 0 || y < 0 || x > rect.width || y > rect.height) return null;

  // Persist geographic coordinates with each brush point so manual edits
  // remain spatially accurate even after pan/zoom changes before recalculation.
  let lat = null;
  let lng = null;
  if (typeof map !== 'undefined' && map && typeof map.containerPointToLatLng === 'function') {
    try {
      const ll = map.containerPointToLatLng([x, y]);
      lat = ll?.lat;
      lng = ll?.lng;
    } catch {}
  }

  return { x, y, lat, lng };
}

function showVegEditCursor(clientX, clientY) {
  if (!vegEditCursor || vegEditMode === 'off') return;
  const rect = vegEditCanvas.getBoundingClientRect();
  const x = clientX - rect.left;
  const y = clientY - rect.top;
  const size = getVegBrushSize();

  vegEditCursor.style.display = 'block';
  vegEditCursor.style.width = `${size}px`;
  vegEditCursor.style.height = `${size}px`;
  vegEditCursor.style.left = `${x}px`;
  vegEditCursor.style.top = `${y}px`;
  vegEditCursor.style.border = vegEditMode === 'erase'
    ? '2px solid rgba(96,165,250,0.95)'
    : '2px solid rgba(239,68,68,0.95)';
  const cursorBgAlpha = Math.max(0.04, Math.min(0.25, getVegOverlayOpacity() * 0.35));
  vegEditCursor.style.background = vegEditMode === 'erase'
    ? `rgba(96,165,250,${cursorBgAlpha})`
    : `rgba(239,68,68,${cursorBgAlpha})`;
}

function hideVegEditCursor() {
  if (vegEditCursor) vegEditCursor.style.display = 'none';
}

function beginVegStroke(point) {
  if (!point || vegEditMode === 'off') return;
  vegEditIsDrawing = true;
  vegCurrentStroke = {
    mode: vegEditMode,
    size: getVegBrushSize(),
    points: [point]
  };
  redrawVegEditCanvas();
}

function extendVegStroke(point) {
  if (!vegEditIsDrawing || !vegCurrentStroke || !point) return;
  const pts = vegCurrentStroke.points;
  const last = pts[pts.length - 1];
  const dx = point.x - last.x;
  const dy = point.y - last.y;
  if ((dx * dx + dy * dy) < 1.5) return;
  pts.push(point);
  redrawVegEditCanvas();
}

function endVegStroke() {
  if (!vegEditIsDrawing || !vegCurrentStroke) return;

  if (vegCurrentStroke.mode === 'erase') vegEraseStrokes.push(vegCurrentStroke);
  else vegAddStrokes.push(vegCurrentStroke);

  const modeText = vegCurrentStroke.mode === 'erase' ? 'erase' : 'add';
  log(`🖌️ Saved ${modeText} vegetation stroke (${vegCurrentStroke.points.length} points, brush ${vegCurrentStroke.size}px).`);

  vegCurrentStroke = null;
  vegEditIsDrawing = false;
  redrawVegEditCanvas();
  updateVegEditStatus();
}

function renderVegEditLayerToCanvas(layerType, cssW, cssH, dpr = 1) {
  const strokes = (layerType === 'erase') ? vegEraseStrokes : vegAddStrokes;
  if (!strokes.length) return null;

  const canvas = document.createElement('canvas');
  canvas.width = Math.max(1, Math.round(cssW * dpr));
  canvas.height = Math.max(1, Math.round(cssH * dpr));
  const ctx = canvas.getContext('2d');

  ctx.setTransform(dpr, 0, 0, dpr, 0, 0);

  for (const stroke of strokes) {
    drawStrokeToContext(ctx, stroke, {
      strokeStyle: layerType === 'erase' ? 'rgba(0,0,0,1)' : 'rgba(255,0,0,1)',
      fillStyle: layerType === 'erase' ? 'rgba(0,0,0,1)' : 'rgba(255,0,0,1)',
      alpha: 1
    });
  }

  return canvas;
}

function initVegEditOverlay() {
  if (vegEditIsInited) return;
  vegEditIsInited = true;

  vegEditCanvas = document.getElementById('vegEditCanvas');
  vegEditCursor = document.getElementById('vegEditCursor');

  if (!vegEditCanvas) {
    log('⚠️ vegEditCanvas not found.');
    return;
  }

  vegEditCtx = vegEditCanvas.getContext('2d');

  vegEditCanvas.style.position = 'absolute';
  vegEditCanvas.style.left = '0';
  vegEditCanvas.style.top = '0';
  vegEditCanvas.style.width = '100%';
  vegEditCanvas.style.height = '100%';
  vegEditCanvas.style.zIndex = '420';
  vegEditCanvas.style.pointerEvents = 'none';
  vegEditCanvas.style.touchAction = 'none';
  vegEditCanvas.style.background = 'transparent';

  if (vegEditCursor) {
    vegEditCursor.style.position = 'absolute';
    vegEditCursor.style.transform = 'translate(-50%, -50%)';
    vegEditCursor.style.pointerEvents = 'none';
    vegEditCursor.style.zIndex = '421';
    vegEditCursor.style.display = 'none';
    vegEditCursor.style.borderRadius = '9999px';
    vegEditCursor.style.boxSizing = 'border-box';
  }

  syncVegEditCanvasSize();

  vegEditCanvas.addEventListener('pointerdown', (e) => {
    if (vegEditMode === 'off') return;
    const pt = clientPointToVegCanvasPoint(e.clientX, e.clientY);
    if (!pt) return;
    e.preventDefault();
    e.stopPropagation();
    beginVegStroke(pt);
    showVegEditCursor(e.clientX, e.clientY);
    try { vegEditCanvas.setPointerCapture(e.pointerId); } catch {}
  }, { passive: false });

  vegEditCanvas.addEventListener('pointermove', (e) => {
    if (vegEditMode !== 'off') {
      showVegEditCursor(e.clientX, e.clientY);
    }
    if (!vegEditIsDrawing) return;
    const pt = clientPointToVegCanvasPoint(e.clientX, e.clientY);
    if (!pt) return;
    e.preventDefault();
    e.stopPropagation();
    extendVegStroke(pt);
  }, { passive: false });

  vegEditCanvas.addEventListener('pointerup', (e) => {
    if (vegEditMode !== 'off') showVegEditCursor(e.clientX, e.clientY);
    if (!vegEditIsDrawing) return;
    e.preventDefault();
    e.stopPropagation();
    endVegStroke();
  }, { passive: false });

  vegEditCanvas.addEventListener('pointercancel', () => {
    endVegStroke();
  });

  vegEditCanvas.addEventListener('mouseleave', () => {
    if (!vegEditIsDrawing) hideVegEditCursor();
  });

  vegEditCanvas.addEventListener('mouseenter', (e) => {
    if (vegEditMode !== 'off') showVegEditCursor(e.clientX, e.clientY);
  });

  window.addEventListener('resize', syncVegEditCanvasSize);
  try { map.on('resize', syncVegEditCanvasSize); } catch {}

  const paintBtn = document.getElementById('vegPaintBtn');
  const eraseBtn = document.getElementById('vegEraseBtn');
  const offBtn = document.getElementById('vegEditOffBtn');
  const undoBtn = document.getElementById('vegUndoBtn');
  const clearBtn = document.getElementById('vegClearBtn');
  const brushSlider = document.getElementById('vegBrushSize');
  const overlayOpacitySlider = document.getElementById('vegOverlayOpacity');

  if (paintBtn) paintBtn.addEventListener('click', () => {
    setVegEditMode('paint');
    log('🖍 Manual vegetation edit mode: ADD VEGETATION.');
  });

  if (eraseBtn) eraseBtn.addEventListener('click', () => {
    setVegEditMode('erase');
    log('🩹 Manual vegetation edit mode: ERASE VEGETATION.');
  });

  if (offBtn) offBtn.addEventListener('click', () => {
    setVegEditMode('off');
    log('✕ Manual vegetation edit mode: OFF.');
  });

  if (undoBtn) undoBtn.addEventListener('click', () => {
    undoVegEdit();
  });

  if (clearBtn) clearBtn.addEventListener('click', () => {
    clearVegEdits();
  });

  if (brushSlider) {
    brushSlider.addEventListener('input', () => {
      localStorage.setItem('gis_pro_veg_brush', brushSlider.value);
      updateVegBrushLabel();
      if (vegEditMode !== 'off') redrawVegEditCanvas();
    });
  }

  if (overlayOpacitySlider) {
    overlayOpacitySlider.addEventListener('input', () => {
      localStorage.setItem('gis_pro_veg_opacity', overlayOpacitySlider.value);
      updateVegOverlayOpacityLabel();
      redrawVegEditCanvas();
    });
  }

  updateVegBrushLabel();
  updateVegOverlayOpacityLabel();
  updateVegEditButtonsUI();
  updateVegEditStatus();
  redrawVegEditCanvas();
}

// ============================================================================
// MOBILE SIDEBAR TOGGLE & COLLAPSIBLE CARDS
// ============================================================================
(function initMobileSidebar() {
  const sidebar = document.getElementById('sidebar');
  const sidebarToggle = document.getElementById('sidebarToggle');
  const sidebarOverlay = document.getElementById('sidebarOverlay');
  const mapElement = document.getElementById('map');

  if (!sidebar || !sidebarToggle || !sidebarOverlay) return;

  function toggleSidebar() {
    sidebar.classList.toggle('open');
    sidebarOverlay.classList.toggle('active');

    if (sidebar.classList.contains('open')) {
      sidebarToggle.textContent = '✕';
      sidebarToggle.setAttribute('aria-expanded', 'true');
    } else {
      sidebarToggle.textContent = '☰';
      sidebarToggle.setAttribute('aria-expanded', 'false');
    }
  }

  function closeSidebar() {
    sidebar.classList.remove('open');
    sidebarOverlay.classList.remove('active');
    sidebarToggle.textContent = '☰';
    sidebarToggle.setAttribute('aria-expanded', 'false');
  }

  sidebarToggle.addEventListener('click', function(e) {
    e.stopPropagation();
    toggleSidebar();
  });

  sidebarToggle.addEventListener('keydown', function(e) {
    if (e.key === 'Enter' || e.key === ' ') {
      e.preventDefault();
      toggleSidebar();
    }
  });

  sidebarOverlay.addEventListener('click', closeSidebar);

  if (mapElement) {
    mapElement.addEventListener('click', function() {
      if (window.innerWidth <= 768 && sidebar.classList.contains('open')) {
        closeSidebar();
      }
    });
  }

  sidebar.addEventListener('click', function(e) {
    if (e.target.tagName === 'BUTTON' && e.target.id !== 'gpsToggleBtn' && e.target.closest('#card-content-sitePhotos') === null && window.innerWidth <= 768) {
      setTimeout(closeSidebar, 300);
    }
  });

  let resizeTimer;
  window.addEventListener('resize', function() {
    clearTimeout(resizeTimer);
    resizeTimer = setTimeout(function() {
      if (window.innerWidth > 768) {
        closeSidebar();
      }
    }, 250);
  });

  const cardHeaders = document.querySelectorAll('.card-header');

  cardHeaders.forEach(header => {
    function toggleCard(e) {
      if (e.target.tagName === 'INPUT' || e.target.tagName === 'BUTTON') {
        return;
      }

      const card = this.closest('.card');
      const content = card.querySelector('.card-content');
      const toggle = this.querySelector('.card-toggle');

      card.classList.toggle('collapsed');

      if (card.classList.contains('collapsed')) {
        content.style.display = 'none';
        toggle.textContent = '▶';
        this.setAttribute('aria-expanded', 'false');
      } else {
        content.style.display = 'block';
        toggle.textContent = '▼';
        this.setAttribute('aria-expanded', 'true');

        if (window.innerWidth <= 768) {
          setTimeout(() => {
            card.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
          }, 100);
        }
      }
    }

    header.addEventListener('click', toggleCard);
    header.addEventListener('keydown', function(e) {
      if (e.key === 'Enter' || e.key === ' ') {
        e.preventDefault();
        toggleCard.call(this, e);
      }
    });
  });

  document.querySelectorAll('.card').forEach((card) => {
    const name = card.querySelector('.card-header')?.dataset.card;
    const open = name === 'location' || name === 'spectral';
    const content = card.querySelector('.card-content');
    const toggle = card.querySelector('.card-toggle');
    card.classList.toggle('collapsed', !open);
    if (content) content.style.display = open ? 'block' : 'none';
    if (toggle) toggle.textContent = open ? '▼' : '▶';
    card.querySelector('.card-header')?.setAttribute('aria-expanded', open ? 'true' : 'false');
  });

  // Optional GPS panel (hidden by default; URL loading is primary workflow)
  const gpsToggleBtn = document.getElementById('gpsToggleBtn');
  const gpsPanel = document.getElementById('gpsPanel');
  if (gpsToggleBtn && gpsPanel) {
    gpsToggleBtn.addEventListener('click', () => {
      const isOpen = gpsPanel.style.display !== 'none';
      gpsPanel.style.display = isOpen ? 'none' : 'block';
      gpsToggleBtn.textContent = isOpen ? 'GPS / Manual Target ▼' : 'GPS / Manual Target ▲';
    });
  }

  // Numeric controls: slider drives readonly value box.
  const sliderBindings = [
    ['minLotAreaSlider', 'minLotArea'],
    ['minVegPlotAreaSlider', 'minVegPlotArea'],
    ['mergeDistMSlider', 'mergeDistM'],
    ['photoMaxDistMSlider', 'photoMaxDistM'],
    ['photoSearchRMSlider', 'photoSearchRM'],
    ['photoAutoPopSlider', 'photoAutoPop'],
    ['vegGroupMinSlider', 'vegGroupMin'],
  ];

  sliderBindings.forEach(([sliderId, inputId]) => {
    const slider = document.getElementById(sliderId);
    const input = document.getElementById(inputId);
    if (!slider || !input) return;

    const apply = () => {
      input.value = slider.value;
      input.dispatchEvent(new Event('input', { bubbles: true }));
      input.dispatchEvent(new Event('change', { bubbles: true }));
    };

    slider.addEventListener('input', apply);
    // Sync slider with existing value at boot in case defaults differ.
    if (input.value !== '') slider.value = String(input.value);
    input.addEventListener('change', () => {
      if (input.value !== '') slider.value = String(input.value);
    });
  });
})();

// ============================================================================
// DRAGGABLE MAP UI (NEW)
// Allows user to drag overlay textboxes on top of the map
// No persistence (no saving positions)
// Safe: only runs if a Leaflet map exists and elements exist
// ============================================================================
(function initDraggableMapUI() {
  if (window.__BAL_DRAG_UI_INITED) return;
  window.__BAL_DRAG_UI_INITED = true;

  function getMapInstance() {
    return window.map || window._map || window.BAL?.map || null;
  }

  function addDragHandle(el, labelText) {
    if (!el || el.querySelector('.bal-drag-handle')) return null;

    const bar = document.createElement('div');
    bar.className = 'bal-drag-handle';
    bar.textContent = labelText || 'Drag';
    bar.style.cssText = `
      cursor: move;
      user-select: none;
      -webkit-user-select: none;
      touch-action: none;
      padding: 6px 10px;
      font: 12px/1 system-ui, -apple-system, Segoe UI, Roboto, Arial, sans-serif;
      background: rgba(0,0,0,.35);
      color: #fff;
      border-top-left-radius: 10px;
      border-top-right-radius: 10px;
    `;

    bar.style.position = 'relative';
    bar.style.zIndex = '2';

    el.prepend(bar);
    return bar;
  }

  function makeDraggable(el, handle, containerEl) {
    if (!el || !handle) return;
    if (el.__balDraggableWired) return;
    el.__balDraggableWired = true;

    const computedPos = window.getComputedStyle(el).position;
    if (computedPos !== 'absolute' && computedPos !== 'fixed') {
      el.style.position = 'absolute';
    }
    el.style.touchAction = 'none';

    try {
      if (window.L && L.DomEvent) {
        L.DomEvent.disableClickPropagation(el);
        L.DomEvent.disableScrollPropagation(el);
      }
    } catch {}

    const parent = containerEl || el.parentElement || document.body;

    let dragging = false;
    let startX = 0, startY = 0;
    let startLeft = 0, startTop = 0;

    function num(v) {
      const n = parseFloat(v);
      return Number.isFinite(n) ? n : 0;
    }

    function currentLeftTop() {
      return { left: num(el.style.left), top: num(el.style.top) };
    }

    function clampToParent(left, top) {
      const pr = parent.getBoundingClientRect();
      const er = el.getBoundingClientRect();

      const maxLeft = Math.max(0, pr.width - er.width);
      const maxTop  = Math.max(0, pr.height - er.height);

      return {
        left: Math.max(0, Math.min(left, maxLeft)),
        top:  Math.max(0, Math.min(top, maxTop))
      };
    }

    function onDown(e) {
      if (e.button != null && e.button !== 0) return;

      dragging = true;
      e.preventDefault?.();
      e.stopPropagation?.();

      const { left, top } = currentLeftTop();
      startLeft = left;
      startTop = top;
      startX = e.clientX ?? 0;
      startY = e.clientY ?? 0;

      document.addEventListener('pointermove', onMove, { passive: false });
      document.addEventListener('pointerup', onUp, { passive: false });
      document.addEventListener('pointercancel', onUp, { passive: false });

      try { handle.setPointerCapture?.(e.pointerId); } catch {}
    }

    function onMove(e) {
      if (!dragging) return;
      e.preventDefault?.();
      e.stopPropagation?.();

      const dx = (e.clientX ?? 0) - startX;
      const dy = (e.clientY ?? 0) - startY;

      let left = startLeft + dx;
      let top  = startTop + dy;

      const clamped = clampToParent(left, top);
      el.style.left = clamped.left + 'px';
      el.style.top  = clamped.top + 'px';
    }

    function onUp(e) {
      if (!dragging) return;
      dragging = false;

      e.preventDefault?.();
      e.stopPropagation?.();

      document.removeEventListener('pointermove', onMove);
      document.removeEventListener('pointerup', onUp);
      document.removeEventListener('pointercancel', onUp);
    }

    handle.addEventListener('pointerdown', onDown, { passive: false });
  }

  function initOnce() {
    const m = getMapInstance();
    if (!m || typeof m.getContainer !== 'function') return false;

    const mapContainer = m.getContainer();

    const addrBar = document.getElementById('addrBar');
    if (addrBar) {
      if (!addrBar.style.left && !addrBar.style.top) {
        addrBar.style.left = '10px';
        addrBar.style.top = '10px';
      }
      const h = addDragHandle(addrBar, 'Address');
      if (h) makeDraggable(addrBar, h, mapContainer);
    }

    const preview = document.getElementById('photoHoverPreview');
    if (preview) {
      if (!preview.style.left && !preview.style.top) {
        preview.style.left = '20px';
        preview.style.top = '80px';
      }
      const h2 = addDragHandle(preview, 'Photo Preview');
      if (h2) makeDraggable(preview, h2, mapContainer);
    }

    return true;
  }

  window.addEventListener('load', () => {
    let tries = 0;
    const t = setInterval(() => {
      tries++;
      const ok = initOnce();
      if (ok || tries > 40) clearInterval(t);
    }, 250);
  });
})();
