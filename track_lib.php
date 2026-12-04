<?php
/**
 * track_lib.php — shared by track.php (team tracking page) and tools/push_worker.php
 * (push alerts to team phones): event, stages, car position, stage progress and
 * the "stopped on stage" rule.
 */

// ── Which event ──────────────────────────────────────────────────────────────
function trk_event(PDO $pdo): array {
    $want = (int)($_GET['event'] ?? 0);
    $tries = [];
    if ($want) $tries[] = ["SELECT id, event_name FROM rally_events WHERE id = ?", [$want]];
    $tries[] = ["SELECT id, event_name FROM rally_events WHERE status = 'active' ORDER BY event_date DESC, id DESC LIMIT 1", []];
    $tries[] = ["SELECT e.id, e.event_name FROM rhl_active_event a JOIN rally_events e ON e.id = a.event_id LIMIT 1", []];
    $tries[] = ["SELECT id, event_name FROM rally_events ORDER BY event_date DESC, id DESC LIMIT 1", []];
    foreach ($tries as [$sql, $args]) {
        try {
            $st = $pdo->prepare($sql); $st->execute($args);
            if ($r = $st->fetch(PDO::FETCH_ASSOC)) return ['id' => (int)$r['id'], 'name' => (string)$r['event_name']];
        } catch (Throwable $e) {}
    }
    return ['id' => 0, 'name' => 'Rally Hub'];
}

/** Stages of the event in running order, with their route for the map. */
function trk_stages(PDO $pdo, array $ev): array {
    $stages = [];
    $orders = ["day_number, sort_order, CAST(SUBSTRING(section_code, 3) AS UNSIGNED), section_code, id",
               "CAST(SUBSTRING(section_code, 3) AS UNSIGNED), section_code, id"];
    foreach ($orders as $ord) {
        try {
            $st = $pdo->prepare("SELECT id, section_code, section_name, distance_km, start_lat, start_lng, end_lat, end_lng,
                                        route_waypoints, status
                                 FROM rally_sections WHERE event_id = ? AND status <> 'cancelled' ORDER BY $ord");
            $st->execute([$ev['id']]);
            $stages = $st->fetchAll(PDO::FETCH_ASSOC);
            break;
        } catch (Throwable $e) {}
    }
    foreach ($stages as &$s) { $s['key'] = 'rs' . $s['id']; $s['rhl_id'] = null; }
    unset($s);
    // Marshal-app stages: linked to a stage above, or belonging to the event by name only
    try {
        $st = $pdo->prepare("SELECT id, rally_section_id, section_code, section_name, distance_km FROM rhl_sections
                             WHERE rally_section_id IN (SELECT id FROM rally_sections WHERE event_id = ?)
                                OR (rally_section_id IS NULL AND event_name = ?)
                             ORDER BY CAST(SUBSTRING(section_code, 3) AS UNSIGNED), section_code, id");
        $st->execute([$ev['id'], $ev['name']]);
        $byRs = [];
        foreach ($stages as $i => $s) $byRs[(int)$s['id']] = $i;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ($r['rally_section_id'] && isset($byRs[(int)$r['rally_section_id']])) {
                $stages[$byRs[(int)$r['rally_section_id']]]['rhl_id'] = (int)$r['id'];
            } elseif (!$r['rally_section_id']) {
                $stages[] = ['id' => null, 'key' => 'rhl' . $r['id'], 'rhl_id' => (int)$r['id'],
                             'section_code' => $r['section_code'], 'section_name' => $r['section_name'],
                             'distance_km' => $r['distance_km'], 'start_lat' => null, 'start_lng' => null,
                             'end_lat' => null, 'end_lng' => null, 'route_waypoints' => null, 'status' => 'active'];
            }
        }
    } catch (Throwable $e) {}
    return $stages;
}

/** Tracker devices of a car number (a car can have more than one record). */
function trk_devices(PDO $pdo, string $car): array {
    $st = $pdo->prepare("SELECT id FROM devices WHERE car_number = ? AND status = 'active'");
    $st->execute([$car]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/** Latest position of the car: the device that reported most recently. */
function trk_position(PDO $pdo, array $devs): ?array {
    if (!$devs) return null;
    $in = implode(',', $devs);
    $r = $pdo->query("SELECT device_id, latitude, longitude, speed, angle, satellites, updated_at,
                             TIMESTAMPDIFF(SECOND, updated_at, NOW()) AS seconds_ago
                      FROM latest_gps WHERE device_id IN ($in) AND latitude <> 0 AND longitude <> 0
                      ORDER BY updated_at DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

/** Done / running / next for every stage, for one car. */
function trk_progress(PDO $pdo, array $stages, string $car, array $devs): array {
    $now = time();
    $rhlIds = array_values(array_filter(array_column($stages, 'rhl_id')));
    $rsIds  = array_values(array_filter(array_map('intval', array_column($stages, 'id'))));
    $ff = $start = $tk = $run = [];
    if ($rhlIds) {
        $in = implode(',', array_map('intval', $rhlIds));
        try {
            $st = $pdo->prepare("SELECT section_id, elapsed_seconds, is_dnf FROM rhl_ff_times
                                 WHERE car_number = ? AND status <> 'cancelled' AND section_id IN ($in)");
            $st->execute([$car]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $ff[(int)$r['section_id']] = $r;
            $st = $pdo->prepare("SELECT section_id, start_time FROM rhl_start_times WHERE car_number = ? AND section_id IN ($in)");
            $st->execute([$car]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $start[(int)$r['section_id']] = $r['start_time'];
        } catch (Throwable $e) {}
    }
    if ($rsIds && $devs) {
        $inS = implode(',', $rsIds); $inD = implode(',', $devs);
        try {
            foreach ($pdo->query("SELECT section_id, total_seconds, status FROM section_times
                                  WHERE device_id IN ($inD) AND section_id IN ($inS)
                                    AND status IN ('completed','penalty','notional') AND total_seconds > 0") as $r)
                $tk[(int)$r['section_id']] = $r;
        } catch (Throwable $e) {}
        try {
            foreach ($pdo->query("SELECT section_id, start_time FROM active_section_runs
                                  WHERE device_id IN ($inD) AND section_id IN ($inS) AND status = 'in_progress'") as $r)
                $run[(int)$r['section_id']] = $r['start_time'];
        } catch (Throwable $e) {}
    }
    $out = []; $last = -1;
    foreach ($stages as $i => $s) {
        $h = $s['rhl_id']; $sid = (int)$s['id'];
        $p = ['key' => $s['key'], 'state' => 'pending', 'time' => null, 'started' => null];
        if ($h && isset($ff[$h])) {
            $p['state'] = (int)$ff[$h]['is_dnf'] ? 'dnf' : 'done';
            $p['time']  = $ff[$h]['elapsed_seconds'] !== null ? (float)$ff[$h]['elapsed_seconds'] : null;
        } elseif ($sid && isset($tk[$sid])) {
            $p['state'] = 'done'; $p['time'] = (float)$tk[$sid]['total_seconds'];
        } elseif ($h && isset($start[$h])) {
            $p['state'] = 'running'; $p['started'] = strtotime($start[$h]);
        } elseif ($sid && isset($run[$sid])) {
            $p['state'] = 'running'; $p['started'] = strtotime($run[$sid]);
        }
        if ($p['state'] === 'running' && $p['started'] && $now - $p['started'] > 3 * 3600) $p['state'] = 'pending'; // stale
        if ($p['state'] !== 'pending') $last = $i;
        $out[] = $p;
    }
    // Next stage: the first one not yet run after the last stage done or running
    foreach ($out as $i => &$p) {
        if ($i > $last && $p['state'] === 'pending') { $p['state'] = 'next'; break; }
    }
    unset($p);
    return $out;
}

/**
 * Team alert for one car: on a running stage and either not moving for 60 s or
 * more (same rule as Race Control), or no position for 90 s. Cars parked in
 * service or on road sections never raise it. Returns null or
 * ['type' => 'stopped'|'no_signal', 'seconds' => int, 'since' => unix time].
 */
function trk_stage_alert(PDO $pdo, array $prog, ?array $pos): ?array {
    if (!$pos || !in_array('running', array_column($prog, 'state'), true)) return null;
    if ((int)$pos['seconds_ago'] > 90) {
        return ['type' => 'no_signal', 'seconds' => (int)$pos['seconds_ago'], 'since' => time() - (int)$pos['seconds_ago']];
    }
    if ((float)$pos['speed'] >= 3) return null;
    $run = array_values(array_filter($prog, fn($p) => $p['state'] === 'running'))[0] ?? null;
    $st = $pdo->prepare("SELECT UNIX_TIMESTAMP(MAX(created_at)) FROM gps_data
                         WHERE device_id = ? AND speed >= 3 AND created_at > NOW() - INTERVAL 30 MINUTE");
    $st->execute([(int)$pos['device_id']]);
    $lastMoving = (int)$st->fetchColumn();
    $since = max($lastMoving ?: 0, (int)($run['started'] ?? 0));   // stopped since (not before the stage start)
    if (!$since) $since = time() - 1800;
    $stopped = time() - $since;
    return $stopped >= 60 ? ['type' => 'stopped', 'seconds' => $stopped, 'since' => $since] : null;
}
