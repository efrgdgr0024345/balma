# GIS Pro - Precision Risk Audit

## Multi-File Project Structure

This project has been organized into separate files for better maintainability and code organization.

### File Organization

```
gis-pro/
├── index.html          # Main HTML structure
├── styles.css          # All CSS styles
├── app-core.js         # Core utilities and state management
├── app-map.js          # Map initialization and geometry processing
└── app-api.js          # API interactions and audit flow
```

### File Descriptions

#### **index.html**
- Main HTML document
- Contains the UI structure (sidebar, controls, map container)
- Loads external dependencies (Leaflet, Turf.js, ESRI Leaflet)
- References the three JavaScript modules in order

#### **styles.css**
- Complete stylesheet for the application
- Technical/regulatory cartography theme
- Responsive design rules
- Custom Leaflet overrides
- UI component styles (buttons, cards, status board, etc.)

#### **app-core.js**
Core functionality and utilities:
- Logging system (`log()`)
- Global state variables (lots, vegetation, photos)
- Utility functions (`safeNum()`, `fmtArea()`, `fmtM()`)
- Local storage persistence
- Hover box helpers
- Photo hover preview
- Address bar UI
- Crosshair tracking
- Manual lot exclusion logic
- Spectral update scheduling

#### **app-map.js**
Map and geometry operations:
- Custom Leaflet layers:
  - `L.VegetationMask` - Spectral vegetation detection tile layer
  - `L.WACadastreTileLayer` - Western Australia cadastre overlay
- Map initialization and layer groups
- Cadastre layer management
- Geometry helper functions:
  - Union, explode, filter polygons
  - Merge nearby vegetation
  - Cut roads/lots from vegetation
- Spectral exclusion updates
- Lot interaction (hover and click events)
- Layer toggles
- Sensitivity slider

#### **app-api.js**
API interactions and main workflows:
- Address lookup API integration
- Road parcels API integration
- Photo API integration
- Photo processing and filtering
- Distance measurements (lot edge to vegetation)
- Vegetation boundary line generation
- Right-click pinpoint functionality
- Main audit initialization flow (`startAuditAt()`)
- Risk blocks calculation

### Load Order

**Critical:** The JavaScript files must be loaded in this specific order (all after Leaflet is loaded):

1. **Leaflet.js** - Must load first (provides `L` global)
2. **Turf.js** - Geospatial analysis library
3. **ESRI Leaflet** - ESRI services integration
4. **app-core.js** - Defines global state, utilities, and UI helpers
5. **app-map.js** - Creates the map and layer structures (depends on Leaflet + core)
6. **app-api.js** - Handles API calls and workflows (depends on all above)

All scripts are loaded at the end of `<body>` to ensure the DOM is ready.

### Dependencies

External libraries loaded from CDN:
- Leaflet 1.9.4 (mapping library)
- Turf.js 6.x (geospatial analysis)
- ESRI Leaflet 3.0.10 (ESRI services integration)

External tile services:
- ESRI World Imagery (base satellite imagery)
- WA SLIP Terrain (2-metre contour lines for Western Australia)
- WA Landgate SLIP (Western Australia cadastre)

### Key Features

- **Spectral Vegetation Detection**: Custom tile layer that processes satellite imagery in real-time
- **Automatic Plot Labeling**: Auto-generates labels for vegetation plots with classification and slope info
- **Report Generation**: One-click export of all audit data (map, photos, vegetation plots) ready for automated reporting
- **Real-time Parameter Updates**: MIN LOT AREA and MIN VEG PLOT changes auto-redraw vegetation layer
- **Multi-Source Data Integration**: Combines cadastre, contours, roads, and street-level photos
- **2-Metre Contour Lines**: WA Government SLIP service with elevation data (major/minor line styling)
- **Interactive Lot Management**: Click lots to exclude from red highlighting
- **Photo-to-Vegetation Mapping**: Automatically filters and orients photos toward vegetation
- **Distance Measurements**: Calculates shortest distance from lot boundary to vegetation
- **Real-time Processing**: Stream-based data loading for large datasets

### API Endpoints

The application communicates with these backend services:
- `addresslookup.php` - Address geocoding
- `road.php` - Road parcel geometry
- `photoapi.php` - Street-level photo metadata
- `stream_worker.php` - Server-sent events for lot/neighbor data
- `hull_worker.php` - Vegetation polygon processing

WA Government SLIP services:
- `Locate/MapServer/4` - Cadastre boundaries
- `Terrain/MapServer/0` - 2-metre elevation contours

### Contour Lines Detail

The 2-metre contour layer provides:
- **Data source**: WA Department of Primary Industries and Regional Development (DPIRD-072)
- **Resolution**: 2-metre elevation intervals
- **Geometry**: Polylines (vector lines, not raster tiles)
- **Loading**: Automatically loads when you click "BAL AUDIT", after the map zooms to the lot area
- **Viewport-based**: Only loads contours for the visible map area (efficient data loading)
- **Styling**: 
  - Major contours (every 10m): Thicker (2px), bright yellow/amber lines at 90% opacity
  - Minor contours (every 2m): Thinner (1.2px), bright yellow/amber lines at 65% opacity
- **Interactive**: Hover over contours to see elevation in metres
- **Display field**: `elevation_m` (elevation in metres above sea level)
- **Toggle**: Can be turned on/off using the "Contour Lines (2m WA)" checkbox

### Parameter Controls

**VEG SENSITIVITY (GLI)**: Adjusts the Green Leaf Index threshold for vegetation detection (5-50)
- Higher = more sensitive, detects more vegetation (may include false positives)
- Lower = less sensitive, only strong vegetation signals
- Changes redraw immediately

**MIN LOT AREA (m²)**: Minimum lot size to show vegetation red pixels
- Lots smaller than this value are excluded from red highlighting
- Default: 1200 m²
- **Auto-redraw**: Changes immediately update red pixel exclusions

**MIN VEG PLOT (m²)**: Minimum vegetation plot size to display
- Vegetation areas smaller than this are filtered out
- Default: 50 m²
- **Auto-redraw**: Changes immediately update red pixel filtering

**MERGE DIST (m)**: Distance to merge nearby vegetation plots
- Vegetation patches within this distance are merged together
- Default: 1.5 m
- Applied when clicking "CALCULATE RISK BLOCKS" (does not auto-redraw)

**PHOTO EDGE MAX (m)**: Maximum distance from vegetation edge to show photos
- Photos further than this from vegetation boundaries are hidden
- Default: 20 m
- **Auto-redraw**: Changes immediately update photo filtering

**PHOTO SEARCH R (m)**: Radius to search for street-level photos
- Default: 150 m from lot boundary
- Applied when audit initializes

### Plot Labeling System

After clicking "CALCULATE RISK BLOCKS", vegetation plots are automatically labeled with:

**Label Contents:**
- **Plot Number**: Sequential numbering (Plot 1, Plot 2, etc.)
- **Classification**: Conditional based on distance from lot center:
  - **≤100m from site**: "Class A Forest" with slope information
    - **Upslope/0 Degrees** (teal text): Plot is north of lot center
    - **Downslope/5 Degrees** (red text): Plot is south of lot center
  - **>100m from site**: "Exclusion 2.2.3.2 A" (no slope info displayed)

**Label Examples:**

*For plots ≤100m from lot center:*
```
Plot 1
Class A Forest
Upslope/0 Degrees
```

*For plots >100m from lot center:*
```
Plot 2
Exclusion 2.2.3.2 A
```

**Label Positioning:**
- Labels positioned at the **shortest distance** from each plot to the 150m circle edge
- Placed ~70m beyond the circle boundary for clarity
- Thicker white lines (2.5px) connect each label to its plot centroid
- Smart collision avoidance spreads labels that would overlap
- Minimizes line crossing by using shortest paths

**Visual Design:**
- White boxes with left-aligned text and tight padding (6px 10px)
- Black text for plot numbers and classification
- Color-coded slope indicators (teal = upslope, red = downslope) for plots ≤100m
- Subtle shadow for readability against any background
- Non-interactive (won't interfere with other map interactions)

**Toggle:** Can be turned on/off using the "Plot Labels (Auto)" checkbox

**Note:** Current slope determination is simplified (north = upslope, south = downslope). Production version would query an elevation API or analyze contour line intersections for accurate slope classification.

### Report Generation

Click **"GENERATE REPORT"** to save all audit data server-side in the `projects/` folder.

**What Gets Saved:**

1. **Project Manifest** (`project_manifest.json`)
   - Complete project metadata
   - Lot information and properties
   - All vegetation plot data with classifications
   - Photo metadata with locations and headings
   - Settings used for the audit

2. **Photo Data** (`photo_metadata.json`)
   - All displayed photos with metadata
   - Coordinates, headings, and distances
   - Image URLs for retrieval
   - Summary statistics

3. **README** (`README.md`)
   - Human-readable project summary
   - Quick reference for all plots and photos
   - Settings documentation

4. **Map Screenshot** (`map_screenshot.png`)
   - Current map view capture
   - Shows all visible layers at time of export

5. **Interactive Index** (`index.html`)
   - Web-based project viewer
   - Quick access to all files
   - Statistics dashboard

**Workflow:**
1. Complete your audit (run BAL AUDIT and CALCULATE RISK BLOCKS)
2. Click "GENERATE REPORT"
3. Files are saved server-side to `projects/[address]_[timestamp]/`
4. Confirmation dialog shows folder path
5. Click "OK" to open the project folder in a new tab

**Server-Side Storage:**
All files are automatically organized in:
```
projects/
└── 505_GREAT_EASTERN_HWY_GREENMOUNT_2026-01-28_12-30-45/
    ├── project_manifest.json
    ├── photo_metadata.json
    ├── map_screenshot.png
    ├── README.md
    ├── index.html
    └── photos/
```

**Folder Naming:**
Folders are named with address and timestamp for easy organization:
- `505_GREAT_EASTERN_HWY_GREENMOUNT_2026-01-28_12-30-45`

**Data Structure:**
The manifest JSON includes:
- `projectName`, `address`, `coordinates`
- `settings` - all parameter values used
- `lot` - main lot geometry and properties
- `vegetation.plots[]` - array of all vegetation plots with:
  - Plot number, classification, area
  - Centroid coordinates
  - Distance from site
  - Full GeoJSON geometry
- `photos.photos[]` - array of all displayed photos with:
  - Photo number, reference ID
  - Coordinates, heading, distance to vegetation
  - Image URL for retrieval

**PHP Endpoint:**
Report generation is handled by `save_report.php` which:
- Creates the project directory structure
- Saves all JSON and text files
- Decodes and saves the map screenshot
- Generates an interactive HTML index
- Returns the folder path for confirmation

### Browser Compatibility

Requires modern browser with:
- ES6+ JavaScript support
- Canvas API (for vegetation processing)
- Server-Sent Events (SSE)
- localStorage API

### Development Notes

- The project uses no build tools - just vanilla JavaScript
- All dependencies are loaded from CDN
- State is managed through global variables
- Event handlers are attached directly to DOM elements
- Debouncing is used for expensive operations (spectral updates, photo filtering)

## Send vegetation to Survey Desk

Calculate or load the plots. Finish any brush edits with **Update vegetation plots**. Choose **Drone planner** on the toolbar or **Plan drone routes** in Vegetation. The new tab opens the Survey Desk 2.1 installation on easyai.com.au. Sign in there if prompted. The default export includes every plot. Select a plot for a separate KML file.

The HTTPS form in drone-planner.js sends the current polygon coordinates, plot numbers, vegetation classifications and World Imagery reference. It omits the address, photos, PIN and other project fields. Only send assessments you are authorised to share with that host. The planner requests imagery tiles from Esri and creates a ground-track preview for pilot review. No aircraft commands are issued.
