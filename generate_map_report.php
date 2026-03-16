<?php
function generateMapReport($manifest, $projectName) {
    $address = isset($manifest['address']) ? $manifest['address'] : 'Unknown';
    $coords = isset($manifest['coordinates']) ? $manifest['coordinates'] : array('lat' => -31.95, 'lng' => 115.86);
    $generatedAt = date('F j, Y g:i A');
    
    $lotData = isset($manifest['lot']) ? $manifest['lot'] : array();
    $lotGeometry = isset($lotData['geometry']) ? json_encode($lotData['geometry']) : 'null';
    $lotCentroid = isset($lotData['centroid']) ? $lotData['centroid'] : $coords;
    
    $vegetationData = isset($manifest['vegetation']) ? $manifest['vegetation'] : array();
    $plots = isset($vegetationData['plots']) ? $vegetationData['plots'] : array();
    
    $photoData = isset($manifest['photos']) ? $manifest['photos'] : array();
    $photos = isset($photoData['photos']) ? $photoData['photos'] : array();
    
    // Get ALL raw photos (photoAll) for dynamic filtering
    $photoAll = isset($manifest['photoAll']) ? $manifest['photoAll'] : array();
    
    // Get neighbor lots
    $neighbors = isset($manifest['neighbors']) ? $manifest['neighbors'] : array();
    
    // Get road parcels
    $roadParcels = isset($manifest['roadParcels']) ? $manifest['roadParcels'] : array();
    
    $totalPlots = isset($vegetationData['totalPlots']) ? $vegetationData['totalPlots'] : 0;
    $displayedPhotos = isset($photoData['displayedPhotos']) ? $photoData['displayedPhotos'] : 0;
    $lotArea = isset($lotData['area']) ? $lotData['area'] : 'N/A';
    
    $plotsJSON = json_encode($plots);
    $photosJSON = json_encode($photos);
    $photoAllJSON = json_encode($photoAll);
    $neighborsJSON = json_encode($neighbors);
    $roadParcelsJSON = json_encode($roadParcels);
    $settingsJSON = json_encode(isset($manifest['settings']) ? $manifest['settings'] : array());
    
    ob_start();
    ?>
<!doctype html>
<html>
<head>
  <meta charset="utf-8"/>
  <title>BAL Assessment Report</title>
  <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css"/>
  <script src="https://cdn.jsdelivr.net/npm/@turf/turf@6/turf.min.js"></script>
  <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
  <script src="https://unpkg.com/esri-leaflet@3.0.12/dist/esri-leaflet.js"></script>
  <style>
    * { margin: 0; padding: 0; box-sizing: border-box; }
    body, html { width: 100%; height: 100%; overflow: hidden; font-family: system-ui, -apple-system, sans-serif; }
    #map { width: 100%; height: 100%; }
    .report-header {
      position: absolute; top: 20px; left: 20px; z-index: 1000;
      background: rgba(255,255,255,0.95); padding: 20px; border-radius: 12px;
      box-shadow: 0 4px 20px rgba(0,0,0,0.15); max-width: 400px; backdrop-filter: blur(10px);
    }
    .report-header h1 { font-size: 20px; margin-bottom: 8px; }
    .report-header .address { font-size: 14px; font-weight: 600; margin-bottom: 4px; }
    .report-header .meta { font-size: 12px; color: #666; margin-bottom: 12px; }
    .report-header .stats { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; font-size: 12px; }
    .stat-label { color: #666; }
    .stat-value { font-weight: 700; }
    
    .plot-label-marker { background: none !important; border: none !important; }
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
    .plot-label-slope.upslope { color: #0f766e; }
    .plot-label-slope.downslope { color: #ef4444; }
    .plot-label-line { pointer-events: none; }
    
    .photo-marker-label {
      background: #1d4ed8 !important; border: none !important;
      color: white; width: 24px; height: 24px; border-radius: 50%;
      display: flex; align-items: center; justify-content: center;
      font-weight: 900; font-size: 12px; border: 3px solid white !important;
      box-shadow: 0 2px 8px rgba(0,0,0,0.3);
    }
    
    /* Distance measurement labels */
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
  <div class="report-header">
    <h1>🔥 BAL Assessment Report</h1>
    <div class="address"><?php echo htmlspecialchars($address); ?></div>
    <div class="meta">Generated: <?php echo $generatedAt; ?></div>
    <div class="stats">
      <div><span class="stat-label">Plots:</span> <span class="stat-value"><?php echo $totalPlots; ?></span></div>
      <div><span class="stat-label">Photos:</span> <span class="stat-value"><?php echo $displayedPhotos; ?></span></div>
      <div><span class="stat-label">Area:</span> <span class="stat-value"><?php echo $lotArea; ?> m²</span></div>
      <div><span class="stat-label">Coords:</span> <span class="stat-value"><?php echo $coords['lat']; ?>, <?php echo $coords['lng']; ?></span></div>
    </div>
  </div>
  <div id="map"></div>

<script>
const DATA = {
  lot: <?php echo $lotGeometry; ?>,
  plots: <?php echo $plotsJSON; ?>,
  photos: <?php echo $photosJSON; ?>,
  photoAll: <?php echo $photoAllJSON; ?>,
  neighbors: <?php echo $neighborsJSON; ?>,
  roadParcels: <?php echo $roadParcelsJSON; ?>,
  settings: <?php echo $settingsJSON; ?>
};

const imageryUrl = 'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}';
const map = L.map('map', { zoomControl: true, maxZoom: 19 }).setView([<?php echo $lotCentroid['lat']; ?>, <?php echo $lotCentroid['lng']; ?>], 17);
const plotLabelLayer = L.layerGroup().addTo(map);

const layoutObstacleState = {
  photoPins: [],
  photoLines: [],
  distanceLines: [],
  plotLabelAnchors: []
};

L.tileLayer(imageryUrl, { maxZoom: 19, crossOrigin: 'anonymous' }).addTo(map);

L.esri.dynamicMapLayer({ url: 'https://services.slip.wa.gov.au/public/rest/services/SLIP_Public_Services/Cadastre/MapServer', layers: [1], opacity: 0.4 }).addTo(map);
L.esri.dynamicMapLayer({ url: 'https://services.slip.wa.gov.au/public/rest/services/SLIP_Public_Services/Cadastre/MapServer', layers: [4], opacity: 0.6 }).addTo(map);

L.esri.featureLayer({
  url: 'https://public-services.slip.wa.gov.au/public/rest/services/SLIP_Public_Services/Terrain/MapServer/0',
  style: function (feature) {
    const elevation = feature.properties.elevation_m || 0;
    const isMajor = elevation % 10 === 0;
    return { color: '#f59e0b', weight: isMajor ? 2 : 1.2, opacity: isMajor ? 0.9 : 0.65, smoothFactor: 1 };
  }
}).addTo(map);

// Render neighbor lots
if (DATA.neighbors && DATA.neighbors.length > 0) {
  L.geoJSON(DATA.neighbors, {
    style: {
      color: '#94a3b8',
      weight: 1,
      fillColor: '#475569',
      fillOpacity: 0.1
    }
  }).addTo(map);
  console.log('Rendered ' + DATA.neighbors.length + ' neighbor lots');
}

// Render road parcels
if (DATA.roadParcels && DATA.roadParcels.length > 0) {
  let roadCount = 0;
  for (const r of DATA.roadParcels) {
    if (!r || !Array.isArray(r.rings_gps)) continue;
    
    for (const ringSet of r.rings_gps) {
      if (!Array.isArray(ringSet) || ringSet.length < 3) continue;
      
      const latlngs = ringSet
        .map(pt => Array.isArray(pt) ? [pt[0], pt[1]] : null)
        .filter(ll => ll && Number.isFinite(ll[0]) && Number.isFinite(ll[1]));
      
      if (latlngs.length < 3) continue;
      
      L.polygon(latlngs, {
        color: '#cbd5e1',
        weight: 2,
        opacity: 0.9,
        fillColor: '#cbd5e1',
        fillOpacity: 0.20
      }).addTo(map);
      
      roadCount++;
    }
  }
  console.log('Rendered ' + roadCount + ' road parcels');
}


if (DATA.lot) {
  // Create 150m buffer FROM LOT EDGE (not center!) - CRITICAL FIX
  const lotFeature = { type: 'Feature', geometry: DATA.lot };
  const buffer150m = turf.buffer(lotFeature, 150, { units: 'meters' });
  
  // Dark mask OUTSIDE 150m (using turf.mask - same as main app)
  L.geoJSON(turf.mask(buffer150m), { 
    style: { fillColor: '#000', fillOpacity: 0.35, weight: 0, interactive: false } 
  }).addTo(map);
  
  // Lot boundary (blue dashed)
  L.geoJSON(DATA.lot, { 
    style: { color: '#1d4ed8', weight: 3, fill: false, dashArray: '8,8' } 
  }).addTo(map);
  
  // 150m circle (red dashed - same as main app)
  L.geoJSON(buffer150m, { 
    style: { color: '#ee5253', weight: 2, dashArray: '5, 8', fillOpacity: 0 } 
  }).addTo(map);
}

DATA.plots.forEach(plot => {
  L.geoJSON(plot.geometry, {
    style: { color: '#4ade80', weight: 2, fillColor: '#1b4332', fillOpacity: 0.3 }
  }).bindPopup('<strong>Plot ' + plot.plotNumber + '</strong><br>Classification: ' + plot.classification + '<br>Area: ' + plot.area + ' m²<br>Distance: ' + plot.distanceFromSite + ' m').addTo(map);
});

function placePlotLabelsWithForces() {
  plotLabelLayer.clearLayers();
  layoutObstacleState.plotLabelAnchors = [];
  if (!DATA.lot || !DATA.plots?.length) return;

  const lotFeature = { type: 'Feature', geometry: DATA.lot };
  const buffer150m = turf.buffer(lotFeature, 150, { units: 'meters' });
  const circleLineString = turf.polygonToLine(buffer150m);
  const lotCenter = turf.centroid(lotFeature);
  const lotCenterCoords = lotCenter.geometry.coordinates;

  const labelSizePx = { w: 140, h: 70 };
  const halfDiagPx = Math.sqrt((labelSizePx.w / 2) ** 2 + (labelSizePx.h / 2) ** 2);
  const metersPerPx = map.distance(
    map.containerPointToLatLng([0, 0]),
    map.containerPointToLatLng([100, 0])
  ) / 100;
  const minRadiusM = 150 + (halfDiagPx * metersPerPx) + 2;
  const baseRadiusM = minRadiusM + 5;
  const maxRadiusM = minRadiusM + 24;

  const vegBoundaryLines = buildVegetationBoundaryLines({
    type: 'FeatureCollection',
    features: DATA.plots.map(plot => ({ type: 'Feature', geometry: plot.geometry, properties: {} }))
  });

  const toLatLng = (angle, radiusM) => {
    const bearing = ((angle * 180 / Math.PI) + 360) % 360;
    const dest = turf.destination(lotCenter, radiusM / 1000, bearing, { units: 'kilometers' });
    return L.latLng(dest.geometry.coordinates[1], dest.geometry.coordinates[0]);
  };

  const nodes = DATA.plots.map((plot) => {
    const plotCenter = turf.point([plot.centroid.lng, plot.centroid.lat]);
    const nearestOnCircle = turf.nearestPointOnLine(circleLineString, plotCenter, { units: 'meters' });
    const anchorCoords = nearestOnCircle.geometry.coordinates;
    return {
      plot,
      angle: Math.atan2(anchorCoords[1] - lotCenterCoords[1], anchorCoords[0] - lotCenterCoords[0]),
      radiusM: baseRadiusM,
      vx: 0,
      vy: 0,
      latLng: null
    };
  });

  const avoidPoints = [...layoutObstacleState.photoPins];
  const avoidLines = [...layoutObstacleState.photoLines, ...layoutObstacleState.distanceLines];

  for (let iter = 0; iter < 22; iter++) {
    for (const n of nodes) {
      n.latLng = toLatLng(n.angle, n.radiusM);

      // Keep labels close to their own plot direction and 150m ring.
      const target = turf.point([n.plot.centroid.lng, n.plot.centroid.lat]);
      const nearCircle = turf.nearestPointOnLine(circleLineString, target, { units: 'meters' });
      const tc = nearCircle.geometry.coordinates;
      const targetAngle = Math.atan2(tc[1] - lotCenterCoords[1], tc[0] - lotCenterCoords[0]);
      let da = targetAngle - n.angle;
      while (da > Math.PI) da -= 2 * Math.PI;
      while (da < -Math.PI) da += 2 * Math.PI;
      n.vx += da * 0.06;
      n.vy += (baseRadiusM - n.radiusM) * 0.05;

      // Repulse from photo pins + key points.
      for (const p of avoidPoints) {
        const d = map.distance(n.latLng, p);
        if (d > 42) continue;
        const push = (42 - d) / 42;
        const bearingFromCenter = turf.bearing(lotCenter, turf.point([p.lng, p.lat])) * Math.PI / 180;
        n.vx += Math.sin(n.angle - bearingFromCenter) * 0.09 * push;
        n.vy += 1.2 * push;
      }

      // Repulse from distance/photo lines.
      for (const line of avoidLines) {
        const nearest = turf.nearestPointOnLine(line, turf.point([n.latLng.lng, n.latLng.lat]), { units: 'meters' });
        const d = Number(nearest?.properties?.dist);
        if (!Number.isFinite(d) || d > 36) continue;
        const push = (36 - d) / 36;
        n.vy += 1.0 * push;
        const c = nearest.geometry.coordinates;
        const obstacleAngle = Math.atan2(c[1] - lotCenterCoords[1], c[0] - lotCenterCoords[0]);
        n.vx += Math.sin(n.angle - obstacleAngle) * 0.07 * push;
      }

      // Repulse from vegetation polygons.
      const nearestVeg = nearestOnLines(turf.point([n.latLng.lng, n.latLng.lat]), vegBoundaryLines);
      if (Number.isFinite(nearestVeg.distM) && nearestVeg.distM < 30) {
        n.vy += ((30 - nearestVeg.distM) / 30) * 1.0;
      }
    }

    for (let i = 0; i < nodes.length; i++) {
      for (let j = i + 1; j < nodes.length; j++) {
        const a = nodes[i], b = nodes[j];
        const d = map.distance(a.latLng, b.latLng);
        if (d > 48) continue;
        const push = (48 - d) / 48;
        let da = a.angle - b.angle;
        while (da > Math.PI) da -= 2 * Math.PI;
        while (da < -Math.PI) da += 2 * Math.PI;
        const dir = da >= 0 ? 1 : -1;
        a.vx += 0.08 * push * dir;
        b.vx -= 0.08 * push * dir;
        a.vy += 1.1 * push;
        b.vy += 1.1 * push;
      }
    }

    for (const n of nodes) {
      n.angle += n.vx;
      n.radiusM = Math.max(minRadiusM, Math.min(maxRadiusM, n.radiusM + n.vy));
      n.vx *= 0.55;
      n.vy *= 0.55;
    }
  }

  for (const n of nodes) {
    const plot = n.plot;
    const labelLatLng = toLatLng(n.angle, n.radiusM);
    const centroidLatLng = L.latLng(plot.centroid.lat, plot.centroid.lng);
    layoutObstacleState.plotLabelAnchors.push(labelLatLng);

    L.polyline([labelLatLng, centroidLatLng], { color: '#ffffff', weight: 2.5, opacity: 0.8, dashArray: '3,6', className: 'plot-label-line' }).addTo(plotLabelLayer);

    let labelHTML;
    if (plot.distanceFromSite > 100) {
      labelHTML = '<div class="plot-label-box"><div class="plot-label-number">Plot ' + plot.plotNumber + '</div><div class="plot-label-class">Exclusion 2.2.3.2 A</div></div>';
    } else {
      const classification = plot.classification === 'Class A Forest' ? 'Flame Zone' : plot.classification;
      labelHTML = '<div class="plot-label-box"><div class="plot-label-number">Plot ' + plot.plotNumber + '</div><div class="plot-label-class">' + classification + '</div><div class="plot-label-slope downslope">Downslope/5 Degrees</div></div>';
    }

    L.marker(labelLatLng, { icon: L.divIcon({ className: 'plot-label-marker', html: labelHTML, iconSize: [140, 70], iconAnchor: [70, 35] }), interactive: false }).addTo(plotLabelLayer);
  }
}

if (DATA.lot && DATA.plots.length > 0) {
  const lotFeature = { type: 'Feature', geometry: DATA.lot };
  const vegGeo = {
    type: 'FeatureCollection',
    features: DATA.plots.map(plot => ({
      type: 'Feature',
      geometry: plot.geometry,
      properties: {}
    }))
  };
  drawDistanceMeasurements(vegGeo, lotFeature);
}

// ============================================================================
// HELPER FUNCTIONS FOR DYNAMIC PHOTO FILTERING
// ============================================================================

function buildLotBoundaryLines(lotFeature) {
  const lines = [];
  try {
    if (!lotFeature?.geometry) return { type: 'FeatureCollection', features: [] };
    
    const geom = lotFeature.geometry;
    if (geom.type === 'Polygon') {
      const line = turf.polygonToLine(lotFeature);
      if (line.type === 'FeatureCollection') {
        lines.push(...line.features);
      } else if (line.type === 'Feature') {
        lines.push(line);
      }
    } else if (geom.type === 'MultiPolygon') {
      for (const polyCoords of geom.coordinates) {
        const poly = turf.polygon(polyCoords);
        const line = turf.polygonToLine(poly);
        if (line.type === 'FeatureCollection') {
          lines.push(...line.features);
        } else if (line.type === 'Feature') {
          lines.push(line);
        }
      }
    }
  } catch (e) {
    console.error('Error building lot boundary lines:', e);
  }
  return { type: 'FeatureCollection', features: lines };
}

function drawDistanceMeasurements(vegGeo, lotFeature) {
  if (!vegGeo?.features?.length || !lotFeature?.geometry) {
    console.log('Distance measurements: missing vegetation or lot data');
    return;
  }

  try {
    const lotBoundary = buildLotBoundaryLines(lotFeature);

    if (!lotBoundary.features.length) {
      console.log('Distance measurements: could not derive lot boundary');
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
          
          // Yellow dashed line
          L.polyline([fromLL, toLL], {
            color: '#f59e0b',
            weight: 2,
            opacity: 0.8,
            dashArray: '4,4'
          }).addTo(map);
          layoutObstacleState.distanceLines.push(turf.lineString([[fromLL.lng, fromLL.lat], [toLL.lng, toLL.lat]]));
          
          // Circle marker at lot edge
          L.circleMarker(fromLL, {
            radius: 3,
            weight: 1,
            color: '#ffffff',
            fillColor: '#f59e0b',
            fillOpacity: 1
          }).addTo(map);
          
          // Circle marker at vegetation edge
          L.circleMarker(toLL, {
            radius: 3,
            weight: 1,
            color: '#ffffff',
            fillColor: '#f59e0b',
            fillOpacity: 1
          }).addTo(map);
          
          // Distance label at midpoint
          const midLat = (fromLL.lat + toLL.lat) / 2;
          const midLng = (fromLL.lng + toLL.lng) / 2;
          const distLabel = Math.round(shortestDist) + 'm';
          
          L.marker([midLat, midLng], {
            icon: L.divIcon({
              className: '',
              html: '<div class="distance-label">' + distLabel + '</div>',
              iconSize: [40, 20],
              iconAnchor: [20, 10]
            })
          }).addTo(map);
          
          measurementCount++;
        }
      } catch (e) {
        console.error('Error processing vegetation feature:', e);
      }
    }

    console.log('Drew ' + measurementCount + ' distance measurements');
  } catch (e) {
    console.error('Distance measurements error:', e);
  }
}

function makeArrowIcon(headingDeg) {
  const size = 16;
  const half = size / 2;
  const tipY = 2;
  const baseY = size - 2;
  const svg = `<svg width="${size}" height="${size}" xmlns="http://www.w3.org/2000/svg" style="transform:rotate(${headingDeg}deg)">
    <polygon points="${half},${tipY} ${size-2},${baseY} ${half},${baseY-3} ${2},${baseY}" 
             fill="#60a5fa" stroke="#1e3a8a" stroke-width="1"/>
  </svg>`;
  return L.divIcon({
    html: svg,
    className: '',
    iconSize: [size, size],
    iconAnchor: [half, half]
  });
}

function buildVegetationBoundaryLines(vegGeo) {
  const lines = [];
  try {
    for (const f of vegGeo.features) {
      if (!f?.geometry) continue;
      const poly = f.geometry.type === 'Polygon' ? f : 
                   (f.geometry.type === 'MultiPolygon' ? turf.multiPolygon(f.geometry.coordinates) : null);
      if (!poly) continue;
      const line = turf.polygonToLine(poly);
      if (line.type === 'FeatureCollection') {
        lines.push(...line.features);
      } else if (line.type === 'Feature') {
        lines.push(line);
      }
    }
  } catch (e) {
    console.error('Error building boundary lines:', e);
  }
  return { type: 'FeatureCollection', features: lines };
}

function nearestOnLines(pt, linesGeo) {
  let bestDist = Infinity;
  let bestNearest = null;
  
  try {
    for (const lineFeature of linesGeo.features) {
      if (!lineFeature?.geometry) continue;
      const n = turf.nearestPointOnLine(lineFeature, pt, { units: 'meters' });
      const d = n?.properties?.dist;
      if (Number.isFinite(d) && d < bestDist) {
        bestDist = d;
        bestNearest = n;
      }
    }
  } catch (e) {
    console.error('Error finding nearest point:', e);
  }
  
  return { distM: bestDist, nearest: bestNearest };
}

// ============================================================================
// DYNAMIC PHOTO FILTERING (SAME AS MAIN APP)
// ============================================================================

function filterAndDisplayPhotos() {
  // Check if we have photoAll (new format) or fall back to filtered photos (old format)
  let rawPhotos = [];
  
  if (DATA.photoAll && DATA.photoAll.length > 0) {
    rawPhotos = DATA.photoAll;
    console.log(`Using ${rawPhotos.length} raw photos from photoAll`);
  } else if (DATA.photos && DATA.photos.length > 0) {
    // Fallback for old saves - convert filtered photos to raw format
    rawPhotos = DATA.photos.map(p => ({
      ref: p.reference || p.imageUrl || '',
      lat: p.coordinates.lat,
      lng: p.coordinates.lng
    }));
    console.log(`Old save format - using ${rawPhotos.length} filtered photos as raw photos`);
  } else {
    console.log('No photos to display');
    return;
  }
  
  if (!DATA.plots || DATA.plots.length === 0) {
    console.log('No vegetation plots to filter photos against');
    return;
  }
  
  // Build vegetation geometry
  const vegGeo = {
    type: 'FeatureCollection',
    features: DATA.plots.map(plot => ({
      type: 'Feature',
      geometry: plot.geometry,
      properties: {}
    }))
  };
  
  // Build boundary lines
  const boundaryLines = buildVegetationBoundaryLines(vegGeo);
  
  if (!boundaryLines.features || boundaryLines.features.length === 0) {
    console.log('Could not create vegetation boundary lines');
    return;
  }
  
  // Get max distance from settings (default 20m)
  const maxDistM = DATA.settings?.photoMaxDistM || 20;
  
  let photoCounter = 1;
  const filteredPhotos = [];
  
  // Filter each photo
  for (const photo of rawPhotos) {
    const pt = turf.point([photo.lng, photo.lat]);
    const result = nearestOnLines(pt, boundaryLines);
    
    // Only keep photos within max distance
    if (!Number.isFinite(result.distM) || result.distM > maxDistM) {
      continue;
    }
    
    const n = result.nearest;
    const nLng = n?.geometry?.coordinates?.[0];
    const nLat = n?.geometry?.coordinates?.[1];
    
    // Calculate heading
    let heading = 0;
    try {
      const b = turf.bearing(pt, n);
      heading = (b + 360) % 360;
    } catch (e) {}
    
    filteredPhotos.push({
      number: photoCounter++,
      ref: photo.ref,
      lat: photo.lat,
      lng: photo.lng,
      heading: heading,
      distM: result.distM,
      nearestLat: nLat,
      nearestLng: nLng
    });
  }
  
  console.log(`Filtered ${filteredPhotos.length} photos from ${rawPhotos.length} total (max dist: ${maxDistM}m)`);
  
  // Display filtered photos with arrows
  filteredPhotos.forEach(photo => {
    const ll = L.latLng(photo.lat, photo.lng);
    
    // Numbered marker
    const marker = L.marker(ll, {
      icon: L.divIcon({
        className: '',
        html: `<div class="photo-marker-label">${photo.number}</div>`,
        iconSize: [24, 24],
        iconAnchor: [12, 12]
      })
    });
    
    marker.bindPopup(
      `<strong>Photo ${photo.number}</strong><br>` +
      `Heading: ${Math.round(photo.heading)}°<br>` +
      `Distance: ${Math.round(photo.distM * 10) / 10} m`
    );
    
    marker.addTo(map);
    layoutObstacleState.photoPins.push(ll);
    
    // Arrow line and head
    if (Number.isFinite(photo.nearestLat) && Number.isFinite(photo.nearestLng)) {
      const toLL = L.latLng(photo.nearestLat, photo.nearestLng);
      
      // Dashed line
      L.polyline([ll, toLL], {
        color: '#60a5fa',
        weight: 2,
        opacity: 0.75,
        dashArray: '6,6'
      }).addTo(map);
      layoutObstacleState.photoLines.push(turf.lineString([[ll.lng, ll.lat], [toLL.lng, toLL.lat]]));
      layoutObstacleState.photoPins.push(toLL);
      
      // Arrow head
      L.marker(toLL, {
        icon: makeArrowIcon(photo.heading),
        interactive: false
      }).addTo(map);
    }
  });
}

function fitReportMapForExport() {
  if (!DATA.lot) return;

  const lotFeature = { type: 'Feature', geometry: DATA.lot };
  const buffer250m = turf.buffer(lotFeature, 250, { units: 'meters' }); // 150m ring + 100m breathing room
  const bbox = turf.bbox(buffer250m);
  const bounds = L.latLngBounds([[bbox[1], bbox[0]], [bbox[3], bbox[2]]]);

  for (const ll of layoutObstacleState.plotLabelAnchors || []) {
    if (ll && Number.isFinite(ll.lat) && Number.isFinite(ll.lng)) bounds.extend(ll);
  }

  const obstaclePts = [...(layoutObstacleState.photoPins || [])];
  for (const ll of obstaclePts) {
    if (ll && Number.isFinite(ll.lat) && Number.isFinite(ll.lng)) bounds.extend(ll);
  }

  map.fitBounds(bounds, {
    paddingTopLeft: [60, 60],
    paddingBottomRight: [60, 60],
    maxZoom: 18
  });
}

// Run photo filtering and layout after map loads
setTimeout(() => {
  filterAndDisplayPhotos();
  placePlotLabelsWithForces();
  fitReportMapForExport();

  // One follow-up fit after layout settles to avoid clipped labels near edges.
  setTimeout(() => fitReportMapForExport(), 250);
}, 100);
</script>
</body>
</html>
<?php
    return ob_get_clean();
}
?>
