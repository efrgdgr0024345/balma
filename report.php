<?php
declare(strict_types=1);

/**
 * report.php — AS 3959 BAL Assessment Report (Single-file, vanilla JS)
 * UPDATED (this revision):
 * - Embed live BAL map (map_only.php) into Page 2 Site Plan area using project=... URL
 * - Added CSP directive: frame-src 'self' (explicitly allow same-origin iframe)
 */

header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: geolocation=(), microphone=(), camera=()');

$csp = [
  "default-src 'self'",
  "base-uri 'self'",
  "frame-ancestors 'self'",
  "frame-src 'self'", // ✅ allow same-origin iframe embed (map_only.php)
  "form-action 'self'",
  "script-src 'self' 'unsafe-inline' https://cdn.tailwindcss.com",
  "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com https://cdn.tailwindcss.com",
  "font-src 'self' https://fonts.gstatic.com data:",
  "img-src 'self' https: data:",
  "connect-src 'self'",
];
header('Content-Security-Policy: ' . implode('; ', $csp));

const APP_VERSION = '1.6';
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
  'Exclusion - Low Threat',
  'Exclusion 2.2.3.2 A',
  'Exclusion 2.2.3.2 B',
  'Exclusion 2.2.3.2 C',
  'Exclusion 2.2.3.2 D',
  'Exclusion 2.2.3.2 E(i)',
  'Exclusion 2.2.3.2 E(ii)',
  'Exclusion 2.2.3.2 F'
];
$BAL_LEVELS = ['BAL-LOW','BAL-12.5','BAL-19','BAL-29','BAL-40','BAL-FZ'];

function h(?string $s): string {
  return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function safe_project(string $p): string {
  return preg_replace('/[^a-zA-Z0-9_\-]/', '', $p);
}

function read_project_json(string $project): array {
  if ($project === '') return [];

  // Preferred location after project storage consolidation.
  $path = __DIR__ . "/projects/{$project}/projectdetails.json";

  // Backward compatibility for older deployments that stored directly under root.
  if (!is_file($path)) {
    $legacyPath = __DIR__ . "/{$project}/projectdetails.json";
    $path = is_file($legacyPath) ? $legacyPath : '';
  }

  if ($path === '' || !is_file($path)) return [];
  $raw = file_get_contents($path);
  $j = json_decode((string)$raw, true);
  return (json_last_error() === JSON_ERROR_NONE && is_array($j)) ? $j : [];
}

function normalize_for_ui(array $src): array {
  $ui = [
    'address' => [
      'unit' => (string)($src['address']['unit'] ?? ''),
      'streetNo' => (string)($src['address']['street_no'] ?? ''),
      'lotNo' => (string)($src['address']['lot_no'] ?? ''),
      'streetName' => (string)($src['address']['street_name'] ?? ''),
      'suburb' => (string)($src['address']['suburb'] ?? ''),
      'state' => (string)($src['address']['state'] ?? ''),
      'postcode' => (string)($src['address']['postcode'] ?? ''),
    ],
    'details' => [
      'lga' => (string)($src['address']['lga'] ?? ''),
      'bcaClass' => (string)($src['building']['bca_class'] ?? ''),
      'useOfBuilding' => (string)($src['building']['use'] ?? ''),
      'description' => (string)($src['building']['description'] ?? ''),
    ],
    'reportInfo' => [
      'jobNumber' => (string)($src['report']['job_number'] ?? ''),
      'version' => (string)($src['report']['version'] ?? APP_VERSION),
      'assessmentDate' => (string)($src['report']['assessment_date'] ?? ''),
      'reportDate' => (string)($src['report']['report_date'] ?? DEFAULT_REPORT_DATE),
    ],
    'practitioner' => [
      'name' => (string)($src['practitioner']['name'] ?? ''),
      'company' => (string)($src['practitioner']['company'] ?? ''),
    ],
    'fdi' => (string)($src['fdi'] ?? ''),
    'balAnalysis' => [],
    'determinedBal' => (string)($src['determined_bal'] ?? ''),
    'shielding' => [
      'applies' => (bool)($src['shielding']['applies'] ?? false),
      'elevations' => (string)($src['shielding']['elevations'] ?? ''),
    ],
    'plots' => [],
    'photos' => [],
    'appendix' => [
      'drawingDescription' => (string)($src['appendix']['plans_description'] ?? ''),
      'jobNumber' => (string)($src['report']['job_number'] ?? ''),
      'revision' => (string)($src['appendix']['revision'] ?? ''),
      'dateOfRevision' => (string)($src['appendix']['date_of_revision'] ?? ''),
      'additionalNotes' => (string)($src['appendix']['additional_notes'] ?? ''),
    ],
  ];

  // Build plots array from source data (plot1, plot2, plot3, etc.)
  $plotNum = 1;
  while (true) {
    $k = "plot{$plotNum}";
    if (!isset($src[$k]) || !is_array($src[$k])) {
      break;
    }

    $p = $src[$k];
    $ui['plots'][] = [
      'plotNumber' => (string)$plotNum,
      'classification' => (string)($p['classification'] ?? ''),
      'description' => (string)($p['description'] ?? ''),
      'effectiveSlope' => (string)($p['effective_slope'] ?? ''),
      'separationDistance' => (string)($p['separation_distance'] ?? ''),
      'photoNumbers' => isset($p['photo_numbers']) && is_array($p['photo_numbers']) ? $p['photo_numbers'] : [],
    ];

    $ui['balAnalysis'][] = [
      'plot' => (string)$plotNum,
      'classification' => (string)($p['classification'] ?? ''),
      'slope' => (string)($p['effective_slope'] ?? ''),
      'separation' => (string)($p['separation_distance'] ?? ''),
      'bal' => (string)($p['bal'] ?? ''),
    ];

    $plotNum++;
  }

  // Build photos array from photos_filtered
  if (isset($src['photos_filtered']) && is_array($src['photos_filtered'])) {
    foreach ($src['photos_filtered'] as $photo) {
      $ui['photos'][] = [
        'photoNumber' => (int)($photo['photo_number'] ?? 0),
        'plotNumber' => (int)($photo['plot_number'] ?? 0),
        'photoUrl' => (string)($photo['url'] ?? ''),
        'photoHeading' => (float)($photo['heading'] ?? 0),
        'photoDescription' => '',
      ];
    }
  }

  if ($ui['reportInfo']['version'] === '') $ui['reportInfo']['version'] = APP_VERSION;
  if ($ui['reportInfo']['reportDate'] === '') $ui['reportInfo']['reportDate'] = DEFAULT_REPORT_DATE;

  return $ui;
}

$project = safe_project($_GET['project'] ?? '');
$projectRaw = read_project_json($project);
$serverData = $projectRaw ? normalize_for_ui($projectRaw) : null;

$storageKey = 'as3959_bal_report_v' . APP_VERSION . ($project ? ('__' . $project) : '');

?><!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>AS 3959 BAL Assessment Report</title>

  <script src="https://cdn.tailwindcss.com"></script>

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
    @page { size: A4; margin: 0; }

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
         
          </div>
          <div class="w-2/3 pl-4 flex flex-col items-end">
            <div class="flex gap-4 text-[10px] text-gray-600 mb-2">
              <span class="text-red-600">Fire Protection Association Australia</span>
              <span>Life Property Environment</span>
            </div>
            <div class="w-full h-48 bg-gray-100 mb-2 overflow-hidden relative">
              <img src="ban.png" class="object-cover w-full h-full opacity-80" alt="Property Header" />
            </div>

          </div>
        </div>
        
        
        
        
        
        
        
        
        
        

        <h2 class="text-3xl font-bold text-center mb-4 uppercase tracking-tighter">AS 3959 BAL Assessment Report</h2>

        <p class="text-[11px] mb-4 text-justify leading-relaxed">
          This report has been prepared by an Accredited BPAD Practitioner using the Simplified Procedure (Method 1) as
          detailed in Section 2 of AS 3959-2018. Consideration has been given to the conditions and factors evident on the
          date of the assessment, including vegetation and slope.
          FPA Australia makes no warranties as to the accuracy of the information provided in the report. All enquiries related
          to the information and conclusions presented in this report must be made to the BPAD Accredited Practitioner.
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
              <div class="mt-4 w-40 h-40 border border-dashed border-gray-300 bg-gray-50 flex items-center justify-center text-[10px] text-gray-400 text-center p-4">
                Practitioner Logo / Photo
              </div>
            </div>
          </div>
          <div class="relative p-2 flex flex-col justify-end items-center">
            <div class="border-t border-gray-400 w-4/5 pt-1 text-center">
              <span class="text-[9px] uppercase font-bold text-gray-500">Authorised Practitioner Stamp</span>
            </div>
          </div>
        </div>

        <div class="bg-gray-50 p-2 mt-4 text-[10px] text-justify text-gray-600 italic border border-gray-200">
          Reliance on the assessment and determination of the Bushfire Attack Level contained in this report should not extend beyond a period of 12 months from the date of issue of the report. If this report was issued more than 12 months ago, it is recommended that the validity of the determination be confirmed with the Accredited Practitioner and where required an updated report issued.
        </div>
      </div>

      <div class="mt-4 pt-2 border-t border-gray-200 flex justify-between text-[10px] text-gray-500 italic">
        <span class="tracking-widest">V e r . <?=h(APP_VERSION)?></span>
        <span>P a g e | 1</span>
      </div>
    </div>

    <!-- PAGE 2 -->
    <div class="a4-page flex flex-col page-break" data-page="2">
      <div class="flex-grow">
        <div class="bg-[#E31F26] text-white px-3 py-1 text-lg font-bold mb-4 w-fit">BAL Assessment Report</div>
        <h3 class="font-bold text-sm mb-2">Site Assessment &amp; Site Plans</h3>
        <p class="text-[11px] mb-4">
          The assessment of this site / development was undertaken on
          <span class="underline font-bold px-1" data-text="reportInfo.assessmentDate.fallback">Select Date</span>
          by a BPAD Accredited Practitioner for the purpose of determining the Bushfire Attack Level in accordance with AS 3959-2018 Simplified Procedure (Method 1).
        </p>

        <!-- ✅ UPDATED: Live embedded map (auto-load by ?project=...) -->
        <div class="border border-gray-300 h-[700px] bg-blue-50/30 relative mb-4 overflow-hidden">
          <iframe
            title="BAL Map Site Plan"
            class="absolute inset-0 w-full h-full"
            style="border:0"
            loading="lazy"
            referrerpolicy="strict-origin-when-cross-origin"
            src="./map_only.php?name=<?= h($project) ?>"
          ></iframe>

          <!-- Optional label (safe, can remove later) -->
          <div class="absolute left-2 top-2 px-2 py-1 bg-white/80 border border-gray-200 rounded text-[9px]">
            Site Plan (auto-loaded): <span class="font-semibold"><?= h($project) ?></span>
          </div>

          <!-- Legend Example (kept) -->
          <div class="absolute top-2 right-2 p-4 bg-white/80 border border-gray-200 rounded text-[9px] w-48">
            <div class="font-bold mb-1 border-b pb-1">Legend Example</div>
            <div class="flex justify-between"><span>Plot 1: Forest</span><span class="w-4 h-2 bg-green-800"></span></div>
            <div class="flex justify-between"><span>100m Radius</span><span class="w-4 h-2 border-2 border-red-500 rounded-full"></span></div>
          </div>

          <!-- Optional loading veil (visual only; iframe will render underneath) -->
          <div class="absolute inset-0 flex items-center justify-center pointer-events-none">
            <span class="text-gray-400 font-bold uppercase tracking-widest text-sm opacity-40">
              Loading map…
            </span>
          </div>
        </div>

        <div class="grid grid-cols-3 gap-2 text-[9px] leading-tight text-gray-700">
          <ul class="list-disc pl-3">
            <li>Legend</li>
            <li>North arrow</li>
            <li>Scale</li>
            <li>Date, job number, address of site</li>
          </ul>
          <ul class="list-disc pl-3">
            <li>All photo points referenced in descriptions</li>
            <li>Site radius i.e. 100m</li>
            <li>Distances to vegetation</li>
            <li>Effective slope transects (annotated)</li>
          </ul>
          <ul class="list-disc pl-3">
            <li>Vegetation types classified to AS3959</li>
            <li>Any exclusions applied, labelled</li>
            <li>All plots clearly labelled</li>
            <li>Slope contours (as needed)</li>
          </ul>
        </div>
      </div>

      <div class="mt-4 pt-2 border-t border-gray-200 flex justify-between text-[10px] text-gray-500 italic">
        <span class="tracking-widest">V e r . <?=h(APP_VERSION)?></span>
        <span>P a g e | 2</span>
      </div>
    </div>

    <template id="tplPhotoPage">
      <div class="a4-page flex flex-col page-break" data-role="photo-page">
        <div class="flex-grow">
          <div class="bg-[#E31F26] text-white px-3 py-1 text-lg font-bold mb-3 w-fit">BAL Assessment Report</div>

          <div data-role="privacy-note" class="border border-cyan-600 p-2 mb-3 text-[9px] text-gray-700 italic bg-cyan-50/20 leading-tight hidden">
            This section includes site photographs and vegetation plots that may show private dwellings, property features, or
            other identifiable elements. These photos can be redacted at the discretion of the decision maker if there are privacy
            concerns or sensitivities about sharing property images or information in a public context.
          </div>

          <div data-role="veg-intro" class="hidden mb-3">
            <h3 class="font-bold text-sm mb-1 uppercase tracking-tight">Vegetation Classification</h3>
            <p class="text-[10px] text-gray-700">
              All vegetation within 150m of the site / proposed development was classified in accordance with Clause 2.2.3 of
              AS 3959-2018. Each distinguishable vegetation plot with the potential to determine the Bushfire Attack Level is
              identified below.
            </p>
          </div>

          <!-- ONE PAGE PER PHOTO: Large photo at top, plot info below -->
          <div class="border border-gray-300">
            <!-- Header with Photo and Plot IDs -->
            <div class="grid grid-cols-2 bg-[#002C5E] text-white text-[11px] font-bold">
              <div class="p-1.5 border-r border-white/20" data-role="photoId">Photo ID: 1</div>
              <div class="p-1.5" data-role="plotNo">Plot: 1</div>
            </div>

            <!-- LARGE PHOTO AREA -->
            <div class="bg-gray-50 p-2">
              <div class="w-full">
                <img data-role="photoImage"
                     alt="Plot Photo"
                     class="w-full h-[480px] object-cover bg-white border border-gray-200 shadow-sm"
                     style="display:none" />
                <div data-role="photoPlaceholder"
                     class="w-full h-[480px] border-2 border-dashed border-gray-300 bg-white flex flex-col items-center justify-center text-gray-400">
                  <svg xmlns="http://www.w3.org/2000/svg" width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" class="mb-3 opacity-40">
                    <rect width="18" height="18" x="3" y="3" rx="2" ry="2"></rect>
                    <circle cx="9" cy="9" r="2"></circle>
                    <path d="m21 15-3.086-3.086a2 2 0 0 0-2.828 0L6 21"></path>
                  </svg>
                  <span class="text-sm font-semibold">Photo will auto-load</span>
                  <span class="text-[10px] text-gray-400 mt-1">(From JSON data)</span>
                </div>
              </div>

              <!-- Photo Description below image -->
              <div class="mt-2 text-[9px] text-gray-600 italic text-center px-2">
                <span class="font-semibold">Photo:</span>
                <input data-bind-photo="photoDescription"
                       class="w-full mt-1 px-2 py-1 bg-white border border-gray-200 outline-none text-center"
                       placeholder="Photo description or viewpoint details..." />
              </div>
            </div>

            <!-- CLASSIFICATION SECTION (from plot data) -->
            <div class="bg-[#002C5E] text-white text-[11px] font-bold p-1.5">
              Vegetation Classification or Exclusion Clause
            </div>

            <div class="p-2 bg-white">
              <select data-bind-plot="classification" class="w-full p-1.5 text-sm outline-none font-semibold text-blue-900 border border-gray-200" disabled>
                <option value="">Select Classification...</option>
                <?php foreach ($VEGETATION_CLASSES as $opt): ?>
                  <option value="<?=h($opt)?>"><?=h($opt)?></option>
                <?php endforeach; ?>
              </select>
              <p class="text-[9px] text-gray-500 mt-1 italic">Classification is set at the plot level</p>
            </div>

            <!-- PLOT DETAILS (from plot data) -->
            <div class="grid grid-cols-2 border-t border-gray-300">
              <div class="p-2 border-r border-gray-300">
                <label class="font-bold text-[9px] uppercase text-gray-600 block mb-1">Effective Slope</label>
                <input data-bind-plot="effectiveSlope"
                       class="w-full px-2 py-1 border border-gray-200 outline-none text-sm bg-gray-50"
                       placeholder="e.g. Upslope 0-5°"
                       disabled />
              </div>
              <div class="p-2">
                <label class="font-bold text-[9px] uppercase text-gray-600 block mb-1">Separation Distance (m)</label>
                <input data-bind-plot="separationDistance"
                       class="w-full px-2 py-1 border border-gray-200 outline-none text-sm bg-gray-50"
                       placeholder="e.g. 28"
                       disabled />
              </div>
            </div>

            <!-- DESCRIPTION SECTION (from plot data) -->
            <div class="p-2 border-t border-gray-300">
              <label class="font-bold text-[10px] uppercase text-gray-700 block mb-1">Vegetation/Plot Description & Justification</label>
              <textarea
                data-bind-plot="description"
                rows="6"
                class="w-full px-2 py-1.5 bg-gray-50 border border-gray-200 outline-none resize-none text-[10px] leading-relaxed"
                placeholder="Plot description (set at plot level)"
                disabled
              ></textarea>
              <p class="text-[9px] text-gray-500 mt-1 italic">Plot details are shared across all photos in this plot</p>
            </div>
          </div>
        </div>

        <div class="mt-4 pt-2 border-t border-gray-200 flex justify-between text-[10px] text-gray-500 italic">
          <span class="tracking-widest">V e r . <?=h(APP_VERSION)?></span>
          <span data-role="pageNo">P a g e | 3</span>
        </div>
      </div>
    </template>

    <!-- PAGE 7 (BAL Analysis) -->
    <div class="a4-page flex flex-col page-break" data-page="7">
      <div class="flex-grow">
        <div class="bg-[#E31F26] text-white px-3 py-1 text-lg font-bold mb-4 w-fit">BAL Assessment Report</div>

        <h3 class="font-bold text-sm mb-2 uppercase">Relevant Fire Danger Index</h3>
        <p class="text-[10px] mb-4 text-gray-700">
          The fire danger index for this site has been determined in accordance with Table 2.1 or otherwise determined in
          accordance with a jurisdictional variation applicable to the site.
        </p>

        <div class="bg-[#002C5E] text-white px-2 py-1 text-sm font-bold uppercase tracking-wide mt-4">Fire Danger Index</div>

        <div class="grid grid-cols-4 border border-gray-300 p-4 mb-6" id="fdiGroup">
          <div class="flex flex-col items-center">
            <div class="flex items-center gap-2 mb-1">
              <span class="font-bold text-sm">FDI 40</span>
              <input type="checkbox" class="w-4 h-4" data-fdi="40">
            </div>
            <span class="text-[9px] text-gray-500">Table 2.7</span>
          </div>
          <div class="flex flex-col items-center">
            <div class="flex items-center gap-2 mb-1">
              <span class="font-bold text-sm">FDI 50</span>
              <input type="checkbox" class="w-4 h-4" data-fdi="50">
            </div>
            <span class="text-[9px] text-gray-500">Table 2.6</span>
          </div>
          <div class="flex flex-col items-center">
            <div class="flex items-center gap-2 mb-1">
              <span class="font-bold text-sm">FDI 80</span>
              <input type="checkbox" class="w-4 h-4" data-fdi="80">
            </div>
            <span class="text-[9px] text-gray-500">Table 2.5</span>
          </div>
          <div class="flex flex-col items-center">
            <div class="flex items-center gap-2 mb-1">
              <span class="font-bold text-sm">FDI 100</span>
              <input type="checkbox" class="w-4 h-4" data-fdi="100">
            </div>
            <span class="text-[9px] text-gray-500">Table 2.4</span>
          </div>
        </div>

        <h3 class="font-bold text-sm mb-2 uppercase">Potential Bushfire Impacts</h3>
        <p class="text-[10px] mb-2 text-gray-700">
          The potential bushfire impact to the site / proposed development from each of the identified vegetation plots are identified below.
        </p>

        <table class="w-full border-collapse border border-gray-300 mb-2">
          <thead class="bg-[#002C5E] text-white text-[11px]">
            <tr>
              <th class="border border-white/20 p-2">Plot</th>
              <th class="border border-white/20 p-2">Vegetation Classification</th>
              <th class="border border-white/20 p-2">Effective Slope</th>
              <th class="border border-white/20 p-2">Separation (m)</th>
              <th class="border border-white/20 p-2">BAL</th>
            </tr>
          </thead>
          <tbody class="text-[11px]" id="balTableBody"></tbody>
        </table>

        <div class="text-center italic text-[9px] mb-6 font-bold">Table 1: BAL Analysis</div>

        <div class="grid grid-cols-12 items-stretch mb-8">
          <div class="col-span-10 bg-[#002C5E] text-white p-2 font-bold text-sm uppercase flex items-center">
            Determined Bushfire Attack Level
          </div>
          <div class="col-span-2 border border-[#002C5E] flex items-center justify-center p-2">
            <select data-bind="determinedBal" class="font-bold text-sm outline-none text-blue-900">
              <option value="">Select BAL</option>
              <?php foreach ($BAL_LEVELS as $opt): ?>
                <option value="<?=h($opt)?>"><?=h($opt)?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>

        <div class="bg-[#002C5E] text-white px-2 py-1 text-sm font-bold uppercase tracking-wide mt-4">Shielding Assessment</div>

        <div class="p-3 border border-gray-300 text-[10px] space-y-2">
          <div class="flex items-center gap-2">
            <input id="shieldNo" type="checkbox" class="w-4 h-4">
            <span>Shielding does not apply to any elevations.</span>
          </div>
          <div class="flex items-center gap-2">
            <input id="shieldYes" type="checkbox" class="w-4 h-4">
            <span>Shielding can be applied to one or more elevations in accordance with AS 3959 Clause 3.5.</span>
          </div>

          <p class="font-bold pt-2">Note: Shielding can reduce an elevation to the next lower BAL, however, it cannot reduce below BAL 12.5.</p>

          <p class="text-gray-600 leading-relaxed italic">
            Shielding may only be applied where all straight lines between the elevation and the source of bushfire attack are fully
            obstructed by another part of the same building, as outlined in AS 3959 Clause 3.5. Shielding applies to all elements of
            the wall, including openings, but does not apply to subfloors or roofs.
          </p>

          <div class="pt-4">
            <span class="font-bold block mb-1">Shielded Elevations</span>
            <textarea data-bind="shielding.elevations" class="w-full border-b border-gray-200 outline-none h-16 resize-none"
              placeholder="(Specify all shielded elevations below, or ensure they are clearly marked on the building plans)"></textarea>
          </div>
        </div>
      </div>

      <div class="mt-4 pt-2 border-t border-gray-200 flex justify-between text-[10px] text-gray-500 italic">
        <span class="tracking-widest">V e r . <?=h(APP_VERSION)?></span>
        <span>P a g e | 7</span>
      </div>
    </div>

    <!-- PAGE 8 -->
    <div class="a4-page flex flex-col page-break" data-page="8">
      <div class="flex-grow">
        <div class="bg-[#E31F26] text-white px-3 py-1 text-lg font-bold mb-4 w-fit">BAL Assessment Report</div>

        <div class="bg-[#002C5E] text-white px-2 py-1 text-sm font-bold uppercase tracking-wide mt-4">
          Appendix 1: Plans and Drawings
        </div>

        <p class="text-[10px] my-2 px-1">Plans and drawings relied on to determine the bushfire attack level</p>

        <div class="border border-gray-300">
          <div class="grid grid-cols-12 bg-white text-[10px] font-bold border-b border-gray-300">
            <div class="col-span-12 p-2">Drawing / Plan Description</div>
          </div>
          <div class="grid grid-cols-12 border-b border-gray-300 h-16">
            <div class="col-span-12 p-2">
              <textarea data-bind="appendix.drawingDescription" class="w-full h-full outline-none text-sm resize-none" placeholder="Enter plan details..."></textarea>
            </div>
          </div>

          <div class="grid grid-cols-3">
            <div class="flex flex-col border-r border-b border-gray-300 p-1 last:border-r-0">
              <label class="text-[10px] font-bold text-gray-700 uppercase leading-tight mb-0.5">Job Number</label>
              <input data-bind="appendix.jobNumber" class="w-full text-sm outline-none bg-transparent" />
            </div>
            <div class="flex flex-col border-r border-b border-gray-300 p-1 last:border-r-0">
              <label class="text-[10px] font-bold text-gray-700 uppercase leading-tight mb-0.5">Revision</label>
              <input data-bind="appendix.revision" class="w-full text-sm outline-none bg-transparent" />
            </div>
            <div class="flex flex-col border-r border-b border-gray-300 p-1 last:border-r-0">
              <label class="text-[10px] font-bold text-gray-700 uppercase leading-tight mb-0.5">Date of Revision</label>
              <input data-bind="appendix.dateOfRevision" class="w-full text-sm outline-none bg-transparent" />
            </div>
          </div>
        </div>

        <div class="mt-8 text-[11px] space-y-4 text-gray-700 leading-snug">
          <p>If building or other plans have been relied upon to determine the actual location of the building and therefore the determination of the separation distance/s from the classified vegetation, the plans should be referenced above and where possible included in this appendix as a point of reference to enable validation of the BAL.</p>
          <div>
            <span class="font-bold block mb-1 underline">Examples include:</span>
            <ul class="list-disc pl-5 space-y-1">
              <li>Builders supplied "Site Plan"</li>
              <li>Plans showing the building footprint/elevations</li>
              <li>Images/maps of building (e.g. Google earth image of an existing house is change of use etc)</li>
            </ul>
          </div>
          <div>
            <span class="font-bold block mb-1 underline">Where shielding in accordance with Clause 3.5 of AS 3959 is proposed to be used:</span>
            <ul class="list-disc pl-5 space-y-1">
              <li>Current detailed site plan showing building's design in relation to bushfire threat must be provided</li>
              <li>identify the elevation shielded, if any, for the application of Clause 3.5 of AS 3959</li>
            </ul>
          </div>
        </div>
      </div>

      <div class="mt-4 pt-2 border-t border-gray-200 flex justify-between text-[10px] text-gray-500 italic">
        <span class="tracking-widest">V e r . <?=h(APP_VERSION)?></span>
        <span>P a g e | 8</span>
      </div>
    </div>

    <!-- PAGE 9 -->
    <div class="a4-page flex flex-col page-break" data-page="9">
      <div class="flex-grow">
        <div class="bg-[#E31F26] text-white px-3 py-1 text-lg font-bold mb-4 w-fit">BAL Assessment Report</div>

        <div class="bg-[#002C5E] text-white px-2 py-1 text-sm font-bold uppercase tracking-wide mt-4">
          Appendix 2: Additional Information / Advisory Notes
        </div>

        <div class="p-4 border border-gray-300 mt-4 min-h-[400px]">
          <p class="text-[11px] text-gray-700 italic mb-4">
            Include in this section any additional comments or notes that support the BAL Assessment made in this report including unique circumstances related to the site.
          </p>

          <textarea data-bind="appendix.additionalNotes"
            class="w-full min-h-[300px] outline-none text-sm leading-relaxed text-gray-800"
            placeholder="Enter additional notes or advisory information here..."></textarea>

          <div class="mt-8 border-t border-gray-100 pt-4 text-[11px] text-gray-500 italic">
            Where advice in relation to the application of the construction provisions detailed in AS 3959-2018 are included in this Appendix, they must only be of an advisory nature. A clear statement must also be included identifying that the advice is advisory only.
          </div>
        </div>
      </div>

      <div class="mt-4 pt-2 border-t border-gray-200 flex justify-between text-[10px] text-gray-500 italic">
        <span class="tracking-widest">V e r . <?=h(APP_VERSION)?></span>
        <span>P a g e | 9</span>
      </div>
    </div>
  </div>

  <div id="toast" class="toast" role="status" aria-live="polite"></div>

  <script>
    (function () {
      const STORAGE_KEY = <?=json_encode($storageKey, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)?>;
      const VEGETATION_CLASSES = <?=json_encode($VEGETATION_CLASSES, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)?>;
      const BAL_LEVELS = <?=json_encode($BAL_LEVELS, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)?>;
      const SERVER_DATA = <?=json_encode($serverData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)?>;

      const INITIAL_DATA = {
        address: { unit: '', streetNo: '', lotNo: '', streetName: '', suburb: '', state: '', postcode: '' },
        details: { lga: '', bcaClass: '', useOfBuilding: '', description: '' },
        reportInfo: { jobNumber: '', version: '<?=h(APP_VERSION)?>', assessmentDate: '', reportDate: '<?=h(DEFAULT_REPORT_DATE)?>' },
        practitioner: { name: '', company: '' },
        fdi: '',
        balAnalysis: [],
        determinedBal: '',
        shielding: { applies: false, elevations: '' },
        plots: [],
        photos: [],
        appendix: { drawingDescription: '', jobNumber: '', revision: '', dateOfRevision: '', additionalNotes: '' }
      };

      function deepMerge(base, over) {
        if (!over || typeof over !== 'object') return base;
        const out = Array.isArray(base) ? base.slice() : Object.assign({}, base);
        Object.keys(over).forEach(k => {
          const bv = base ? base[k] : undefined;
          const ov = over[k];
          if (Array.isArray(ov)) out[k] = ov.slice();
          else if (ov && typeof ov === 'object') out[k] = deepMerge((bv && typeof bv === 'object') ? bv : {}, ov);
          else out[k] = ov;
        });
        return out;
      }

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
      function safeJsonParse(s) { try { return JSON.parse(s); } catch { return null; } }

      function toast(msg) {
        const el = document.getElementById('toast');
        if (!el) return;
        el.textContent = msg;
        el.classList.add('show');
        window.clearTimeout(toast._t);
        toast._t = window.setTimeout(() => el.classList.remove('show'), 1400);
      }

      // Load saved draft
      let data = structuredClone(INITIAL_DATA);
      const saved = safeJsonParse(localStorage.getItem(STORAGE_KEY) || '');
      if (saved && typeof saved === 'object') data = deepMerge(structuredClone(INITIAL_DATA), saved);

      // Merge server data
      if (SERVER_DATA && typeof SERVER_DATA === 'object') {
        if (!(saved && typeof saved === 'object')) {
          data = deepMerge(structuredClone(INITIAL_DATA), SERVER_DATA);
        } else {
          // fill blanks only
          function fillBlanks(dst, src) {
            if (!src || typeof src !== 'object') return;
            Object.keys(src).forEach(k => {
              const sv = src[k];
              const dv = dst[k];
              if (Array.isArray(sv)) {
                if (!Array.isArray(dv) || dv.length === 0) dst[k] = sv.slice();
                else {
                  const max = Math.max(dv.length, sv.length);
                  const out = dv.slice();
                  for (let i = 0; i < max; i++) {
                    if (!out[i]) out[i] = structuredClone(sv[i]);
                    else if (sv[i] && typeof sv[i] === 'object' && out[i] && typeof out[i] === 'object') {
                      Object.keys(sv[i]).forEach(f => {
                        const cur = out[i][f];
                        if (cur === '' || cur === null || cur === undefined) out[i][f] = sv[i][f];
                      });
                    }
                  }
                  dst[k] = out;
                }
              } else if (sv && typeof sv === 'object') {
                if (!dv || typeof dv !== 'object') dst[k] = {};
                fillBlanks(dst[k], sv);
              } else {
                if (dv === '' || dv === null || dv === undefined) dst[k] = sv;
              }
            });
          }
          fillBlanks(data, SERVER_DATA);
        }
      }

      // Ensure arrays exist
      if (!Array.isArray(data.plots)) data.plots = [];
      if (!Array.isArray(data.photos)) data.photos = [];
      if (!Array.isArray(data.balAnalysis)) data.balAnalysis = [];

      // Synchronize balAnalysis with plots
      function normalizeBalAnalysisFromPlots() {
        while (data.balAnalysis.length < data.plots.length) {
          const i = data.balAnalysis.length;
          data.balAnalysis.push({
            plot: String(i + 1),
            classification: '',
            slope: '',
            separation: '',
            bal: ''
          });
        }

        for (let i = 0; i < data.plots.length; i++) {
          const p = data.plots[i] || {};
          const r = data.balAnalysis[i] || (data.balAnalysis[i] = {
            plot: String(i + 1),
            classification: '',
            slope: '',
            separation: '',
            bal: ''
          });
          if (!r.plot) r.plot = String(i + 1);
          if (!r.classification && p.classification) r.classification = p.classification;
          if (!r.slope && p.effectiveSlope) r.slope = p.effectiveSlope;
          if (!r.separation && p.separationDistance) r.separation = p.separationDistance;
        }
      }
      normalizeBalAnalysisFromPlots();

      /* Build Photo Pages - ONE PAGE PER PHOTO */
      const tpl = document.getElementById('tplPhotoPage');
      const page7 = document.querySelector('[data-page="7"]');
      const insertBeforeNode = page7 ? page7 : null;

      function setPhotoImage(pageEl, url) {
        const img = pageEl.querySelector('[data-role="photoImage"]');
        const ph  = pageEl.querySelector('[data-role="photoPlaceholder"]');
        const u = (url || '').trim();
        if (!img || !ph) return;

        if (u) {
          img.src = u;
          img.style.display = 'block';
          ph.style.display = 'none';
        } else {
          img.removeAttribute('src');
          img.style.display = 'none';
          ph.style.display = 'flex';
        }
      }

      function buildPhotoPages() {
        // Remove existing photo pages
        document.querySelectorAll('[data-role="photo-page"]').forEach(n => n.remove());

        const photos = Array.isArray(data.photos) ? data.photos : [];

        // Create one page per photo
        photos.forEach((photo, photoIdx) => {
          const photoNum = photo.photoNumber || (photoIdx + 1);
          const plotNum = photo.plotNumber || 0;
          const pageNo = 3 + photoIdx; // Start from page 3

          // Find the corresponding plot data
          const plot = data.plots.find(p => String(p.plotNumber) === String(plotNum)) || {};

          const frag = tpl.content.cloneNode(true);
          const pageEl = frag.querySelector('[data-role="photo-page"]');
          if (!pageEl) return;

          // Show privacy note and intro only on first photo page
          const privacy = pageEl.querySelector('[data-role="privacy-note"]');
          const intro = pageEl.querySelector('[data-role="veg-intro"]');
          if (photoIdx === 0) {
            privacy && privacy.classList.remove('hidden');
            intro && intro.classList.remove('hidden');
          }

          // Set photo and plot IDs in header
          const photoIdEl = pageEl.querySelector('[data-role="photoId"]');
          const plotNoEl = pageEl.querySelector('[data-role="plotNo"]');
          const pageNoEl = pageEl.querySelector('[data-role="pageNo"]');
          if (photoIdEl) photoIdEl.textContent = 'Photo ID: ' + photoNum;
          if (plotNoEl) plotNoEl.textContent = 'Plot: ' + (plotNum || 'N/A');
          if (pageNoEl) pageNoEl.textContent = 'P a g e | ' + pageNo;

          // Set the photo image
          setPhotoImage(pageEl, photo.photoUrl || '');

          // Bind photo-specific fields (editable)
          pageEl.querySelectorAll('[data-bind-photo]').forEach(el => {
            const field = el.getAttribute('data-bind-photo');
            const v = photo[field] ?? '';
            if (el.tagName === 'INPUT' || el.tagName === 'TEXTAREA') el.value = v;

            const handler = () => {
              if (!field) return;
              data.photos[photoIdx][field] = el.value;
            };

            el.addEventListener('input', handler);
            el.addEventListener('change', handler);
          });

          // Bind plot-level fields (read-only, from plot data)
          pageEl.querySelectorAll('[data-bind-plot]').forEach(el => {
            const field = el.getAttribute('data-bind-plot');
            const v = plot[field] ?? '';

            if (el.tagName === 'SELECT' || el.tagName === 'TEXTAREA' || el.tagName === 'INPUT') {
              el.value = v;
            }
          });

          if (insertBeforeNode) insertBeforeNode.parentNode.insertBefore(pageEl, insertBeforeNode);
          else document.body.appendChild(pageEl);
        });
      }

      /* BAL Analysis Table */
      function buildBalRows() {
        const tbody = document.getElementById('balTableBody');
        if (!tbody) return;
        tbody.innerHTML = '';

        normalizeBalAnalysisFromPlots();

        data.balAnalysis.forEach((row, i) => {
          const tr = document.createElement('tr');
          tr.className = 'h-8';

          const tdPlot = document.createElement('td');
          tdPlot.className = 'border border-gray-300 p-1';
          const inpPlot = document.createElement('input');
          inpPlot.className = 'w-full outline-none text-center';
          inpPlot.value = row.plot || String(i + 1);
          inpPlot.addEventListener('input', () => { data.balAnalysis[i].plot = inpPlot.value; });
          tdPlot.appendChild(inpPlot);

          const tdVeg = document.createElement('td');
          tdVeg.className = 'border border-gray-300 p-1';
          const selVeg = document.createElement('select');
          selVeg.className = 'w-full outline-none bg-transparent';
          const opt0 = document.createElement('option');
          opt0.textContent = 'Select Vegetation...';
          opt0.value = '';
          selVeg.appendChild(opt0);
          VEGETATION_CLASSES.forEach(v => {
            const o = document.createElement('option');
            o.value = v; o.textContent = v;
            selVeg.appendChild(o);
          });
          selVeg.value = row.classification || '';
          selVeg.addEventListener('change', () => { data.balAnalysis[i].classification = selVeg.value; });
          tdVeg.appendChild(selVeg);

          const tdSlope = document.createElement('td');
          tdSlope.className = 'border border-gray-300 p-1';
          const inpSlope = document.createElement('input');
          inpSlope.className = 'w-full outline-none text-center';
          inpSlope.value = row.slope || '';
          inpSlope.placeholder = 'e.g. Upslope 0–5°';
          inpSlope.addEventListener('input', () => { data.balAnalysis[i].slope = inpSlope.value; });
          tdSlope.appendChild(inpSlope);

          const tdSep = document.createElement('td');
          tdSep.className = 'border border-gray-300 p-1';
          const inpSep = document.createElement('input');
          inpSep.className = 'w-full outline-none text-center';
          inpSep.placeholder = 'm';
          inpSep.value = row.separation || '';
          inpSep.addEventListener('input', () => { data.balAnalysis[i].separation = inpSep.value; });
          tdSep.appendChild(inpSep);

          const tdBal = document.createElement('td');
          tdBal.className = 'border border-gray-300 p-1 font-bold text-blue-900';
          const selBal = document.createElement('select');
          selBal.className = 'w-full outline-none bg-transparent';
          const o0 = document.createElement('option');
          o0.value = ''; o0.textContent = 'BAL...';
          selBal.appendChild(o0);
          BAL_LEVELS.forEach(v => {
            const o = document.createElement('option');
            o.value = v; o.textContent = v;
            selBal.appendChild(o);
          });
          selBal.value = row.bal || '';
          selBal.addEventListener('change', () => { data.balAnalysis[i].bal = selBal.value; });
          tdBal.appendChild(selBal);

          tr.appendChild(tdPlot);
          tr.appendChild(tdVeg);
          tr.appendChild(tdSlope);
          tr.appendChild(tdSep);
          tr.appendChild(tdBal);
          tbody.appendChild(tr);
        });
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

      function setupFDI() {
        const group = document.getElementById('fdiGroup');
        if (!group) return;

        const boxes = Array.from(group.querySelectorAll('input[type="checkbox"][data-fdi]'));
        const sync = () => boxes.forEach(b => b.checked = (String(data.fdi || '') === String(b.getAttribute('data-fdi') || '')));

        boxes.forEach(b => {
          b.addEventListener('change', () => {
            const val = b.getAttribute('data-fdi') || '';
            data.fdi = b.checked ? val : '';
            if (b.checked) boxes.forEach(other => { if (other !== b) other.checked = false; });
            sync();
          });
        });

        sync();
      }

      function setupShielding() {
        const no = document.getElementById('shieldNo');
        const yes = document.getElementById('shieldYes');
        if (!no || !yes) return;

        const sync = () => {
          const applies = !!(data.shielding && data.shielding.applies);
          yes.checked = applies;
          no.checked = !applies;
        };

        no.addEventListener('change', () => { data.shielding.applies = false; sync(); });
        yes.addEventListener('change', () => { data.shielding.applies = true; sync(); });

        sync();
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

      // Boot
      buildPhotoPages();
      buildBalRows();
      applyBindings();
      setupFDI();
      setupShielding();
      refreshDerivedText();
    })();
  </script>
</body>
</html>
