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

    // Apply manual vegetation paint/erase strokes from the edit overlay.
    if (typeof renderVegEditLayerToCanvas === 'function') {
      const addCanvas = renderVegEditLayerToCanvas('add', cssW, cssH, dpr);
      if (addCanvas) {
        ctx.save();
        ctx.setTransform(1, 0, 0, 1, 0, 0);
        ctx.globalCompositeOperation = 'source-over';
        ctx.drawImage(addCanvas, 0, 0);
        ctx.restore();
      }

      const eraseCanvas = renderVegEditLayerToCanvas('erase', cssW, cssH, dpr);
      if (eraseCanvas) {
        ctx.save();
        ctx.setTransform(1, 0, 0, 1, 0, 0);
        ctx.globalCompositeOperation = 'destination-out';
        ctx.drawImage(eraseCanvas, 0, 0);
        ctx.restore();
      }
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
  vegGroups: L.layerGroup(),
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

function createPlotLabels(vegGeoJSON, lotCenterLatLng, circle150mBounds) {
  groups.plotLabels.clearLayers();

  if (!vegGeoJSON?.features?.length || !lotCenterLatLng) {
    log('⚠️ Plot labels: missing vegetation or lot center');
    return;
  }

  const features = vegGeoJSON.features;
  const lotCenter = [lotCenterLatLng.lng, lotCenterLatLng.lat];
  const lotCenterPoint = turf.point(lotCenter);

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
        if (!Array.isArray(c) || c.length < 2) continue;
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

      const anchorCoords = best?.circleCoords || centroidCoords;
      const angle = Math.atan2(anchorCoords[1] - lotCenter[1], anchorCoords[0] - lotCenter[0]);

      plots.push({
        number: i + 1,
        centroidLatLng: L.latLng(centroidCoords[1], centroidCoords[0]),
        boundaryLine,
        isUpslope,
        distanceM,
        anchorCoords,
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

  const labelNodes = plots.map(plot => ({ plot, latLng: null, candidates: [] }));

  const toLatLng = (angle, radiusM) => {
    const bearing = ((angle * 180 / Math.PI) + 360) % 360;
    const dest = turf.destination(lotCenterPoint, radiusM / 1000, bearing, { units: 'kilometers' });
    return L.latLng(dest.geometry.coordinates[1], dest.geometry.coordinates[0]);
  };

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

  const rectsOverlapPx = (a, b, pad = 8) => (
    a.left < b.right + pad &&
    a.right > b.left - pad &&
    a.top < b.bottom + pad &&
    a.bottom > b.top - pad
  );

  const distancePointToSegmentPx = (p, a, b) => {
    const dx = b.x - a.x;
    const dy = b.y - a.y;
    if (dx === 0 && dy === 0) return Math.hypot(p.x - a.x, p.y - a.y);
    const t = Math.max(0, Math.min(1, ((p.x - a.x) * dx + (p.y - a.y) * dy) / (dx * dx + dy * dy)));
    const projX = a.x + t * dx;
    const projY = a.y + t * dy;
    return Math.hypot(p.x - projX, p.y - projY);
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

  const obstaclePointsPx = [];
  const obstacleSegmentsPx = [];

  for (const layer of groups.photos.getLayers()) {
    if (typeof layer.getLatLng === 'function') {
      obstaclePointsPx.push(map.latLngToContainerPoint(layer.getLatLng()));
    }
  }
  for (const grp of [groups.parrows, groups.measurements]) {
    for (const layer of grp.getLayers()) {
      if (typeof layer.getLatLngs !== 'function') continue;
      const pts = flattenLatLngs(layer.getLatLngs()).map(ll => map.latLngToContainerPoint(ll));
      for (let i = 0; i < pts.length; i++) {
        obstaclePointsPx.push(pts[i]);
        if (i > 0) obstacleSegmentsPx.push([pts[i - 1], pts[i]]);
      }
    }
  }
  for (const plot of plots) {
    const coords = coordsFromLineLike(plot.boundaryLine);
    for (const c of coords) {
      if (!Array.isArray(c) || c.length < 2) continue;
      obstaclePointsPx.push(map.latLngToContainerPoint(L.latLng(c[1], c[0])));
    }
  }

  const obstaclePenalty = (rect) => {
    const center = rect.center;
    let penalty = 0;
    for (const op of obstaclePointsPx) {
      const d = Math.hypot(op.x - center.x, op.y - center.y);
      if (d < 24) penalty += (24 - d) * 4;
    }
    for (const [a, b] of obstacleSegmentsPx) {
      const d = distancePointToSegmentPx(center, a, b);
      if (d < 18) penalty += (18 - d) * 5;
    }
    return penalty;
  };

  const nearestPlotEdgeTo = (plot, latLng) => {
    try {
      const markerPoint = turf.point([latLng.lng, latLng.lat]);
      const nearest = turf.nearestPointOnLine(plot.boundaryLine, markerPoint, { units: 'meters' });
      const c = nearest?.geometry?.coordinates;
      if (Array.isArray(c) && c.length >= 2) {
        return L.latLng(c[1], c[0]);
      }
    } catch {}
    return plot.centroidLatLng;
  };

  const connectorDistanceM = (plot, labelLatLng) => {
    const target = nearestPlotEdgeTo(plot, labelLatLng);
    return map.distance(labelLatLng, target);
  };

  const segmentsCross = (a, b, c, d) => {
    const side = (p, q, r) => (q.x - p.x) * (r.y - p.y) - (q.y - p.y) * (r.x - p.x);
    const d1 = side(a, b, c);
    const d2 = side(a, b, d);
    const d3 = side(c, d, a);
    const d4 = side(c, d, b);
    return ((d1 > 0 && d2 < 0) || (d1 < 0 && d2 > 0)) && ((d3 > 0 && d4 < 0) || (d3 < 0 && d4 > 0));
  };

  const pointInPlot = (latLng, feature) => {
    try { return turf.booleanPointInPolygon(turf.point([latLng.lng, latLng.lat]), feature); }
    catch { return false; }
  };

  const parkedBeside = (plot, bearing, gapM) => {
    const origin = turf.point([plot.centroidLatLng.lng, plot.centroidLatLng.lat]);
    let dist = 6;
    while (dist < 220) {
      const step = turf.destination(origin, dist / 1000, bearing, { units: 'kilometers' });
      const ll = L.latLng(step.geometry.coordinates[1], step.geometry.coordinates[0]);
      if (!pointInPlot(ll, plot.feature)) {
        const parked = turf.destination(origin, (dist + gapM) / 1000, bearing, { units: 'kilometers' });
        return L.latLng(parked.geometry.coordinates[1], parked.geometry.coordinates[0]);
      }
      dist += 8;
    }
    return plot.centroidLatLng;
  };

  for (const node of labelNodes) {
    const outward = ((node.plot.angle * 180 / Math.PI) + 360) % 360;
    const candidates = [];
    for (let step = 0; step < 12; step++) {
      const bearing = (outward + step * 30) % 360;
      for (const gap of [8, 16, 28, 44]) {
        const latLng = parkedBeside(node.plot, bearing, gap);
        const rect = toContainerRect(latLng);
        const connM = connectorDistanceM(node.plot, latLng);
        const covered = pointInPlot(latLng, node.plot.feature) ? 8000 : 0;
        const turn = Math.abs(((bearing - outward + 540) % 360) - 180);
        candidates.push({
          latLng,
          rect,
          score: connM * 2.2 + turn * 0.35 + covered + gap * 0.25 + obstaclePenalty(rect)
        });
      }
    }
    candidates.sort((a, b) => a.score - b.score);
    node.candidates = candidates.slice(0, 18);
    node.latLng = node.candidates[0]?.latLng || node.plot.centroidLatLng;
  }

  const connectorPx = (plot, latLng) => {
    const target = nearestPlotEdgeTo(plot, latLng);
    return {
      a: map.latLngToContainerPoint(latLng),
      b: map.latLngToContainerPoint(target)
    };
  };

  const placed = [];
  labelNodes.sort((a, b) => a.plot.distanceM - b.plot.distanceM);
  for (const node of labelNodes) {
    let best = null;
    for (const c of node.candidates) {
      let score = c.score;
      const conn = connectorPx(node.plot, c.latLng);
      for (const other of placed) {
        if (rectsOverlapPx(c.rect, other.rect, 12)) score += 7000;
        if (segmentsCross(conn.a, conn.b, other.conn.a, other.conn.b)) score += 4000;
      }
      if (!best || score < best.score) best = { ...c, score, conn };
    }
    node.latLng = best?.latLng || node.latLng;
    placed.push({
      node,
      rect: best?.rect || toContainerRect(node.latLng),
      conn: best?.conn || connectorPx(node.plot, node.latLng)
    });
  }

  for (let pass = 0; pass < 4; pass++) {
    let moved = 0;
    for (const item of placed) {
      let best = null;
      for (const c of item.node.candidates) {
        let score = c.score;
        const conn = connectorPx(item.node.plot, c.latLng);
        for (const other of placed) {
          if (other === item) continue;
          if (rectsOverlapPx(c.rect, other.rect, 12)) score += 7000;
          if (segmentsCross(conn.a, conn.b, other.conn.a, other.conn.b)) score += 4000;
        }
        if (!best || score < best.score) best = { score, latLng: c.latLng, rect: c.rect, conn };
      }
      if (best && !best.latLng.equals(item.node.latLng)) moved++;
      if (best) {
        item.node.latLng = best.latLng;
        item.rect = best.rect;
        item.conn = best.conn;
      }
    }
    if (moved === 0) break;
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
      autoPan: false
    });

    const line = L.polyline([labelLatLng, plot.centroidLatLng], {
      color: '#ffffff',
      weight: 2.1,
      opacity: 0.78,
      dashArray: '3,6',
      className: 'plot-label-line'
    }).addTo(groups.plotLabels);

    const getNearestPlotEdgeLatLng = () => {
      try {
        const markerPoint = turf.point([labelMarker.getLatLng().lng, labelMarker.getLatLng().lat]);
        const nearest = turf.nearestPointOnLine(plot.boundaryLine, markerPoint, { units: 'meters' });
        const c = nearest?.geometry?.coordinates;
        if (Array.isArray(c) && c.length >= 2) return L.latLng(c[1], c[0]);
      } catch {}
      return plot.centroidLatLng;
    };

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
      const target = getNearestPlotEdgeLatLng();
      const fromEdge = getLabelEdgeAnchor(labelMarker, target);
      line.setLatLngs([fromEdge, target]);
    };

    labelMarker.on('drag', updateConnector);
    labelMarker.on('dragend', updateConnector);
    map.on('zoomend', updateConnector);
    map.on('moveend', updateConnector);

    labelMarker.on('dblclick', (e) => {
      L.DomEvent.stopPropagation(e);
      bindPlotEditor(plot, (changes) => {
        plot.feature.properties = { ...plot.feature.properties, ...changes };
        refreshLabelPresentation(true);
        updateConnector();
      });
    });

    labelMarker.addTo(groups.plotLabels);
    updateConnector();
  }

  const excludedCount = labelNodes.filter(lp => lp.plot.distanceM > 100).length;
  const normalCount = labelNodes.length - excludedCount;
  log(`🏷️ Created ${plots.length} plot labels (${normalCount} Class A Forest, ${excludedCount} Exclusion 2.2.3.2 A)`);
}

// Initialize contour layer on page load - wait for audit click

// ============================================================================
// GEOMETRY HELPERS
// ============================================================================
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

function cutRoadsOutOfVegetation(vegFC) {
  const roadFeats = collectRoadParcelFeatures();
  if (!roadFeats.length) {
    log('ℹ️ No road parcel polygons found to subtract (skipping road cut).');
    return vegFC;
  }
  const roadsU = unionPolygons(roadFeats);
  if (!roadsU) {
    log('⚠️ Road union failed; returning vegetation polygons unchanged.');
    return vegFC;
  }

  const inFeats = explodeToFeatures(vegFC);
  const out = [];
  let dropCount = 0;

  for (const vf of inFeats) {
    try {
      const diff = turf.difference(vf, roadsU);
      if (diff && diff.geometry) out.push(...explodeToFeatures(diff));
      else dropCount++;
    } catch {
      out.push(vf);
    }
  }

  log(`✂️ Road cut: kept ${out.length}/${inFeats.length} (fully removed: ${dropCount}).`);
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
    if (lid === 'vegGroups' && e.target.checked && typeof scheduleVegetationGroups === 'function') {
      scheduleVegetationGroups();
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

// ============================================================================
// VEGETATION GROUPS
// Coarse blocks are kept where the pattern matches itself. Mixed blocks are
// split. A frozen pattern then grows outward until the ground no longer
// matches. Brightness is not used. Small leftovers (a tree, a bush) are dropped.
// ============================================================================
function getSmallestGroupM2() {
  const n = Number(document.getElementById('vegGroupMin')?.value);
  return Number.isFinite(n) && n >= 40 ? n : 200;
}

function median(values) {
  if (!values.length) return 0;
  const sorted = values.slice().sort((a, b) => a - b);
  const mid = sorted.length >> 1;
  return sorted.length % 2 ? sorted[mid] : (sorted[mid - 1] + sorted[mid]) / 2;
}

function patternDist(a, b) {
  return Math.hypot((a.fine - b.fine) * 3.2, (a.coarse - b.coarse) * 3.2);
}

function blockPattern(cells, x, y, size, cols, rows) {
  const fines = [];
  const coarses = [];
  let vegCount = 0;
  let seen = 0;
  const x1 = Math.min(cols, x + size);
  const y1 = Math.min(rows, y + size);
  for (let cy = Math.max(0, y); cy < y1; cy++) {
    for (let cx = Math.max(0, x); cx < x1; cx++) {
      const cell = cells[cy * cols + cx];
      if (!cell || !cell.inside) continue;
      seen++;
      if (!cell.veg) continue;
      vegCount++;
      fines.push(cell.fine);
      coarses.push(cell.coarse);
    }
  }
  if (!vegCount) return { seen, vegCount, disagreement: 1, center: null };
  const center = { fine: median(fines), coarse: median(coarses) };
  const distances = [];
  for (let i = 0; i < fines.length; i++) {
    distances.push(patternDist(center, { fine: fines[i], coarse: coarses[i] }));
  }
  distances.sort((a, b) => a - b);
  const kept = distances.slice(0, Math.max(1, Math.ceil(distances.length * 0.85)));
  let bad = 0;
  for (const d of kept) if (d > 0.2) bad++;
  return { seen, vegCount, disagreement: bad / kept.length, center };
}

function collectPatterns(cells, cols, rows) {
  let size = 1;
  while (size < Math.max(cols, rows)) size *= 2;
  const seeds = [];

  function visit(x, y, side) {
    if (x >= cols || y >= rows) return;
    const stats = blockPattern(cells, x, y, side, cols, rows);
    if (!stats.vegCount) return;
    const uniform = stats.disagreement < 0.34;
    const mostlyVegetation = stats.vegCount >= stats.seen * 0.45;
    if (uniform && mostlyVegetation && side >= 2) {
      seeds.push({ x, y, side, center: stats.center, vegCount: stats.vegCount });
      return;
    }
    if (side <= 2) return;
    const half = side >> 1;
    visit(x, y, half);
    visit(x + half, y, half);
    visit(x, y + half, half);
    visit(x + half, y + half, half);
  }

  visit(0, 0, size);
  return seeds;
}

function mergeSeeds(seeds) {
  const parent = seeds.map((_, index) => index);
  const find = (id) => {
    while (parent[id] !== id) {
      parent[id] = parent[parent[id]];
      id = parent[id];
    }
    return id;
  };
  for (let a = 0; a < seeds.length; a++) {
    for (let b = a + 1; b < seeds.length; b++) {
      if (patternDist(seeds[a].center, seeds[b].center) <= 0.24) parent[find(b)] = find(a);
    }
  }
  return { parent, find };
}

function growPatterns(cells, cols, rows, seeds, find) {
  const labels = new Int32Array(cols * rows);
  const closeness = new Float32Array(cols * rows);
  closeness.fill(1e9);
  const queues = new Map();

  const push = (index, label, dist) => {
    if (!cells[index].veg || !cells[index].inside) return;
    if (dist >= closeness[index]) return;
    closeness[index] = dist;
    labels[index] = label;
    if (!queues.has(label)) queues.set(label, []);
    queues.get(label).push(index);
  };

  seeds.forEach((seed, index) => {
    const label = find(index) + 1;
    const x1 = Math.min(cols, seed.x + seed.side);
    const y1 = Math.min(rows, seed.y + seed.side);
    for (let cy = Math.max(0, seed.y); cy < y1; cy++) {
      for (let cx = Math.max(0, seed.x); cx < x1; cx++) {
        const id = cy * cols + cx;
        const cell = cells[id];
        if (!cell?.veg) continue;
        push(id, label, patternDist(cell, seed.center));
      }
    }
  });

  const dirs = [[1, 0], [-1, 0], [0, 1], [0, -1]];
  for (const [label, queue] of queues) {
    const center = seeds[label - 1].center;
    for (let head = 0; head < queue.length; head++) {
      const cur = queue[head];
      if (labels[cur] !== label) continue;
      const x = cur % cols;
      const y = (cur / cols) | 0;
      for (const [dx, dy] of dirs) {
        const nx = x + dx;
        const ny = y + dy;
        if (nx < 0 || ny < 0 || nx >= cols || ny >= rows) continue;
        const ni = ny * cols + nx;
        const cell = cells[ni];
        if (!cell?.veg || !cell.inside) continue;
        const dist = patternDist(cell, center);
        if (dist > 0.22) continue;
        if (dist + 0.02 < closeness[ni]) {
          closeness[ni] = dist;
          labels[ni] = label;
          queue.push(ni);
        }
      }
    }
  }

  for (let pass = 0; pass < 3; pass++) {
    for (let y = 0; y < rows; y++) {
      for (let x = 0; x < cols; x++) {
        const id = y * cols + x;
        const cell = cells[id];
        if (!cell?.veg || !cell.inside || labels[id]) continue;
        let best = 0;
        let bestDist = 0.34;
        for (const [dx, dy] of dirs) {
          const nx = x + dx;
          const ny = y + dy;
          if (nx < 0 || ny < 0 || nx >= cols || ny >= rows) continue;
          const other = labels[ny * cols + nx];
          if (!other) continue;
          const dist = patternDist(cell, seeds[other - 1].center);
          if (dist < bestDist) {
            bestDist = dist;
            best = other;
          }
        }
        if (best) labels[id] = best;
      }
    }
  }

  return labels;
}

function dropSmallGroups(labels, cols, rows, minCells) {
  const seen = new Uint8Array(labels.length);
  const dirs = [[1, 0], [-1, 0], [0, 1], [0, -1]];
  for (let i = 0; i < labels.length; i++) {
    if (!labels[i] || seen[i]) continue;
    const queue = [i];
    const cells = [];
    seen[i] = 1;
    for (let head = 0; head < queue.length; head++) {
      const cur = queue[head];
      cells.push(cur);
      const x = cur % cols;
      const y = (cur / cols) | 0;
      for (const [dx, dy] of dirs) {
        const nx = x + dx;
        const ny = y + dy;
        if (nx < 0 || ny < 0 || nx >= cols || ny >= rows) continue;
        const ni = ny * cols + nx;
        if (seen[ni] || labels[ni] !== labels[cur]) continue;
        seen[ni] = 1;
        queue.push(ni);
      }
    }
    if (cells.length >= minCells) continue;
    for (const id of cells) labels[id] = 0;
  }
}

function ringsFromMask(mask, cols, rows) {
  const on = (x, y) => x >= 0 && y >= 0 && x < cols && y < rows && mask[y * cols + x] === 1;
  const outgoing = new Map();
  const addEdge = (x1, y1, x2, y2) => {
    const key = x1 + ',' + y1;
    if (!outgoing.has(key)) outgoing.set(key, []);
    outgoing.get(key).push([x2, y2]);
  };
  for (let y = 0; y < rows; y++) {
    for (let x = 0; x < cols; x++) {
      if (!on(x, y)) continue;
      if (!on(x, y - 1)) addEdge(x, y, x + 1, y);
      if (!on(x + 1, y)) addEdge(x + 1, y, x + 1, y + 1);
      if (!on(x, y + 1)) addEdge(x + 1, y + 1, x, y + 1);
      if (!on(x - 1, y)) addEdge(x, y + 1, x, y);
    }
  }
  const used = new Set();
  const rings = [];
  for (const [key, nexts] of outgoing) {
    for (const next of nexts) {
      const [sx, sy] = key.split(',').map(Number);
      const startEdge = key + '>' + next[0] + ',' + next[1];
      if (used.has(startEdge)) continue;
      const ring = [[sx, sy]];
      let x = sx;
      let y = sy;
      let nx = next[0];
      let ny = next[1];
      let guard = 0;
      let closed = false;
      while (guard++ < cols * rows * 8) {
        const edgeKey = x + ',' + y + '>' + nx + ',' + ny;
        if (used.has(edgeKey)) break;
        used.add(edgeKey);
        ring.push([nx, ny]);
        if (nx === sx && ny === sy) {
          closed = true;
          break;
        }
        const options = outgoing.get(nx + ',' + ny) || [];
        const step = options.find((point) => !used.has(nx + ',' + ny + '>' + point[0] + ',' + point[1]));
        if (!step) break;
        x = nx;
        y = ny;
        nx = step[0];
        ny = step[1];
      }
      if (closed && ring.length >= 4) rings.push(ring);
    }
  }
  rings.sort((a, b) => b.length - a.length);
  return rings;
}

function smoothClosedRing(ring) {
  const count = ring.length - 1;
  if (count < 8) return ring;
  let current = ring.slice(0, count);
  for (let pass = 0; pass < 2; pass++) {
    const next = [];
    for (let i = 0; i < current.length; i++) {
      const prev = current[(i - 1 + current.length) % current.length];
      const point = current[i];
      const after = current[(i + 1) % current.length];
      next.push([
        (prev[0] + point[0] * 2 + after[0]) / 4,
        (prev[1] + point[1] * 2 + after[1]) / 4
      ]);
    }
    current = next;
  }
  current.push(current[0]);
  return current;
}

function loadMapTile(z, x, y) {
  const url = L.Util.template(imageryUrl, { z, x, y });
  return new Promise((resolve, reject) => {
    const img = new Image();
    img.crossOrigin = 'anonymous';
    img.onload = () => resolve(img);
    img.onerror = () => reject(new Error('tile ' + z + '/' + y + '/' + x));
    img.src = url;
  });
}

let vegGroupRun = 0;

function scheduleVegetationGroups() {
  if (window.__vegGroupTimer) clearTimeout(window.__vegGroupTimer);
  window.__vegGroupTimer = setTimeout(() => {
    rebuildVegetationGroups();
  }, 400);
}

const VEG_GROUP_FILLS = ['#d6e26a', '#1d6b3c', '#3dce7a', '#e0b84a', '#7d8f3a', '#2f6f8f', '#c47b3a', '#6aa84f'];

async function rebuildVegetationGroups() {
  try {
  if (!groups?.vegGroups || !global150m?.geometry || typeof map === 'undefined') return;
  const run = ++vegGroupRun;
  const bounds = L.geoJSON(global150m).getBounds().pad(0.02);
  let zoom = 17;
  for (let z = 18; z >= 16; z--) {
    const a = map.project(bounds.getNorthWest(), z);
    const b = map.project(bounds.getSouthEast(), z);
    if (Math.abs(b.x - a.x) < 1100 && Math.abs(b.y - a.y) < 1100) {
      zoom = z;
      break;
    }
  }

  const nw = map.project(bounds.getNorthWest(), zoom);
  const se = map.project(bounds.getSouthEast(), zoom);
  const x0 = Math.floor(nw.x / 256);
  const y0 = Math.floor(nw.y / 256);
  const x1 = Math.floor(se.x / 256);
  const y1 = Math.floor(se.y / 256);
  const originX = x0 * 256;
  const originY = y0 * 256;
  const canvas = document.createElement('canvas');
  canvas.width = (x1 - x0 + 1) * 256;
  canvas.height = (y1 - y0 + 1) * 256;
  const ctx = canvas.getContext('2d', { willReadFrequently: true });
  const jobs = [];
  for (let x = x0; x <= x1; x++) {
    for (let y = y0; y <= y1; y++) {
      jobs.push(loadMapTile(zoom, x, y).then((img) => {
        ctx.drawImage(img, (x - x0) * 256, (y - y0) * 256);
      }).catch(() => {}));
    }
  }
  await Promise.all(jobs);
  if (run !== vegGroupRun) return;

  const image = ctx.getImageData(0, 0, canvas.width, canvas.height).data;
  const lat = bounds.getCenter().lat;
  const metresPerPx = (Math.cos(lat * Math.PI / 180) * 2 * Math.PI * 6378137) / (256 * Math.pow(2, zoom));
  const cellPx = Math.max(4, Math.round(4 / metresPerPx));
  const left = Math.max(0, Math.floor(nw.x - originX));
  const top = Math.max(0, Math.floor(nw.y - originY));
  const right = Math.min(canvas.width, Math.ceil(se.x - originX));
  const bottom = Math.min(canvas.height, Math.ceil(se.y - originY));
  const cols = Math.max(1, Math.floor((right - left) / cellPx));
  const rows = Math.max(1, Math.floor((bottom - top) / cellPx));
  const cellArea = (cellPx * metresPerPx) * (cellPx * metresPerPx);
  const cells = new Array(cols * rows);

  const sampleCell = (cx, cy) => {
    const xStart = left + cx * cellPx;
    const yStart = top + cy * cellPx;
    const n = 4;
    const lum = new Array(n * n);
    let greenSum = 0;
    let rgbSum = 0;
    let count = 0;
    for (let iy = 0; iy < n; iy++) {
      for (let ix = 0; ix < n; ix++) {
        const px = Math.min(canvas.width - 1, xStart + Math.floor((ix + 0.5) * cellPx / n));
        const py = Math.min(canvas.height - 1, yStart + Math.floor((iy + 0.5) * cellPx / n));
        const i = (py * canvas.width + px) * 4;
        const r = image[i];
        const g = image[i + 1];
        const b = image[i + 2];
        lum[iy * n + ix] = 0.25 * r + 0.5 * g + 0.25 * b;
        greenSum += g;
        rgbSum += r + g + b;
        count++;
      }
    }
    let mean = 0;
    for (const value of lum) mean += value;
    mean /= lum.length;
    let variance = 0;
    for (const value of lum) variance += (value - mean) * (value - mean);
    const fine = Math.sqrt(variance / lum.length) / (mean + 12);
    const bins = [0, 0, 0, 0];
    let magnitude = 0;
    for (let iy = 0; iy < n - 1; iy++) {
      for (let ix = 0; ix < n - 1; ix++) {
        const gx = lum[iy * n + ix + 1] - lum[iy * n + ix];
        const gy = lum[(iy + 1) * n + ix] - lum[iy * n + ix];
        const mag = Math.abs(gx) + Math.abs(gy);
        if (mag < 6) continue;
        magnitude += mag;
        if (Math.abs(gx) > Math.abs(gy) * 1.6) bins[0] += mag;
        else if (Math.abs(gy) > Math.abs(gx) * 1.6) bins[1] += mag;
        else if (gx * gy > 0) bins[2] += mag;
        else bins[3] += mag;
      }
    }
    const straight = magnitude > 0 ? Math.max(...bins) / magnitude : 0;
    const px = originX + left + (cx + 0.5) * cellPx;
    const py = originY + top + (cy + 0.5) * cellPx;
    const ll = map.unproject(L.point(px, py), zoom);
    let inside = false;
    try {
      inside = turf.booleanPointInPolygon(turf.point([ll.lng, ll.lat]), global150m);
    } catch {}
    return {
      fine,
      straight,
      green: greenSum / (rgbSum + 1),
      lum: mean,
      coarse: 0,
      veg: false,
      inside
    };
  };

  for (let cy = 0; cy < rows; cy++) {
    for (let cx = 0; cx < cols; cx++) cells[cy * cols + cx] = sampleCell(cx, cy);
  }

  for (let cy = 0; cy < rows; cy++) {
    for (let cx = 0; cx < cols; cx++) {
      const cell = cells[cy * cols + cx];
      const samples = [];
      for (let dy = -1; dy <= 1; dy++) {
        for (let dx = -1; dx <= 1; dx++) {
          const nx = cx + dx;
          const ny = cy + dy;
          if (nx < 0 || ny < 0 || nx >= cols || ny >= rows) continue;
          const other = cells[ny * cols + nx];
          if (other.inside) samples.push(other.lum);
        }
      }
      const mid = median(samples);
      let variance = 0;
      for (const value of samples) {
        const ratio = value / (mid + 1);
        variance += (ratio - 1) * (ratio - 1);
      }
      cell.coarse = samples.length ? Math.sqrt(variance / samples.length) : 0;
      const built = (cell.straight > 0.72 && cell.fine < 0.09) || (cell.green < 0.31 && cell.fine < 0.07 && cell.straight > 0.45);
      const alive = cell.green >= 0.345 || cell.fine > 0.05 || cell.coarse > 0.06;
      cell.veg = cell.inside && !built && alive;
    }
  }

  const seeds = collectPatterns(cells, cols, rows);
  const { find } = mergeSeeds(seeds);
  const labels = seeds.length ? growPatterns(cells, cols, rows, seeds, find) : new Int32Array(cols * rows);
  dropSmallGroups(labels, cols, rows, Math.max(4, Math.round(getSmallestGroupM2() / cellArea)));

  const features = [];
  const seen = new Uint8Array(labels.length);
  const dirs = [[1, 0], [-1, 0], [0, 1], [0, -1]];
  const cornerLatLng = (cx, cy) => {
    const ll = map.unproject(L.point(originX + left + cx * cellPx, originY + top + cy * cellPx), zoom);
    return [ll.lng, ll.lat];
  };

  for (let i = 0; i < labels.length; i++) {
    if (!labels[i] || seen[i]) continue;
    const queue = [i];
    const member = [];
    seen[i] = 1;
    for (let head = 0; head < queue.length; head++) {
      const cur = queue[head];
      member.push(cur);
      const x = cur % cols;
      const y = (cur / cols) | 0;
      for (const [dx, dy] of dirs) {
        const nx = x + dx;
        const ny = y + dy;
        if (nx < 0 || ny < 0 || nx >= cols || ny >= rows) continue;
        const ni = ny * cols + nx;
        if (seen[ni] || labels[ni] !== labels[cur]) continue;
        seen[ni] = 1;
        queue.push(ni);
      }
    }
    const mask = new Uint8Array(labels.length);
    for (const id of member) mask[id] = 1;
    const rings = ringsFromMask(mask, cols, rows);
    if (!rings.length) continue;
    const toRing = (ring) => {
      const geographic = smoothClosedRing(ring.map(([cx, cy]) => cornerLatLng(cx, cy)));
      return geographic;
    };
    const outer = toRing(rings[0]);
    if (outer.length < 4) continue;
    const holes = rings.slice(1).filter((ring) => ring.length >= 12).map(toRing);
    let feature;
    try {
      feature = turf.polygon([outer, ...holes]);
      const simple = turf.simplify(feature, { tolerance: 0.000035, highQuality: true });
      if (simple?.geometry?.coordinates?.[0]?.length >= 4) feature = simple;
    } catch {
      continue;
    }
    feature.properties = {
      area_m2: Math.round(member.length * cellArea),
      name: 'Vegetation group'
    };
    features.push(feature);
  }

  if (run !== vegGroupRun) return;
  groups.vegGroups.clearLayers();
  features.sort((a, b) => b.properties.area_m2 - a.properties.area_m2);
  features.forEach((feature, index) => {
    L.geoJSON(feature, {
      style: {
        color: '#b42318',
        weight: 2.5,
        fillColor: VEG_GROUP_FILLS[index % VEG_GROUP_FILLS.length],
        fillOpacity: 0.22,
        interactive: true
      },
      onEachFeature: (f, layer) => {
        layer.bindTooltip(`${f.properties.name} · ${Number(f.properties.area_m2).toLocaleString()} m²`, {
          sticky: true,
          className: 'contour-tooltip'
        });
      }
    }).addTo(groups.vegGroups);
  });
  log(`🌿 Vegetation groups: ${features.length} pattern patches inside 150 m (smallest kept ${Math.round(getSmallestGroupM2())} m²).`);
  const status = document.getElementById('h-vegGroups');
  if (status) status.classList.toggle('ok', features.length > 0);
  } catch (err) {
    console.error(err);
    log('⚠️ Vegetation groups failed. The red mask was not changed.');
  }
}

document.getElementById('vegGroupMin')?.addEventListener('input', () => {
  scheduleVegetationGroups();
});
