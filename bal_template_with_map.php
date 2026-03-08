<?php
declare(strict_types=1);

/**
 * BAL Assessment Report Template with Integrated Map
 * Map logic kept 100% identical to working map_report.html
 */

header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: geolocation=(), microphone=(), camera=()');

$csp = [
  "default-src 'self'",
  "base-uri 'self'",
  "frame-ancestors 'self'",
  "form-action 'self'",
  "script-src 'self' 'unsafe-inline' https://cdn.tailwindcss.com https://cdn.jsdelivr.net https://unpkg.com",
  "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com https://cdn.tailwindcss.com https://unpkg.com",
  "font-src 'self' https://fonts.gstatic.com data:",
  "img-src 'self' https: data:",
  "connect-src 'self' https://server.arcgisonline.com https://services.slip.wa.gov.au https://public-services.slip.wa.gov.au",
];
header('Content-Security-Policy: ' . implode('; ', $csp));

const APP_VERSION = '1.4';
const DEFAULT_REPORT_DATE = '30 June 2025';

$BCA_CLASSES = ['1a','1b','2','3','4','5','6','7','8','9','10a','10b','10c'];
$VEGETATION_CLASSES = [
  'Group A - Forest',
  'Group B - Woodland',
  'Group C - Shrubland',
  'Group D - Scrub',
  'Group E - Mallee/Mulga',
  'Group F - Rainforest',
  'Group G - Grassland',
  'Exclusion - Non-Vegetated',
  'Exclusion - Low Threat'
];
$BAL_LEVELS = ['BAL-LOW','BAL-12.5','BAL-19','BAL-29','BAL-40','BAL-FZ'];

function h(?string $s): string {
  return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

?><!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>AS 3959 BAL Assessment Report</title>

  <script src="https://cdn.tailwindcss.com"></script>

  <!-- Map Libraries (from working map_report.html) -->
  <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css"/>
  <script src="https://cdn.jsdelivr.net/npm/@turf/turf@6/turf.min.js"></script>
  <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
  <script src="https://unpkg.com/esri-leaflet@3.0.12/dist/esri-leaflet.js"></script>

  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">

  <style>
    @media print {
      .no-print { display: none !important; }
      body { background: white !important; }
      .page-break { page-break-after: always; }
    }
    body {
      font-family: 'Inter', sans-serif;
      background-color: #f0f2f5;
    }
    .a4-page {
      width: 210mm;
      min-height: 297mm;
      padding: 10mm;
      margin: 10mm auto;
      background: white;
      box-shadow: 0 0 10px rgba(0,0,0,0.1);
      position: relative;
      overflow: hidden;
    }
    @page {
      size: A4;
      margin: 0;
    }

    .toast {
      position: fixed;
      left: 50%;
      bottom: 24px;
      transform: translateX(-50%);
      z-index: 60;
      background: rgba(17,24,39,0.92);
      color: white;
      padding: 10px 14px;
      border-radius: 999px;
      font-size: 12px;
      box-shadow: 0 10px 25px rgba(0,0,0,0.25);
      opacity: 0;
      pointer-events: none;
      transition: opacity 200ms ease;
    }
    .toast.show { opacity: 1; }

    /* Map styles (from working map_report.html) */
    #siteMap { width: 100%; height: 100%; }
    .plot-label-box {
      background: rgba(255, 255, 255, 0.98);
      border: 2px solid rgba(255, 255, 255, 1);
      border-radius: 8px;
      padding: 6px 10px;
      box-shadow: 0 4px 12px rgba(0, 0, 0, 0.5);
      text-align: left;
      min-width: 140px;
      backdrop-filter: blur(4px);
    }
    .plot-label-number {
      font-weight: 900;
      font-size: 12px;
      color: #0a0f1c;
      margin-bottom: 4px;
      letter-spacing: 0.02em;
    }
    .plot-label-class {
      font-weight: 700;
      font-size: 11px;
      color: #0a0f1c;
      margin-bottom: 4px;
    }
    .plot-label-slope {
      font-weight: 600;
      font-size: 10px;
      margin-top: 2px;
    }
    .plot-label-slope.downslope { color: #ef4444; }
    .photo-marker-label {
      background: #1d4ed8 !important;
      border: 3px solid white !important;
      color: white;
      width: 24px;
      height: 24px;
      border-radius: 50%;
      display: flex;
      align-items: center;
      justify-content: center;
      font-weight: 900;
      font-size: 12px;
      box-shadow: 0 2px 8px rgba(0,0,0,0.3);
    }
    .distance-label {
      background: rgba(245,158,11,.95);
      color: #000000;
      padding: 3px 6px;
      border-radius: 4px;
      font-weight: 900;
      font-size: 10px;
      border: 1px solid rgba(0,0,0,.3);
      box-shadow: 0 2px 8px rgba(0,0,0,.4);
      white-space: nowrap;
      pointer-events: none;
    }
  </style>
</head>

<body>
  <div class="min-h-screen pb-20">
    <div class="no-print fixed bottom-6 right-6 flex flex-col gap-3 z-50">
      <button id="btnSave" type="button" class="bg-blue-600 text-white p-4 rounded-full shadow-lg hover:bg-blue-700 transition" title="Save locally">
        <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2Z"></path>
          <path d="M17 21v-8H7v8"></path>
          <path d="M7 3v5h8"></path>
        </svg>
      </button>

      <button id="btnPrint" type="button" class="bg-green-600 text-white p-4 rounded-full shadow-lg hover:bg-green-700 transition" title="Print">
        <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <path d="M6 9V2h12v7"></path>
          <path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"></path>
          <path d="M6 14h12v8H6z"></path>
        </svg>
      </button>
    </div>

    <!-- PAGE 1 -->
    <div class="a4-page flex flex-col page-break" data-page="1">
      <div class="flex-grow">
        <div class="flex justify-between items-start mb-4">
          <div class="bg-[#E31F26] text-white p-6 w-1/3">
            <h1 class="text-2xl font-bold leading-tight uppercase">Bushfire Attack<br/>Level Assessment<br/>Report</h1>
            <p class="mt-4 text-sm font-medium">Prepared by a BPAD<br/>Accredited Practitioner</p>
          </div>
          <div class="w-2/3 pl-4 flex flex-col items-end">
            <div class="flex gap-4 text-[10px] text-gray-600 mb-2">
              <span class="text-red-600">Fire Protection Association Australia</span>
              <span>Life Property Environment</span>
            </div>
            <div class="w-full h-48 bg-gradient-to-br from-orange-100 to-red-100 mb-2 flex items-center justify-center">
              <span class="text-gray-400 text-sm">Property Photo</span>
            </div>
          </div>
        </div>

        <h2 class="text-3xl font-bold text-center mb-4 uppercase tracking-tighter">AS 3959 BAL Assessment Report</h2>

        <p class="text-[11px] mb-4 text-justify leading-relaxed">
          This report has been prepared by an Accredited BPAD Practitioner using the Simplified Procedure (Method 1) as
          detailed in Section 2 of AS 3959-2018. Consideration has been given to the conditions and factors evident on the
          date of the assessment, including vegetation and slope.
        </p>

        <div class="bg-[#002C5E] text-white px-2 py-1 text-sm font-bold uppercase tracking-wide mt-4">
          Property Details and Description of Works
        </div>

        <div class="border border-gray-300">
          <div class="grid grid-cols-12">
            <div class="col-span-3 border-r border-b border-gray-300 p-2 text-[11px] font-bold flex items-center">Address Details</div>
            <div class="col-span-9 grid grid-cols-4">
              <div class="flex flex-col border-r border-b border-gray-300 p-1 last:border-r-0">
                <label class="text-[10px] font-bold text-gray-700 uppercase leading-tight mb-0.5">Unit no</label>
                <input data-bind="address.unit" type="text" class="w-full text-sm outline-none bg-transparent" />
              </div>
              <div class="flex flex-col border-r border-b border-gray-300 p-1 last:border-r-0">
                <label class="text-[10px] font-bold text-gray-700 uppercase leading-tight mb-0.5">Street no</label>
                <input data-bind="address.streetNo" type="text" class="w-full text-sm outline-none bg-transparent" />
              </div>
              <div class="flex flex-col border-r border-b border-gray-300 p-1 last:border-r-0">
                <label class="text-[10px] font-bold text-gray-700 uppercase leading-tight mb-0.5">Lot no</label>
                <input data-bind="address.lotNo" type="text" class="w-full text-sm outline-none bg-transparent" />
              </div>
              <div class="flex flex-col border-r border-b border-gray-300 p-1 last:border-r-0">
                <label class="text-[10px] font-bold text-gray-700 uppercase leading-tight mb-0.5">Street name / Plan Reference</label>
                <input data-bind="address.streetName" type="text" class="w-full text-sm outline-none bg-transparent" />
              </div>
            </div>
          </div>

          <div class="grid grid-cols-12">
            <div class="col-span-3 border-r border-b border-gray-300 p-2 text-[11px] font-bold flex items-center">Suburb</div>
            <div class="col-span-9 grid grid-cols-3">
              <div class="flex flex-col border-r border-b border-gray-300 p-1 last:border-r-0 col-span-1">
                <label class="text-[10px] font-bold text-gray-700 uppercase leading-tight mb-0.5">Suburb</label>
                <input data-bind="address.suburb" type="text" class="w-full text-sm outline-none bg-transparent" />
              </div>
              <div class="flex flex-col border-r border-b border-gray-300 p-1 last:border-r-0">
                <label class="text-[10px] font-bold text-gray-700 uppercase leading-tight mb-0.5">State</label>
                <input data-bind="address.state" type="text" class="w-full text-sm outline-none bg-transparent" />
              </div>
              <div class="flex flex-col border-r border-b border-gray-300 p-1 last:border-r-0">
                <label class="text-[10px] font-bold text-gray-700 uppercase leading-tight mb-0.5">Postcode</label>
                <input data-bind="address.postcode" type="text" class="w-full text-sm outline-none bg-transparent" />
              </div>
            </div>
          </div>

          <div class="grid grid-cols-12">
            <div class="col-span-3 border-r border-b border-gray-300 p-2 text-[11px] font-bold">Local government area</div>
            <div class="col-span-9 border-b border-gray-300 px-1 py-2 h-10">
              <input data-bind="details.lga" class="w-full text-sm outline-none" />
            </div>
          </div>

          <div class="grid grid-cols-12">
            <div class="col-span-3 border-r border-b border-gray-300 p-2 text-[11px] font-bold leading-tight">Main BCA class of the building</div>
            <div class="col-span-9 grid grid-cols-2">
              <div class="flex flex-col border-r border-b border-gray-300 p-1 last:border-r-0">
                <label class="text-[10px] font-bold text-gray-700 uppercase leading-tight mb-0.5">Select Class</label>
                <select data-bind="details.bcaClass" class="w-full text-sm outline-none bg-transparent appearance-none">
                  <option value="">Select...</option>
                  <?php foreach ($BCA_CLASSES as $opt): ?>
                    <option value="<?=h($opt)?>"><?=h($opt)?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="flex flex-col border-r border-b border-gray-300 p-1 last:border-r-0">
                <label class="text-[10px] font-bold text-gray-700 uppercase leading-tight mb-0.5">Use(s) of the building</label>
                <input data-bind="details.useOfBuilding" type="text" class="w-full text-sm outline-none bg-transparent" />
              </div>
            </div>
          </div>

          <div class="grid grid-cols-12">
            <div class="col-span-3 border-r border-gray-300 p-2 text-[11px] font-bold leading-tight">Description of the building or works</div>
            <div class="col-span-9 p-2">
              <textarea data-bind="details.description" rows="2" class="w-full text-sm outline-none resize-none"></textarea>
            </div>
          </div>
        </div>

        <div class="bg-[#002C5E] text-white px-2 py-1 text-sm font-bold uppercase tracking-wide mt-4">
          Report Details
        </div>
        <div class="border border-gray-300 grid grid-cols-4 bg-white">
          <div class="flex flex-col border-r border-b border-gray-300 p-1 last:border-r-0">
            <label class="text-[10px] font-bold text-gray-700 uppercase leading-tight mb-0.5">Report / Job Number</label>
            <input data-bind="reportInfo.jobNumber" class="w-full text-sm outline-none bg-transparent" />
          </div>
          <div class="flex flex-col border-r border-b border-gray-300 p-1 last:border-r-0">
            <label class="text-[10px] font-bold text-gray-700 uppercase leading-tight mb-0.5">Report Version</label>
            <input data-bind="reportInfo.version" class="w-full text-sm outline-none bg-transparent" />
          </div>
          <div class="flex flex-col border-r border-b border-gray-300 p-1 last:border-r-0">
            <label class="text-[10px] font-bold text-gray-700 uppercase leading-tight mb-0.5">Assessment Date</label>
            <input data-bind="reportInfo.assessmentDate" type="date" class="w-full text-sm outline-none bg-transparent" />
          </div>
          <div class="flex flex-col border-r border-b border-gray-300 p-1 last:border-r-0">
            <label class="text-[10px] font-bold text-gray-700 uppercase leading-tight mb-0.5">Report Date</label>
            <input data-bind="reportInfo.reportDate" class="w-full text-sm outline-none bg-transparent" />
          </div>
        </div>

        <div class="bg-[#002C5E] text-white px-2 py-1 text-sm font-bold uppercase tracking-wide mt-4">
          BPAD Accredited Practitioner Statement and Details
        </div>

        <p class="text-[11px] font-bold my-2 px-1">
          I have taken all reasonable steps to ensure that the information provided is correct and reflects the conditions of the site on the date of the assessment
        </p>

        <div class="border border-gray-300 grid grid-cols-2">
          <div class="border-r border-gray-300">
            <div class="p-2 border-b border-gray-300">
              <label class="text-[10px] font-bold block">Name</label>
              <input data-bind="practitioner.name" class="w-full text-sm font-semibold outline-none" />
            </div>
            <div class="p-2">
              <label class="text-[10px] font-bold block mb-2">Company Details</label>
              <textarea data-bind="practitioner.company" rows="3" class="w-full text-sm outline-none resize-none"></textarea>
            </div>
          </div>
          <div class="relative p-2 flex flex-col justify-end items-center">
            <div class="border-t border-gray-400 w-4/5 pt-1 text-center">
              <span class="text-[9px] uppercase font-bold text-gray-500">Authorised Practitioner Stamp</span>
            </div>
          </div>
        </div>

        <div class="bg-gray-50 p-2 mt-4 text-[10px] text-justify text-gray-600 italic border border-gray-200">
          Reliance on the assessment and determination of the Bushfire Attack Level contained in this report should not extend beyond a period of 12 months from the date of issue of the report.
        </div>
      </div>

      <div class="mt-4 pt-2 border-t border-gray-200 flex justify-between text-[10px] text-gray-500 italic">
        <span class="tracking-widest">V e r . <?=h(APP_VERSION)?></span>
        <span>P a g e | 1</span>
      </div>
    </div>

    <!-- PAGE 2 - SITE PLAN WITH MAP -->
    <div class="a4-page flex flex-col page-break" data-page="2">
      <div class="flex-grow">
        <div class="bg-[#E31F26] text-white px-3 py-1 text-lg font-bold mb-4 w-fit">BAL Assessment Report</div>
        <h3 class="font-bold text-sm mb-2">Site Assessment &amp; Site Plans</h3>
        <p class="text-[11px] mb-4">
          The assessment of this site / development was undertaken on
          <span class="underline font-bold px-1" data-text="reportInfo.assessmentDate.fallback">Select Date</span>
          by a BPAD Accredited Practitioner for the purpose of determining the Bushfire Attack Level in accordance with AS 3959-2018 Simplified Procedure (Method 1).
        </p>

        <!-- MAP CONTAINER (from working map_report.html) -->
        <div id="siteMap" class="border border-gray-300 h-[700px] bg-white mb-4"></div>

        <div class="grid grid-cols-3 gap-2 text-[9px] leading-tight text-gray-700">
          <ul class="list-disc pl-3">
            <li>Satellite imagery</li>
            <li>Cadastre boundaries</li>
            <li>150m assessment radius</li>
          </ul>
          <ul class="list-disc pl-3">
            <li>Photo points with arrows</li>
            <li>Vegetation plots labeled</li>
            <li>Distance measurements</li>
          </ul>
          <ul class="list-disc pl-3">
            <li>2m contour lines</li>
            <li>Road network</li>
            <li>Neighbor properties</li>
          </ul>
        </div>
      </div>

      <div class="mt-4 pt-2 border-t border-gray-200 flex justify-between text-[10px] text-gray-500 italic">
        <span class="tracking-widest">V e r . <?=h(APP_VERSION)?></span>
        <span>P a g e | 2</span>
      </div>
    </div>

    <!-- PAGES 3+ would continue here... (keeping original template) -->

  </div>

  <div id="toast" class="toast" role="status" aria-live="polite"></div>

  <script>
    // Load manifest from same folder (like map_report.html does)
    let MANIFEST = null;
    
    fetch('./project_manifest.json')
      .then(response => {
        if (!response.ok) throw new Error('Could not load project manifest');
        return response.json();
      })
      .then(manifest => {
        MANIFEST = manifest;
        renderMap(MANIFEST);
      })
      .catch(err => {
        console.error('Error loading manifest:', err);
        const mapContainer = document.getElementById('siteMap');
        if (mapContainer) {
          mapContainer.innerHTML = '<div style="padding:40px;text-align:center;color:#999;">Map data not found. This file must be in the same folder as project_manifest.json</div>';
        }
      });

    // ============================================================================
    // MAP RENDERING (100% identical to working map_report.html)
    // ============================================================================
    let siteMapInstance = null;

    async function renderMap(manifest) {
      const mapContainer = document.getElementById('siteMap');
      if (!mapContainer) return;

      if (siteMapInstance) siteMapInstance.remove();

      const coords = manifest.coordinates || { lat: -31.95, lng: 115.86 };
      siteMapInstance = L.map('siteMap', { zoomControl: true, maxZoom: 19 }).setView([coords.lat, coords.lng], 17);

      // Satellite imagery
      const imageryUrl = 'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}';
      L.tileLayer(imageryUrl, { maxZoom: 19, crossOrigin: 'anonymous' }).addTo(siteMapInstance);

      // Cadastre layers
      L.esri.dynamicMapLayer({ 
        url: 'https://services.slip.wa.gov.au/public/rest/services/SLIP_Public_Services/Cadastre/MapServer', 
        layers: [1], opacity: 0.4 
      }).addTo(siteMapInstance);
      
      L.esri.dynamicMapLayer({ 
        url: 'https://services.slip.wa.gov.au/public/rest/services/SLIP_Public_Services/Cadastre/MapServer', 
        layers: [4], opacity: 0.6 
      }).addTo(siteMapInstance);

      // Contours
      L.esri.featureLayer({
        url: 'https://public-services.slip.wa.gov.au/public/rest/services/SLIP_Public_Services/Terrain/MapServer/0',
        style: function (feature) {
          const elevation = feature.properties.elevation_m || 0;
          const isMajor = elevation % 10 === 0;
          return { color: '#f59e0b', weight: isMajor ? 2 : 1.2, opacity: isMajor ? 0.9 : 0.65, smoothFactor: 1 };
        }
      }).addTo(siteMapInstance);

      // Neighbors
      if (manifest.neighbors && manifest.neighbors.length > 0) {
        L.geoJSON(manifest.neighbors, {
          style: { color: '#94a3b8', weight: 1, fillColor: '#475569', fillOpacity: 0.1 }
        }).addTo(siteMapInstance);
      }

      // Road parcels
      if (manifest.roadParcels && manifest.roadParcels.length > 0) {
        for (const r of manifest.roadParcels) {
          if (!r || !Array.isArray(r.rings_gps)) continue;
          for (const ringSet of r.rings_gps) {
            if (!Array.isArray(ringSet) || ringSet.length < 3) continue;
            const latlngs = ringSet.map(pt => Array.isArray(pt) ? [pt[0], pt[1]] : null)
              .filter(ll => ll && Number.isFinite(ll[0]) && Number.isFinite(ll[1]));
            if (latlngs.length < 3) continue;
            L.polygon(latlngs, {
              color: '#cbd5e1', weight: 2, opacity: 0.9,
              fillColor: '#cbd5e1', fillOpacity: 0.20
            }).addTo(siteMapInstance);
          }
        }
      }

      // Lot and 150m buffer
      if (manifest.lot) {
        const lotFeature = { type: 'Feature', geometry: manifest.lot.geometry };
        const buffer150m = turf.buffer(lotFeature, 150, { units: 'meters' });

        // Dark mask
        L.geoJSON(turf.mask(buffer150m), { 
          style: { fillColor: '#000', fillOpacity: 0.35, weight: 0, interactive: false } 
        }).addTo(siteMapInstance);

        // Lot boundary
        L.geoJSON(manifest.lot.geometry, { 
          style: { color: '#1d4ed8', weight: 3, fill: false, dashArray: '8,8' } 
        }).addTo(siteMapInstance);

        // 150m circle
        L.geoJSON(buffer150m, { 
          style: { color: '#ee5253', weight: 2, dashArray: '5, 8', fillOpacity: 0 } 
        }).addTo(siteMapInstance);
      }

      // Vegetation plots
      if (manifest.vegetation && manifest.vegetation.plots) {
        manifest.vegetation.plots.forEach(plot => {
          L.geoJSON(plot.geometry, {
            style: { color: '#4ade80', weight: 2, fillColor: '#1b4332', fillOpacity: 0.3 }
          }).addTo(siteMapInstance);
        });

        drawDistanceMeasurements(manifest);
        drawPlotLabels(manifest);
      }

      // Photos
      if (manifest.photoAll && manifest.photoAll.length > 0 && manifest.vegetation && manifest.vegetation.plots) {
        filterAndDisplayPhotos(manifest);
      }

      // Fit bounds
      if (manifest.lot) {
        const lotFeature = { type: 'Feature', geometry: manifest.lot.geometry };
        const buffer150m = turf.buffer(lotFeature, 150, { units: 'meters' });
        const bbox = turf.bbox(buffer150m);
        setTimeout(() => {
          siteMapInstance.fitBounds([[bbox[1], bbox[0]], [bbox[3], bbox[2]]], { padding: [20, 20] });
        }, 500);
      }
    }

    function drawDistanceMeasurements(manifest) {
      if (!manifest.lot || !manifest.vegetation) return;
      const lotFeature = { type: 'Feature', geometry: manifest.lot.geometry };
      const lotBoundary = buildLotBoundaryLines(lotFeature);

      manifest.vegetation.plots.forEach(plot => {
        const vegLine = turf.polygonToLine({ type: 'Feature', geometry: plot.geometry });
        let shortestDist = Infinity, bestFromPoint = null, bestToPoint = null;

        turf.flattenEach(vegLine, (vegLineFeature) => {
          const vegLength = turf.length(vegLineFeature, { units: 'meters' });
          const numSamples = Math.min(Math.ceil(vegLength / 5), 30);
          for (let i = 0; i <= numSamples; i++) {
            const along = (i / numSamples) * vegLength;
            const vegSamplePoint = turf.along(vegLineFeature, along, { units: 'meters' });
            for (const lotLine of lotBoundary.features) {
              const nearestOnLot = turf.nearestPointOnLine(lotLine, vegSamplePoint, { units: 'meters' });
              const dist = nearestOnLot.properties.dist;
              if (dist < shortestDist) {
                shortestDist = dist;
                bestFromPoint = nearestOnLot.geometry.coordinates;
                bestToPoint = vegSamplePoint.geometry.coordinates;
              }
            }
          }
        });

        if (bestFromPoint && bestToPoint) {
          const fromLL = L.latLng(bestFromPoint[1], bestFromPoint[0]);
          const toLL = L.latLng(bestToPoint[1], bestToPoint[0]);
          L.polyline([fromLL, toLL], { color: '#f59e0b', weight: 2, opacity: 0.8, dashArray: '4,4' }).addTo(siteMapInstance);
          L.circleMarker(fromLL, { radius: 3, weight: 1, color: '#ffffff', fillColor: '#f59e0b', fillOpacity: 1 }).addTo(siteMapInstance);
          L.circleMarker(toLL, { radius: 3, weight: 1, color: '#ffffff', fillColor: '#f59e0b', fillOpacity: 1 }).addTo(siteMapInstance);
          const midLat = (fromLL.lat + toLL.lat) / 2, midLng = (fromLL.lng + toLL.lng) / 2;
          L.marker([midLat, midLng], {
            icon: L.divIcon({ className: '', html: `<div class="distance-label">${Math.round(shortestDist)}m</div>`, iconSize: [40, 20], iconAnchor: [20, 10] })
          }).addTo(siteMapInstance);
        }
      });
    }

    function buildLotBoundaryLines(lotFeature) {
      const lines = [];
      const geom = lotFeature.geometry;
      if (geom.type === 'Polygon') {
        const line = turf.polygonToLine(lotFeature);
        if (line.type === 'FeatureCollection') lines.push(...line.features);
        else if (line.type === 'Feature') lines.push(line);
      }
      return { type: 'FeatureCollection', features: lines };
    }

    function drawPlotLabels(manifest) {
      if (!manifest.lot || !manifest.vegetation) return;
      const lotFeature = { type: 'Feature', geometry: manifest.lot.geometry };
      const buffer150m = turf.buffer(lotFeature, 150, { units: 'meters' });
      const circleLineString = turf.polygonToLine(buffer150m);
      const lotCenter = turf.centroid(lotFeature);
      const lotCenterCoords = lotCenter.geometry.coordinates;

      manifest.vegetation.plots.forEach(plot => {
        const plotCenter = turf.point([plot.centroid.lng, plot.centroid.lat]);
        const nearestOnCircle = turf.nearestPointOnLine(circleLineString, plotCenter, { units: 'meters' });
        const nearestCoords = nearestOnCircle.geometry.coordinates;
        const dx = nearestCoords[0] - lotCenterCoords[0], dy = nearestCoords[1] - lotCenterCoords[1];
        const length = Math.sqrt(dx * dx + dy * dy);
        const offsetDistance = 0.00065;
        const labelLng = nearestCoords[0] + (dx / length) * offsetDistance;
        const labelLat = nearestCoords[1] + (dy / length) * offsetDistance;
        const labelLatLng = L.latLng(labelLat, labelLng);
        const centroidLatLng = L.latLng(plot.centroid.lat, plot.centroid.lng);

        L.polyline([labelLatLng, centroidLatLng], { color: '#ffffff', weight: 2.5, opacity: 0.8, dashArray: '3,6' }).addTo(siteMapInstance);
        const classification = plot.classification === 'Class A Forest' ? 'Flame Zone' : plot.classification;
        const labelHTML = `<div class="plot-label-box">
          <div class="plot-label-number">Plot ${plot.plotNumber}</div>
          <div class="plot-label-class">${classification}</div>
          <div class="plot-label-slope downslope">Downslope/5°</div>
        </div>`;
        L.marker(labelLatLng, { 
          icon: L.divIcon({ className: '', html: labelHTML, iconSize: [140, 70], iconAnchor: [70, 35] }), 
          interactive: false 
        }).addTo(siteMapInstance);
      });
    }

    function filterAndDisplayPhotos(manifest) {
      const vegGeo = { type: 'FeatureCollection', features: manifest.vegetation.plots.map(plot => ({ type: 'Feature', geometry: plot.geometry })) };
      const boundaryLines = buildVegetationBoundaryLines(vegGeo);
      const maxDistM = manifest.settings?.photoMaxDistM || 20;
      let photoCounter = 1;

      manifest.photoAll.forEach(photo => {
        const pt = turf.point([photo.lng, photo.lat]);
        const result = nearestOnLines(pt, boundaryLines);
        if (!Number.isFinite(result.distM) || result.distM > maxDistM) return;
        const n = result.nearest;
        const nLng = n?.geometry?.coordinates?.[0], nLat = n?.geometry?.coordinates?.[1];
        let heading = 0;
        try { const b = turf.bearing(pt, n); heading = (b + 360) % 360; } catch (e) {}
        const ll = L.latLng(photo.lat, photo.lng);
        L.marker(ll, {
          icon: L.divIcon({ className: '', html: `<div class="photo-marker-label">${photoCounter}</div>`, iconSize: [24, 24], iconAnchor: [12, 12] })
        }).addTo(siteMapInstance);
        if (Number.isFinite(nLat) && Number.isFinite(nLng)) {
          const toLL = L.latLng(nLat, nLng);
          L.polyline([ll, toLL], { color: '#60a5fa', weight: 2, opacity: 0.75, dashArray: '6,6' }).addTo(siteMapInstance);
          L.marker(toLL, { icon: makeArrowIcon(heading), interactive: false }).addTo(siteMapInstance);
        }
        photoCounter++;
      });
    }

    function buildVegetationBoundaryLines(vegGeo) {
      const lines = [];
      for (const f of vegGeo.features) {
        const line = turf.polygonToLine(f);
        if (line.type === 'FeatureCollection') lines.push(...line.features);
        else if (line.type === 'Feature') lines.push(line);
      }
      return { type: 'FeatureCollection', features: lines };
    }

    function nearestOnLines(pt, linesGeo) {
      let bestDist = Infinity, bestNearest = null;
      for (const lineFeature of linesGeo.features) {
        const n = turf.nearestPointOnLine(lineFeature, pt, { units: 'meters' });
        const d = n?.properties?.dist;
        if (Number.isFinite(d) && d < bestDist) { bestDist = d; bestNearest = n; }
      }
      return { distM: bestDist, nearest: bestNearest };
    }

    function makeArrowIcon(headingDeg) {
      const size = 16, half = size / 2, tipY = 2, baseY = size - 2;
      const svg = `<svg width="${size}" height="${size}" xmlns="http://www.w3.org/2000/svg" style="transform:rotate(${headingDeg}deg)">
        <polygon points="${half},${tipY} ${size-2},${baseY} ${half},${baseY-3} ${2},${baseY}" fill="#60a5fa" stroke="#1e3a8a" stroke-width="1"/>
      </svg>`;
      return L.divIcon({ html: svg, className: '', iconSize: [size, size], iconAnchor: [half, half] });
    }

    // ============================================================================
    // FORM DATA MANAGEMENT (original template logic)
    // ============================================================================
    (function () {
      const STORAGE_KEY = 'as3959_bal_report_v<?=h(APP_VERSION)?>';

      const INITIAL_DATA = {
        address: { unit: '', streetNo: '', lotNo: '', streetName: '', suburb: '', state: '', postcode: '' },
        details: { lga: '', bcaClass: '', useOfBuilding: '', description: '' },
        reportInfo: { jobNumber: '', version: '<?=h(APP_VERSION)?>', assessmentDate: '', reportDate: '<?=h(DEFAULT_REPORT_DATE)?>' },
        practitioner: { name: '', company: '' }
      };

      function getByPath(obj, path) {
        return path.split('.').reduce((acc, k) => (acc && acc[k] !== undefined ? acc[k] : undefined), obj);
      }
      function setByPath(obj, path, value) {
        const keys = path.split('.');
        let cur = obj;
        for (let i = 0; i < keys.length - 1; i++) {
          const k = keys[i];
          if (!cur[k] || typeof cur[k] !== 'object') cur[k] = {};
          cur = cur[k];
        }
        cur[keys[keys.length - 1]] = value;
      }

      function safeJsonParse(s) {
        try { return JSON.parse(s); } catch { return null; }
      }

      function toast(msg) {
        const el = document.getElementById('toast');
        if (!el) return;
        el.textContent = msg;
        el.classList.add('show');
        window.clearTimeout(toast._t);
        toast._t = window.setTimeout(() => el.classList.remove('show'), 1400);
      }

      let data = structuredClone(INITIAL_DATA);
      const saved = safeJsonParse(localStorage.getItem(STORAGE_KEY) || '');
      if (saved && typeof saved === 'object') {
        data = Object.assign(structuredClone(INITIAL_DATA), saved);
      }

      function applyBindings() {
        document.querySelectorAll('[data-bind]').forEach(el => {
          const path = el.getAttribute('data-bind');
          if (!path) return;

          const v = getByPath(data, path);
          if (el.tagName === 'INPUT' || el.tagName === 'TEXTAREA' || el.tagName === 'SELECT') {
            el.value = (v === undefined || v === null) ? '' : String(v);
          }

          const handler = () => {
            setByPath(data, path, el.value);
            refreshDerivedText();
          };

          el.addEventListener('input', handler);
          el.addEventListener('change', handler);
        });
      }

      function refreshDerivedText() {
        document.querySelectorAll('[data-text="reportInfo.assessmentDate.fallback"]').forEach(el => {
          const d = (data.reportInfo && data.reportInfo.assessmentDate) ? String(data.reportInfo.assessmentDate) : '';
          el.textContent = d ? d : 'Select Date';
        });
      }

      function saveLocal() {
        localStorage.setItem(STORAGE_KEY, JSON.stringify(data));
        toast('Saved locally!');
      }

      document.getElementById('btnSave')?.addEventListener('click', saveLocal);
      document.getElementById('btnPrint')?.addEventListener('click', () => window.print());

      let autosaveT = null;
      function scheduleAutosave() {
        window.clearTimeout(autosaveT);
        autosaveT = window.setTimeout(() => {
          try { localStorage.setItem(STORAGE_KEY, JSON.stringify(data)); } catch {}
        }, 400);
      }
      document.addEventListener('input', scheduleAutosave, true);
      document.addEventListener('change', scheduleAutosave, true); 

      applyBindings();
      refreshDerivedText();

      if (!data.reportInfo) data.reportInfo = { jobNumber: '', version: '<?=h(APP_VERSION)?>', assessmentDate: '', reportDate: '<?=h(DEFAULT_REPORT_DATE)?>' };
      if (!data.reportInfo.version) data.reportInfo.version = '<?=h(APP_VERSION)?>';
      if (!data.reportInfo.reportDate) data.reportInfo.reportDate = '<?=h(DEFAULT_REPORT_DATE)?>';
      refreshDerivedText();
    })();
  </script>
</body>
</html>
