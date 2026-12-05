<?php
/**
 * Penalties found automatically from the system's own data (2026 FMU NCR).
 *
 * Already automatic elsewhere (tc_lib.php): late / early at time controls (Art. 44.2.10)
 * and maximum lateness (Art. 45.1).
 *
 * Found here, each with the evidence, for the Clerk of the Course to apply with one click
 * (or applied straight away when "apply automatically" is on for the event):
 *   start_delay  Art. 48.4.1  stage start later than the provisional start (TC check-in + the itinerary's gap, 2 min here; Art. 44.3.1),
 *                             more than the delay the whole field had at that start (organiser delays are not the crew's fault)
 *   false_start  Art. 48.6    tracker shows the car moving away from the start line before its start time
 *   speeding     Art. 34.3.4  tracker speed above the limit of a speed-controlled zone (slow zones)
 *   no_checkin   —            a time control with no time while the car has times further on (report only, no penalty)
 * Offence numbers (1st, 2nd, 3rd) are counted per car across the rally.
 */
require_once __DIR__ . '/results_lib.php';
require_once __DIR__ . '/tc_lib.php';

const RH_FS_WINDOW_S = 30;    // look this far before the start time (car must be still on the line, Art. 48.2.4)
const RH_FS_MARGIN_S = 2;     // ignore the last 2 s (GPS fix every second, clocks rounded)
const RH_FS_SPEED    = 15;    // km/h: moving, not creeping / GPS noise
const RH_FS_RADIUS_M = 150;   // only points this close to the start line
const RH_AUTO_EVERY_S = 60;   // automatic apply runs at most once a minute
const RH_LOCAL_TZ = 'Africa/Kampala';

function rh_auto_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS rally_penalty_auto (
        id INT AUTO_INCREMENT PRIMARY KEY,
        event_id INT NOT NULL,
        akey VARCHAR(120) NOT NULL,
        state VARCHAR(12) NOT NULL,
        penalty_id INT NULL,
        decided_by VARCHAR(60) NULL,
        decided_at DATETIME NULL,
        UNIQUE KEY uk_ev_key (event_id, akey)
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS rally_auto_settings (
        event_id INT PRIMARY KEY,
        auto_apply TINYINT(1) NOT NULL DEFAULT 0,
        last_run DATETIME NULL
    )");
}

function rh_auto_settings(PDO $pdo, int $eventId): array {
    try { $q = $pdo->prepare("SELECT * FROM rally_auto_settings WHERE event_id = ?"); $q->execute([$eventId]); $r = $q->fetch(PDO::FETCH_ASSOC); }
    catch (Throwable $e) { $r = false; }
    return ['auto_apply' => (bool)($r['auto_apply'] ?? false), 'last_run' => $r['last_run'] ?? null];
}

/** A tracker's GPS time (true UTC seconds) as the same kind of number strtotime() gives for the officials' local clock times. */
function rh_gps_local_ts(int $unix): int {
    $d = new DateTime('@' . $unix); $d->setTimezone(new DateTimeZone(RH_LOCAL_TZ));
    return strtotime($d->format('Y-m-d H:i:s'));
}
function rh_local_to_gps(int $ts): int {   // inverse of the above
    $d = new DateTime(date('Y-m-d H:i:s', $ts), new DateTimeZone(RH_LOCAL_TZ));
    return $d->getTimestamp();
}
function rh_dist_m(float $a, float $b, float $c, float $d): float {
    $r = 6371000; $p1 = deg2rad($a); $p2 = deg2rad($c);
    $x = sin(($p2 - $p1) / 2) ** 2 + cos($p1) * cos($p2) * sin(deg2rad($d - $b) / 2) ** 2;
    return 2 * $r * asin(min(1, sqrt($x)));
}

/**
 * Everything found, keyed by a stable id: [akey => [rule, section_id, car, qty, offence, seconds, reason, evidence, at, state, penalty_id]]
 * state: '' (waiting for a decision), 'applied' or 'dismissed'.
 */
function rh_auto_detect(PDO $pdo, int $eventId, array $sections, array $devices, ?array $TC = null): array {
    rh_auto_schema($pdo);
    $TC = $TC ?? rh_tc_compute($pdo, $eventId, array_map(fn($d) => (string)$d['car_number'], $devices));
    $secById = []; $order = [];
    foreach ($sections as $i => $s) { $secById[(int)$s['id']] = $s; $order[(int)$s['id']] = $i; }
    $found = [];
    $add = function (string $key, array $f) use (&$found) { $found[$key] = $f + ['qty' => null, 'offence' => null, 'seconds' => 0, 'evidence' => '', 'at' => 0]; };
    $manual = ['time card', 'marshal app', 'start app', 'TC screen'];   // times entered by officials (not tracker guesses)
    $hm = fn($ts) => date('H:i:s', $ts);

    // 1. Stage start delayed by the crew (Art. 48.4.1) and 4. controls with no time
    $ctrls = $TC['controls'];
    foreach ($ctrls as $i => $c) {
        $prev = $ctrls[$i - 1] ?? null;
        if ($c['tc_type'] === 'sc' && !empty($c['section_id']) && isset($secById[(int)$c['section_id']]) && $prev && $prev['leg'] == $c['leg'] && $prev['tc_type'] !== 'sc') {
            $delays = []; $ssGap = rh_tc_ss_gap($prev, $c);
            foreach ($TC['grid'] as $car => $g) {
                $p = $g[$prev['id']] ?? null; $a = $g[$c['id']] ?? null;
                if (!$p || !$a || $p['actual'] === null || $a['actual'] === null || !in_array($a['src'], $manual, true)) continue;
                $prov = intdiv($p['actual'], 60) * 60 + $ssGap;   // provisional start = check-in minute + the itinerary's gap (Art. 44.3.1)
                $delays[(string)$car] = ['d' => $a['actual'] - $prov, 'prov' => $prov, 'act' => $a['actual'], 'tc' => $p['actual']];
            }
            if (count($delays) >= 1) {
                $v = array_map(fn($x) => max(0, $x['d']), array_values($delays)); sort($v);
                $field = $v[intdiv(count($v), 2)];   // delay most cars had (organiser), not counted
                foreach ($delays as $car => $x) {
                    $over = $x['d'] - $field;
                    if ($over < 60) continue;
                    $min = (int)ceil($over / 60);
                    $add("start_delay:{$c['section_id']}:$car", ['rule' => 'start_delay', 'section_id' => (int)$c['section_id'], 'car' => $car, 'qty' => $min, 'seconds' => $min * 60, 'at' => $x['act'],
                        'reason' => "Started {$secById[(int)$c['section_id']]['section_code']} at {$hm($x['act'])}; provisional start " . date('H:i', $x['prov']) . " (TC {$prev['tc_code']} " . date('H:i', $x['tc']) . " + " . ($ssGap / 60) . " min)",
                        'evidence' => ($field > 0 ? 'Field delay of ' . round($field / 60, 1) . ' min not counted. ' : '') . 'Check the delay was the crew\'s fault.']);
                }
            }
        }
    }
    foreach ($TC['grid'] as $car => $g) {
        foreach ($ctrls as $i => $c) {
            $cell = $g[$c['id']] ?? null;
            if (!$cell || $cell['actual'] !== null || $c['tc_type'] === 'sc') continue;
            $later = false;
            for ($j = $i + 1; $j < count($ctrls) && $ctrls[$j]['leg'] == $c['leg']; $j++) if (($g[$ctrls[$j]['id']]['actual'] ?? null) !== null) { $later = true; break; }
            if ($later) $add("no_checkin:{$c['id']}:$car", ['rule' => 'no_checkin', 'section_id' => 0, 'car' => (string)$car, 'tc' => $c['tc_code'],
                'reason' => "No time at TC {$c['tc_code']} ({$c['tc_name']}) but the car has times further on", 'evidence' => 'Enter the time from the time card, or report to the Stewards.']);
        }
    }

    // 2. False start from the tracker (Art. 48.6)
    $devByCar = []; foreach ($devices as $d) if (!empty($d['id']) && is_numeric($d['id'])) $devByCar[(string)$d['car_number']] = (int)$d['id'];
    $gpsQ = null;
    try { $gpsQ = $pdo->prepare("SELECT latitude, longitude, speed, `timestamp` FROM gps_data WHERE device_id = ? AND `timestamp` BETWEEN ? AND ? ORDER BY `timestamp`"); } catch (Throwable $e) {}
    if ($gpsQ) foreach ($ctrls as $c) {
        if ($c['tc_type'] !== 'sc' || empty($c['section_id'])) continue;
        $s = $secById[(int)$c['section_id']] ?? null;
        if (!$s || empty($s['start_lat']) || empty($s['start_lng'])) continue;
        foreach ($TC['grid'] as $car => $g) {
            $a = $g[$c['id']] ?? null; $dev = $devByCar[(string)$car] ?? null;
            if (!$a || $a['actual'] === null || !$dev || !in_array($a['src'], $manual, true)) continue;
            $t0 = rh_local_to_gps($a['actual']);
            try { $gpsQ->execute([$dev, $t0 - RH_FS_WINDOW_S, $t0 - RH_FS_MARGIN_S]); $pts = $gpsQ->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) { $pts = []; }
            foreach ($pts as $pt) {
                if ((float)$pt['speed'] < RH_FS_SPEED) continue;
                if (rh_dist_m((float)$pt['latitude'], (float)$pt['longitude'], (float)$s['start_lat'], (float)$s['start_lng']) > RH_FS_RADIUS_M) continue;
                $early = $t0 - (int)$pt['timestamp'];
                $add("false_start:{$s['id']}:$car", ['rule' => 'false_start', 'section_id' => (int)$s['id'], 'car' => (string)$car, 'at' => $a['actual'],
                    'reason' => "Tracker: moving at " . round((float)$pt['speed']) . " km/h at " . $hm(rh_gps_local_ts((int)$pt['timestamp'])) . ", {$early} s before the start time {$hm($a['actual'])} ({$s['section_code']})",
                    'evidence' => 'GPS point ' . round(rh_dist_m((float)$pt['latitude'], (float)$pt['longitude'], (float)$s['start_lat'], (float)$s['start_lng'])) . ' m from the start line.']);
                break;
            }
        }
    }

    // 3. Speeding in speed-controlled zones, from the tracker (Art. 34.3.4)
    try {
        $q = $pdo->prepare("SELECT i.id, i.device_id, i.entry_time, i.max_speed_kph, sz.speed_limit_kph, sz.name AS zone, sz.section_id, d.car_number
            FROM slow_zone_infractions i JOIN slow_zones sz ON sz.id = i.slow_zone_id JOIN devices d ON d.id = i.device_id
            WHERE sz.event_id = ? AND i.max_speed_kph > sz.speed_limit_kph ORDER BY i.entry_time");
        $q->execute([$eventId]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $over = (int)floor((float)$r['max_speed_kph'] - (float)$r['speed_limit_kph']);   // whole km/h over (GPS benefit to the crew)
            if ($over < 1 || !isset($secById[(int)$r['section_id']])) continue;
            $at = is_numeric($r['entry_time']) ? rh_gps_local_ts((int)$r['entry_time']) : (int)strtotime((string)$r['entry_time']);
            $add("speeding:zone{$r['id']}", ['rule' => 'speeding', 'section_id' => (int)$r['section_id'], 'car' => (string)$r['car_number'], 'qty' => $over, 'at' => $at,
                'reason' => "Tracker: " . round((float)$r['max_speed_kph'], 1) . " km/h in {$r['zone']} (limit {$r['speed_limit_kph']} km/h), {$over} km/h over",
                'evidence' => $at ? 'At ' . date('H:i:s', $at) . '.' : '']);
        }
    } catch (Throwable $e) {}

    // Decisions already taken
    $dec = [];
    // (an applied one whose penalty was later removed in the Penalties tab counts as dismissed)
    try { $q = $pdo->prepare("SELECT a.akey, IF(a.state = 'applied' AND (p.id IS NULL OR p.voided_at IS NOT NULL), 'dismissed', a.state) AS state, a.penalty_id
            FROM rally_penalty_auto a LEFT JOIN rally_penalties p ON p.id = a.penalty_id WHERE a.event_id = ?");
          $q->execute([$eventId]); foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $dec[$r['akey']] = $r; }
    catch (Throwable $e) {}
    foreach ($found as $k => &$f) { $f['state'] = $dec[$k]['state'] ?? ''; $f['penalty_id'] = $dec[$k]['penalty_id'] ?? null; } unset($f);

    // Offence number per car (1st, 2nd, 3rd …): earlier stage first, then time; dismissed ones do not count.
    // Penalties of the same kind entered by hand count too.
    $handCount = [];
    try {
        $q = $pdo->prepare("SELECT p.id, p.car_number, p.rule, p.section_id FROM rally_penalties p WHERE p.event_id = ? AND p.voided_at IS NULL AND p.rule IN ('false_start','speeding')");
        $q->execute([$eventId]);
        $autoIds = array_filter(array_map(fn($x) => (int)$x['penalty_id'], $dec));
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) if (!in_array((int)$r['id'], $autoIds, true)) $handCount[$r['rule']][(string)$r['car_number']][] = $order[(int)$r['section_id']] ?? 0;
    } catch (Throwable $e) {}
    $RULES = rh_penalty_rules();
    $by = [];
    foreach ($found as $k => $f) if (in_array($f['rule'], ['false_start', 'speeding'], true) && $f['state'] !== 'dismissed') $by[$f['rule']][$f['car']][] = $k;
    foreach ($by as $rule => $cars) foreach ($cars as $car => $keys) {
        usort($keys, fn($a, $b) => [($order[$found[$a]['section_id']] ?? 0), $found[$a]['at']] <=> [($order[$found[$b]['section_id']] ?? 0), $found[$b]['at']]);
        foreach ($keys as $n => $k) {
            $pos = $order[$found[$k]['section_id']] ?? 0;
            $before = count(array_filter($handCount[$rule][$car] ?? [], fn($o) => $o <= $pos));
            $off = $n + 1 + $before;
            $found[$k]['offence'] = $off;
            $r = $RULES[$rule];
            if ($rule === 'false_start') $found[$k]['seconds'] = $r['offence'][$off] ?? null;              // 4th+: Stewards
            else $found[$k]['seconds'] = isset($r['offence_per'][$off]) ? $r['offence_per'][$off] * $found[$k]['qty'] : null;   // 4th: disqualification (Stewards)
        }
    }
    uasort($found, fn($a, $b) => [($order[$a['section_id']] ?? -1), $a['at'], $a['car']] <=> [($order[$b['section_id']] ?? -1), $b['at'], $b['car']]);
    return $found;
}

/** Turn a finding into a penalty. Returns the new penalty id, or null when it cannot be applied (report only / Stewards). */
function rh_auto_apply(PDO $pdo, int $eventId, string $key, array $f, string $by): ?int {
    if ($f['state'] !== '' || $f['rule'] === 'no_checkin' || !$f['section_id'] || $f['seconds'] === null || $f['seconds'] <= 0) return null;
    $reason = ($f['offence'] ? ['', '1st', '2nd', '3rd'][$f['offence']] . ' offence. ' : '') . $f['reason'];
    $pdo->beginTransaction();
    try {
        $ins = $pdo->prepare("INSERT INTO rally_penalty_auto (event_id, akey, state, decided_by, decided_at) VALUES (?, ?, 'applied', ?, NOW())");
        $ins->execute([$eventId, $key, $by]);   // unique key: never applied twice
        $pdo->prepare("INSERT INTO rally_penalties (event_id, section_id, car_number, rule, quantity, seconds, reason, decision_ref, entered_by) VALUES (?,?,?,?,?,?,?,?,?)")
            ->execute([$eventId, $f['section_id'], $f['car'], $f['rule'], $f['qty'], $f['seconds'], mb_substr($reason, 0, 200), 'Auto', $by]);
        $pid = (int)$pdo->lastInsertId();
        $pdo->prepare("UPDATE rally_penalty_auto SET penalty_id = ? WHERE event_id = ? AND akey = ?")->execute([$pid, $eventId, $key]);
        $pdo->commit();
        return $pid;
    } catch (Throwable $e) { $pdo->rollBack(); return null; }
}

function rh_auto_dismiss(PDO $pdo, int $eventId, string $key, string $by): void {
    rh_auto_schema($pdo);
    $pdo->prepare("INSERT INTO rally_penalty_auto (event_id, akey, state, decided_by, decided_at) VALUES (?, ?, 'dismissed', ?, NOW())
        ON DUPLICATE KEY UPDATE state = IF(state = 'applied', state, 'dismissed'), decided_by = VALUES(decided_by), decided_at = NOW()")->execute([$eventId, $key, $by]);
}

/** When "apply automatically" is on: apply everything new (at most once a minute). Safe to call on every page load. */
function rh_auto_run(PDO $pdo, int $eventId): int {
    try {
        rh_auto_schema($pdo);
        $set = rh_auto_settings($pdo, $eventId);
        if (!$set['auto_apply']) return 0;
        if ($set['last_run'] && time() - strtotime($set['last_run']) < RH_AUTO_EVERY_S) return 0;
        $pdo->prepare("UPDATE rally_auto_settings SET last_run = NOW() WHERE event_id = ?")->execute([$eventId]);
        [$sections, $devices] = rh_results_load($pdo, $eventId);
        $n = 0;
        foreach (rh_auto_detect($pdo, $eventId, $sections, $devices) as $k => $f) if (rh_auto_apply($pdo, $eventId, $k, $f, 'auto')) $n++;
        return $n;
    } catch (Throwable $e) { error_log('[auto penalties] ' . $e->getMessage()); return 0; }
}
