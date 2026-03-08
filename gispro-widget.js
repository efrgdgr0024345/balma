/* gispro-widget.js — Known-good widget that DEFINES window.GisProWidget
   - Creates a modal window with a Leaflet map
   - Loads Leaflet + Turf automatically if missing
   - Exposes: GisProWidget.open(), GisProWidget.close(), GisProWidget.startAudit(lat,lng)
*/

(function () {
  function loadCss(href) {
    return new Promise((resolve, reject) => {
      const el = document.createElement("link");
      el.rel = "stylesheet";
      el.href = href;
      el.onload = resolve;
      el.onerror = reject;
      document.head.appendChild(el);
    });
  }

  function loadScript(src) {
    return new Promise((resolve, reject) => {
      const el = document.createElement("script");
      el.src = src;
      el.defer = true;
      el.onload = resolve;
      el.onerror = () => reject(new Error("Failed to load " + src));
      document.head.appendChild(el);
    });
  }

  function ensureDom() {
    if (document.getElementById("gisproWidgetOverlay")) return;

    const wrap = document.createElement("div");
    wrap.innerHTML = `
      <style>
        #gisproWidgetOverlay{
          position:fixed; inset:0;
          background:rgba(0,0,0,.55);
          display:none;
          align-items:center;
          justify-content:center;
          z-index:999999;
        }
        #gisproWidgetWindow{
          width:min(1200px, 95vw);
          height:min(760px, 92vh);
          background:#0e1626;
          border:1px solid rgba(255,255,255,.10);
          border-radius:14px;
          box-shadow:0 20px 80px rgba(0,0,0,.55);
          overflow:hidden;
          display:flex;
          flex-direction:column;
        }
        #gisproWidgetTitlebar{
          display:flex;
          align-items:center;
          justify-content:space-between;
          padding:10px 12px;
          background:rgba(255,255,255,.04);
          border-bottom:1px solid rgba(255,255,255,.08);
          color:#eef3ff;
          font-family:system-ui, -apple-system, Segoe UI, Roboto, Arial;
        }
        #gisproWidgetTitlebar .left{
          display:flex;
          align-items:center;
          gap:10px;
          font-weight:900;
          letter-spacing:.02em;
        }
        #gisproWidgetTitlebar button{
          background:rgba(255,255,255,.08);
          color:#eef3ff;
          border:1px solid rgba(255,255,255,.10);
          border-radius:10px;
          padding:6px 10px;
          cursor:pointer;
          font-weight:800;
        }
        #gisproWidgetTitlebar button:hover{ background:rgba(255,255,255,.12); }

        #gisproWidgetToolbar{
          display:flex;
          flex-wrap:wrap;
          gap:8px;
          padding:10px 12px;
          background:rgba(0,0,0,.10);
          border-bottom:1px solid rgba(255,255,255,.08);
          color:#eef3ff;
          font-family:system-ui, -apple-system, Segoe UI, Roboto, Arial;
          font-size:12px;
        }
        #gisproWidgetToolbar input{
          width:150px;
          background:#101a2d;
          color:#eef3ff;
          border:1px solid rgba(255,255,255,.10);
          border-radius:10px;
          padding:8px 10px;
          outline:none;
        }
        #gisproWidgetToolbar .btn{
          background:#1d4ed8;
          color:white;
          border:none;
          border-radius:10px;
          padding:8px 12px;
          cursor:pointer;
          font-weight:900;
        }
        #gisproWidgetToolbar .btn:hover{ background:#2563eb; }
        #gisproWidgetToolbar .hint{ opacity:.75; padding:8px 0; }

        #gisproWidgetBody{
          flex:1;
          display:grid;
          grid-template-columns: 1fr 320px;
          min-height:0;
        }
        #gisproWidgetMap{ width:100%; height:100%; background:#0a0f1c; }
        #gisproWidgetSide{
          border-left:1px solid rgba(255,255,255,.08);
          background:rgba(255,255,255,.03);
          display:flex;
          flex-direction:column;
          min-height:0;
        }
        #gisproWidgetAddress{
          padding:10px 12px;
          border-bottom:1px solid rgba(255,255,255,.08);
          color:#eef3ff;
          font-family:system-ui, -apple-system, Segoe UI, Roboto, Arial;
        }
        #gisproWidgetAddress .sub{ font-size:11px; opacity:.75; margin-top:4px; }
        #gisproWidgetLog{
          padding:10px 12px;
          font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
          font-size:11px;
          color:#cbd5e1;
          overflow:auto;
          flex:1;
          min-height:0;
          white-space:pre-wrap;
        }
        .leaflet-container{ background:#0a0f1c; }
      </style>

      <div id="gisproWidgetOverlay">
        <div id="gisproWidgetWindow" role="dialog" aria-modal="true">
          <div id="gisproWidgetTitlebar">
            <div class="left">
              <span>GIS Pro Widget</span>
              <span style="opacity:.7;font-weight:700;font-size:12px">Embed Window</span>
            </div>
            <button id="gisproWidgetCloseBtn">✕ Close</button>
          </div>

          <div id="gisproWidgetToolbar">
            <input id="gisproWidgetLat" placeholder="lat e.g. -31.9505" />
            <input id="gisproWidgetLng" placeholder="lng e.g. 115.8605" />
            <button class="btn" id="gisproWidgetRunBtn">BAL AUDIT</button>
            <span class="hint">Right-click map to set target</span>
          </div>

          <div id="gisproWidgetBody">
            <div id="gisproWidgetMap"></div>
            <div id="gisproWidgetSide">
              <div id="gisproWidgetAddress">
                <div id="gisproWidgetAddrLine1" style="font-weight:900">Address: (idle)</div>
                <div id="gisproWidgetAddrSub" class="sub"></div>
              </div>
              <div id="gisproWidgetLog"></div>
            </div>
          </div>
        </div>
      </div>
    `;
    document.body.appendChild(wrap);
  }

  const Widget = {
    _ready: false,
    _overlay: null,
    _map: null,
    _groups: null,

    async init() {
      if (this._ready) return;

      // Ensure DOM exists
      ensureDom();

      // Load Leaflet if needed
      if (!window.L) {
        await loadCss("https://unpkg.com/leaflet@1.9.4/dist/leaflet.css");
        await loadScript("https://unpkg.com/leaflet@1.9.4/dist/leaflet.js");
      }
      // Load Turf if needed
      if (!window.turf) {
        await loadScript("https://unpkg.com/@turf/turf@6/turf.min.js");
      }

      this._overlay = document.getElementById("gisproWidgetOverlay");

      // Close
      document.getElementById("gisproWidgetCloseBtn").onclick = () => this.close();
      this._overlay.addEventListener("click", (e) => {
        if (e.target === this._overlay) this.close();
      });

      // Create map
      this._map = L.map("gisproWidgetMap", { zoomControl: true }).setView([-31.9505, 115.8605], 17);
      L.tileLayer("https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png", { maxZoom: 20 }).addTo(this._map);

      // Groups expected by app-api.js
      this._groups = {
        lot: L.featureGroup().addTo(this._map),
        mask: L.featureGroup().addTo(this._map),
        veg: L.featureGroup().addTo(this._map),
        vblocks: L.featureGroup().addTo(this._map),
        plotLabels: L.featureGroup().addTo(this._map),
        roads: L.featureGroup().addTo(this._map),
        neighbors: L.featureGroup().addTo(this._map),
        photos: L.featureGroup().addTo(this._map),
        parrows: L.featureGroup().addTo(this._map),
        measurements: L.featureGroup().addTo(this._map),
        contours: L.featureGroup().addTo(this._map),
      };

      // Bridge globals for app-api.js
      window.map = this._map;
      window.groups = this._groups;

      // Provide minimal UI hooks if not already defined
      if (typeof window.log !== "function") {
        window.log = (m) => this.log(m);
      }
      if (typeof window.setAddressUI !== "function") {
        window.setAddressUI = (state, line1, sub) => {
          const a = document.getElementById("gisproWidgetAddrLine1");
          const b = document.getElementById("gisproWidgetAddrSub");
          if (a) a.textContent = line1 || "";
          if (b) b.textContent = sub || "";
        };
      }
      if (typeof window.setStatus !== "function") {
        window.setStatus = () => {}; // no-op
      }

      // Right click sets inputs
      this._map.on("contextmenu", (e) => {
        document.getElementById("gisproWidgetLat").value = e.latlng.lat.toFixed(6);
        document.getElementById("gisproWidgetLng").value = e.latlng.lng.toFixed(6);
        this.log(`📍 Target set: ${e.latlng.lat.toFixed(6)}, ${e.latlng.lng.toFixed(6)}`);
      });

      // Run button calls app-api.js startAuditAt if present
      document.getElementById("gisproWidgetRunBtn").onclick = () => {
        const lat = parseFloat(document.getElementById("gisproWidgetLat").value);
        const lng = parseFloat(document.getElementById("gisproWidgetLng").value);
        if (!isFinite(lat) || !isFinite(lng)) {
          alert("Enter valid lat/lng");
          return;
        }
        this.startAudit(lat, lng);
      };

      this._ready = true;
      this.log("✅ Widget ready.");
    },

    async open() {
      await this.init();
      this._overlay.style.display = "flex";
      // Leaflet needs resize when shown
      setTimeout(() => this._map.invalidateSize(true), 30);
    },

    close() {
      if (this._overlay) this._overlay.style.display = "none";
    },

    log(msg) {
      const el = document.getElementById("gisproWidgetLog");
      if (!el) return;
      el.textContent += (typeof msg === "string" ? msg : JSON.stringify(msg)) + "\n";
      el.scrollTop = el.scrollHeight;
      try { console.log("[GISPRO WIDGET]", msg); } catch {}
    },

    startAudit(lat, lng) {
      if (typeof window.startAuditAt === "function") {
        this.log(`🚀 startAuditAt(${lat}, ${lng})`);
        window.startAuditAt(lat, lng);
      } else {
        this.log("❌ startAuditAt() not found (app-api.js not loaded or not global).");
        alert("startAuditAt() not found. Check app-api.js loaded successfully.");
      }
    }
  };

  // CRITICAL: define global (your error says this is missing)
  window.GisProWidget = Widget;
})();
