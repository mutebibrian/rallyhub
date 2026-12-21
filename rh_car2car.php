<?php
/**
 * Car-to-car warnings — Rally Hub
 *
 * Each car's app asks car_api.php?action=poll every few seconds. On each poll this file checks
 * the recent alerts of the OTHER cars and gives this car an alarm when:
 *
 *   stopped / SOS / impact / danger  — that car is AHEAD of this car on the same stage,
 *                                      within 500 m along the route  → "slow down"
 *   overtake                         — that car is BEHIND this car, within 500 m,
 *                                      and asked to pass              → "let it pass"
 *
 * "Ahead/behind" is measured along the stage route (rally_sections.route_waypoints) of the stage
 * the alerting car is running. Without a route it falls back to 500 m straight-line distance.
 * Positions come from the tracker (latest_gps) or from the crew's phone (sent with each poll).
 * Every warning is stored in car_warnings (who was warned, how far, when acknowledged), and the
 * alert on the Race Control dashboard gets "warned #X (320 m behind)" added to its text.
 */
require_once __DIR__ . '/rh_route.php';

const C2C_RANGE_KM = 0.5;

function c2c_schema(PDO $pdo): void {
    static $done = false; if ($done) return; $done = true;
    $pdo->exec("CREATE TABLE IF NOT EXISTS car_warnings (
        id INT AUTO_INCREMENT PRIMARY KEY,
        alert_id INT NOT NULL,
        to_device_id INT NOT NULL,
        from_device_id INT NOT NULL,
        kind VARCHAR(20) NOT NULL,
        message VARCHAR(255) NOT NULL,
        distance_m INT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        acked_at DATETIME NULL,
        UNIQUE KEY one_per_car (alert_id, to_device_id),
        KEY to_dev (to_device_id, acked_at)
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS car_phone_pos (
        device_id INT PRIMARY KEY,
        latitude DECIMAL(10,7) NOT NULL,
        longitude DECIMAL(10,7) NOT NULL,
        updated_at DATETIME NOT NULL
    )");
}

/** The crew's phone position, sent with the poll. */
function c2c_note_position(PDO $pdo, int $dev, ?float $lat, ?float $lng): void {
    if (!$dev || !$lat || !$lng || abs($lat) > 90 || abs($lng) > 180) return;
    $pdo->prepare("REPLACE INTO car_phone_pos (device_id, latitude, longitude, updated_at) VALUES (?,?,?,NOW())")->execute([$dev, $lat, $lng]);
}

/** Freshest position of a car (phone or tracker) not older than $maxAge seconds, or null. */
function c2c_pos(PDO $pdo, int $dev, int $maxAge = 90): ?array {
    $best = null;
    $q = $pdo->prepare("SELECT latitude, longitude, TIMESTAMPDIFF(SECOND, updated_at, NOW()) AS age FROM car_phone_pos WHERE device_id = ?");
    $q->execute([$dev]);
    if (($r = $q->fetch(PDO::FETCH_ASSOC)) && $r['age'] <= $maxAge) $best = [(float)$r['latitude'], (float)$r['longitude'], (int)$r['age']];
    try {
        $q = $pdo->prepare("SELECT latitude, longitude, TIMESTAMPDIFF(SECOND, updated_at, NOW()) AS age FROM latest_gps WHERE device_id = ?");
        $q->execute([$dev]);
        if (($r = $q->fetch(PDO::FETCH_ASSOC)) && $r['latitude'] && $r['age'] <= $maxAge && (!$best || $r['age'] < $best[2]))
            $best = [(float)$r['latitude'], (float)$r['longitude'], (int)$r['age']];
    } catch (Throwable $e) {}
    return $best;
}

/** Route of the stage a car is running now (in-progress run), or []. */
function c2c_route_for(PDO $pdo, int $dev): array {
    static $cache = [];
    try {
        $q = $pdo->prepare("SELECT rs.id, rs.route_waypoints FROM active_section_runs asr JOIN rally_sections rs ON rs.id = asr.section_id
                            WHERE asr.device_id = ? AND asr.status = 'in_progress' ORDER BY asr.id DESC LIMIT 1");
        $q->execute([$dev]);
        $s = $q->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return []; }
    if (!$s) return [];
    return $cache[$s['id']] ??= rh_route_points($s);
}

/**
 * How far $b is ahead of $a along the route, in km (negative = behind). A closed circuit
 * (start and finish within 150 m) wraps, so a car just past the line is still close.
 * Without a route: null.
 */
function c2c_ahead_km(array $route, array $a, array $b): ?float {
    if (count($route) < 2) return null;
    $d = rh_distance_along_km($route, $b[0], $b[1]) - rh_distance_along_km($route, $a[0], $a[1]);
    $first = $route[0]; $last = $route[count($route) - 1];
    if (rh_km($first[0], $first[1], $last[0], $last[1]) < 0.15) {
        $len = 0.0; for ($i = 1; $i < count($route); $i++) $len += rh_km($route[$i-1][0], $route[$i-1][1], $route[$i][0], $route[$i][1]);
        if ($len > 0) { if ($d > $len / 2) $d -= $len; elseif ($d < -$len / 2) $d += $len; }
    }
    return $d;
}

/**
 * Run on each poll of car $me. Creates new warnings for this car and returns the ones it has
 * not acknowledged yet (newest first).
 */
function c2c_check(PDO $pdo, int $me, ?float $lat = null, ?float $lng = null): array {
    c2c_schema($pdo);
    c2c_note_position($pdo, $me, $lat, $lng);
    $mine = c2c_pos($pdo, $me);
    if ($mine) {
        $alerts = $pdo->prepare("
            SELECT a.id, a.device_id, a.alert_type, a.latitude, a.longitude, d.car_number, d.driver_name
            FROM alerts a JOIN devices d ON d.id = a.device_id
            WHERE a.device_id <> ?
              AND (   (a.alert_type IN ('section_stopped','sos','impact') AND a.created_at >= NOW() - INTERVAL 6 MINUTE)
                   OR (a.alert_type = 'danger'   AND a.created_at >= NOW() - INTERVAL 3 MINUTE)
                   OR (a.alert_type = 'overtake' AND a.created_at >= NOW() - INTERVAL 60 SECOND))
              AND NOT EXISTS (SELECT 1 FROM car_warnings w WHERE w.alert_id = a.id AND w.to_device_id = ?)
            ORDER BY a.id DESC LIMIT 30");
        $alerts->execute([$me, $me]);
        $seenSrc = [];
        foreach ($alerts->fetchAll(PDO::FETCH_ASSOC) as $a) {
            $src = (int)$a['device_id'];
            $kind = ['section_stopped' => 'stopped', 'sos' => 'sos', 'impact' => 'impact', 'danger' => 'danger', 'overtake' => 'overtake'][$a['alert_type']];
            if (isset($seenSrc[$src . $kind])) continue;     // newest alert of that car/kind only
            $seenSrc[$src . $kind] = true;
            // where the other car is: now (stopped cars do not move), else where the alert was raised
            $p = c2c_pos($pdo, $src, 120) ?: (($a['latitude'] && $a['longitude']) ? [(float)$a['latitude'], (float)$a['longitude']] : null);
            if (!$p) continue;
            $straight = rh_km($mine[0], $mine[1], $p[0], $p[1]);
            if ($straight > C2C_RANGE_KM + 0.2) continue;
            $route = c2c_route_for($pdo, $src) ?: c2c_route_for($pdo, $me);
            $ahead = c2c_ahead_km($route, $mine, $p);         // + : the other car is ahead of me
            if ($kind === 'overtake') {
                // the car asking to pass must be BEHIND me
                if ($ahead === null) { if ($straight > C2C_RANGE_KM) continue; $dist = $straight; }
                elseif ($ahead >= 0 || -$ahead > C2C_RANGE_KM) continue; else $dist = -$ahead;
            } else {
                // the stopped / hazard car must be AHEAD of me
                if ($ahead === null) { if ($straight > C2C_RANGE_KM) continue; $dist = $straight; }
                elseif ($ahead < -0.03 || $ahead > C2C_RANGE_KM) continue; else $dist = max(0, $ahead);
            }
            $m = (int)round($dist * 1000 / 10) * 10;
            $carTxt = 'CAR #' . ($a['car_number'] ?: $src);
            $msg = [
                'stopped'  => "$carTxt STOPPED {$m} m AHEAD — SLOW DOWN",
                'sos'      => "$carTxt SOS {$m} m AHEAD — SLOW DOWN, BE READY TO STOP",
                'impact'   => "$carTxt CRASHED {$m} m AHEAD — SLOW DOWN",
                'danger'   => "DANGER {$m} m AHEAD (reported by $carTxt) — SLOW DOWN",
                'overtake' => "$carTxt {$m} m BEHIND WANTS TO PASS — LET IT THROUGH",
            ][$kind];
            $ins = $pdo->prepare("INSERT IGNORE INTO car_warnings (alert_id, to_device_id, from_device_id, kind, message, distance_m) VALUES (?,?,?,?,?,?)");
            $ins->execute([$a['id'], $me, $src, $kind, $msg, $m]);
            if ($ins->rowCount()) {
                // show it on the Race Control dashboard alert too
                $meCar = (string)$pdo->query("SELECT car_number FROM devices WHERE id = " . (int)$me)->fetchColumn();
                $note = ' · warned #' . ($meCar ?: $me) . " ({$m} m " . ($kind === 'overtake' ? 'ahead' : 'behind') . ')';
                try { $pdo->prepare("UPDATE alerts SET alert_value = LEFT(CONCAT(alert_value, ?), 500) WHERE id = ?")->execute([$note, $a['id']]); } catch (Throwable $e) {}
            }
        }
    }
    $q = $pdo->prepare("SELECT id AS warning_id, kind, message, distance_m, created_at FROM car_warnings
                        WHERE to_device_id = ? AND acked_at IS NULL AND created_at >= NOW() - INTERVAL 10 MINUTE ORDER BY id DESC LIMIT 5");
    $q->execute([$me]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

function c2c_ack(PDO $pdo, int $me, int $id): void {
    c2c_schema($pdo);
    $pdo->prepare("UPDATE car_warnings SET acked_at = NOW() WHERE id = ? AND to_device_id = ? AND acked_at IS NULL")->execute([$id, $me]);
}
