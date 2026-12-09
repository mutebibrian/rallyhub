<?php
/**
 * Spectator data for an event, shared by spectators.php and tools/fan_viewing_points.php:
 *   stages  — stages (not cancelled) with due_date / due_time (first car, from the itinerary)
 *   routes  — stage roads, one per road (SS1 / SS3 / SS5 on one road = one route): codes, name, pts [[lat,lng],..]
 *   spots   — points from kml/spectators/<event>.kml: name, desc, kind (view|service|info), lat, lng,
 *             routes (indexes of stage roads within 1 km, nearest first), km (to the nearest)
 *   lines   — spectator access roads; areas — parking / service / VIP areas (polygons)
 */
function rh_spectator_data(PDO $pdo, int $eid): array
{
    // ── Stages, with first-car due time from the itinerary (stage start controls) ──
    $stages = [];
    if ($eid) {
        $q = $pdo->prepare("SELECT * FROM rally_sections WHERE event_id = ? AND COALESCE(status,'') <> 'cancelled' ORDER BY day_number, sort_order, CAST(SUBSTRING(section_code,3) AS UNSIGNED)");
        $q->execute([$eid]); $stages = $q->fetchAll();
        $due = [];
        try { $t = $pdo->prepare("SELECT section_id, leg_date, plan_due, classes FROM rally_time_controls WHERE event_id = ? AND tc_type = 'sc' AND section_id IS NOT NULL");
            $t->execute([$eid]); foreach ($t->fetchAll() as $r) $due[(int)$r['section_id']] = $r; } catch (Throwable $e) {}
        foreach ($stages as &$s) { $d = $due[(int)$s['id']] ?? null;
            $s['due_date'] = $d['leg_date'] ?? null; $s['due_time'] = !empty($d['plan_due']) ? substr($d['plan_due'], 0, 5) : null;
            $s['crc_skip'] = ($d['classes'] ?? '') === '!CRC'; }
        unset($s);
    }
    // Same road run more than once (e.g. SS1 / SS3 / SS5) is drawn once
    $routes = [];
    foreach ($stages as $s) {
        $pts = [];
        if (!empty($s['route_waypoints']) && ($j = json_decode($s['route_waypoints'], true)) && is_array($j))
            foreach ($j as $p) if (isset($p['lat'], $p['lng'])) $pts[] = [round((float)$p['lat'], 5), round((float)$p['lng'], 5)];
        if (count($pts) < 2 && $s['start_lat'] !== null && $s['end_lat'] !== null) $pts = [[(float)$s['start_lat'], (float)$s['start_lng']], [(float)$s['end_lat'], (float)$s['end_lng']]];
        if (count($pts) < 2 || abs($pts[0][0]) > 90) continue;
        if (count($pts) > 500) { $st = count($pts) / 500; $th = []; for ($i = 0; $i < 500; $i++) $th[] = $pts[(int)floor($i * $st)]; $th[] = end($pts); $pts = $th; }
        $key = sprintf('%.4f,%.4f,%.4f,%.4f', $pts[0][0], $pts[0][1], end($pts)[0], end($pts)[1]);
        if (!isset($routes[$key])) $routes[$key] = ['codes' => [], 'name' => preg_replace('/\s*\d+$/', '', (string)$s['section_name']), 'pts' => $pts];
        $routes[$key]['codes'][] = $s['section_code'];
    }
    $routes = array_values($routes);

    // ── Spectator layers from the KML ──
    $spots = []; $lines = []; $areas = [];
    $kf = __DIR__ . '/kml/spectators/' . $eid . '.kml';
    if ($eid && is_file($kf) && ($x = @simplexml_load_file($kf))) {
        $co = function ($txt) { $o = []; foreach (preg_split('/\s+/', trim((string)$txt)) as $t) { $p = explode(',', $t); if (count($p) >= 2) $o[] = [round((float)$p[1], 6), round((float)$p[0], 6)]; } return $o; };
        foreach ($x->xpath('//*[local-name()="Placemark"]') as $pm) {
            $nm = trim((string)($pm->xpath('*[local-name()="name"]')[0] ?? ''));
            $ds = trim(strip_tags((string)($pm->xpath('*[local-name()="description"]')[0] ?? '')));
            $lc = strtolower($nm);
            if ($g = $pm->xpath('.//*[local-name()="Point"]/*[local-name()="coordinates"]')) {
                $c = $co($g[0]); if (!$c) continue;
                $kind = (strpos($lc, 'spectator') !== false) || (strpos($lc, 'view') !== false) ? 'view' : (preg_match('/service|regroup|refuel/', $lc) ? 'service' : 'info');
                $spots[] = ['name' => ucwords($lc), 'desc' => $ds, 'kind' => $kind, 'lat' => $c[0][0], 'lng' => $c[0][1]];
            } elseif ($g = $pm->xpath('.//*[local-name()="LineString"]/*[local-name()="coordinates"]')) {
                $c = $co($g[0]); if (count($c) < 2) continue;
                $lines[] = ['name' => $lc === 'spectators' ? 'Spectator road' : ucwords($lc), 'pts' => $c];
            } elseif ($g = $pm->xpath('.//*[local-name()="Polygon"]//*[local-name()="outerBoundaryIs"]//*[local-name()="coordinates"]')) {
                $c = $co($g[0]); if (count($c) < 3) continue;
                $kind = (strpos($lc, 'parking') !== false) ? 'parking' : ((strpos($lc, 'service') !== false) ? 'service' : ((strpos($lc, 'spectator') !== false) ? 'view' : 'info'));
                $areas[] = ['name' => ucwords($lc), 'kind' => $kind, 'pts' => $c];
            }
        }
    }
    // Nearest stage for each viewing point (distance to the route line)
    $segDist = function ($p, $a, $b) { $k = cos(deg2rad($p[0])) * 111.32; $ax = ($a[1] - $p[1]) * $k; $ay = ($a[0] - $p[0]) * 110.57; $bx = ($b[1] - $p[1]) * $k; $by = ($b[0] - $p[0]) * 110.57;
        $dx = $bx - $ax; $dy = $by - $ay; $l = $dx * $dx + $dy * $dy; $t = $l > 0 ? max(0, min(1, -($ax * $dx + $ay * $dy) / $l)) : 0; return hypot($ax + $t * $dx, $ay + $t * $dy); };
    foreach ($spots as &$sp) {
        // every stage road within 1 km of the point (two roads can share a viewing point), nearest first
        $near = [];
        foreach ($routes as $ri => $r) { $d = INF; for ($i = 1; $i < count($r['pts']); $i++) $d = min($d, $segDist([$sp['lat'], $sp['lng']], $r['pts'][$i - 1], $r['pts'][$i]));
            if ($d < 1) $near[$ri] = $d; }
        asort($near); $sp['routes'] = array_keys($near); $sp['km'] = $near ? round(reset($near), 2) : null;
    }
    unset($sp);
    usort($spots, fn($a, $b) => [$a['kind'] !== 'view', $a['name']] <=> [$b['kind'] !== 'view', $b['name']]);
    return ['stages' => $stages, 'routes' => $routes, 'spots' => $spots, 'lines' => $lines, 'areas' => $areas];
}
