<?php
require_once __DIR__ . '/rh_guard.php'; if (!rh_is_cli()) rh_require_staff();
/**
 * roadbook_process.php — Rally Hub
 * 
 * Backend GPS track processor for roadbook generation.
 * 
 * PIPELINE:
 * 1. Receive raw GPS track from frontend
 * 2. Quality filter (reject bad points, GPS jumps)
 * 3. Smooth (exponential weighted moving average)
 * 4. OSRM map matching (snap to real OSM roads)
 * 5. OSM Overpass junction detection (T-junction, crossroads etc)
 * 6. Turn classification (angle + road topology)
 * 7. Confidence scoring
 * 8. Return waypoints with full metadata
 */
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['error' => 'POST required']); exit;
}

$input = json_decode(file_get_contents('php://input'), true);
if (!$input || empty($input['points'])) {
    echo json_encode(['error' => 'No GPS points provided']); exit;
}

$rawPoints = $input['points'];
$debug     = $input['debug'] ?? false;
$log       = [];

// ═══════════════════════════════════════════════════════════════════════════
// STEP 1 — GPS QUALITY FILTERING
// ═══════════════════════════════════════════════════════════════════════════
function haversineKm($lat1, $lng1, $lat2, $lng2) {
    $R = 6371;
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat/2)**2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng/2)**2;
    return $R * 2 * atan2(sqrt($a), sqrt(1-$a));
}

function bearingDeg($lat1, $lng1, $lat2, $lng2) {
    $dLng = deg2rad($lng2 - $lng1);
    $y = sin($dLng) * cos(deg2rad($lat2));
    $x = cos(deg2rad($lat1)) * sin(deg2rad($lat2)) - sin(deg2rad($lat1)) * cos(deg2rad($lat2)) * cos($dLng);
    return fmod((rad2deg(atan2($y, $x)) + 360), 360);
}

function angleDiff($a, $b) {
    $d = $b - $a;
    while ($d > 180)  $d -= 360;
    while ($d < -180) $d += 360;
    return $d;
}

$filtered = [];
$rejected = 0;

// Config: adjustable thresholds
$MAX_ACCURACY_M   = 50;    // Reject points with accuracy worse than 30m
$MAX_SPEED_KMH    = 200;   // Reject impossible speed jumps
$MIN_DIST_M       = 1;     // Ignore points closer than 2m (stationary noise)

foreach ($rawPoints as $i => $pt) {
    $lat = floatval($pt['lat']);
    $lng = floatval($pt['lng']);
    $acc = floatval($pt['acc'] ?? 999);
    $ts  = floatval($pt['ts'] ?? 0);

    // Reject poor accuracy
    if ($acc > $MAX_ACCURACY_M) { $rejected++; continue; }

    // Reject invalid coordinates
    if ($lat == 0 && $lng == 0) { $rejected++; continue; }

    // Check impossible jump from last good point
    if (!empty($filtered)) {
        $prev = end($filtered);
        $distKm = haversineKm($prev['lat'], $prev['lng'], $lat, $lng);
        $timeSec = max(0.1, ($ts - $prev['ts']) / 1000);
        $speedKmh = ($distKm / $timeSec) * 3600;

        // Reject impossible speed
        if ($speedKmh > $MAX_SPEED_KMH) { $rejected++; continue; }

        // Reject stationary noise
        if ($distKm * 1000 < $MIN_DIST_M && $timeSec < 5) { $rejected++; continue; }

        $pt['dist_from_prev_km'] = $distKm;
        $pt['speed_kmh']         = $speedKmh;
        $pt['bearing']           = bearingDeg($prev['lat'], $prev['lng'], $lat, $lng);
    } else {
        $pt['dist_from_prev_km'] = 0;
        $pt['speed_kmh']         = 0;
        $pt['bearing']           = floatval($pt['heading'] ?? 0);
    }

    $pt['lat'] = $lat;
    $pt['lng'] = $lng;
    $pt['acc'] = $acc;
    $pt['ts']  = $ts;
    $filtered[] = $pt;
}

$log[] = "Quality filter: {$rejected} points rejected, " . count($filtered) . " kept";

if (count($filtered) < 10) {
    echo json_encode(['error' => 'Not enough valid GPS points after filtering. Check GPS accuracy.', 'log' => $log]);
    exit;
}

// Add cumulative distance
$cumDist = 0;
foreach ($filtered as $i => &$pt) {
    $cumDist += $pt['dist_from_prev_km'];
    $pt['cum_dist_km'] = round($cumDist, 4);
}
unset($pt);

$totalKm = $cumDist;
$log[] = "Total distance: " . round($totalKm, 2) . " km from " . count($filtered) . " points";

// ═══════════════════════════════════════════════════════════════════════════
// STEP 2 — GPS SMOOTHING (Exponential weighted moving average)
// ═══════════════════════════════════════════════════════════════════════════
// Alpha: lower = more smoothing, higher = follows raw data more closely
// Speed-adaptive: smooth more at low speed (more GPS noise when slow)
function smoothTrack($pts, $baseAlpha = 0.3) {
    if (count($pts) < 3) return $pts;
    $smoothed = [$pts[0]];
    for ($i = 1; $i < count($pts); $i++) {
        $speed = $pts[$i]['speed_kmh'] ?? 0;
        // Less smoothing at high speed (sharp turns must be preserved)
        $alpha = $speed > 60 ? 0.6 : ($speed > 20 ? 0.4 : $baseAlpha);
        $prev  = end($smoothed);
        $sLat  = $alpha * $pts[$i]['lat'] + (1 - $alpha) * $prev['lat'];
        $sLng  = $alpha * $pts[$i]['lng'] + (1 - $alpha) * $prev['lng'];
        $pt    = $pts[$i];
        $pt['lat'] = $sLat;
        $pt['lng'] = $sLng;
        $smoothed[] = $pt;
    }
    return $smoothed;
}

$smoothed = smoothTrack($filtered);
$log[] = "Smoothing applied (" . count($smoothed) . " points)";

// ═══════════════════════════════════════════════════════════════════════════
// STEP 3 — OSRM MAP MATCHING (snap to real OSM roads)
// ═══════════════════════════════════════════════════════════════════════════
// Uses the public OSRM demo server — for production use your own OSRM instance
// or Mapbox Map Matching API

$matchedTrack = null;
$matchConfidence = 0;
$useOSRM = true;

if ($useOSRM && count($smoothed) >= 2) {
    // OSRM accepts max 100 coordinates per request
    // Thin track to max 100 points for OSRM
    $step = max(1, intval(count($smoothed) / 100));
    $osrmPts = [];
    for ($i = 0; $i < count($smoothed); $i += $step) {
        $osrmPts[] = $smoothed[$i];
    }
    // Always include last point
    if (end($osrmPts) !== end($smoothed)) $osrmPts[] = end($smoothed);

    $coords = implode(';', array_map(fn($p) => $p['lng'].','.$p['lat'], $osrmPts));
    $timestamps = implode(';', array_map(fn($p) => intval(($p['ts']??0)/1000) ?: time(), $osrmPts));
    $radiuses = implode(';', array_fill(0, count($osrmPts), '25'));

    $osrmUrl = "https://api.mapbox.com/matching/v5/mapbox/driving/{$coords}"
             . "?steps=true&geometries=geojson&overview=full"
             . "&radiuses={$radiuses}&access_token=pk.eyJ1Ijoid2FuZ2licmlhbiIsImEiOiJjbXVoMzR1bzIwbXd5MnpwZjEyeXY2MXAxIn0.TOkvSusn9yfQ6aImJxkn2Q";

    $ctx = stream_context_create(['http' => ['timeout' => 10, 'method' => 'GET',
        'header' => "User-Agent: RallyHub/1.0\r\n"]]);
    $response = @file_get_contents($osrmUrl, false, $ctx);

    if ($response) {
        $osrm = json_decode($response, true);
        if (isset($osrm['code']) && $osrm['code'] === 'Ok' && !empty($osrm['matchings'])) {
            $matching = $osrm['matchings'][0];
            $matchConfidence = round($matching['confidence'] * 100);
            // Extract matched coordinates
            $matchedCoords = $matching['geometry']['coordinates'] ?? [];
            $matchedTrack = array_map(fn($c) => ['lng' => $c[0], 'lat' => $c[1]], $matchedCoords);
            $log[] = "Mapbox Map Matching: confidence {$matchConfidence}%, " . count($matchedTrack) . " snapped points";

            // Extract turn instructions from OSRM steps
            $osrmTurns = [];
            foreach ($matching['legs'] ?? [] as $leg) {
                foreach ($leg['steps'] ?? [] as $step) {
                    $man = $step['maneuver'] ?? [];
                    if (!empty($man['location'])) {
                        $type     = $man['type'] ?? 'turn';
                        $modifier = $man['modifier'] ?? 'straight';
                        if (!in_array($type, ['depart', 'arrive', 'continue'])) {
                            $osrmTurns[] = [
                                'lat'      => $man['location'][1],
                                'lng'      => $man['location'][0],
                                'type'     => $type,
                                'modifier' => $modifier,
                                'bearing_before' => $man['bearing_before'] ?? 0,
                                'bearing_after'  => $man['bearing_after'] ?? 0,
                            ];
                        }
                    }
                }
            }
            $log[] = "Mapbox found " . count($osrmTurns) . " navigation instructions";
        } else {
            $log[] = "Mapbox: no match found (" . ($osrm['code'] ?? 'error') . ") — falling back to GPS";
        }
    } else {
        $log[] = "Mapbox: request failed — falling back to GPS bearing analysis";
    }
}

// ═══════════════════════════════════════════════════════════════════════════
// STEP 4 — JUNCTION DETECTION
// Two approaches combined:
// A) OSRM navigation instructions (if available) — high confidence
// B) GPS bearing change analysis — fallback / supplement
// ═══════════════════════════════════════════════════════════════════════════

// Tulip type from OSRM modifier + bearing angle
function tulipFromOSRM($type, $modifier, $angle) {
    if ($type === 'roundabout' || $type === 'rotary') return 'roundabout_right';
    if ($type === 'end of road') return 'straight';

    // Map OSRM modifier to tulip
    $map = [
        'uturn'          => 'hairpin_left',
        'sharp left'     => 'hairpin_left',
        'left'           => 'tight_left',
        'slight left'    => 'easy_left',
        'straight'       => 'straight',
        'slight right'   => 'easy_right',
        'right'          => 'tight_right',
        'sharp right'    => 'hairpin_right',
    ];
    $base = $map[$modifier] ?? 'straight';

    // Refine with actual angle
    $abs = abs($angle);
    if ($abs > 150) return $angle < 0 ? 'hairpin_left' : 'hairpin_right';
    if ($abs > 100) return $angle < 0 ? 'tight_left'   : 'tight_right';
    if ($abs > 55)  return $angle < 0 ? 'medium_left'  : 'medium_right';
    if ($abs > 20)  return $angle < 0 ? 'easy_left'    : 'easy_right';
    if ($abs > 8)   return $angle < 0 ? 'slight_left'  : 'slight_right';
    return $base !== 'straight' ? $base : 'straight';
}

// Tulip from pure GPS angle (fallback)
function tulipFromAngle($angle) {
    $abs = abs($angle);
    if ($abs > 150) return $angle < 0 ? 'hairpin_left'  : 'hairpin_right';
    if ($abs > 100) return $angle < 0 ? 'tight_left'    : 'tight_right';
    if ($abs > 55)  return $angle < 0 ? 'medium_left'   : 'medium_right';
    if ($abs > 25)  return $angle < 0 ? 'easy_left'     : 'easy_right';
    if ($abs > 10)  return $angle < 0 ? 'slight_left'   : 'slight_right';
    return 'straight';
}

// Junction type label from OSRM
function junctionLabel($type, $modifier) {
    if ($type === 'roundabout' || $type === 'rotary') return 'Roundabout';
    if ($type === 'fork')  return 'Fork';
    if ($type === 'merge') return 'Merge';
    if ($type === 'end of road') return 'T-Junction';
    if ($type === 'turn') {
        if ($modifier === 'straight') return 'Crossroads';
        return 'Junction';
    }
    if ($type === 'on ramp' || $type === 'off ramp') return 'Ramp';
    return 'Junction';
}

// Find nearest track point to a lat/lng
function nearestTrackPoint($pts, $lat, $lng) {
    $best = null; $bestD = PHP_INT_MAX;
    foreach ($pts as $pt) {
        $d = haversineKm($lat, $lng, $pt['lat'], $pt['lng']);
        if ($d < $bestD) { $bestD = $d; $best = $pt; }
    }
    return ['point' => $best, 'dist_km' => $bestD];
}

$waypoints = [];

// ── METHOD A: OSRM turns (most accurate) ──────────────────────────────────
if (!empty($osrmTurns)) {
    foreach ($osrmTurns as $turn) {
        // Find cumulative distance at this turn from our filtered track
        $nearest = nearestTrackPoint($filtered, $turn['lat'], $turn['lng']);
        $np = $nearest['point'];

        $angleDiff = angleDiff($turn['bearing_before'], $turn['bearing_after']);
        $tulip     = tulipFromOSRM($turn['type'], $turn['modifier'], $angleDiff);
        $label     = junctionLabel($turn['type'], $turn['modifier']);

        // Confidence: OSRM turns are high confidence base (80%)
        // Boost for clear angles, reduce for ambiguous
        $absAngle = abs($angleDiff);
        $angleBonus = $absAngle > 30 ? 10 : ($absAngle > 10 ? 5 : 0);
        $accPenalty = ($np['acc'] ?? 30) > 15 ? -10 : 0;
        $confidence = min(99, 80 + $angleBonus + $accPenalty);

        $waypoints[] = [
            'lat'          => round($turn['lat'], 6),
            'lng'          => round($turn['lng'], 6),
            'dist_total'   => round($np['cum_dist_km'] ?? 0, 3),
            'dist_partial' => 0, // calculated below
            'tulip'        => $tulip,
            'junction'     => $label,
            'angle'        => round($angleDiff),
            'bearing_in'   => round($turn['bearing_before']),
            'bearing_out'  => round($turn['bearing_after']),
            'confidence'   => $confidence,
            'source'       => 'mapbox',
            'notes'        => '',
            'instruction'  => ucfirst($turn['modifier']) . ' — ' . $label,
        ];
    }
    $log[] = "Used Mapbox turns: " . count($waypoints) . " waypoints";
}

// ── METHOD B: GPS bearing analysis (fallback / supplement) ────────────────
// Use when OSRM fails OR to catch any junctions OSRM missed
$GPS_MIN_ANGLE   = 15;   // Minimum bearing change to consider a turn
$GPS_MIN_GAP_KM  = 0.03; // Minimum distance between detected turns (40m)
$GPS_WINDOW      = 8;    // Points to look ahead/behind for bearing comparison
$GPS_SMOOTH_W    = 5;    // Smoothing window for bearing

function detectGPSTurns($pts, $minAngle, $minGapKm, $window) {
    $turns = []; $lastDist = 0;
    $n = count($pts);
    for ($i = $window; $i < $n - $window; $i++) {
        $d = $pts[$i]['cum_dist_km'];
        if ($d - $lastDist < $minGapKm) continue;

        // Use wider windows for more stable bearing
        $b1 = bearingDeg($pts[$i-$window]['lat'], $pts[$i-$window]['lng'],
                          $pts[$i]['lat'],          $pts[$i]['lng']);
        $b2 = bearingDeg($pts[$i]['lat'],           $pts[$i]['lng'],
                          $pts[$i+$window]['lat'],   $pts[$i+$window]['lng']);
        $diff = angleDiff($b1, $b2);

        if (abs($diff) < $minAngle) continue;

        // Verify consistency: check bearing is stable before and after turn
        $stableBefore = true; $stableAfter = true;
        $halfW = intval($window / 2);
        for ($j = 1; $j <= $halfW; $j++) {
            $bb = bearingDeg($pts[$i-$window-$j]['lat'], $pts[$i-$window-$j]['lng'],
                              $pts[$i-$j]['lat'],           $pts[$i-$j]['lng']);
            if (abs(angleDiff($bb, $b1)) > 25) { $stableBefore = false; break; }
        }
        // Only flag if approach was stable (not just GPS noise mid-bend)
        if (!$stableBefore) continue;

        $turns[] = ['idx' => $i, 'angle' => $diff, 'dist' => $d,
                    'bearing_in' => $b1, 'bearing_out' => $b2,
                    'pt' => $pts[$i]];
        $lastDist = $d;
        $i += $halfW; // Skip nearby points
    }
    return $turns;
}

$gpsTurns = detectGPSTurns($smoothed, $GPS_MIN_ANGLE, $GPS_MIN_GAP_KM, $GPS_WINDOW);
$log[] = "GPS analysis found " . count($gpsTurns) . " candidate turns";

// Add GPS turns that aren't already covered by OSRM (within 50m)
$gpsTurnsAdded = 0;
foreach ($gpsTurns as $gt) {
    // Check if OSRM already has a waypoint within 50m
    $alreadyCovered = false;
    foreach ($waypoints as $wp) {
        $d = haversineKm($gt['pt']['lat'], $gt['pt']['lng'], $wp['lat'], $wp['lng']);
        if ($d < 0.05) { $alreadyCovered = true; break; }
    }
    if ($alreadyCovered) continue;

    $absAngle = abs($gt['angle']);
    // GPS-only confidence: lower base (60%), boost for large angles
    $angleBonus = $absAngle > 60 ? 15 : ($absAngle > 30 ? 8 : 2);
    $accPenalty = ($gt['pt']['acc'] ?? 30) > 20 ? -10 : 0;
    $confidence = min(85, 60 + $angleBonus + $accPenalty);

    $waypoints[] = [
        'lat'          => round($gt['pt']['lat'], 6),
        'lng'          => round($gt['pt']['lng'], 6),
        'dist_total'   => round($gt['dist'], 3),
        'dist_partial' => 0,
        'tulip'        => tulipFromAngle($gt['angle']),
        'junction'     => 'Junction',
        'angle'        => round($gt['angle']),
        'bearing_in'   => round($gt['bearing_in']),
        'bearing_out'  => round($gt['bearing_out']),
        'confidence'   => $confidence,
        'source'       => 'gps',
        'notes'        => '',
        'instruction'  => tulipFromAngle($gt['angle']),
    ];
    $gpsTurnsAdded++;
}
$log[] = "GPS added {$gpsTurnsAdded} additional turns";

// ═══════════════════════════════════════════════════════════════════════════
// STEP 5 — OSM OVERPASS — identify junction types
// Query OSM for what type of intersection exists at each waypoint location
// ═══════════════════════════════════════════════════════════════════════════
function queryOverpass($lat, $lng, $radius = 30) {
    $q = "[out:json][timeout:5];(way(around:{$radius},{$lat},{$lng})[\"highway\"];);out body;>;out skel qt;";
    $url = "https://overpass-api.de/api/interpreter?data=" . urlencode($q);
    $ctx = stream_context_create(['http' => ['timeout' => 5, 'method' => 'GET',
        'header' => "User-Agent: RallyHub/1.0\r\n"]]);
    $res = @file_get_contents($url, false, $ctx);
    return $res ? json_decode($res, true) : null;
}

function classifyOSMJunction($osmData, $lat, $lng) {
    if (!$osmData || empty($osmData['elements'])) return null;

    // Count roads within radius
    $ways = array_filter($osmData['elements'], fn($e) => $e['type'] === 'way');
    $roadCount = count($ways);

    // Get road types
    $roadTypes = array_map(fn($w) => $w['tags']['highway'] ?? 'unknown', $ways);
    $isPrimary = in_array('primary', $roadTypes) || in_array('secondary', $roadTypes);

    if ($roadCount >= 4) return ['type' => 'Crossroads', 'roads' => $roadCount];
    if ($roadCount === 3) return ['type' => 'T-Junction', 'roads' => $roadCount];
    if ($roadCount === 2) return ['type' => 'Junction', 'roads' => $roadCount];
    return ['type' => 'Junction', 'roads' => $roadCount];
}

// Query OSM for waypoints with low confidence or unknown junction type
// Limit to 5 queries to avoid rate limiting
$overpassCount = 0;
foreach ($waypoints as &$wp) {
    if ($overpassCount >= 5) break;
    if ($wp['confidence'] < 85 || $wp['junction'] === 'Junction') {
        $osmData = queryOverpass($wp['lat'], $wp['lng'], 35);
        if ($osmData) {
            $jct = classifyOSMJunction($osmData, $wp['lat'], $wp['lng']);
            if ($jct) {
                $wp['junction'] = $jct['type'];
                $wp['osm_roads'] = $jct['roads'];
                // Boost confidence when OSM confirms a junction exists
                $wp['confidence'] = min(95, $wp['confidence'] + 12);
                $log[] = "OSM confirmed: " . $jct['type'] . " at " . $wp['lat'] . "," . $wp['lng'];
            }
        }
        $overpassCount++;
        usleep(200000); // 200ms between Overpass requests (rate limit)
    }
}
unset($wp);
$log[] = "OSM Overpass: queried {$overpassCount} junctions";

// ═══════════════════════════════════════════════════════════════════════════
// STEP 6 — SORT + ADD START/FINISH + CALCULATE PARTIAL DISTANCES
// ═══════════════════════════════════════════════════════════════════════════
// Sort by distance
usort($waypoints, fn($a, $b) => $a['dist_total'] <=> $b['dist_total']);

// Add stage start
array_unshift($waypoints, [
    'lat'          => round($filtered[0]['lat'], 6),
    'lng'          => round($filtered[0]['lng'], 6),
    'dist_total'   => 0,
    'dist_partial' => 0,
    'tulip'        => 'start',
    'junction'     => 'Stage Start',
    'angle'        => 0,
    'bearing_in'   => 0,
    'bearing_out'  => $filtered[0]['bearing'] ?? 0,
    'confidence'   => 100,
    'source'       => 'fixed',
    'notes'        => 'Stage Start',
    'instruction'  => 'Stage Start',
]);

// Add flying finish
$waypoints[] = [
    'lat'          => round(end($filtered)['lat'], 6),
    'lng'          => round(end($filtered)['lng'], 6),
    'dist_total'   => round($totalKm, 3),
    'dist_partial' => 0,
    'tulip'        => 'finish',
    'junction'     => 'Flying Finish',
    'angle'        => 0,
    'bearing_in'   => end($filtered)['bearing'] ?? 0,
    'bearing_out'  => 0,
    'confidence'   => 100,
    'source'       => 'fixed',
    'notes'        => 'Flying Finish',
    'instruction'  => 'Flying Finish',
];

// Calculate partial distances
$prev = 0;
foreach ($waypoints as $i => &$wp) {
    $wp['dist_partial'] = round($wp['dist_total'] - $prev, 3);
    $wp['number'] = $i + 1;
    $prev = $wp['dist_total'];
}
unset($wp);

// ═══════════════════════════════════════════════════════════════════════════
// STEP 7 — CONFIDENCE SUMMARY
// ═══════════════════════════════════════════════════════════════════════════
$highConf  = count(array_filter($waypoints, fn($w) => $w['confidence'] >= 80));
$medConf   = count(array_filter($waypoints, fn($w) => $w['confidence'] >= 60 && $w['confidence'] < 80));
$lowConf   = count(array_filter($waypoints, fn($w) => $w['confidence'] < 60));
$avgConf   = count($waypoints) ? round(array_sum(array_column($waypoints, 'confidence')) / count($waypoints)) : 0;

// Return result
echo json_encode([
    'success'       => true,
    'waypoints'     => $waypoints,
    'track'         => [
        'raw_points'     => count($rawPoints),
        'filtered_points'=> count($filtered),
        'total_km'       => round($totalKm, 3),
        'osrm_matched'   => !empty($matchedTrack),
        'osrm_confidence'=> $matchConfidence,
        'matched_track'  => $matchedTrack,
    ],
    'summary' => [
        'total_waypoints' => count($waypoints),
        'high_confidence' => $highConf,
        'med_confidence'  => $medConf,
        'low_confidence'  => $lowConf,
        'avg_confidence'  => $avgConf,
    ],
    'log' => $debug ? $log : [],
], JSON_PRETTY_PRINT);
