<?php
/**
 * Distance helpers for stages.
 *   rh_km(lat1, lng1, lat2, lng2)                 great-circle distance in km
 *   rh_route_points($sectionRow)                  stage route as [[lat,lng], ...] (from route_waypoints)
 *   rh_distance_along_km($route, $lat, $lng)      how far along the route a position is (km)
 *   rh_travelled_km($pdo, $section, $deviceId)    how far a car has got into a stage (km), or null
 */
function rh_km(float $a1, float $o1, float $a2, float $o2): float {
    $r = M_PI / 180; $dA = ($a2 - $a1) * $r; $dO = ($o2 - $o1) * $r;
    $h = sin($dA / 2) ** 2 + cos($a1 * $r) * cos($a2 * $r) * sin($dO / 2) ** 2;
    return 6371.0 * 2 * atan2(sqrt($h), sqrt(1 - $h));
}

function rh_route_points(array $sec): array {
    $raw = $sec['route_waypoints'] ?? null;
    $wp  = is_string($raw) ? json_decode($raw, true) : (is_array($raw) ? $raw : null);
    $pts = [];
    foreach ((array)$wp as $p) {
        if (isset($p['lat'], $p['lng']))      $pts[] = [(float)$p['lat'], (float)$p['lng']];
        elseif (isset($p[0], $p[1]))          $pts[] = [(float)$p[0], (float)$p[1]];
    }
    return $pts;
}

/** Project a position onto the route polyline; distance from the start to that point. */
function rh_distance_along_km(array $route, float $lat, float $lng): float {
    $best = INF; $bestAlong = 0.0; $acc = 0.0;
    $kx = cos(deg2rad($lat)) * 111.320; $ky = 110.574;      // local flat projection, km per degree
    for ($i = 1, $n = count($route); $i < $n; $i++) {
        [$a1, $o1] = $route[$i - 1]; [$a2, $o2] = $route[$i];
        $ax = $o1 * $kx; $ay = $a1 * $ky; $bx = $o2 * $kx; $by = $a2 * $ky; $px = $lng * $kx; $py = $lat * $ky;
        $dx = $bx - $ax; $dy = $by - $ay; $len2 = $dx * $dx + $dy * $dy;
        $t  = $len2 > 0 ? max(0, min(1, (($px - $ax) * $dx + ($py - $ay) * $dy) / $len2)) : 0;
        $cx = $ax + $t * $dx; $cy = $ay + $t * $dy;
        $d  = hypot($px - $cx, $py - $cy);
        $seg = rh_km($a1, $o1, $a2, $o2);
        if ($d < $best) { $best = $d; $bestAlong = $acc + $t * $seg; }
        $acc += $seg;
    }
    return $bestAlong;
}

/** Car's latest position. */
function rh_latest_position(PDO $pdo, int $deviceId): ?array {
    try {
        $st = $pdo->prepare("SELECT latitude, longitude FROM latest_gps WHERE device_id = ?");
        $st->execute([$deviceId]);
        if (($r = $st->fetch(PDO::FETCH_ASSOC)) && $r['latitude']) return [(float)$r['latitude'], (float)$r['longitude']];
    } catch (Throwable $e) {}
    $st = $pdo->prepare("SELECT latitude, longitude FROM gps_data WHERE device_id = ? ORDER BY id DESC LIMIT 1");
    $st->execute([$deviceId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return ($r && $r['latitude']) ? [(float)$r['latitude'], (float)$r['longitude']] : null;
}

/** km travelled into the stage: along the stored route, else straight-line from the start. */
function rh_travelled_km(PDO $pdo, array $sec, int $deviceId): ?float {
    $pos = rh_latest_position($pdo, $deviceId);
    if (!$pos) return null;
    $route = rh_route_points($sec);
    if (count($route) >= 2) return rh_distance_along_km($route, $pos[0], $pos[1]);
    if (!empty($sec['start_lat']) && !empty($sec['start_lng'])) return rh_km((float)$sec['start_lat'], (float)$sec['start_lng'], $pos[0], $pos[1]);
    return null;
}
