<?php
// wedgettest.php — visible Leaflet map in hero window + app-api.js (no edits to app-api.js)
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>GIS Pro | Widget Test</title>
<meta name="viewport" content="width=device-width, initial-scale=1">

<link rel="stylesheet" href="./vendor/leaflet.css">

<style>
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:system-ui,-apple-system,Segoe UI,Roboto,Arial;background:#0a0f1c;color:#eef3ff;min-height:100vh}
.hero{min-height:100vh;display:flex;flex-direction:column;align-items:center;justify-content:center;padding:4vh 4vw;gap:24px}
.hero-header{text-align:center;max-width:1000px}
.hero-header h1{font-size:clamp(26px,4vw,40px);font-weight:900;letter-spacing:.03em}
.hero-header p{margin-top:10px;opacity:.75;font-size:14px}
.hero-window{width:80%;height:80vh;max-width:1600px;background:#0e1626;border-radius:16px;border:1px solid rgba(255,255,255,.12);box-shadow:0 30px 120px rgba(0,0,0,.65);overflow:hidden;display:flex;flex-direction:column}
.hero-window-bar{height:44px;display:flex;align-items:center;justify-content:space-between;padding:0 14px;background:rgba(255,255,255,.05);border-bottom:1px solid rgba(255,255,255,.08);font-weight:800;letter-spacing:.04em;font-size:12px}
.hero-window-body{flex:1;position:relative}

/* THIS is the visible map container */
#map{
  position:absolute;
  inset:0;
  width:100%;
  height:100%;
  background:#0a0f1c;
}

/* boot overlay */
.launch-overlay{
  position:absolute; inset:0;
  display:flex; flex-direction:column; gap:12px;
  align-items:center; justify-content:center;
  background:linear-gradient(180deg, rgba(10,15,28,.55), rgba(10,15,28,.85));
  z-index:500; /* above map */
}
.launch-overlay button{
  background:#1d4ed8;color:#fff;border:none;border-radius:14px;
  padding:16px 28px;font-size:14px;font-weight:900;cursor:pointer;
  box-shadow:0 10px 40px rgba(29,78,216,.45)
}
.launch-overlay button[disabled]{opacity:.55;cursor:not-allowed;box-shadow:none}
.launch-overlay button:hover:not([disabled]){background:#2563eb}
#bootStatus{
  font-size:12px;opacity:.75;padding:8px 10px;border-radius:10px;
  background:rgba(0,0,0,.25);border:1px solid rgba(255,255,255,.10);
  max-width:900px;text-align:center
}

/* hidden stash for app-api DOM assumptions */
#compatDom{
  position:fixed; left:-99999px; top:-99999px;
  width:1px; height:1px; overflow:hidden;
}

/* Leaflet tweaks */
.leaflet-container{ background:#0a0f1c; }
</style>
</head>

<body>

<section class="hero">
  <div class="hero-header">
    <h1>GIS Pro — Visible Map Harness</h1>
    <p>Leaflet map renders inside the hero window (80%). app-api.js loads after map is created.</p>
  </div>

  <div class="hero-window">
    <div class="hero-window-bar">
      <span>GIS PRO • MAP WINDOW</span>
      <span style="opacity:.6">Boot Harness</span>
    </div>

    <div class="hero-window-body">
      <div id="map"></div>

      <div class="launch-overlay" id="launchOverlay">
        <button id="launchBtn" disabled>BOOTING…</button>
        <div id="bootStatus">Booting…</div>
      </div>
    </div>
  </div>
</section>

<div id="compatDom" aria-hidden="true"></div>

<script src="./vendor/leaflet.js"></script>
<script src="./vendor/turf.min.js"></script>

<script>
/* ============================================================
   DOM SHIMS — NO RECURSION
   ============================================================ */
(function domShims(){
  const root = document.getElementById('compatDom');

  const nativeQS = Document.prototype.querySelector;
  const nativeGet = Document.prototype.getElementById;

  function guessTagFromId(id){
    const s = String(id||'').toLowerCase();
    if (s.includes('modal') || s.includes('list') || s.includes('container') || s.includes('preview')) return 'div';
    if (s.includes('btn') || s.includes('button') || s.startsWith('close')) return 'button';
    if (s.includes('slider') || s.includes('range') || s.includes('sens') || s.includes('maxdist')) return 'input';
    if (s === 'lat' || s === 'lng') return 'input';
    if (s.includes('val') || s.includes('text') || s.includes('status')) return 'div';
    return 'input';
  }

  function initDefaults(el){
    el.style.display = 'none';
    if (el.tagName === 'INPUT'){
      if (!el.type) el.type = 'text';
      if (el.id === 'lat' && !el.value) el.value = '-31.950500';
      if (el.id === 'lng' && !el.value) el.value = '115.860500';
      if (el.id === 'sensSlider'){
        el.type='range'; el.min='1'; el.max='40';
        if (!el.value) el.value='18';
      }
      if (el.id === 'photoMaxDistM'){
        el.type='range'; el.min='1'; el.max='60';
        if (!el.value) el.value='20';
      }
      if (el.id === 'photoSearchRM'){
        el.type='number';
        if (!el.value) el.value='150';
      }
    }
    if (el.tagName === 'BUTTON'){
      el.type='button';
      if (!el.textContent) el.textContent = el.id || 'button';
    }
  }

  function ensureId(id){
    if (!id) return null;
    const existing = nativeQS.call(document, '#' + CSS.escape(id));
    if (existing) return existing;

    const tag = guessTagFromId(id);
    const el = document.createElement(tag);
    el.id = id;
    initDefaults(el);
    root.appendChild(el);
    return el;
  }

  [
    'lat','lng',
    'analyzeBtn','traceBtn','saveProjectBtn','loadProjectBtn','reportBtn',
    'sensSlider','sensVal',
    'minLotArea','minVegPlotArea','mergeDistM',
    'photoMaxDistM','photoSearchRM',
    'addrText',
    'loadProjectModal','projectList','closeLoadModal',
    'photoPreviewInfo','photoPreviewImgContainer',
    'h-lot','h-veg','h-vblocks','h-plotLabels','h-roads','h-neighbors','h-photos','h-parrows','h-measurements','h-contours'
  ].forEach(ensureId);

  Document.prototype.getElementById = function(id){
    return nativeGet.call(this, id) || ensureId(id);
  };

  Document.prototype.querySelector = function(sel){
    const found = nativeQS.call(this, sel);
    if (found) return found;
    if (typeof sel === 'string' && sel.startsWith('#')) return ensureId(sel.slice(1));
    return null;
  };
})();
</script>

<script>
/* ============================================================
   BOOT: Create visible map -> load app-api.js -> hide overlay
   ============================================================ */
function setBootStatus(msg){
  const el = document.getElementById('bootStatus');
  if (el) el.textContent = msg;
}

function loadScript(src){
  return new Promise((resolve, reject) => {
    const s = document.createElement('script');
    s.src = src + (src.includes('?') ? '&' : '?') + 'v=' + Date.now();
    s.defer = true;
    s.onload = resolve;
    s.onerror = () => reject(new Error('Failed JS: ' + src));
    document.head.appendChild(s);
  });
}

async function boot(){
  const btn = document.getElementById('launchBtn');

  try{
    if (!window.L) throw new Error('Leaflet not loaded. Check ./vendor/leaflet.js');
    if (!window.turf) throw new Error('Turf not loaded. Check ./vendor/turf.min.js');

    setBootStatus('Creating visible map…');

    // Create the VISIBLE map on #map
    window.map = L.map('map', { zoomControl:true }).setView([-31.9505, 115.8605], 17);

    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
      maxZoom: 20,
      attribution: ''
    }).addTo(window.map);

    // Groups expected by app-api.js
    window.groups = {
      lot: L.featureGroup().addTo(window.map),
      mask: L.featureGroup().addTo(window.map),
      veg: L.featureGroup().addTo(window.map),
      vblocks: L.featureGroup().addTo(window.map),
      plotLabels: L.featureGroup().addTo(window.map),
      roads: L.featureGroup().addTo(window.map),
      neighbors: L.featureGroup().addTo(window.map),
      photos: L.featureGroup().addTo(window.map),
      parrows: L.featureGroup().addTo(window.map),
      measurements: L.featureGroup().addTo(window.map),
      contours: L.featureGroup().addTo(window.map),
    };

    // Safe fallbacks expected by app-api.js
    window.setStatus = window.setStatus || function(){};
    window.setAddressUI = window.setAddressUI || function(){};
    window.hideHover = window.hideHover || function(){};
    window.initCadastreLayer = window.initCadastreLayer || function(){};
    window.initContourLayer = window.initContourLayer || function(){};
    window.scheduleSpectralUpdate = window.scheduleSpectralUpdate || function(){};
    window.updateSpectralExclusionsAndRedraw = window.updateSpectralExclusionsAndRedraw || function(){};
    window.log = window.log || function(m){ try{ console.log('[APP]', m); }catch{} };

    setBootStatus('Loading ./app-api.js …');
    await loadScript('./app-api.js');

    setBootStatus('Ready. app-api.js loaded.');
    btn.textContent = 'READY';
    btn.disabled = false;

    // Hide overlay automatically after a short delay
    setTimeout(() => {
      const ov = document.getElementById('launchOverlay');
      if (ov) ov.style.display = 'none';
      // Ensure Leaflet sizes correctly after overlay change
      setTimeout(() => window.map.invalidateSize(true), 50);
    }, 350);

  }catch(e){
    console.error(e);
    setBootStatus('BOOT ERROR: ' + (e.message || e));
    btn.textContent = 'FAILED';
    btn.disabled = true;
    alert('Boot failed:\n\n' + (e.message || e));
  }
}

boot();
</script>

</body>
</html>
