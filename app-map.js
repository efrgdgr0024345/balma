/**
 * ---------------------------------------------------------------------------------
 * APP-MAP.JS
 * Map initialization, custom Leaflet layers, geometry operations, vegetation processing
 * ---------------------------------------------------------------------------------
 */

// ============================================================================
// SPECTRAL TILE LAYER (VEGETATION DETECTION)
// ============================================================================
L.VegetationMask = L.TileLayer.extend({
  options: {
    sensitivity: 18,
    clipPolygon: null,
    excludePolygons: null,
    minAreaM2: 50
  },
  
  createTile: function (coords, done) {
    if (typeof window.__vegTileActivity === 'function') window.__vegTileActivity('start');
    const tile = document.createElement('canvas'); 
    tile.width = tile.height = 256;
    const ctx = tile.getContext('2d', { willReadFrequently: true });
    const img = new Image(); 
    img.crossOrigin = 'anonymous';
    img.src = L.Util.template(this._url, coords);

    img.onload = () => {
      ctx.clearRect(0,0,256,256);
      ctx.drawImage(img, 0, 0);
      const imageData = ctx.getImageData(0, 0, 256, 256);
      const data = imageData.data;

      const sensitivity = Number(this.options.sensitivity);
      const clipPoly = this.options.clipPolygon || null;
      const exPolys = Array.isArray(this.options.excludePolygons) ? this.options.excludePolygons : null;

      const z = coords.z;
      const tileOrigin = coords.scaleBy(new L.Point(256, 256));

      const latLngToTilePx = (lat, lng) => {
        const p = this._map.project([lat, lng], z);
        return [p.x - tileOrigin.x, p.y - tileOrigin.y];
      };

      const addRingToPath = (path, ring) => {
        if (!Array.isArray(ring) || ring.length < 3) return;
        for (let i = 0; i < ring.length; i++) {
          const pt = ring[i];
          if (!Array.isArray(pt) || pt.length < 2) continue;
          const lng = pt[0], lat = pt[1];
          const [x, y] = latLngToTilePx(lat, lng);
          if (i === 0) path.moveTo(x, y);
          else path.lineTo(x, y);
        }
        path.closePath();
      };

      const appendGeoJSONToPath = (path, feature) => {
        if (!feature?.geometry) return;
        const g = feature.geometry;
        const type = g.type;
        const coords = g.coordinates;
        if (!coords) return;

        if (type === 'Polygon') {
          const rings = coords || [];
          for (const ring of rings) addRingToPath(path, ring);
          return;
        }

        if (type === 'MultiPolygon') {
          const polys = coords || [];
          for (const poly of polys) {
            for (const ring of (poly || [])) addRingToPath(path, ring);
          }
          return;
        }
      };

      const clipPath = (clipPoly && clipPoly.geometry) ? new Path2D() : null;
      if (clipPath) appendGeoJSONToPath(clipPath, clipPoly);

      const exPath = (exPolys && exPolys.length) ? new Path2D() : null;
      if (exPath) {
        for (const f of exPolys) appendGeoJSONToPath(exPath, f);
      }

      const hasClip = !!clipPath;
      const hasEx   = !!exPath;

      for (let i = 0; i < data.length; i += 4) {
        const r = data[i], g = data[i+1], b = data[i+2];
        const gli = (2 * g - r - b) / (Math.max(1, 2 * g + r + b));

        if (gli > 0 && ((2*g)-r-b) > sensitivity && g > 45) {
          const pxX = (i/4)%256;
          const pxY = Math.floor((i/4)/256);

          if (hasClip && !ctx.isPointInPath(clipPath, pxX, pxY)) { data[i+3]=0; continue; }
          if (hasEx   &&  ctx.isPointInPath(exPath,   pxX, pxY)) { data[i+3]=0; continue; }

          data[i]=255; data[i+1]=0; data[i+2]=0; data[i+3]=160;
        } else {
          data[i+3]=0;
        }
      }

      ctx.putImageData(imageData, 0, 0);
      done(null, tile);
      if (typeof window.__vegTileActivity === 'function') window.__vegTileActivity('done');
    };

    img.onerror = (e) => {
      done(e, tile);
      if (typeof window.__vegTileActivity === 'function') window.__vegTileActivity('done');
    };
    return tile;
  },

  _filterSmallBlobs: function (canvas, minPixels) {
    if (minPixels <= 1) return;
    const ctx = canvas.getContext("2d"), w = canvas.width, h = canvas.height;
    const imgData = ctx.getImageData(0, 0, w, h), data = imgData.data, visited = new Uint8Array(w * h);
    for (let i = 0; i < data.length; i += 4) {
      const idx = i / 4;
      if (data[i + 3] > 0 && !visited[idx]) {
        const segment = [], queue = [idx]; visited[idx] = 1;
        let head = 0;
        while (head < queue.length) {
          const curr = queue[head++]; segment.push(curr);
          const x = curr % w, y = (curr / w) | 0;
          const neighbors = [[x+1,y],[x-1,y],[x,y+1],[x,y-1]];
          for (const [nx, ny] of neighbors) {
            if (nx >= 0 && nx < w && ny >= 0 && ny < h) {
              const nIdx = ny * w + nx;
              if (data[nIdx * 4 + 3] > 0 && !visited[nIdx]) { visited[nIdx] = 1; queue.push(nIdx); }
            }
          }
        }
        if (segment.length < minPixels) { for (const pIdx of segment) data[pIdx * 4 + 3] = 0; }
      }
    }
    ctx.putImageData(imgData, 0, 0);
  },

  exportViewportMask: function(map, opts = {}) {
    const dpr = (opts.useDevicePixelRatio !== false) ? (window.devicePixelRatio || 1) : 1;
    const size = map.getSize(), cssW = size.x, cssH = size.y;
    const canvas = document.createElement('canvas');
    canvas.width = Math.round(cssW * dpr); canvas.height = Math.round(cssH * dpr);
    const ctx = canvas.getContext('2d');
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    const mRect = map.getContainer().getBoundingClientRect();
    const tiles = this._tiles || {};
    for (const k in tiles) {
      const t = tiles[k];
      if (!t || !t.el) continue;
      const r = t.el.getBoundingClientRect();
      if (r.right <= mRect.left || r.left >= mRect.right || r.bottom <= mRect.top || r.top >= mRect.bottom) continue;
      ctx.drawImage(t.el, r.left - mRect.left, r.top - mRect.top, r.width, r.height);
    }

    const zoom = map.getZoom(), lat = map.getCenter().lat;
    const metersPerPx = (Math.cos(lat * Math.PI / 180) * 2 * Math.PI * 6378137) / (256 * Math.pow(2, zoom));
    const minPixels = (opts.minAreaM2 || this.options.minAreaM2) / ((metersPerPx * metersPerPx) / (dpr * dpr));
    this._filterSmallBlobs(canvas, minPixels);
    const nw = map.containerPointToLatLng([0, 0]), ne = map.containerPointToLatLng([cssW, 0]), sw = map.containerPointToLatLng([0, cssH]);

    // Keep the PNG small enough for hull_worker.php. The corner math still
    // covers the same map view because dpr shrinks with the bitmap.
    let out = canvas;
    let outDpr = dpr;
    const maxEdge = 1000;
    if (canvas.width > maxEdge || canvas.height > maxEdge) {
      const scale = maxEdge / Math.max(canvas.width, canvas.height);
      const sw = Math.max(1, Math.round(canvas.width * scale));
      const sh = Math.max(1, Math.round(canvas.height * scale));
      const small = document.createElement('canvas');
      small.width = sw;
      small.height = sh;
      const sctx = small.getContext('2d');
      sctx.imageSmoothingEnabled = false;
      sctx.drawImage(canvas, 0, 0, sw, sh);
      out = small;
      outDpr = dpr * (sw / canvas.width);
    }

    return { maskDataUrl: out.toDataURL('image/png'), cssW, cssH, dpr: outDpr, corners: { nw, ne, sw } };
  }
});

// ============================================================================
// WA CADASTRE TILE LAYER
// ============================================================================
L.WACadastreTileLayer = L.TileLayer.extend({
  getTileUrl: function(coords) {
    const tileSize = this.options.tileSize || 256;
    const nwPoint = coords.scaleBy(L.point(tileSize, tileSize));
    const sePoint = nwPoint.add(L.point(tileSize, tileSize));
    
    const nw = this._map.unproject(nwPoint, coords.z);
    const se = this._map.unproject(sePoint, coords.z);
    
    const nwProj = L.CRS.EPSG3857.project(nw);
    const seProj = L.CRS.EPSG3857.project(se);
    
    const bbox = `${nwProj.x},${seProj.y},${seProj.x},${nwProj.y}`;
    
    const dynamicLayers = encodeURIComponent(JSON.stringify([{
      "id": 4,
      "name": "Image",
      "source": {"type": "mapLayer", "mapLayerId": 4},
      "minScale": 0,
      "maxScale": 0
    }]));
    
    return `https://services.slip.wa.gov.au/public/rest/services/SLIP_Public_Services/Locate/MapServer/export?` +
      `dynamicLayers=${dynamicLayers}&` +
      `dpi=96&transparent=true&format=png32&` +
      `bbox=${bbox}&` +
      `bboxSR=102100&imageSR=102100&` +
      `size=${tileSize},${tileSize}&f=image`;
  }
});

// ============================================================================
// MAP & LAYER GROUPS INITIALIZATION
// ============================================================================
const imageryUrl = 'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}';
const map = L.map('map', { 
  zoomControl: true, 
  touchZoom: false, 
  scrollWheelZoom: false, 
  maxZoom: 19 
}).setView([-31.90135, 116.04742], 16);

L.tileLayer(imageryUrl, { maxZoom: 19, crossOrigin: 'anonymous' }).addTo(map);

const groups = {
  cadastre: L.featureGroup().addTo(map),
  contours: L.layerGroup(),  // Don't add to map initially - loads on audit
  veg: L.layerGroup().addTo(map),
  mask: L.featureGroup().addTo(map),
  lot: L.featureGroup().addTo(map),
  roads: L.featureGroup().addTo(map),
  neighbors: L.featureGroup().addTo(map),
  vblocks: L.featureGroup().addTo(map),
  plotLabels: L.featureGroup().addTo(map),  // Auto-generated plot labels
  photos: L.featureGroup().addTo(map),
  sitePhotos: L.featureGroup().addTo(map),
  parrows: L.featureGroup().addTo(map),
  measurements: L.featureGroup().addTo(map),
};

// Initialize crosshair tracking now that map exists
initCrosshairTracking();

// Initialize manual vegetation edit overlay (if present on this page).
if (document.getElementById('vegEditCanvas') && typeof initVegEditOverlay === 'function') {
  initVegEditOverlay();
}

// Ensure Leaflet recalculates viewport once layout is fully painted.
window.addEventListener('load', () => {
  setTimeout(() => {
    try { map.invalidateSize(true); } catch {}
  }, 0);
});

// ============================================================================
// CADASTRE LAYER INITIALIZATION
// ============================================================================
function initCadastreLayer() {
  if (!cadastreLayer) {
    cadastreLayer = new L.WACadastreTileLayer('', {
      attribution: 'WA Cadastre © Landgate',
      opacity: 1,
      maxZoom: 19,
      tileSize: 256
    });
    log('✅ WA Cadastre layer object created.');
  }

  cadastreLayer.addTo(groups.cadastre);
  setStatus('cadastre', 'success');
  log('✅ WA Cadastre layer added to map group.');
}

// ============================================================================
// CONTOUR LINES LAYER (WA SLIP 2m Contours)
// Loads on "BAL AUDIT" click, after map zooms to lot area
// ============================================================================
let contourLayer = null;

function initContourLayer() {
  if (!contourLayer) {
    // Using WA Government SLIP 2-metre contours
    contourLayer = L.esri.featureLayer({
      url: 'https://public-services.slip.wa.gov.au/public/rest/services/SLIP_Public_Services/Terrain/MapServer/0',
      style: function (feature) {
        // Style contour lines based on elevation
        const elevation = feature.properties.elevation_m || 0;
        const isMajor = elevation % 10 === 0; // Every 10m is a major contour
        
        return {
          color: '#f59e0b',  // Bright yellow/amber color for high visibility
          weight: isMajor ? 2 : 1.2,
          opacity: isMajor ? 0.9 : 0.65,
          smoothFactor: 1
        };
      },
      onEachFeature: function (feature, layer) {
        const elev = feature.properties.elevation_m;
        if (elev !== undefined && elev !== null) {
          // Add tooltip showing elevation
          layer.bindTooltip(`${elev}m`, {
            permanent: false,
            direction: 'center',
            className: 'contour-tooltip'
          });
        }
      }
    });
    
    log('✅ WA SLIP 2m contour lines layer created.');
  }

  contourLayer.addTo(groups.contours);
  
  // Add the contours group to the map and check the checkbox
  groups.contours.addTo(map);
  const checkbox = document.querySelector('.chk-box[data-layer="contours"]');
  if (checkbox) checkbox.checked = true;
  
  setStatus('contours', 'success');
  log('✅ Contour lines layer added to map.');
}

// ============================================================================
// PLOT LABELING SYSTEM
// Auto-labels vegetation plots with Class A Forest designation and slope info
// ============================================================================

const PLOT_VEGETATION_CLASSES = [
  'Class A Forest',
  'Class B Woodland',
  'Class C Shrubland',
  'Class D Scrub',
  'Class E Mallee/Mulga',
  'Class G Grassland',
  'Exclusion 2.2.3.2 A'
];

const LEGACY_BAL_DISTANCE_TABLE = {
  'Class A Forest': {
    'Upslope/0 Degrees':    [[10, 'BAL-FZ'], [16, 'BAL-40'], [24, 'BAL-29'], [32, 'BAL-19'], [49, 'BAL-12.5']],
    'Downslope/5 Degrees':  [[16, 'BAL-FZ'], [20, 'BAL-40'], [29, 'BAL-29'], [38, 'BAL-19'], [57, 'BAL-12.5']],
    'Downslope/10 Degrees': [[20, 'BAL-FZ'], [25, 'BAL-40'], [36, 'BAL-29'], [47, 'BAL-19'], [70, 'BAL-12.5']],
    'Downslope/15 Degrees': [[25, 'BAL-FZ'], [31, 'BAL-40'], [44, 'BAL-29'], [57, 'BAL-19'], [84, 'BAL-12.5']],
    'Downslope/20 Degrees': [[31, 'BAL-FZ'], [37, 'BAL-40'], [52, 'BAL-29'], [68, 'BAL-19'], [100, 'BAL-12.5']]
  }
};

const BAL_CONFIG_PATH = 'config/as3959_bal_2018_wa_fdi80.json';
const BAL_PRIORITY = ['BAL-FZ', 'BAL-40', 'BAL-29', 'BAL-19', 'BAL-12.5', 'BAL-LOW'];
let balRatingConfig = null;

async function loadBalRatingConfig() {
  if (balRatingConfig || typeof fetch !== 'function') return balRatingConfig;
  try {
    const response = await fetch(BAL_CONFIG_PATH, { cache: 'no-store' });
    if (!response.ok) throw new Error(`HTTP ${response.status}`);
    balRatingConfig = await response.json();
    log('✅ BAL rating config loaded from JSON file.');
  } catch (err) {
    console.warn('⚠️ Failed to load BAL rating JSON config, using fallback table.', err);
  }
  return balRatingConfig;
}

function normalizeSlopeType(slope) {
  const value = String(slope || '').toLowerCase();
  if (value.includes('downslope')) return 'downslope';
  if (value.includes('flat')) return 'flat';
  if (value.includes('upslope') && value.includes('/0')) return 'flat';
  if (value.includes('upslope')) return 'upslope';
  return 'flat';
}

function getVegetationClassCode(classification) {
  const text = String(classification || '');
  const directMatch = text.match(/class\s*([a-g])\b/i);
  if (directMatch) return directMatch[1].toUpperCase();
  if (/forest/i.test(text)) return 'A';
  if (/woodland/i.test(text)) return 'B';
  if (/shrubland/i.test(text)) return 'C';
  if (/scrub/i.test(text)) return 'D';
  if (/mallee|mulga/i.test(text)) return 'E';
  if (/rainforest/i.test(text)) return 'F';
  if (/grassland/i.test(text)) return 'G';
  return 'A';
}

function thresholdMatchesDistance(threshold, distanceM) {
  if (!threshold || !Number.isFinite(distanceM)) return false;
  const compact = String(threshold).replace(/\s+/g, '');

  if (/^>=\d+(\.\d+)?$/i.test(compact)) {
    const min = Number(compact.replace('>=', ''));
    return distanceM >= min;
  }

  if (/^<\d+(\.\d+)?$/i.test(compact)) {
    const max = Number(compact.replace('<', ''));
    return distanceM < max;
  }

  const rangeMatch = compact.match(/^(\d+(?:\.\d+)?)\D+<(\d+(?:\.\d+)?)$/);
  if (rangeMatch) {
    const min = Number(rangeMatch[1]);
    const max = Number(rangeMatch[2]);
    return distanceM >= min && distanceM < max;
  }

  return false;
}

function calculateBalFromConfig(classification, slope, distanceM) {
  if (!balRatingConfig || !Array.isArray(balRatingConfig.vegetation_classes)) return null;
  const vegetationClassCode = getVegetationClassCode(classification);
  const classConfig = balRatingConfig.vegetation_classes.find(v => v.class === vegetationClassCode);
  if (!classConfig?.slope_rows) return null;

  const slopeType = normalizeSlopeType(slope);
  const slopeRow = classConfig.slope_rows.find(row => row.slope_type === slopeType)
    || classConfig.slope_rows.find(row => row.slope_type === 'flat')
    || classConfig.slope_rows[0];
  if (!slopeRow?.distance_thresholds_m) return null;

  for (const bal of BAL_PRIORITY) {
    const threshold = slopeRow.distance_thresholds_m[bal];
    if (thresholdMatchesDistance(threshold, distanceM)) return bal;
  }

  return null;
}

function calculateBalForPlot(classification, slope, distanceM) {
  if (!classification || String(classification).toLowerCase().includes('exclusion')) return 'BAL-LOW';

  const configBal = calculateBalFromConfig(classification, slope, distanceM);
  if (configBal) return configBal;

  const byClass = LEGACY_BAL_DISTANCE_TABLE[classification] || LEGACY_BAL_DISTANCE_TABLE['Class A Forest'];
  const rows = byClass?.[slope] || byClass?.['Upslope/0 Degrees'];
  if (!rows || !Number.isFinite(distanceM)) return 'BAL-LOW';
  for (const [maxDist, bal] of rows) {
    if (distanceM <= maxDist) return bal;
  }
  return 'BAL-LOW';
}

loadBalRatingConfig();

function ensurePlotEditorModal() {
  if (document.getElementById('plotEditorModal')) return;
  const wrap = document.createElement('div');
  wrap.id = 'plotEditorModal';
  wrap.className = 'plot-editor-modal';
  wrap.innerHTML = `
    <div class="plot-editor-panel">
      <div class="plot-editor-head">
        <strong id="plotEditorTitle">Edit Plot</strong>
        <button type="button" id="plotEditorClose">✕</button>
      </div>
      <label>Vegetation Class
        <select id="plotEditorClass"></select>
      </label>
      <label>Slope
        <select id="plotEditorSlope">
          <option>Upslope/0 Degrees</option>
          <option>Downslope/5 Degrees</option>
          <option>Downslope/10 Degrees</option>
          <option>Downslope/15 Degrees</option>
          <option>Downslope/20 Degrees</option>
        </select>
      </label>
      <label>Separation Distance (m)
        <input id="plotEditorDistance" type="number" min="0" step="1" />
      </label>
      <div class="plot-editor-bal">BAL Rating: <span id="plotEditorBal">BAL-LOW</span></div>
    </div>`;
  document.body.appendChild(wrap);

  const clsSel = wrap.querySelector('#plotEditorClass');
  PLOT_VEGETATION_CLASSES.forEach(c => {
    const opt = document.createElement('option');
    opt.value = c;
    opt.textContent = c;
    clsSel.appendChild(opt);
  });

  wrap.querySelector('#plotEditorClose').onclick = () => wrap.classList.remove('open');
  wrap.addEventListener('click', (e) => {
    if (e.target === wrap) wrap.classList.remove('open');
  });
}

function bindPlotEditor(plot, onChange) {
  ensurePlotEditorModal();
  const modal = document.getElementById('plotEditorModal');
  const title = modal.querySelector('#plotEditorTitle');
  const cls = modal.querySelector('#plotEditorClass');
  const slope = modal.querySelector('#plotEditorSlope');
  const dist = modal.querySelector('#plotEditorDistance');
  const bal = modal.querySelector('#plotEditorBal');

  title.textContent = `Edit Plot ${plot.number}`;
  cls.value = plot.feature.properties.classification || 'Class A Forest';
  slope.value = plot.feature.properties.slope || 'Upslope/0 Degrees';
  dist.value = Number.isFinite(plot.feature.properties.distanceM) ? plot.feature.properties.distanceM : '';

  const sync = () => {
    const nextDistance = Number(dist.value);
    const nextBal = calculateBalForPlot(cls.value, slope.value, nextDistance);
    bal.textContent = nextBal;
    onChange({
      classification: cls.value,
      slope: slope.value,
      distanceM: Number.isFinite(nextDistance) ? nextDistance : null,
      balRating: nextBal
    });
  };

  cls.onchange = sync;
  slope.onchange = sync;
  dist.oninput = sync;
  sync();
  modal.classList.add('open');
}

function renderPlotLabelHTML(plotNum, classification, slope, balRating, scale = 1) {
  const slopeClass = String(slope || '').toLowerCase().includes('up') ? 'upslope' : 'downslope';
  const slopeLine = slope ? `<div class="plot-label-slope ${slopeClass}">${slope}</div>` : '';
  return `
    <div class="plot-label-box" data-plot="${plotNum}" title="Drag to move. Double-click to edit." style="--plot-label-scale:${scale};">
      <div class="plot-label-number">Plot ${plotNum}</div>
      <div class="plot-label-class">${classification || 'Class A Forest'}</div>
      ${slopeLine}
      <div class="plot-label-bal">${balRating || 'BAL-LOW'}</div>
    </div>`;
}

let plotLabelPxToMetersCache = { zoom: null, value: null };
let plotLabelPins = new Map();
let plotLabelRelayouting = false;

function createPlotLabels(vegGeoJSON, lotCenterLatLng, circle150mBounds, options = {}) {
  if (!options.keepPins) plotLabelPins.clear();
  if (window.__plotLabelZoomHandler) map.off('zoomend', window.__plotLabelZoomHandler);
  if (window.__plotLabelMoveHandler) map.off('moveend', window.__plotLabelMoveHandler);
  window.__plotLabelZoomHandler = null;
  window.__plotLabelMoveHandler = null;
  groups.plotLabels.clearLayers();

  if (!vegGeoJSON?.features?.length || !lotCenterLatLng) {
    log('⚠️ Plot labels: missing vegetation or lot center');
    return;
  }

  const features = vegGeoJSON.features;
  const lotCenter = [lotCenterLatLng.lng, lotCenterLatLng.lat];
  const lotCenterPoint = turf.point(lotCenter);

  let circleLineString = null;
  try {
    const geom = circle150mBounds?.geometry;
    const ring = geom?.type === 'Polygon'
      ? geom.coordinates?.[0]
      : (geom?.type === 'MultiPolygon' ? geom.coordinates?.[0]?.[0] : null);
    if (Array.isArray(ring) && ring.length >= 4) {
      circleLineString = turf.lineString(ring.map((c) => [c[0], c[1]]));
    }
  } catch (e) {
    log(`⚠️ 150 m circle line for labels failed: ${e.message}`);
  }

  const baseLabelIconSize = [124, 58];
  const referenceZoom = map.getZoom();
  const getLabelScale = () => {
    const zoomDelta = map.getZoom() - referenceZoom;
    return Math.max(0.65, Math.min(1.2, 1 - (zoomDelta * 0.08)));
  };
  const getLabelMetrics = () => {
    const scale = getLabelScale();
    const width = baseLabelIconSize[0] * scale;
    const height = baseLabelIconSize[1] * scale;
    const halfW = width / 2;
    const halfH = height / 2;
    return {
      scale,
      iconSize: [width, height],
      halfW,
      halfH,
      halfDiagPx: Math.sqrt((halfW * halfW) + (halfH * halfH))
    };
  };

  const pxToMeters = (px) => {
    const zoom = map.getZoom();
    if (plotLabelPxToMetersCache.zoom !== zoom || !Number.isFinite(plotLabelPxToMetersCache.value)) {
      const c = map.getSize();
      const a = map.containerPointToLatLng([c.x / 2, c.y / 2]);
      const b = map.containerPointToLatLng([c.x / 2 + 1, c.y / 2]);
      plotLabelPxToMetersCache = {
        zoom,
        value: map.distance(a, b)
      };
    }
    return px * plotLabelPxToMetersCache.value;
  };

  function coordsFromLineLike(lineLike) {
    const g = lineLike?.geometry;
    if (!g) return [];
    if (g.type === 'LineString') return g.coordinates || [];
    if (g.type === 'MultiLineString') return (g.coordinates || []).flat();
    return [];
  }

  const plots = [];
  for (let i = 0; i < features.length; i++) {
    const feature = features[i];
    if (!feature?.geometry) continue;

    try {
      const centroid = turf.centroid(feature);
      const centroidCoords = centroid.geometry.coordinates;
      const distanceKm = turf.distance(lotCenterPoint, centroid, { units: 'kilometers' });
      const distanceM = distanceKm * 1000;
      const isUpslope = centroidCoords[1] > lotCenter[1];

      const boundaryLine = turf.polygonToLine(feature);
      const boundaryCoords = coordsFromLineLike(boundaryLine);

      // Anchor direction based on shortest plot-edge to 150m-circle distance.
      let best = null;
      for (const c of boundaryCoords) {
        if (!Array.isArray(c) || c.length < 2 || !circleLineString) continue;
        const edgePt = turf.point([c[0], c[1]]);
        const nearestOnCircle = turf.nearestPointOnLine(circleLineString, edgePt, { units: 'meters' });
        const d = Number(nearestOnCircle?.properties?.dist);
        if (!Number.isFinite(d)) continue;
        if (!best || d < best.dist) {
          best = {
            dist: d,
            edgeCoords: [c[0], c[1]],
            circleCoords: nearestOnCircle.geometry.coordinates
          };
        }
      }

      const anchorCoords = best?.edgeCoords || centroidCoords;
      const anchorLatLng = L.latLng(anchorCoords[1], anchorCoords[0]);
      const angle = Math.atan2(anchorCoords[1] - lotCenter[1], anchorCoords[0] - lotCenter[0]);

      plots.push({
        number: i + 1,
        centroidLatLng: L.latLng(centroidCoords[1], centroidCoords[0]),
        boundaryLine,
        isUpslope,
        distanceM,
        anchorLatLng,
        angle,
        feature
      });
    } catch (e) {
      log(`⚠️ Failed to process plot ${i + 1}: ${e.message}`);
    }
  }

  if (!plots.length) {
    log('⚠️ No valid plots to label');
    return;
  }

  const labelNodes = plots.map(plot => ({ plot, latLng: null, outside: true }));

  const toContainerRect = (latLng) => {
    const { halfW, halfH } = getLabelMetrics();
    const p = map.latLngToContainerPoint(latLng);
    return {
      left: p.x - halfW,
      right: p.x + halfW,
      top: p.y - halfH,
      bottom: p.y + halfH,
      center: p
    };
  };

  const rectsOverlapPx = (a, b, pad = 10) => (
    a.left < b.right + pad &&
    a.right > b.left - pad &&
    a.top < b.bottom + pad &&
    a.bottom > b.top - pad
  );

  const segmentsCross = (a, b, c, d) => {
    const side = (p, q, r) => (q.x - p.x) * (r.y - p.y) - (q.y - p.y) * (r.x - p.x);
    const d1 = side(a, b, c);
    const d2 = side(a, b, d);
    const d3 = side(c, d, a);
    const d4 = side(c, d, b);
    return ((d1 > 0 && d2 < 0) || (d1 < 0 && d2 > 0)) && ((d3 > 0 && d4 < 0) || (d3 < 0 && d4 > 0));
  };

  const pointInRect = (p, rect, pad = 0) => (
    p.x >= rect.left - pad && p.x <= rect.right + pad &&
    p.y >= rect.top - pad && p.y <= rect.bottom + pad
  );

  const segmentHitsRect = (a, b, rect, pad = 4) => {
    const r = {
      left: rect.left - pad,
      right: rect.right + pad,
      top: rect.top - pad,
      bottom: rect.bottom + pad
    };
    if (pointInRect(a, r) || pointInRect(b, r)) return true;
    const edges = [
      [{ x: r.left, y: r.top }, { x: r.right, y: r.top }],
      [{ x: r.right, y: r.top }, { x: r.right, y: r.bottom }],
      [{ x: r.right, y: r.bottom }, { x: r.left, y: r.bottom }],
      [{ x: r.left, y: r.bottom }, { x: r.left, y: r.top }]
    ];
    return edges.some(([c, d]) => segmentsCross(a, b, c, d));
  };

  const flattenLatLngs = (latLngs) => {
    if (!Array.isArray(latLngs)) return [];
    const out = [];
    const walk = (arr) => {
      for (const item of arr) {
        if (!item) continue;
        if (Array.isArray(item)) walk(item);
        else if (typeof item.lat === 'number' && typeof item.lng === 'number') out.push(item);
      }
    };
    walk(latLngs);
    return out;
  };

  const measurePoints = [];
  const measureSegs = [];
  const collectGroup = (grp) => {
    if (!grp || typeof grp.eachLayer !== 'function') return;
    const walk = (layer) => {
      if (!layer) return;
      if (typeof layer.getLatLng === 'function') {
        const ll = layer.getLatLng();
        if (ll) measurePoints.push(map.latLngToContainerPoint(ll));
      }
      if (typeof layer.getLatLngs === 'function') {
        const pts = flattenLatLngs(layer.getLatLngs()).map((ll) => map.latLngToContainerPoint(ll));
        for (let i = 1; i < pts.length; i++) measureSegs.push([pts[i - 1], pts[i]]);
      }
      if (typeof layer.eachLayer === 'function') layer.eachLayer(walk);
    };
    grp.eachLayer(walk);
  };
  collectGroup(groups.measurements);
  collectGroup(groups.parrows);
  collectGroup(groups.photos);

  const captionPoints = [];
  if (groups.lot && typeof groups.lot.eachLayer === 'function') {
    const walkLot = (layer) => {
      if (!layer) return;
      const cls = String(layer.options?.icon?.options?.className || '');
      if (cls.includes('bal-ring-label') && typeof layer.getLatLng === 'function') {
        const ll = layer.getLatLng();
        if (ll) captionPoints.push(map.latLngToContainerPoint(ll));
      }
      if (typeof layer.eachLayer === 'function') layer.eachLayer(walkLot);
    };
    groups.lot.eachLayer(walkLot);
  }

  const onScreen = (rect) => {
    const size = map.getSize();
    const m = 4;
    return rect.left >= m && rect.top >= m && rect.right <= size.x - m && rect.bottom <= size.y - m;
  };

  const pointInside = (latLng, feature) => {
    if (!feature?.geometry || !latLng) return false;
    try { return turf.booleanPointInPolygon(turf.point([latLng.lng, latLng.lat]), feature); }
    catch { return false; }
  };

  const rectFeature = (rect) => {
    try {
      const corners = [
        [rect.left, rect.top],
        [rect.right, rect.top],
        [rect.right, rect.bottom],
        [rect.left, rect.bottom]
      ].map(([x, y]) => {
        const ll = map.containerPointToLatLng([x, y]);
        return [ll.lng, ll.lat];
      });
      corners.push(corners[0]);
      return turf.polygon([corners]);
    } catch { return null; }
  };

  const coversFeature = (rect, feature) => {
    if (!feature?.geometry) return false;
    const samples = [
      [rect.center.x, rect.center.y],
      [rect.left, rect.top],
      [rect.right, rect.top],
      [rect.right, rect.bottom],
      [rect.left, rect.bottom]
    ];
    for (const [x, y] of samples) {
      if (pointInside(map.containerPointToLatLng([x, y]), feature)) return true;
    }
    if (feature === mainLotFeature) {
      const poly = rectFeature(rect);
      if (!poly) return false;
      try { return turf.booleanIntersects(poly, feature); } catch { return false; }
    }
    return false;
  };

  const roadFeatures = (typeof collectRoadParcelFeatures === 'function') ? collectRoadParcelFeatures() : [];

  const ringPointAtBearing = (bearingDeg) => {
    try {
      const far = turf.destination(lotCenterPoint, 0.5, bearingDeg, { units: 'kilometers' });
      const ray = turf.lineString([lotCenter, far.geometry.coordinates]);
      const boundary = circleLineString || (circle150mBounds ? turf.polygonToLine(circle150mBounds) : null);
      if (!boundary) return null;
      const hits = turf.lineIntersect(ray, boundary);
      let best = null;
      let bestD = Infinity;
      for (const f of hits?.features || []) {
        const c = f.geometry?.coordinates;
        if (!c) continue;
        const ll = L.latLng(c[1], c[0]);
        const d = map.distance(lotCenterLatLng, ll);
        if (d < bestD) { bestD = d; best = ll; }
      }
      return best;
    } catch { return null; }
  };

  const offsetAlongRay = (ringLatLng, signedPx) => {
    const c = map.latLngToContainerPoint(lotCenterLatLng);
    const p = map.latLngToContainerPoint(ringLatLng);
    const dx = p.x - c.x;
    const dy = p.y - c.y;
    const len = Math.hypot(dx, dy) || 1;
    const ux = dx / len;
    const uy = dy / len;
    const { halfW, halfH } = getLabelMetrics();
    const radialHalf = Math.abs(ux) * halfW + Math.abs(uy) * halfH;
    const dist = signedPx >= 0
      ? len + radialHalf + signedPx
      : Math.max(28, len - radialHalf + signedPx);
    return map.containerPointToLatLng(L.point(c.x + ux * dist, c.y + uy * dist));
  };

  const leaderCrossesLot = (fromLL, toLL) => {
    if (!mainLotFeature?.geometry) return false;
    try {
      const line = turf.lineString([[fromLL.lng, fromLL.lat], [toLL.lng, toLL.lat]]);
      const hits = turf.lineIntersect(line, mainLotFeature);
      const anchor = turf.point([toLL.lng, toLL.lat]);
      for (const f of hits?.features || []) {
        if (turf.distance(anchor, f, { units: 'meters' }) > 4) return true;
      }
      return false;
    } catch { return false; }
  };

  const placed = [];

  const seatOk = (latLng, anchorLatLng, mode) => {
    const rect = toContainerRect(latLng);
    if (mode !== 'force' && !onScreen(rect)) return null;
    for (const other of placed) {
      if (rectsOverlapPx(rect, other.rect, 10)) return null;
    }
    for (const p of captionPoints) {
      if (pointInRect(p, rect, 8)) return null;
    }
    for (const p of measurePoints) {
      if (pointInRect(p, rect, 6)) return null;
    }
    for (const [a, b] of measureSegs) {
      if (segmentHitsRect(a, b, rect, 3)) return null;
    }
    const inCircle = circle150mBounds ? pointInside(latLng, circle150mBounds) : false;
    if (mode === 'outside' && inCircle) return null;
    if (mode === 'inside' && !inCircle) return null;
    if (mode !== 'force' && coversFeature(rect, mainLotFeature)) return null;
    if (mode !== 'force') {
      for (const plot of plots) {
        if (coversFeature(rect, plot.feature)) return null;
      }
    }
    if (mode === 'inside') {
      for (const road of roadFeatures) {
        if (pointInside(latLng, road)) return null;
      }
    }
    const a = map.latLngToContainerPoint(latLng);
    const b = map.latLngToContainerPoint(anchorLatLng);
    if (mode !== 'force' && leaderCrossesLot(latLng, anchorLatLng)) return null;
    if (mode !== 'force') {
      for (const other of placed) {
        if (segmentsCross(a, b, other.a, other.b)) return null;
        if (segmentHitsRect(a, b, other.rect, 2)) return null;
      }
    }
    return { rect, a, b };
  };

  const findSeat = (plot) => {
    const pin = plotLabelPins.get(plot.number);
    if (pin) {
      const latLng = L.latLng(pin.lat, pin.lng);
      const rect = toContainerRect(latLng);
      return {
        latLng,
        rect,
        a: map.latLngToContainerPoint(latLng),
        b: map.latLngToContainerPoint(plot.anchorLatLng),
        outside: circle150mBounds ? !pointInside(latLng, circle150mBounds) : true
      };
    }

    const home = ((plot.angle * 180 / Math.PI) + 360) % 360;
    const sample = ringPointAtBearing(home);
    const centerPt = map.latLngToContainerPoint(lotCenterLatLng);
    const ringPx = sample
      ? Math.hypot(map.latLngToContainerPoint(sample).x - centerPt.x, map.latLngToContainerPoint(sample).y - centerPt.y)
      : 220;
    const { halfW } = getLabelMetrics();
    const stepDeg = Math.min(16, Math.max(8, ((halfW * 2 + 20) / Math.max(120, ringPx)) * (180 / Math.PI)));
    const maxK = Math.ceil(170 / stepDeg);

    const search = (mode, gaps) => {
      for (const gap of gaps) {
        for (let k = 0; k <= maxK; k++) {
          const signs = k === 0 ? [0] : [1, -1];
          for (const sign of signs) {
            const bearing = (home + sign * k * stepDeg + 360) % 360;
            const ringPt = ringPointAtBearing(bearing);
            if (!ringPt) continue;
            const latLng = offsetAlongRay(ringPt, mode === 'outside' ? gap : -gap);
            const seat = seatOk(latLng, plot.anchorLatLng, mode);
            if (!seat) continue;
            return { latLng, rect: seat.rect, a: seat.a, b: seat.b, outside: mode === 'outside' };
          }
        }
      }
      return null;
    };

    const outside = search('outside', [16, 42, 76]);
    if (outside) return outside;
    const inside = search('inside', [20, 48, 90, 140]);
    if (inside) return inside;

    const ringPt = ringPointAtBearing(home);
    const latLng = ringPt ? offsetAlongRay(ringPt, 16) : plot.anchorLatLng;
    const rect = toContainerRect(latLng);
    return {
      latLng,
      rect,
      a: map.latLngToContainerPoint(latLng),
      b: map.latLngToContainerPoint(plot.anchorLatLng),
      outside: true
    };
  };

  const pinnedNodes = [];
  const freeNodes = [];
  for (const node of labelNodes) {
    if (plotLabelPins.has(node.plot.number)) pinnedNodes.push(node);
    else freeNodes.push(node);
  }
  freeNodes.sort((a, b) => a.plot.angle - b.plot.angle);
  for (const node of pinnedNodes.concat(freeNodes)) {
    const seat = findSeat(node.plot);
    node.latLng = seat.latLng;
    node.outside = seat.outside;
    placed.push(seat);
  }

  const getLabelEdgeAnchor = (labelMarker, targetLatLng) => {
    const currentIconSize = labelMarker?.options?.icon?.options?.iconSize || baseLabelIconSize;
    const halfW = currentIconSize[0] / 2;
    const halfH = currentIconSize[1] / 2;
    const centerPt = map.latLngToContainerPoint(labelMarker.getLatLng());
    const targetPt = map.latLngToContainerPoint(targetLatLng);
    const dx = targetPt.x - centerPt.x;
    const dy = targetPt.y - centerPt.y;
    const len = Math.sqrt(dx * dx + dy * dy);
    if (len < 1) return labelMarker.getLatLng();
    const scale = 1 / Math.max(Math.abs(dx) / halfW, Math.abs(dy) / halfH);
    const edgePt = L.point(centerPt.x + dx * scale, centerPt.y + dy * scale);
    return map.containerPointToLatLng(edgePt);
  };

  const bindings = [];

  for (const n of labelNodes) {
    const plot = n.plot;
    const labelLatLng = n.latLng;

    let classification, slope;
    if (plot.distanceM > 100) {
      classification = 'Exclusion 2.2.3.2 A';
      slope = null;
    } else {
      classification = 'Class A Forest';
      slope = plot.isUpslope ? 'Upslope/0 Degrees' : 'Downslope/5 Degrees';
    }

    const balRating = calculateBalForPlot(classification, slope || 'Upslope/0 Degrees', Math.round(plot.distanceM));

    plot.feature.properties = {
      ...plot.feature.properties,
      plotNumber: plot.number,
      classification,
      slope,
      distanceM: Math.round(plot.distanceM),
      balRating
    };

    const createLabelIcon = (classificationValue, slopeValue, balRatingValue, scaleValue) => {
      const { iconSize, halfW, halfH } = getLabelMetrics();
      return L.divIcon({
        className: 'plot-label-marker',
        html: renderPlotLabelHTML(plot.number, classificationValue, slopeValue, balRatingValue, scaleValue),
        iconSize,
        iconAnchor: [halfW, halfH]
      });
    };

    const labelMarker = L.marker(labelLatLng, {
      icon: createLabelIcon(classification, slope, balRating, getLabelScale()),
      interactive: true,
      draggable: true,
      autoPan: true
    });

    const line = L.polyline([labelLatLng, plot.anchorLatLng], {
      color: '#ffffff',
      weight: 2.1,
      opacity: 0.78,
      dashArray: '3,6',
      className: 'plot-label-line',
      interactive: false
    }).addTo(groups.plotLabels);

    let lastScale = null;
    const refreshLabelPresentation = (force = false) => {
      const nextScale = getLabelScale();
      if (!force && Number.isFinite(lastScale) && Math.abs(lastScale - nextScale) < 0.01) return;
      const props = plot.feature.properties || {};
      labelMarker.setIcon(createLabelIcon(
        props.classification || classification,
        props.slope ?? slope,
        props.balRating || balRating,
        nextScale
      ));
      lastScale = nextScale;
    };

    const updateConnector = () => {
      refreshLabelPresentation();
      const target = plot.anchorLatLng || plot.centroidLatLng;
      const fromEdge = getLabelEdgeAnchor(labelMarker, target);
      line.setLatLngs([fromEdge, target]);
    };

    labelMarker.on('drag', updateConnector);
    labelMarker.on('dragend', () => {
      const ll = labelMarker.getLatLng();
      plotLabelPins.set(plot.number, { lat: ll.lat, lng: ll.lng });
      updateConnector();
    });
    labelMarker.on('dblclick', (e) => {
      L.DomEvent.stopPropagation(e);
      if (!plotLabelMoveOn) return;
      bindPlotEditor(plot, (changes) => {
        plot.feature.properties = { ...plot.feature.properties, ...changes };
        refreshLabelPresentation(true);
        updateConnector();
      });
    });

    labelMarker.addTo(groups.plotLabels);
    if (!plotLabelMoveOn && labelMarker.dragging) labelMarker.dragging.disable();
    applyPlotLabelPointer(labelMarker);
    updateConnector();
    bindings.push({ updateConnector });
  }

  window.__plotLabelMoveHandler = () => {
    for (const b of bindings) b.updateConnector();
  };
  window.__plotLabelZoomHandler = () => {
    if (plotLabelRelayouting) return;
    plotLabelRelayouting = true;
    setTimeout(() => {
      try {
        createPlotLabels(vegGeoJSON, lotCenterLatLng, circle150mBounds, { keepPins: true });
      } finally {
        plotLabelRelayouting = false;
      }
    }, 40);
  };
  map.on('moveend', window.__plotLabelMoveHandler);
  map.on('zoomend', window.__plotLabelZoomHandler);

  const outsideCount = labelNodes.filter((n) => n.outside).length;
  const insideCount = labelNodes.length - outsideCount;
  const excludedCount = labelNodes.filter(lp => lp.plot.distanceM > 100).length;
  const normalCount = labelNodes.length - excludedCount;
  log(`🏷️ Created ${plots.length} plot labels (${normalCount} Class A Forest, ${excludedCount} Exclusion 2.2.3.2 A, ${outsideCount} outside the circle${insideCount ? `, ${insideCount} inside` : ''}).`);
}

let plotLabelMoveOn = false;

function applyPlotLabelPointer(marker) {
  const el = marker?.getElement?.();
  if (!el) return;
  el.style.pointerEvents = plotLabelMoveOn ? 'auto' : 'none';
}

function setPlotLabelMoveMode(on) {
  plotLabelMoveOn = typeof on === 'boolean' ? on : !plotLabelMoveOn;
  document.body.classList.toggle('label-move', plotLabelMoveOn);
  document.querySelector('[data-tool="labels"]')?.classList.toggle('is-on', plotLabelMoveOn);
  if (plotLabelMoveOn && typeof setVegEditMode === 'function') setVegEditMode('off');
  if (groups?.plotLabels) {
    groups.plotLabels.eachLayer((layer) => {
      if (!(layer instanceof L.Marker) || !layer.dragging) return;
      if (plotLabelMoveOn) layer.dragging.enable();
      else layer.dragging.disable();
      applyPlotLabelPointer(layer);
    });
  }
  if (plotLabelMoveOn) log('✋ Drag a plot label. Where you drop it is where it stays.');
}

// Initialize contour layer on page load - wait for audit click

// ============================================================================
// GEOMETRY HELPERS
// ============================================================================
function cloneGeo(obj) {
  return JSON.parse(JSON.stringify(obj));
}

function unionPolygons(features) {
  let u = null;
  for (const f of features) {
    try { u = u ? turf.union(u, f) : f; } catch {}
  }
  return u;
}

function explodeToFeatures(obj) {
  if (!obj) return [];
  if (obj.type === 'FeatureCollection') return (obj.features || []).filter(f => f?.geometry);
  if (obj.type === 'Feature') {
    const t = obj.geometry?.type;
    if (t === 'Polygon') return [obj];
    if (t === 'MultiPolygon') {
      return obj.geometry.coordinates.map(coords => turf.polygon(coords, obj.properties || {}));
    }
    return [obj];
  }
  return [];
}

function filterByMinPolygonArea(fc, minAreaM2) {
  const feats = explodeToFeatures(fc);
  const out = [];
  for (const f of feats) {
    if (!f?.geometry) continue;
    try {
      const a = turf.area(f);
      if (a >= minAreaM2) out.push(f);
    } catch {}
  }
  log(`📏 Veg area filter: kept ${out.length}/${feats.length} (min ${Math.round(minAreaM2).toLocaleString()} m²).`);
  return turf.featureCollection(out);
}

function mergeNearbyVegetation(fc, mergeMeters = 1.5) {
  const feats = explodeToFeatures(fc);
  if (feats.length <= 1 || mergeMeters <= 0) return turf.featureCollection(feats);

  const buffed = [];
  for (const f of feats) {
    try {
      const b = turf.buffer(f, mergeMeters, { units: 'meters' });
      if (b?.geometry) buffed.push(b);
    } catch {}
  }
  if (!buffed.length) return turf.featureCollection(feats);

  let merged = null;
  for (const f of buffed) {
    try { merged = merged ? turf.union(merged, f) : f; } catch {}
  }
  if (!merged?.geometry) return turf.featureCollection(feats);

  let shrunken = null;
  try { shrunken = turf.buffer(merged, -mergeMeters, { units: 'meters' }); }
  catch { shrunken = merged; }

  // The shrink used to pull the outline inside the red and delete thin canopy.
  // Union the original patches back so every traced red area stays inside a plot.
  let combined = (shrunken && shrunken.geometry) ? shrunken : null;
  for (const f of feats) {
    try { combined = combined ? turf.union(combined, f) : f; } catch {}
  }

  const outFeats = explodeToFeatures(combined || turf.featureCollection(feats));
  log(`🧩 Merge nearby: ${feats.length} → ${outFeats.length} (dist ${mergeMeters} m).`);
  return turf.featureCollection(outFeats);
}

function collectRoadParcelFeatures() {
  const feats = [];
  groups.roads.eachLayer(layer => {
    if (!(layer instanceof L.Polygon)) return;
    try {
      const gj = layer.toGeoJSON();
      const t = gj?.geometry?.type;
      if (t === 'Polygon' || t === 'MultiPolygon') feats.push(gj);
    } catch {}
  });
  return feats;
}

function subtractCutter(feature, cutter) {
  const run = (subject) => {
    const diff = turf.difference(cloneGeo(subject), cloneGeo(cutter));
    if (!diff?.geometry) return [];
    return explodeToFeatures(diff).filter((part) => {
      const t = part?.geometry?.type;
      return t === 'Polygon' || t === 'MultiPolygon';
    });
  };
  try {
    return run(feature);
  } catch {
    try {
      const cleaned = turf.buffer(cloneGeo(feature), 0, { units: 'meters' });
      if (cleaned?.geometry) return run(cleaned);
    } catch {}
    return null;
  }
}

function cutRoadsOutOfVegetation(vegFC) {
  const roadFeats = collectRoadParcelFeatures();
  if (!roadFeats.length) {
    log('ℹ️ No road parcel polygons found to subtract (skipping road cut).');
    return vegFC;
  }
  const roadsU = unionPolygons(roadFeats.map((f) => cloneGeo(f)));
  if (!roadsU?.geometry) {
    log('⚠️ Road union failed; returning vegetation polygons unchanged.');
    return vegFC;
  }
  const roadCutter = cloneGeo(roadsU);

  const inFeats = explodeToFeatures(vegFC);
  const out = [];
  let dropCount = 0;
  let failed = 0;

  for (const vf of inFeats) {
    if (!vf?.geometry) continue;
    const parts = subtractCutter(vf, roadCutter);
    if (parts === null) {
      failed++;
      out.push(cloneGeo(vf));
      continue;
    }
    if (!parts.length) dropCount++;
    else out.push(...parts);
  }

  log(`✂️ Road cut: kept ${out.length}/${inFeats.length} (fully on a road: ${dropCount}${failed ? `, unchanged after error: ${failed}` : ''}).`);
  return turf.featureCollection(out);
}

function collectSmallLotFeatures(minLotAreaM2) {
  const feats = [];
  if (mainLotFeature?.geometry) {
    try { if (turf.area(mainLotFeature) < minLotAreaM2) feats.push(mainLotFeature); } catch {}
  }
  for (const f of (neighborFeatures || [])) {
    if (!f?.geometry) continue;
    try { if (turf.area(f) < minLotAreaM2) feats.push(f); } catch {}
  }
  return feats;
}

function cutSmallLotsOutOfVegetation(vegFC, minLotAreaM2) {
  const smallLots = collectSmallLotFeatures(minLotAreaM2);
  if (!smallLots.length) {
    log(`ℹ️ Lot filter: no lots under ${Math.round(minLotAreaM2).toLocaleString()} m² found (skipping lot cut).`);
    return vegFC;
  }
  const smallLotsU = unionPolygons(smallLots);
  if (!smallLotsU) {
    log('⚠️ Small-lot union failed; returning vegetation polygons unchanged.');
    return vegFC;
  }

  const inFeats = explodeToFeatures(vegFC);
  const out = [];
  let dropCount = 0;

  for (const vf of inFeats) {
    try {
      const diff = turf.difference(vf, smallLotsU);
      if (diff && diff.geometry) out.push(...explodeToFeatures(diff));
      else dropCount++;
    } catch {
      out.push(vf);
    }
  }

  log(`🧹 Lot filter (<${Math.round(minLotAreaM2).toLocaleString()} m²): kept ${out.length}/${inFeats.length} (fully removed: ${dropCount}).`);
  return turf.featureCollection(out);
}

// ============================================================================
// SPECTRAL EXCLUSIONS UPDATE
// ============================================================================
function computeExcludePolygonList() {
  const list = [];

  const roadFeats = collectRoadParcelFeatures();
  for (const f of roadFeats) if (f?.geometry) list.push(f);

  const minLotAreaM2 = getMinLotAreaM2();
  const smallLots = collectSmallLotFeatures(minLotAreaM2);
  for (const f of smallLots) if (f?.geometry) list.push(f);

  for (const f of manualExcludedFeatures.values()) if (f?.geometry) list.push(f);

  return list;
}

function updateSpectralExclusionsAndRedraw() {
  if (!vegLayer) {
    log('⚠️ Spectral update skipped - no vegLayer yet');
    return;
  }

  const exList = computeExcludePolygonList();
  vegLayer.options.excludePolygons = exList.length ? exList : null;
  
  // Force a complete redraw by removing all tiles first
  if (vegLayer._tiles) {
    for (const key in vegLayer._tiles) {
      const tile = vegLayer._tiles[key];
      if (tile.el && tile.el.parentNode) {
        tile.el.parentNode.removeChild(tile.el);
      }
    }
    vegLayer._tiles = {};
  }
  
  vegLayer.redraw();
  if (typeof scheduleAutoTrace === 'function') scheduleAutoTrace();

  if (exList.length) {
    const roadCount = collectRoadParcelFeatures().length;
    const minLot = Math.round(getMinLotAreaM2()).toLocaleString();
    log(`🧯 Spectral exclusions: ${exList.length} polys (${roadCount} roads, lots < ${minLot} m²)`);
  } else {
    log(`🧯 Spectral exclusions cleared.`);
  }
}

// ============================================================================
// LOT INTERACTION (HOVER + CLICK)
// ============================================================================
const NEIGHBOR_STYLE_BASE  = { color: '#93c5fd', weight: 1, fillOpacity: 0.05, dashArray: '3,3' };
const NEIGHBOR_STYLE_HOVER = { color: '#00e6ff', weight: 3, fillOpacity: 0.10, dashArray: '' };
const MAIN_LOT_STYLE_BASE  = { color: '#00e6ff', weight: 4, fillOpacity: 0.10, dashArray: null };
const MAIN_LOT_STYLE_HOVER = { color: '#38bdf8', weight: 5, fillOpacity: 0.15, dashArray: null };

function attachLotHoverEvents(feature, layer, isMain=false) {
  const baseStyle  = isMain ? MAIN_LOT_STYLE_BASE : NEIGHBOR_STYLE_BASE;
  const hoverStyle = isMain ? MAIN_LOT_STYLE_HOVER : NEIGHBOR_STYLE_HOVER;

  layer.on('mousemove', (ev) => {
    try { layer.setStyle(hoverStyle); } catch {}

    let areaStr = '—';
    try { areaStr = fmtArea(turf.area(feature)); } catch {}

    const title = (isMain ? 'Main lot' : 'Lot') + ` size: ${areaStr}`;
    const props = feature?.properties || {};
    const sub = buildLotPropsSummary(props) || (isMain ? 'Main lot polygon' : 'Neighbor polygon');

    const mRect = map.getContainer().getBoundingClientRect();
    showHover(
      ev.originalEvent.clientX - mRect.left,
      ev.originalEvent.clientY - mRect.top,
      title,
      sub,
      manualExcluded.has(keyForFeature(feature, isMain)) ? 'NO RED (click again to load)' : ''
    );
  });

  layer.on('mouseout', () => {
    try { layer.setStyle(baseStyle); } catch {}
    hideHover();
  });

  layer.on('click', (ev) => {
    if (ev?.originalEvent) {
      ev.originalEvent.preventDefault?.();
      ev.originalEvent.stopPropagation?.();
    }

    const k = keyForFeature(feature, isMain);

    if (manualExcluded.has(k)) {
      try {
        // NOTE: centroid can fall outside concave/battle-axe parcels, which can
        // cause stream_worker lot lookup to miss and return "No lot found".
        // Prefer a guaranteed on-surface point when switching audits by lot click.
        const c = turf.pointOnFeature(feature) || turf.centerOfMass(feature) || turf.centroid(feature);
        const lng = c?.geometry?.coordinates?.[0];
        const lat = c?.geometry?.coordinates?.[1];
        if (Number.isFinite(lat) && Number.isFinite(lng)) {
          setPendingLocation({ lat, lng });
          startAuditAt(lat, lng);
          log(`📦 Loaded audit at excluded lot ${k} (point-on-feature).`);
          return;
        }
      } catch (e) {}

      log(`⚠️ Could not get a valid on-lot point for ${k}; not loading audit.`);
      return;
    }

    excludeLotFeature(feature, isMain);
  });
}

// ============================================================================
// LAYER TOGGLES
// ============================================================================
document.querySelectorAll('.chk-box').forEach(chk => {
  chk.onchange = (e) => {
    const lid = e.target.getAttribute('data-layer');
    if (groups[lid]) {
      if (e.target.checked) map.addLayer(groups[lid]);
      else map.removeLayer(groups[lid]);
    }
    const state = {};
    document.querySelectorAll('.chk-box[data-layer]').forEach((box) => {
      state[box.getAttribute('data-layer')] = box.checked;
    });
    localStorage.setItem('gis_pro_layers', JSON.stringify(state));
  };
});

// ============================================================================
// SENSITIVITY SLIDER
// ============================================================================
document.getElementById('sensSlider').oninput = (e) => {
  const val = e.target.value;
  document.getElementById('sensVal').innerText = val;
  localStorage.setItem('gis_pro_veg_sensitivity', val);
  if (vegLayer) { 
    vegLayer.options.sensitivity = val; 
    vegLayer.redraw(); 
  }
};

// ============================================================================
// INPUT CHANGE LISTENERS - AUTO REDRAW
// ============================================================================
document.getElementById('minLotArea').addEventListener('input', () => {
  if (window.__minLotDebounce) clearTimeout(window.__minLotDebounce);
  window.__minLotDebounce = setTimeout(() => {
    log('🔄 MIN LOT AREA changed, updating spectral exclusions...');
    scheduleSpectralUpdate();
  }, 220);
});

document.getElementById('minVegPlotArea').addEventListener('input', () => {
  if (window.__minVegDebounce) clearTimeout(window.__minVegDebounce);
  window.__minVegDebounce = setTimeout(() => {
    if (!vegLayer) return;
    const newMinArea = getMinVegPlotAreaM2();
    vegLayer.options.minAreaM2 = newMinArea;
    log(`🔄 MIN VEG PLOT changed to ${Math.round(newMinArea)} m², redrawing...`);
    vegLayer.redraw();
  }, 220);
});

document.getElementById('mergeDistM').addEventListener('input', () => {
  if (window.__mergeDebounce) clearTimeout(window.__mergeDebounce);
  window.__mergeDebounce = setTimeout(() => {
    const mergeDist = getMergeDistM();
    log(`🔄 MERGE DIST changed to ${mergeDist} m`);
    log(`   ℹ️ Click "CALCULATE RISK BLOCKS" to apply new merge distance`);
    
    // Flash the risk blocks status to remind user
    const h = document.getElementById('h-vblocks');
    if (h) {
      h.classList.add('loading');
      setTimeout(() => h.classList.remove('loading'), 1000);
    }
  }, 220);
});
