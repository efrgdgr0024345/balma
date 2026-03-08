<?php
declare(strict_types=1);

/**
 * index.php — AS 3959 BAL Assessment Report (Single-file, vanilla JS)
 */

/* ─────────────────────────────
   Security headers
   ───────────────────────────── */
header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: geolocation=(), microphone=(), camera=()');

$csp = [
  "default-src 'self'",
  "base-uri 'self'",
  "frame-ancestors 'self'",
  "form-action 'self'",
  // Tailwind CDN (script) + inline script for simple JS + inline styles
  "script-src 'self' 'unsafe-inline' https://cdn.tailwindcss.com",
  "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com https://cdn.tailwindcss.com",
  "font-src 'self' https://fonts.gstatic.com data:",
  "img-src 'self' https: data:",
  "connect-src 'self'",
];
header('Content-Security-Policy: ' . implode('; ', $csp));

/* ─────────────────────────────
   Config translated from app constants
   ───────────────────────────── */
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

/* ─────────────────────────────
   Helper for safe HTML output
   ───────────────────────────── */
function h(?string $s): string {
  return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

?><!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>AS 3959 BAL Assessment Report</title>

  <!-- Tailwind CDN (allowed by requirement) -->
  <script src="https://cdn.tailwindcss.com"></script>

  <!-- Inter font (matches original) -->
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

    /* Tiny UX: toast */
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
    <!-- Floating Toolbar (matches original placement) -->
    <div class="no-print fixed bottom-6 right-6 flex flex-col gap-3 z-50">
      <button id="btnSave" type="button" class="bg-blue-600 text-white p-4 rounded-full shadow-lg hover:bg-blue-700 transition" title="Save locally">
        <!-- Save icon (inline SVG) -->
        <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2Z"></path>
          <path d="M17 21v-8H7v8"></path>
          <path d="M7 3v5h8"></path>
        </svg>
      </button>

      <button id="btnPrint" type="button" class="bg-green-600 text-white p-4 rounded-full shadow-lg hover:bg-green-700 transition" title="Print">
        <!-- Printer icon -->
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
            <div class="mt-8">
              <img src="https://picsum.photos/id/101/200/150" alt="BPAD Logo" class="w-32 bg-white p-2 rounded" />
            </div>
          </div>
          <div class="w-2/3 pl-4 flex flex-col items-end">
            <div class="flex gap-4 text-[10px] text-gray-600 mb-2">
              <span class="text-red-600">Fire Protection Association Australia</span>
              <span>Life Property Environment</span>
            </div>
            <div class="w-full h-48 bg-gray-100 mb-2 overflow-hidden relative">
              <img src="https://picsum.photos/id/431/800/400" class="object-cover w-full h-full opacity-80" alt="Property Header" />
            </div>
            <img src="https://picsum.photos/id/102/100/100" class="w-24 mb-4" alt="FPA Logo" />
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

        <!-- SectionHeader -->
        <div class="bg-[#002C5E] text-white px-2 py-1 text-sm font-bold uppercase tracking-wide mt-4">
          Property Details and Description of Works
        </div>

        <div class="border border-gray-300">
          <div class="grid grid-cols-12">
            <div class="col-span-3 border-r border-b border-gray-300 p-2 text-[11px] font-bold flex items-center">Address Details</div>
            <div class="col-span-9 grid grid-cols-4">
              <!-- TableInput -->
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

      <!-- Footer -->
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

        <div class="border border-gray-300 h-[700px] bg-blue-50/30 flex items-center justify-center relative mb-4">
          <span class="text-gray-400 font-bold uppercase tracking-widest text-xl opacity-20">Insert A3 landscape scaled Site Plan</span>
          <div class="absolute top-2 right-2 p-4 bg-white/80 border border-gray-200 rounded text-[9px] w-48">
            <div class="font-bold mb-1 border-b pb-1">Legend Example</div>
            <div class="flex justify-between"><span>Plot 1: Forest</span><span class="w-4 h-2 bg-green-800"></span></div>
            <div class="flex justify-between"><span>100m Radius</span><span class="w-4 h-2 border-2 border-red-500 rounded-full"></span></div>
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

    <!-- PAGES 3-4 (plots) injected by JS from template -->

    <template id="tplPlotPage">
      <div class="a4-page flex flex-col page-break" data-role="plot-page">
        <div class="flex-grow">
          <div class="bg-[#E31F26] text-white px-3 py-1 text-lg font-bold mb-4 w-fit">BAL Assessment Report</div>

          <div data-role="privacy-note" class="border border-cyan-600 p-3 mb-4 text-[10px] text-gray-700 italic bg-cyan-50/20 leading-relaxed hidden">
            This section includes site photographs and vegetation plots that may show private dwellings, property features, or
            other identifiable elements. These photos can be redacted at the discretion of the decision maker if there are privacy
            concerns or sensitivities about sharing property images or information in a public context.
          </div>

          <div data-role="veg-intro" class="hidden">
            <h3 class="font-bold text-sm mb-1 uppercase tracking-tight">Vegetation Classification</h3>
            <p class="text-[10px] mb-4 text-gray-700">
              All vegetation within 150m of the site / proposed development was classified in accordance with Clause 2.2.3 of
              AS 3959-2018. Each distinguishable vegetation plot with the potential to determine the Bushfire Attack Level is
              identified below.
            </p>
          </div>

          <div class="grid grid-cols-2 border border-gray-300">
            <div class="border-r border-gray-300">
              <div class="grid grid-cols-2 bg-[#002C5E] text-white text-[10px] font-bold">
                <div class="p-1 border-r border-white/20" data-role="photoId">Photo ID: 1</div>
                <div class="p-1" data-role="plotNo">Plot: 1</div>
              </div>
              <div class="bg-[#002C5E] text-white text-[11px] font-bold p-1 border-t border-white/20">
                Vegetation Classification or Exclusion Clause
              </div>
              <div class="p-2 border-b border-gray-300">
                <select data-bind-plot="classification" class="w-full text-sm outline-none font-semibold text-blue-900">
                  <option value="">Select Classification...</option>
                  <?php foreach ($VEGETATION_CLASSES as $opt): ?>
                    <option value="<?=h($opt)?>"><?=h($opt)?></option>
                  <?php endforeach; ?>
                </select>
              </div>

              <div class="bg-[#002C5E] text-white text-[11px] font-bold p-1">
                Description / Justification for Classification
              </div>

              <div class="p-2 text-[10px] space-y-3">
                <div>
                  <span class="font-bold block uppercase mb-1">Vegetation/plot description:</span>
                  <textarea
                    data-bind-plot="description"
                    rows="8"
                    class="w-full bg-transparent outline-none resize-none leading-relaxed"
                    placeholder="• Note about understory and fuel load&#10;• Height of vegetation&#10;• Density of vegetation&#10;• Description of exclusion clause if applied"
                  ></textarea>
                </div>

                <div class="grid grid-cols-1 gap-2 pt-2 border-t border-gray-100">
                  <div class="flex items-center gap-2">
                    <span class="font-bold whitespace-nowrap">Effective slope:</span>
                    <input data-bind-plot="effectiveSlope" class="w-full border-b outline-none text-[11px]" />
                  </div>
                  <div class="flex items-center gap-2">
                    <span class="font-bold whitespace-nowrap">Separation distance:</span>
                    <input data-bind-plot="separationDistance" class="w-full border-b outline-none text-[11px]" />
                  </div>
                  <div class="flex items-center gap-2">
                    <span class="font-bold whitespace-nowrap">Photo description:</span>
                    <input data-bind-plot="photoDescription" class="w-full border-b outline-none text-[11px]" />
                  </div>
                </div>
              </div>
            </div>

            <div class="bg-gray-50 flex items-center justify-center p-4">
              <div class="w-full h-80 border-2 border-dashed border-gray-300 bg-white flex flex-col items-center justify-center text-gray-400">
                <!-- Plus icon -->
                <svg xmlns="http://www.w3.org/2000/svg" width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" class="mb-2">
                  <path d="M12 5v14"></path>
                  <path d="M5 12h14"></path>
                </svg>
                <span class="text-[10px] font-bold">Add Site Photo</span>
              </div>
            </div>
          </div>
        </div>

        <div class="mt-4 pt-2 border-t border-gray-200 flex justify-between text-[10px] text-gray-500 italic">
          <span class="tracking-widest">V e r . <?=h(APP_VERSION)?></span>
          <span data-role="pageNo">P a g e | 3</span>
        </div>
      </div>
    </template>

    <!-- PAGE 7 -->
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
          <tbody class="text-[11px]" id="balTableBody">
            <!-- rows injected by JS -->
          </tbody>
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
            <textarea
              data-bind="shielding.elevations"
              class="w-full border-b border-gray-200 outline-none h-16 resize-none"
              placeholder="(Specify all shielded elevations below, or ensure they are clearly marked on the building plans)"
            ></textarea>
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
              <li>Builders supplied “Site Plan”</li>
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

          <textarea
            data-bind="appendix.additionalNotes"
            class="w-full min-h-[300px] outline-none text-sm leading-relaxed text-gray-800"
            placeholder="Enter additional notes or advisory information here..."
          ></textarea>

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
      const STORAGE_KEY = 'as3959_bal_report_v<?=h(APP_VERSION)?>';

      const INITIAL_DATA = {
        address: { unit: '', streetNo: '', lotNo: '', streetName: '', suburb: '', state: '', postcode: '' },
        details: { lga: '', bcaClass: '', useOfBuilding: '', description: '' },
        reportInfo: { jobNumber: '', version: '<?=h(APP_VERSION)?>', assessmentDate: '', reportDate: '<?=h(DEFAULT_REPORT_DATE)?>' },
        practitioner: { name: '', company: '' },
        fdi: '',
        balAnalysis: Array.from({ length: 6 }, (_, i) => ({ plot: String(i + 1), classification: '', slope: '', separation: '', bal: '' })),
        determinedBal: '',
        shielding: { applies: false, elevations: '' },
        plots: [
          { photoId: '1', plot: '1', classification: '', description: '', effectiveSlope: '', separationDistance: '', photoDescription: '' },
          { photoId: '2', plot: '2', classification: '', description: '', effectiveSlope: '', separationDistance: '', photoDescription: '' }
        ],
        appendix: { drawingDescription: '', jobNumber: '', revision: '', dateOfRevision: '', additionalNotes: '' }
      };

      /** Deep get/set by dot path */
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

      /** Load + merge (best-effort) */
      let data = structuredClone(INITIAL_DATA);
      const saved = safeJsonParse(localStorage.getItem(STORAGE_KEY) || '');
      if (saved && typeof saved === 'object') {
        // Shallow merge top-level; nested handled by binds on render
        data = Object.assign(structuredClone(INITIAL_DATA), saved);
        // Ensure required arrays exist
        if (!Array.isArray(data.plots) || data.plots.length === 0) data.plots = structuredClone(INITIAL_DATA.plots);
        if (!Array.isArray(data.balAnalysis) || data.balAnalysis.length === 0) data.balAnalysis = structuredClone(INITIAL_DATA.balAnalysis);
      }

      /* ─────────────────────────────
         Build Plot pages (pages 3..)
         ───────────────────────────── */
      const tpl = document.getElementById('tplPlotPage');
      const page7 = document.querySelector('[data-page="7"]');
      const insertBeforeNode = page7 ? page7 : null;

      function buildPlotPages() {
        // remove any existing plot pages (rebuild)
        document.querySelectorAll('[data-role="plot-page"]').forEach(n => n.remove());

        const plots = Array.isArray(data.plots) ? data.plots : [];
        plots.forEach((plot, idx) => {
          const pageNo = 3 + idx;
          const frag = tpl.content.cloneNode(true);
          const pageEl = frag.querySelector('[data-role="plot-page"]');
          if (!pageEl) return;

          // Intro notes only on first plot page
          const privacy = pageEl.querySelector('[data-role="privacy-note"]');
          const intro = pageEl.querySelector('[data-role="veg-intro"]');
          if (idx === 0) {
            privacy && privacy.classList.remove('hidden');
            intro && intro.classList.remove('hidden');
          }

          // labels
          const photoIdEl = pageEl.querySelector('[data-role="photoId"]');
          const plotNoEl = pageEl.querySelector('[data-role="plotNo"]');
          const pageNoEl = pageEl.querySelector('[data-role="pageNo"]');
          if (photoIdEl) photoIdEl.textContent = 'Photo ID: ' + (plot.photoId || String(idx + 1));
          if (plotNoEl) plotNoEl.textContent = 'Plot: ' + (plot.plot || String(idx + 1));
          if (pageNoEl) pageNoEl.textContent = 'P a g e | ' + pageNo;

          // wire plot binds
          pageEl.querySelectorAll('[data-bind-plot]').forEach(el => {
            const field = el.getAttribute('data-bind-plot');
            const pIdx = idx;

            // initial values
            const v = (data.plots[pIdx] && field) ? (data.plots[pIdx][field] ?? '') : '';
            if (el.tagName === 'SELECT' || el.tagName === 'TEXTAREA' || el.tagName === 'INPUT') {
              el.value = v;
            }

            el.addEventListener('input', () => {
              if (!field) return;
              data.plots[pIdx][field] = el.value;
              // no live compute; just persist in memory
            });
          });

          if (insertBeforeNode) {
            insertBeforeNode.parentNode.insertBefore(pageEl, insertBeforeNode);
          } else {
            document.body.appendChild(pageEl);
          }
        });
      }

      /* ─────────────────────────────
         Render BAL analysis rows (6)
         ───────────────────────────── */
      const VEGETATION_CLASSES = <?=json_encode($VEGETATION_CLASSES, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)?>;
      const BAL_LEVELS = <?=json_encode($BAL_LEVELS, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)?>;

      function buildBalRows() {
        const tbody = document.getElementById('balTableBody');
        if (!tbody) return;
        tbody.innerHTML = '';

        const rows = Array.isArray(data.balAnalysis) ? data.balAnalysis : [];
        const ensureLen = 6;
        while (rows.length < ensureLen) rows.push({ plot: String(rows.length + 1), classification: '', slope: '', separation: '', bal: '' });
        data.balAnalysis = rows.slice(0, ensureLen);

        data.balAnalysis.forEach((row, i) => {
          const tr = document.createElement('tr');
          tr.className = 'h-8';

          // Plot
          const tdPlot = document.createElement('td');
          tdPlot.className = 'border border-gray-300 p-1';
          const inpPlot = document.createElement('input');
          inpPlot.className = 'w-full outline-none text-center';
          inpPlot.value = row.plot || String(i + 1);
          inpPlot.addEventListener('input', () => { data.balAnalysis[i].plot = inpPlot.value; });
          tdPlot.appendChild(inpPlot);

          // Vegetation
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

          // Slope
          const tdSlope = document.createElement('td');
          tdSlope.className = 'border border-gray-300 p-1';
          const selSlope = document.createElement('select');
          selSlope.className = 'w-full outline-none bg-transparent';
          [
            { v: '', t: 'Choose slope...' },
            { v: 'Flat / Upslope', t: 'Flat / Upslope' },
            { v: 'Downslope >0-5°', t: 'Downslope >0-5°' },
            { v: 'Downslope >5-10°', t: 'Downslope >5-10°' }
          ].forEach(x => {
            const o = document.createElement('option');
            o.value = x.v; o.textContent = x.t;
            selSlope.appendChild(o);
          });
          selSlope.value = row.slope || '';
          selSlope.addEventListener('change', () => { data.balAnalysis[i].slope = selSlope.value; });
          tdSlope.appendChild(selSlope);

          // Separation
          const tdSep = document.createElement('td');
          tdSep.className = 'border border-gray-300 p-1';
          const inpSep = document.createElement('input');
          inpSep.className = 'w-full outline-none text-center';
          inpSep.placeholder = 'm';
          inpSep.value = row.separation || '';
          inpSep.addEventListener('input', () => { data.balAnalysis[i].separation = inpSep.value; });
          tdSep.appendChild(inpSep);

          // BAL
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

      /* ─────────────────────────────
         Bind all [data-bind] inputs
         ───────────────────────────── */
      function applyBindings() {
        document.querySelectorAll('[data-bind]').forEach(el => {
          const path = el.getAttribute('data-bind');
          if (!path) return;

          const v = getByPath(data, path);
          if (el.tagName === 'INPUT' || el.tagName === 'TEXTAREA' || el.tagName === 'SELECT') {
            // Avoid clobbering date inputs with non-string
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
        // Assessment date fallback label on Page 2
        document.querySelectorAll('[data-text="reportInfo.assessmentDate.fallback"]').forEach(el => {
          const d = (data.reportInfo && data.reportInfo.assessmentDate) ? String(data.reportInfo.assessmentDate) : '';
          el.textContent = d ? d : 'Select Date';
        });
      }

      /* ─────────────────────────────
         FDI single-select checkboxes
         ───────────────────────────── */
      function setupFDI() {
        const group = document.getElementById('fdiGroup');
        if (!group) return;

        const boxes = Array.from(group.querySelectorAll('input[type="checkbox"][data-fdi]'));
        const sync = () => {
          boxes.forEach(b => b.checked = (String(data.fdi || '') === String(b.getAttribute('data-fdi') || '')));
        };

        boxes.forEach(b => {
          b.addEventListener('change', () => {
            const val = b.getAttribute('data-fdi') || '';
            data.fdi = b.checked ? val : '';
            // enforce single select
            if (b.checked) {
              boxes.forEach(other => { if (other !== b) other.checked = false; });
            }
            sync();
          });
        });

        sync();
      }

      /* ─────────────────────────────
         Shielding toggle (fixes React’s non-clickable checkboxes)
         ───────────────────────────── */
      function setupShielding() {
        const no = document.getElementById('shieldNo');
        const yes = document.getElementById('shieldYes');
        if (!no || !yes) return;

        const sync = () => {
          const applies = !!(data.shielding && data.shielding.applies);
          yes.checked = applies;
          no.checked = !applies;
        };

        no.addEventListener('change', () => {
          data.shielding.applies = false;
          sync();
        });
        yes.addEventListener('change', () => {
          data.shielding.applies = true;
          sync();
        });

        sync();
      }

      /* ─────────────────────────────
         Save / Print
         ───────────────────────────── */
      function saveLocal() {
        localStorage.setItem(STORAGE_KEY, JSON.stringify(data));
        toast('Saved locally!');
      }

      document.getElementById('btnSave')?.addEventListener('click', saveLocal);
      document.getElementById('btnPrint')?.addEventListener('click', () => window.print());

      // Autosave lightly (debounced)
      let autosaveT = null;
      function scheduleAutosave() {
        window.clearTimeout(autosaveT);
        autosaveT = window.setTimeout(() => {
          try { localStorage.setItem(STORAGE_KEY, JSON.stringify(data)); } catch {}
        }, 400);
      }
      document.addEventListener('input', scheduleAutosave, true);
      document.addEventListener('change', scheduleAutosave, true); 

      /* ─────────────────────────────
         Boot
         ───────────────────────────── */
      buildPlotPages();
      buildBalRows();
      applyBindings();
      setupFDI();
      setupShielding();
      refreshDerivedText();

      // Ensure version/report date defaults present
      if (!data.reportInfo) data.reportInfo = { jobNumber: '', version: '<?=h(APP_VERSION)?>', assessmentDate: '', reportDate: '<?=h(DEFAULT_REPORT_DATE)?>' };
      if (!data.reportInfo.version) data.reportInfo.version = '<?=h(APP_VERSION)?>';
      if (!data.reportInfo.reportDate) data.reportInfo.reportDate = '<?=h(DEFAULT_REPORT_DATE)?>';

      // Set initial field values after defaults
      // (bindings already set values once, so just refresh derived text again)
      refreshDerivedText();
    })();
  </script>
</body>
</html>
