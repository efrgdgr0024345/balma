<?php
/**
 * generate_report_data.php - Convert GIS Pro project to AS 3959 report format
 * Reads project_manifest.json and creates projectdetails.json
 */

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

$input = file_get_contents('php://input');
$data = json_decode($input, true);

if (!$data || !isset($data['projectName'])) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Project name required']);
    exit;
}

$projectName = preg_replace('/[^a-zA-Z0-9_-]/', '', $data['projectName']);
$projectsDir = __DIR__ . '/projects';
$projectDir = $projectsDir . '/' . $projectName;
$manifestPath = $projectDir . '/project_manifest.json';

// Check if project exists
if (!is_dir($projectDir)) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Project not found']);
    exit;
}

if (!file_exists($manifestPath)) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Project manifest not found']);
    exit;
}

// Read manifest
$manifestContent = file_get_contents($manifestPath);
$manifest = json_decode($manifestContent, true);

if ($manifest === null) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Invalid manifest JSON']);
    exit;
}

// Parse address from GIS Pro format
function parseAddress($addressString, $addressParts = null) {
    // Example: "66 EWART ST, MIDLAND WA 6056"
    $address = [
        'unit' => '',
        'street_no' => '',
        'lot_no' => '',
        'street_name' => '',
        'suburb' => '',
        'state' => '',
        'postcode' => '',
        'lga' => ''
    ];
    
    if (empty($addressString)) {
        $addressString = '';
    }

    if (is_array($addressParts)) {
        $address['lot_no'] = trim((string)($addressParts['lot_no'] ?? $addressParts['lotNo'] ?? ''));
        $address['street_no'] = trim((string)($addressParts['street_no'] ?? $addressParts['streetNo'] ?? ''));
        $address['street_name'] = trim((string)($addressParts['street_name'] ?? $addressParts['streetName'] ?? ''));
        $address['suburb'] = trim((string)($addressParts['suburb'] ?? $addressParts['locality'] ?? ''));
        $address['state'] = trim((string)($addressParts['state'] ?? ''));
        $address['postcode'] = trim((string)($addressParts['postcode'] ?? $addressParts['post_code'] ?? ''));
    }
    
    // Remove "Address: " prefix if present
    $addressString = preg_replace('/^Address:\s*/i', '', trim($addressString));
    
    // Split by comma
    $parts = array_map('trim', explode(',', $addressString));
    
    if (count($parts) >= 1) {
        // First part: street number and name
        $streetPart = $parts[0];
        if (preg_match('/^lot\s+([A-Za-z0-9\/-]+)\s+(.+)$/i', $streetPart, $lotMatches)) {
            if ($address['lot_no'] === '') {
                $address['lot_no'] = $lotMatches[1];
            }
            $streetPart = trim($lotMatches[2]);
        }

        if (preg_match('/^(\d+[A-Z]?(?:-\d+[A-Z]?)?)\s+(.+)$/', $streetPart, $matches)) {
            if ($address['street_no'] === '') {
                $address['street_no'] = $matches[1];
            }
            if ($address['street_name'] === '') {
                $address['street_name'] = $matches[2];
            }
        } else {
            if ($address['street_name'] === '') {
                $address['street_name'] = $streetPart;
            }
        }
    }
    
    if (count($parts) >= 2) {
        // Second part: suburb, state, postcode
        $locationPart = $parts[1];
        if (preg_match('/^(.+?)\s+([A-Z]{2,3})\s+(\d{4})$/', $locationPart, $matches)) {
            if ($address['suburb'] === '') $address['suburb'] = $matches[1];
            if ($address['state'] === '') $address['state'] = $matches[2];
            if ($address['postcode'] === '') $address['postcode'] = $matches[3];
        } else {
            if ($address['suburb'] === '') $address['suburb'] = $locationPart;
        }
    }
    
    return $address;
}

function getDirectionFromHeading($heading) {
    $h = (float)$heading;
    
    if ($h >= 337.5 || $h < 22.5) return 'north';
    if ($h >= 22.5 && $h < 67.5) return 'north-east';
    if ($h >= 67.5 && $h < 112.5) return 'east';
    if ($h >= 112.5 && $h < 157.5) return 'south-east';
    if ($h >= 157.5 && $h < 202.5) return 'south';
    if ($h >= 202.5 && $h < 247.5) return 'south-west';
    if ($h >= 247.5 && $h < 292.5) return 'west';
    if ($h >= 292.5 && $h < 337.5) return 'north-west';
    
    return 'north';
}

// Extract address info
$addressData = parseAddress($manifest['address'] ?? '', $manifest['addressParts'] ?? null);

// Get coordinates for LGA lookup (simplified - you might want to add actual LGA API lookup)
$lat = $manifest['coordinates']['lat'] ?? null;
$lng = $manifest['coordinates']['lng'] ?? null;

// Determine LGA based on coordinates (WA specific)
$lga = '';
if ($lat && $lng) {
    // Simple WA LGA determination based on coordinates
    // You could enhance this with actual API lookup
    if ($lat >= -32.0 && $lat <= -31.8 && $lng >= 115.9 && $lng <= 116.1) {
        $lga = 'City of Swan'; // Example for Midland area
    } else if ($lat >= -32.1 && $lat <= -31.9 && $lng >= 115.8 && $lng <= 116.0) {
        $lga = 'City of Perth';
    } else {
        $lga = 'Western Australia'; // Default
    }
}

$addressData['lga'] = $lga;

// Process vegetation plots
$plots = [];
$plotCount = 0;
$photosForReportPages = [];
if (isset($manifest['vegetation']['plots']) && is_array($manifest['vegetation']['plots'])) {
    error_log("Processing vegetation plots: " . count($manifest['vegetation']['plots']) . " plots found");
    
    foreach ($manifest['vegetation']['plots'] as $index => $plot) {
        if ($index >= 6) break; // Max 6 plots for report
        
        $plotCount++;
        $plotNumber = $index + 1;
        error_log("Processing plot {$plotNumber}");
        
        $classification = $plot['classification'] ?? '';
        
        // Check if classification is already in AS 3959 format (starts with "Group" or "Exclusion")
        if (stripos($classification, 'group ') === 0 || stripos($classification, 'exclusion') === 0) {
            // Already in correct format, use as-is
            $as3959Class = $classification;
        } else {
            // Map GIS classifications to AS 3959 groups
            $as3959Class = '';
            if (stripos($classification, 'forest') !== false) {
                $as3959Class = 'Group A - Forest';
            } elseif (stripos($classification, 'woodland') !== false) {
                $as3959Class = 'Group B - Woodland';
            } elseif (stripos($classification, 'shrubland') !== false) {
                $as3959Class = 'Group C - Shrubland';
            } elseif (stripos($classification, 'scrub') !== false) {
                $as3959Class = 'Group D - Scrub';
            } elseif (stripos($classification, 'mallee') !== false || stripos($classification, 'mulga') !== false) {
                $as3959Class = 'Group E - Mallee/Mulga';
            } elseif (stripos($classification, 'rainforest') !== false) {
                $as3959Class = 'Group F - Rainforest';
            } elseif (stripos($classification, 'grassland') !== false || stripos($classification, 'grass') !== false) {
                $as3959Class = 'Group G - Grassland';
            } else {
                $as3959Class = $classification; // Use as-is if no mapping found
            }
        }
        
        // Get separation distance from plot data
        $separationDistance = '';
        if (isset($plot['separationDistance'])) {
            $separationDistance = $plot['separationDistance'];
        } elseif (isset($plot['separation'])) {
            $separationDistance = $plot['separation'];
        } elseif (isset($plot['distance'])) {
            $separationDistance = $plot['distance'];
        }
        
        // Get slope and format it
        $effectiveSlope = '';
        if (isset($plot['effectiveSlope'])) {
            // Use the stored effective slope directly
            $effectiveSlope = $plot['effectiveSlope'];
        } elseif (isset($plot['slope'])) {
            $slope = floatval($plot['slope']);
            if ($slope <= 5) {
                $effectiveSlope = 'Flat 0–5°';
            } elseif ($slope <= 10) {
                $effectiveSlope = 'Upslope >5–10°';
            } elseif ($slope <= 15) {
                $effectiveSlope = 'Upslope >10–15°';
            } elseif ($slope <= 20) {
                $effectiveSlope = 'Upslope >15–20°';
            } else {
                $effectiveSlope = 'Upslope >20°';
            }
        }
        
        // Get description from plot
        $description = '';
        if (isset($plot['description']) && !empty($plot['description'])) {
            $description = $plot['description'];
        } else {
            // Generate default description
            $description = "Plot {$plotNumber}: {$as3959Class}. Vegetation assessment area within 150m radius of the subject site.";
        }
        
        // Find matching photos - just photo numbers for this plot
        $photoUrl = '';
        $photoDescription = '';
        $photoHeading = 0;
        $photoNumbers = [];  // Just the photo numbers linked to this plot
        
        // FIXED: Get photos from the main photos array, filtered by plotNumber
        // The plot['photos'] array may contain all photos - use the authoritative plotNumber field instead
        if (isset($manifest['photos']['photos']) && is_array($manifest['photos']['photos'])) {
            error_log("Checking main photos array for plot {$plotNumber}");
            $plotPhotos = [];
            
            // Filter photos by their plotNumber field (authoritative mapping)
            foreach ($manifest['photos']['photos'] as $photo) {
                if (isset($photo['plotNumber']) && $photo['plotNumber'] == $plotNumber) {
                    $plotPhotos[] = $photo;
                    $photoNum = $photo['photoNumber'] ?? '?';
                    error_log("  ✓ Photo {$photoNum} belongs to plot {$plotNumber}");
                }
            }
            
            error_log("Plot {$plotNumber}: Found " . count($plotPhotos) . " photos after filtering by plotNumber");
            
            // Extract photo numbers
            foreach ($plotPhotos as $photo) {
                $photoNum = $photo['photoNumber'] ?? null;
                if ($photoNum !== null) {
                    $photoNumbers[] = (int)$photoNum;
                }
            }
            
            // Sort photo numbers
            sort($photoNumbers);
            error_log("Plot {$plotNumber} photo numbers: [" . implode(', ', $photoNumbers) . "]");
            
            // Preserve all selected photos for this plot in report photo pages
            foreach ($plotPhotos as $photo) {
                $ref = $photo['reference'] ?? $photo['ref'] ?? $photo['imageUrl'] ?? '';
                $headingVal = $photo['heading'] ?? 0;
                $photosForReportPages[] = [
                    'photo_number' => $photo['photoNumber'] ?? null,
                    'ref' => $ref,
                    'url' => $ref ? "https://easyai.com.au/natasha/liveapi/photoapi.php?ref=" . urlencode($ref) . "&heading=" . $headingVal : '',
                    'coordinates' => $photo['coordinates'] ?? null,
                    'heading' => $headingVal,
                    'plot_number' => $photo['plotNumber'] ?? $plotNumber
                ];
            }

            // Use first photo as primary for display
            if (count($plotPhotos) > 0) {
                $firstPhoto = $plotPhotos[0];
                $photoRef = $firstPhoto['reference'] ?? $firstPhoto['imageUrl'] ?? '';
                $photoHeading = $firstPhoto['heading'] ?? 0;
                
                // Generate photo URL
                if ($photoRef) {
                    $photoUrl = "https://easyai.com.au/natasha/liveapi/photoapi.php?ref=" . urlencode($photoRef) . "&heading=" . $photoHeading;
                }
                
                // Generate professional BAL description based on heading
                if (count($photoNumbers) > 1) {
                    $direction = getDirectionFromHeading($photoHeading);
                    $photoDescription = "Vegetation to the {$direction} of the proposed building envelope. Photos " . implode(', ', $photoNumbers) . ".";
                } else if (count($photoNumbers) === 1) {
                    $direction = getDirectionFromHeading($photoHeading);
                    $photoDescription = "Vegetation to the {$direction} of the proposed building envelope, viewed from the subject site.";
                }
            }
        }
        
        // FALLBACK: Old method using plot['photos'] array (for backwards compatibility)
        if (empty($photoNumbers) && isset($plot['photos']) && is_array($plot['photos']) && count($plot['photos']) > 0) {
            error_log("FALLBACK: Using plot['photos'] array for plot {$plotNumber}");
            foreach ($plot['photos'] as $photo) {
                $photoNum = $photo['photoNumber'] ?? null;
                if ($photoNum !== null) {
                    $photoNumbers[] = (int)$photoNum;
                }
            }
            
            if (count($plot['photos']) > 0) {
                $firstPhoto = $plot['photos'][0];
                $photoUrl = $firstPhoto['url'] ?? '';
                $photoHeading = $firstPhoto['heading'] ?? 0;
            }
        }
        
        // Fallback: Check for old single photo format
        if (empty($photoUrl)) {
            if (isset($plot['photoUrl']) && !empty($plot['photoUrl'])) {
                $photoUrl = $plot['photoUrl'];
                $photoHeading = $plot['photoHeading'] ?? $plot['photo_heading'] ?? $plot['heading'] ?? 0;
            } elseif (isset($plot['photo_url']) && !empty($plot['photo_url'])) {
                $photoUrl = $plot['photo_url'];
                $photoHeading = $plot['photoHeading'] ?? $plot['photo_heading'] ?? $plot['heading'] ?? 0;
            }
            
            if (isset($plot['photoDescription']) && !empty($plot['photoDescription'])) {
                $photoDescription = $plot['photoDescription'];
            } elseif (isset($plot['photo_description']) && !empty($plot['photo_description'])) {
                $photoDescription = $plot['photo_description'];
            }
        }
        
        // Fallback: Try to find from photos array or photoAll  
        if (empty($photoUrl) && isset($manifest['photos']['photos']) && is_array($manifest['photos']['photos'])) {
            foreach ($manifest['photos']['photos'] as $photo) {
                if (isset($photo['plotNumber']) && $photo['plotNumber'] == $plotNumber) {
                    $photoRef = $photo['reference'] ?? $photo['ref'] ?? $photo['imageUrl'] ?? '';
                    if (isset($photo['heading'])) {
                        $photoHeading = $photo['heading'];
                    }
                    break;
                }
            }
        }
        
        // If no photo found, try photoAll array
        if (empty($photoUrl) && empty($photoRef) && isset($manifest['photoAll']) && is_array($manifest['photoAll'])) {
            if (isset($manifest['photoAll'][$index])) {
                $photoRef = $manifest['photoAll'][$index]['ref'] ?? '';
                if (isset($manifest['photoAll'][$index]['heading'])) {
                    $photoHeading = $manifest['photoAll'][$index]['heading'];
                }
            }
        }
        
        // Construct proper photoapi.php URL if we have a ref
        if (empty($photoUrl) && !empty($photoRef)) {
            // Extract ref parameter if it's already a full URL
            if (strpos($photoRef, 'photoapi.php') !== false) {
                // Already a full URL, use as-is
                $photoUrl = $photoRef;
            } elseif (strpos($photoRef, 'ref=') !== false) {
                // Has ref parameter, extract it
                if (preg_match('/ref=([^&]+)/', $photoRef, $matches)) {
                    $ref = $matches[1];
                    $heading = '0'; // Default heading
                    
                    // Try to extract heading if present
                    if (preg_match('/heading=([^&]+)/', $photoRef, $hMatches)) {
                        $heading = $hMatches[1];
                    }
                    
                    $photoUrl = "https://easyai.com.au/natasha/liveapi/photoapi.php?ref={$ref}&heading={$heading}";
                } else {
                    $photoUrl = $photoRef;
                }
            } else {
                // Just a ref code, construct URL
                // Try to extract heading from photo data or default to 0
                $heading = !empty($photoHeading) ? $photoHeading : '0';
                if (empty($heading) && isset($plot['heading'])) {
                    $heading = $plot['heading'];
                }
                
                $photoUrl = "https://easyai.com.au/natasha/liveapi/photoapi.php?ref={$photoRef}&heading={$heading}";
            }
        }
        
        // Generate photo description only if not already provided
        if (empty($photoDescription)) {
            if (!empty($photoUrl)) {
                // Generate based on classification
                if (stripos($as3959Class, 'exclusion') !== false || stripos($as3959Class, 'low threat') !== false) {
                    $photoDescription = "Managed area sector; no classified vegetation edge observed within the plotted assessment extent.";
                } else {
                    $photoDescription = "View of vegetation plot {$plotNumber} showing {$as3959Class}" . (!empty($separationDistance) ? " at approximately {$separationDistance}m from subject site." : ".");
                }
            }
        }
        
        // Get BAL if available (usually set in report, but check if stored)
        $bal = '';
        if (isset($plot['bal'])) {
            $bal = $plot['bal'];
        }
        
        $plots["plot{$plotNumber}"] = [
            'classification' => $as3959Class,
            'description' => $description,
            'effective_slope' => $effectiveSlope,
            'separation_distance' => $separationDistance,
            'photo_description' => $photoDescription,
            'photo_url' => $photoUrl,
            'photo_heading' => $photoHeading,
            'photo_numbers' => $photoNumbers,  // Array of photo numbers [1, 3, 7]
            'bal' => $bal
        ];
    }
}

error_log("Total plots processed: {$plotCount}, Total plots in array: " . count($plots));

// Log each plot's data for debugging
error_log("========================================");
error_log("REPORT DATA - PLOTS SUMMARY");
error_log("========================================");
foreach ($plots as $key => $plotData) {
    if (!empty($plotData['classification'])) {
        error_log("{$key}:");
        error_log("  Classification: {$plotData['classification']}");
        error_log("  Separation: {$plotData['separation_distance']}m");
        error_log("  Photo numbers: [" . implode(', ', $plotData['photo_numbers']) . "]");
        error_log("  Photo count: " . count($plotData['photo_numbers']));
        if (!empty($plotData['photo_url'])) {
            error_log("  Primary photo URL: " . substr($plotData['photo_url'], 0, 60) . "...");
        }
    }
}
error_log("========================================");

// Fill remaining plots with empty data
for ($i = count($plots) + 1; $i <= 6; $i++) {
    $plots["plot{$i}"] = [
        'classification' => '',
        'description' => '',
        'effective_slope' => '',
        'separation_distance' => '',
        'photo_description' => '',
        'photo_url' => '',
        'photo_heading' => 0,
        'photo_numbers' => [],  // Empty array for no photos
        'bal' => ''
    ];
}

error_log("Final plot count after filling: " . count($plots));

// Process ALL photos from photoAll (complete photo database)
$allPhotos = [];
if (isset($manifest['photoAll']) && is_array($manifest['photoAll'])) {
    foreach ($manifest['photoAll'] as $index => $photo) {
        $allPhotos[] = [
            'photo_number' => $index + 1,
            'ref' => $photo['ref'] ?? '',
            'url' => isset($photo['ref']) ? "https://easyai.com.au/natasha/liveapi/photoapi.php?ref={$photo['ref']}&heading=" . ($photo['heading'] ?? 0) : '',
            'coordinates' => [
                'lat' => $photo['lat'] ?? null,
                'lng' => $photo['lng'] ?? null
            ],
            'heading' => $photo['heading'] ?? 0
        ];
    }
}

// Process filtered photos (the ones shown with numbers on map)
$filteredPhotos = [];
if (!empty($photosForReportPages)) {
    $filteredPhotos = $photosForReportPages;
} elseif (isset($manifest['photos']['photos']) && is_array($manifest['photos']['photos'])) {
    foreach ($manifest['photos']['photos'] as $photo) {
        $ref = $photo['reference'] ?? $photo['ref'] ?? '';
        $filteredPhotos[] = [
            'photo_number' => $photo['photoNumber'] ?? null,
            'ref' => $ref,
            'url' => $ref ? "https://easyai.com.au/natasha/liveapi/photoapi.php?ref=" . urlencode($ref) . "&heading=" . ($photo['heading'] ?? 0) : '',
            'coordinates' => $photo['coordinates'] ?? null,
            'heading' => $photo['heading'] ?? 0,
            'plot_number' => $photo['plotNumber'] ?? null
        ];
    }
}

// Build report data structure
$reportData = [
    'address' => $addressData,
    'building' => [
        'bca_class' => '', // User to fill in report
        'use' => 'Residential', // Default
        'description' => 'Proposed residential development'
    ],
    'report' => [
        'job_number' => $projectName,
        'version' => '1.5',
        'assessment_date' => date('Y-m-d'),
        'report_date' => date('d F Y')
    ],
    'practitioner' => [
        'name' => '',
        'company' => ''
    ],
    'fdi' => '80', // Default FDI 80 for WA
    'determined_bal' => '',
    'shielding' => [
        'applies' => false,
        'elevations' => ''
    ],
    'photos_all' => $allPhotos,  // ALL photos from initial search
    'photos_filtered' => $filteredPhotos,  // Photos shown on map with numbers
    'appendix' => [
        'plans_description' => 'GIS Pro generated site assessment with vegetation classification',
        'revision' => 'v1',
        'date_of_revision' => date('d/m/Y'),
        'additional_notes' => 'This assessment was prepared using GIS Pro automated vegetation detection and classification system. All vegetation within 150m radius has been identified and classified according to AS 3959-2018 standards.'
    ]
];

// Merge plots into report data
$reportData = array_merge($reportData, $plots);

// Save projectdetails.json
$reportPath = $projectDir . '/projectdetails.json';
$success = file_put_contents($reportPath, json_encode($reportData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

if ($success === false) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Failed to write report data']);
    exit;
}

// Return success
echo json_encode([
    'ok' => true,
    'message' => 'Report data generated successfully',
    'reportUrl' => "./report.php?project=" . urlencode($projectName),
    'projectName' => $projectName
]);
?>
