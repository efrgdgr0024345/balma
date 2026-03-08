<?php
// /bal/map_only.php
$name = '';
if (isset($_GET['name'])) $name = trim((string)$_GET['name']);
if (!$name && isset($_GET['project'])) $name = trim((string)$_GET['project']);
if (!$name && isset($_GET['p'])) $name = trim((string)$_GET['p']);

if ($name && !preg_match('/^[a-zA-Z0-9_-]+$/', $name)) {
  $name = '';
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
  <title>GIS Pro | BAL Audit (Map Only)</title>

  <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
  <link rel="stylesheet" href="styles.css?v=2.1">

  <style>
    /* FULLSCREEN MAP */
    html, body { height:100%; width:100%; margin:0; padding:0; overflow:hidden; }
    .map-wrap { position:fixed; inset:0; width:100vw; height:100vh; margin:0; padding:0; }
    #map { position:absolute; inset:0; width:100%; height:100%; }

    /* HIDE ALL UI */
    .side,
    .sidebar-overlay,
    .sidebar-toggle,
    #addrBar,
    #hoverBox,
    #rcHint,
    #crosshairLayer,
    #loadProjectModal { display:none !important; }

    /* Small debug badge */
    #mapOnlyBadge{
      position:fixed;left:10px;bottom:10px;z-index:99999;
      background:rgba(0,0,0,.55);color:#fff;padding:6px 10px;border-radius:10px;
      font:12px/1.2 system-ui, -apple-system, Segoe UI, Roboto, Arial, sans-serif;
      max-width:70vw;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;
      pointer-events:none;
    }

    /* ===== PICK-2 UI (NEW) ===== */
    #pick2Btn{
      position:fixed;
      left:10px;
      top:10px;
      z-index:100000;
      border:0;
      border-radius:10px;
      padding:10px 12px;
      font:13px/1 system-ui, -apple-system, Segoe UI, Roboto, Arial, sans-serif;
      cursor:pointer;
      background:#ffffff;
      color:#111;
      box-shadow:0 6px 18px rgba(0,0,0,.18);
    }
    #pick2Btn.is-armed{
      background:#1e8e3e; /* green */
      color:#fff;
      box-shadow:0 6px 18px rgba(30,142,62,.35);
    }
    #pick2Btn.is-done{
      background:#0b57d0; /* blue */
      color:#fff;
    }
  </style>

  <script>
    // Expose autoload name to your existing app
    window.__BAL_AUTOLOAD_NAME = <?php echo json_encode($name, JSON_UNESCAPED_SLASHES); ?>;
  </script>
</head>

<body>
  <div class="sidebar-overlay" id="sidebarOverlay"></div>

  <div class="side" id="sidebar">
    <div class="card collapsible">
      <div class="card-header" data-card="location"></div>
      <div class="card-content" data-content="location">
        <input type="text" id="lat" value="-31.90135" placeholder="Latitude">
        <input type="text" id="lng" value="116.04742" placeholder="Longitude">
        <button class="btn" id="analyzeBtn">BAL AUDIT</button>
      </div>
    </div>

    <div class="card collapsible">
      <div class="card-header" data-card="spectral"></div>
      <div class="card-content" data-content="spectral">
        <label id="sensVal">VEG SENSITIVITY (GLI): 18</label>
        <input type="range" id="sensSlider" min="5" max="50" value="18" style="width:100%">

        <input type="text" id="minLotArea" value="1200">
        <input type="text" id="minVegPlotArea" value="50">
        <input type="text" id="mergeDistM" value="1.5">
        <input type="text" id="photoMaxDistM" value="20">
        <input type="text" id="photoSearchRM" value="150">
        <input type="text" id="photoAutoPop" value="0">

        <button class="btn btn-green" id="traceBtn">CALCULATE RISK BLOCKS</button>
        <button class="btn" id="saveProjectBtn">ðŸ’¾ SAVE</button>
        <button class="btn" id="loadProjectBtn">ðŸ“‚ LOAD</button>
        <button class="btn" id="reportBtn">ðŸ“‹ GENERATE REPORT</button>
      </div>
    </div>

    <div class="card collapsible collapsed">
      <div class="card-header" data-card="layers"></div>
      <div class="card-content" data-content="layers"></div>
    </div>

    <div class="card collapsible collapsed">
      <div class="card-header" data-card="debug"></div>
      <div class="card-content" data-content="debug">
        <div id="debugBox">> System Ready.</div>
      </div>
    </div>
  </div>

  <div class="map-wrap">
    <button class="sidebar-toggle" id="sidebarToggle">â˜°</button>

    <div id="addrBar">
      <div id="addrPill"></div>
      <div id="addrText">Address: (waiting for lotâ€¦)</div>
      <div id="addrSub"></div>
    </div>

    <div id="crosshairLayer">
      <div id="crosshairV" class="crosshair-line"></div>
      <div id="crosshairH" class="crosshair-line"></div>
      <div id="crosshairDot"></div>
    </div>

    <div id="hoverBox">
      <div class="t1" id="hbTitle">...</div>
      <div class="t2" id="hbSub">...</div>
      <div class="badge" id="hbBadge" style="display:none">...</div>
    </div>

    <div id="rcHint"></div>
    <div id="map"></div>
  </div>

  <div id="loadProjectModal"></div>

  <!-- NEW: Pick-2 button -->
  <button id="pick2Btn" type="button" title="Pick 2 points from the map">SET (Pick 2)</button>

  <div id="mapOnlyBadge"><?php echo $name ? 'Autoloading: ' . htmlspecialchars($name) : 'No ?name= provided'; ?></div>

  <!-- Libraries -->
  <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
  <script src="https://unpkg.com/@turf/turf@6/turf.min.js"></script>
  <script src="https://unpkg.com/esri-leaflet@3.0.10/dist/esri-leaflet.js"></script>

  <!-- Your existing app modules -->
  <script src="/bal/app-core.js?v=2.0"></script>
  <script src="/bal/app-map.js?v=2.0"></script>
  <script src="/bal/app-api.js"></script>

  <script>
    (function () {
      const name = (window.__BAL_AUTOLOAD_NAME || '').trim();
      if (!name) return;

      const badge = document.getElementById('mapOnlyBadge');
      const say = (t) => { if (badge) badge.textContent = t; };

      function tryCallLoader() {
        const candidates = [
          () => window.loadProjectByName?.(name),
          () => window.BAL?.loadProjectByName?.(name),
          () => window.BAL?.loadProject?.(name),
          () => window.loadProject?.(name),
        ];

        for (const fn of candidates) {
          try {
            const r = fn();
            if (r !== undefined) return true;
          } catch (e) {}
        }
        return false;
      }

      function forceLeafletResize() {
        try { window.map?.invalidateSize?.(true); } catch(e){}
        try { window._map?.invalidateSize?.(true); } catch(e){}
        try { window.BAL?.map?.invalidateSize?.(true); } catch(e){}
      }

      /**
       * Forces the zoom level to 19 on any available map instance
       */
      function forceZoomTo19() {
        const m = window.map || window._map || window.BAL?.map;
        if (m && typeof m.setZoom === 'function') {
          m.setZoom(19);
          console.log('[map_only] Zoom forced to 19');
        }
      }

      async function fallbackFetchForDebug() {
        const url = `/bal/load_project.php?name=${encodeURIComponent(name)}`;
        try {
          const r = await fetch(url, { cache: 'no-store' });
          await r.json();
          say(`Data exists (${name}) but no loader found.`);
        } catch (e) {
          say(`Fetch failed: ${name}`);
        }
      }

      function clickLoadUIFallback() {
        const btn = document.getElementById('loadProjectBtn');
        if (btn) btn.click();

        const tryFill = () => {
          const input =
            document.querySelector('#loadProjectModal input[type="text"]') ||
            document.querySelector('input[name="name"]') ||
            document.querySelector('input[name="project"]');
          if (input) {
            input.value = name;
            input.dispatchEvent(new Event('input', { bubbles: true }));
          }

          const loadBtn =
            document.querySelector('#loadProjectModal button[data-action="load"]') ||
            Array.from(document.querySelectorAll('#loadProjectModal button'))
              .find(b => (b.textContent || '').toLowerCase().includes('load'));

          if (loadBtn) loadBtn.click();
        };

        setTimeout(tryFill, 300);
        setTimeout(tryFill, 800);
      }

      window.addEventListener('load', () => {
        let attempts = 0;
        const timer = setInterval(async () => {
          attempts++;

          forceLeafletResize();

          const ok = tryCallLoader();
          if (ok) {
            clearInterval(timer);
            say(`Project Loaded: ${name}`);

            // Wait a moment for the project's own fitBounds logic to finish, then force zoom 19
            setTimeout(() => {
              forceZoomTo19();
              forceLeafletResize();
            }, 800);

            // Final safety refresh
            setTimeout(forceLeafletResize, 2000);
            return;
          }

          if (attempts === 8) {
            clickLoadUIFallback();
          }

          if (attempts >= 14) {
            clearInterval(timer);
            await fallbackFetchForDebug();
          }
        }, 250);
      });
    })();
  </script>

  <script>
    // ===== PICK-2 MODE (NEW) =====
    (function () {
      const LS_KEY = 'bal_map_only_pick2';
      const btn = document.getElementById('pick2Btn');

      // Map getter (works with your different globals)
      function getMap() {
        return window.map || window._map || window.BAL?.map || null;
      }

      // Get lat/lng from click event across Leaflet / DOM fallback
      function clickToLatLng(e) {
        // Leaflet map click
        if (e && e.latlng && typeof e.latlng.lat === 'number' && typeof e.latlng.lng === 'number') {
          return { lat: e.latlng.lat, lng: e.latlng.lng, source: 'leaflet' };
        }
        // DOM click fallback -> convert container point to lat/lng
        const m = getMap();
        if (!m || typeof m.mouseEventToLatLng !== 'function') return null;
        const ll = m.mouseEventToLatLng(e);
        if (!ll) return null;
        return { lat: ll.lat, lng: ll.lng, source: 'dom' };
      }

      let armed = false;
      let picks = []; // [{lat,lng,ts}...]

      function setBtnState() {
        if (!btn) return;
        btn.classList.toggle('is-armed', armed);
        btn.textContent = armed ? `SET (Click 2 points) ${picks.length}/2` : 'SET (Pick 2)';
      }

      function resetMode() {
        armed = false;
        picks = [];
        setBtnState();
      }

      function savePicks() {
        const payload = {
          v: 1,
          saved_at: new Date().toISOString(),
          p1: picks[0] || null,
          p2: picks[1] || null,
        };
        try {
          localStorage.setItem(LS_KEY, JSON.stringify(payload));
        } catch (e) {
          console.warn('[pick2] localStorage failed', e);
        }
      }

      function logPick(n, p) {
        // "GPS number" => lat,lng
        console.log(`[pick2] P${n}:`, { lat: p.lat, lng: p.lng });
      }

      function onMapClick(e) {
        if (!armed) return;

        const ll = clickToLatLng(e);
        if (!ll) return;

        const p = { lat: +ll.lat.toFixed(7), lng: +ll.lng.toFixed(7), ts: Date.now() };
        picks.push(p);

        logPick(picks.length, p);

        if (picks.length >= 2) {
          savePicks();
          // turn button off & restore original look/text
          resetMode();
        } else {
          setBtnState();
        }
      }

      function wire() {
        const m = getMap();
        if (m && typeof m.on === 'function') {
          m.on('click', onMapClick);
          return true;
        }
        // Fallback: listen on map div and translate mouse to latlng
        const mapEl = document.getElementById('map');
        if (mapEl) {
          mapEl.addEventListener('click', onMapClick);
          return true;
        }
        return false;
      }

      // button toggles armed mode
      if (btn) {
        btn.addEventListener('click', () => {
          armed = !armed;
          picks = [];
          setBtnState();
          if (armed) console.log('[pick2] Armed: click 2 points on the map');
        });
      }

      // hook after load; retry a few times for map creation timing
      window.addEventListener('load', () => {
        let tries = 0;
        const t = setInterval(() => {
          tries++;
          if (wire()) {
            clearInterval(t);
            setBtnState();
          }
          if (tries > 40) clearInterval(t);
        }, 250);
      });
    })();
  </script>
</body>
</html>
