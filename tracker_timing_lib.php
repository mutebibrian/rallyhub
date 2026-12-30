<?php
/**
 * tracker_timing_lib.php: stage times from the GPS trackers, worked out by line crossing.
 *
 * How a stage time is found:
 *  - FINISH: the flying-finish is a LINE across the road (two points, one at each road edge).
 *    When the car's path between two GPS fixes crosses that line, the exact moment is worked
 *    out between the two fixes, using the distance to the line and the car's speed at both
 *    fixes. With fixes every second this gives the crossing to a few tenths of a second.
 *  - START: the official start time is the one the start marshal gave (Rally Hub Live marshal
 *    app, rhl_start_times). Stage time = finish crossing - official start. If no marshal start
 *    exists, the moment the car crossed the start line is used instead and marked as a GPS start.
 *  - JUMP START: if the car crosses the start line more than 1 s before its official start,
 *    Race Control gets a "possible jump start" alert to check. It is never a penalty by itself.
 *  - Every time uses the tracker's own GPS clock, so fixes stored without signal and sent later
 *    still give the right time.
 *  - A crossing is only matched to a stage the car was started on (marshal start), or to a stage
 *    whose time window (optional) is open, so stages that share a road do not get the same run.
 *
 * Used by tcp_server.php (live) and tools/tracker_recompute.php (re-running saved GPS data).
 * Needs the columns added by tools/tracker_timing_setup.php; rtl_schema_ready() says if they exist.
 */

const RTL_TZ            = 'Africa/Kampala';
const RTL_MIN_STAGE_S   = 20;        // a finish less than 20 s after the start is not a stage run
const RTL_MAX_STAGE_S   = 3 * 3600;  // nor one more than 3 hours after it
const RTL_MAX_FIX_GAP_S = 60;        // fixes further apart than this are not joined into a crossing
const RTL_JUMP_TOL_MS   = 1000;      // start-line crossing this much before the official start = possible jump start

/** True when the timing columns exist (tools/tracker_timing_setup.php --apply has been run). */
function rtl_schema_ready(PDO $pdo): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    try {
        $a = $pdo->query("SHOW COLUMNS FROM rally_sections LIKE 'ff_lat1'")->fetch();
        $b = $pdo->query("SHOW COLUMNS FROM section_times LIKE 'timing_method'")->fetch();
        $c = $pdo->query("SHOW COLUMNS FROM active_section_runs LIKE 'start_exact'")->fetch();
        $ok = (bool)($a && $b && $c);
    } catch (Throwable $e) { $ok = false; }
    return $ok;
}

/** Epoch milliseconds -> 'Y-m-d H:i:s.vvv' in Kampala time (the database's clock). */
function rtl_ms_to_local(int $ms): string {
    $sec = intdiv($ms, 1000); $frac = $ms - $sec * 1000;
    if ($frac < 0) { $sec--; $frac += 1000; }
    $d = new DateTime('@' . $sec); $d->setTimezone(new DateTimeZone(RTL_TZ));
    return $d->format('Y-m-d H:i:s') . sprintf('.%03d', $frac);
}

/** 'Y-m-d H:i:s[.fff]' in Kampala time -> epoch milliseconds (null if empty or unreadable). */
function rtl_local_to_ms(?string $s): ?int {
    $s = trim((string)$s);
    if ($s === '' || strpos($s, '0000-00-00') === 0) return null;
    $frac = 0;
    if (preg_match('/\.(\d{1,6})$/', $s, $m)) { $frac = (int)round((float)('0.' . $m[1]) * 1000); $s = substr($s, 0, -strlen($m[0])); }
    $d = DateTime::createFromFormat('Y-m-d H:i:s', $s, new DateTimeZone(RTL_TZ));
    if (!$d) return null;
    return $d->getTimestamp() * 1000 + $frac;
}

/** Stage time in seconds as m:ss.sss */
function rtl_fmt(float $s): string {
    $m = (int)floor($s / 60);
    return sprintf('%d:%06.3f', $m, $s - $m * 60);
}

/** Point -> metres east/north of an origin (flat-earth; exact enough within a few km). */
function rtl_xy(float $lat, float $lng, float $lat0, float $lng0): array {
    $k = 111320.0;
    return [($lng - $lng0) * $k * cos(deg2rad($lat0)), ($lat - $lat0) * $k];
}

function rtl_dist(float $lat1, float $lng1, float $lat2, float $lng2): float {
    $r = 6371000; $dLat = deg2rad($lat2 - $lat1); $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
    return $r * 2 * atan2(sqrt($a), sqrt(1 - $a));
}

/**
 * Does the car's path p0->p1 cross the line A-B?
 * The line is lengthened by $margin metres at each end, to allow for GPS error at the road edge.
 * Returns the fraction (0..1) of the way from p0 to p1 where it crosses, or null.
 */
function rtl_segment_cross(array $p0, array $p1, array $a, array $b, float $margin = 10.0): ?float {
    $lat0 = $a['lat']; $lng0 = $a['lng'];
    [$px, $py] = rtl_xy($p0['lat'], $p0['lng'], $lat0, $lng0);
    [$qx, $qy] = rtl_xy($p1['lat'], $p1['lng'], $lat0, $lng0);
    [$bx, $by] = rtl_xy($b['lat'], $b['lng'], $lat0, $lng0);
    $len = hypot($bx, $by);
    if ($len < 0.5) return null;
    $ux = $bx / $len; $uy = $by / $len;
    // line from (A - margin) to (B + margin)
    $ax2 = -$ux * $margin; $ay2 = -$uy * $margin;
    $bx2 = $bx + $ux * $margin; $by2 = $by + $uy * $margin;
    $rx = $qx - $px; $ry = $qy - $py;          // car path
    $sx = $bx2 - $ax2; $sy = $by2 - $ay2;      // line
    $den = $rx * $sy - $ry * $sx;
    if (abs($den) < 1e-9) return null;         // moving along the line
    $t = (($ax2 - $px) * $sy - ($ay2 - $py) * $sx) / $den;
    $u = (($ax2 - $px) * $ry - ($ay2 - $py) * $rx) / $den;
    if ($t < 0 || $t > 1 || $u < 0 || $u > 1) return null;
    return $t;
}

/**
 * Car leaves a circle (centre, radius) between p0 (inside) and p1 (outside): fraction of the way
 * where it crosses the edge. Used when a stage has no start/finish line drawn yet.
 */
function rtl_circle_cross(array $p0, array $p1, float $clat, float $clng, float $radius, bool $entering): ?float {
    $d0 = rtl_dist($p0['lat'], $p0['lng'], $clat, $clng);
    $d1 = rtl_dist($p1['lat'], $p1['lng'], $clat, $clng);
    if ($entering ? !($d0 > $radius && $d1 <= $radius) : !($d0 <= $radius && $d1 > $radius)) return null;
    if (abs($d1 - $d0) < 1e-6) return 0.0;
    return max(0.0, min(1.0, ($radius - $d0) / ($d1 - $d0)));
}

/**
 * The moment (epoch ms) the car was at fraction $t of the way from p0 to p1.
 * Uses the speeds at both fixes (steady acceleration between them) when they agree with the
 * distance covered; otherwise assumes steady speed. Speeds are km/h, times epoch ms.
 */
function rtl_time_at(array $p0, array $p1, float $t): int {
    $T = ($p1['ms'] - $p0['ms']) / 1000.0;
    if ($T <= 0) return (int)$p1['ms'];
    $L  = rtl_dist($p0['lat'], $p0['lng'], $p1['lat'], $p1['lng']);
    $dc = $t * $L;
    $x  = $t * $T;                                   // steady speed
    $v0 = max(0.0, (float)($p0['speed'] ?? 0)) / 3.6;
    $v1 = max(0.0, (float)($p1['speed'] ?? 0)) / 3.6;
    $model = ($v0 + $v1) / 2 * $T;                   // distance the speeds say was covered
    if ($L > 1 && $model > 0 && abs($model - $L) / $L <= 0.35) {
        $k = $L / $model;                            // fit the speed curve to the real distance
        $a = ($v1 - $v0) / $T;
        $need = $dc / $k;
        if (abs($a) < 1e-6) { if ($v0 > 0) $x = $need / $v0; }
        else {
            $disc = $v0 * $v0 + 2 * $a * $need;
            if ($disc >= 0) { $cand = (-$v0 + sqrt($disc)) / $a; if ($cand >= 0 && $cand <= $T) $x = $cand; }
        }
    }
    return (int)round($p0['ms'] + $x * 1000);
}

/** Stages that can be timed by GPS now: active, with a finish line or a finish point. */
function rtl_sections(PDO $pdo, ?int $eventId = null, bool $activeOnly = true): array {
    static $cache = []; static $at = [];
    $key = ($eventId ?? 0) . ($activeOnly ? 'a' : 'x');
    if (isset($cache[$key]) && time() - $at[$key] < 30) return $cache[$key];   // re-read every 30 s
    $w = []; $p = [];
    if ($activeOnly) $w[] = "status = 'active'";
    if ($eventId) { $w[] = 'event_id = ?'; $p[] = $eventId; }
    $sql = "SELECT * FROM rally_sections" . ($w ? ' WHERE ' . implode(' AND ', $w) : '');
    $st = $pdo->prepare($sql); $st->execute($p);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $s) {
        $hasFinish = ($s['ff_lat1'] !== null && $s['ff_lat2'] !== null) || ($s['end_lat'] !== null && $s['end_lng'] !== null);
        if ($hasFinish) $out[] = $s;
    }
    $cache[$key] = $out; $at[$key] = time();
    return $out;
}

function rtl_has_line(array $s, string $pfx): bool {
    return isset($s[$pfx . 'lat1'], $s[$pfx . 'lng1'], $s[$pfx . 'lat2'], $s[$pfx . 'lng2'])
        && $s[$pfx . 'lat1'] !== null && $s[$pfx . 'lat2'] !== null;
}
function rtl_line(array $s, string $pfx): array {
    return [['lat' => (float)$s[$pfx . 'lat1'], 'lng' => (float)$s[$pfx . 'lng1']],
            ['lat' => (float)$s[$pfx . 'lat2'], 'lng' => (float)$s[$pfx . 'lng2']]];
}

/** Is the stage's optional time window open at this moment? (no window = always) */
function rtl_in_window(array $s, int $ms): bool {
    $a = rtl_local_to_ms($s['window_start'] ?? null);
    $b = rtl_local_to_ms($s['window_end'] ?? null);
    if ($a !== null && $ms < $a) return false;
    if ($b !== null && $ms > $b) return false;
    return true;
}

/** The car's official start on this stage from the marshal app (epoch ms), the newest entry. */
function rtl_marshal_start(PDO $pdo, int $sectionId, string $carNumber): ?int {
    $car = trim($carNumber);
    if ($car === '') return null;
    try {
        $st = $pdo->prepare("SELECT st.start_time FROM rhl_start_times st
                               JOIN rhl_sections h ON h.id = st.section_id
                              WHERE h.rally_section_id = ? AND (TRIM(st.car_number) = ? OR (TRIM(st.car_number) REGEXP '^[0-9]+$' AND ? REGEXP '^[0-9]+$' AND CAST(st.car_number AS UNSIGNED) = CAST(? AS UNSIGNED)))
                              ORDER BY st.id DESC LIMIT 1");
        $st->execute([$sectionId, $car, $car, $car]);
        $v = $st->fetchColumn();
        return $v ? rtl_local_to_ms((string)$v) : null;
    } catch (Throwable $e) { return null; }
}

/**
 * Looks at one move of a car (prev fix -> current fix) and records what it finds.
 * $prev/$cur: ['lat','lng','ms','speed']. $deviceId: devices.id. $car: its car number.
 * $opts: write (bool, default true) to save start runs and stage times;
 *        alert (callable($type, $text, $fix)) for Race Control alerts;
 *        log (callable($text)); sections (array) to use instead of the active stages;
 *        skip_existing (default true): skip stages the car already has a time on;
 *        gps_starts ([section_id => ms]) start-line crossings, used when write is false.
 * Returns a list of events: ['type' => 'start'|'finish'|'jump_start', 'section_id', ...].
 */
function rtl_handle_move(PDO $pdo, int $deviceId, string $car, array $prev, array $cur, array $opts = []): array {
    $write = $opts['write'] ?? true;
    $log   = $opts['log']   ?? function ($m) {};
    $alert = $opts['alert'] ?? function ($t, $m, $f) {};
    $events = [];
    $gapS = ($cur['ms'] - $prev['ms']) / 1000.0;
    if ($gapS <= 0 || $gapS > RTL_MAX_FIX_GAP_S) return $events;      // out of order, or a hole in the data
    $sections = $opts['sections'] ?? rtl_sections($pdo);

    // ---- 1. start line (or leaving the start circle) -------------------------------------------
    foreach ($sections as $s) {
        $t = null;
        if (rtl_has_line($s, 'sl_')) {
            [$A, $B] = rtl_line($s, 'sl_');
            $t = rtl_segment_cross($prev, $cur, $A, $B, (float)($s['line_margin_m'] ?? 10));
        } elseif ($s['start_lat'] !== null && $s['start_lng'] !== null) {
            $t = rtl_circle_cross($prev, $cur, (float)$s['start_lat'], (float)$s['start_lng'], (float)($s['start_radius'] ?: 30), false);
        }
        if ($t === null || max($prev['speed'] ?? 0, $cur['speed'] ?? 0) < 3) continue;
        $sMs = rtl_time_at($prev, $cur, $t);
        if (!rtl_in_window($s, $sMs)) continue;
        $sid = (int)$s['id'];
        if (($opts['skip_existing'] ?? true) && rtl_has_time($pdo, $deviceId, $sid)) continue;   // stage already done
        $events[] = ['type' => 'start', 'section_id' => $sid, 'ms' => $sMs];
        if ($write) {
            // the last start-line crossing before the finish counts (cars may move in the start queue)
            $pdo->prepare("UPDATE active_section_runs SET status = 'replaced' WHERE device_id = ? AND section_id = ? AND status = 'in_progress'")
                ->execute([$deviceId, $sid]);
            $pdo->prepare("INSERT INTO active_section_runs (device_id, section_id, start_time, start_exact, start_lat, start_lng, status)
                           VALUES (?, ?, ?, ?, ?, ?, 'in_progress')")
                ->execute([$deviceId, $sid, substr(rtl_ms_to_local($sMs), 0, 19), rtl_ms_to_local($sMs), $cur['lat'], $cur['lng']]);
        }
        $official = rtl_marshal_start($pdo, $sid, $car);
        if ($official !== null && $sMs < $official - RTL_JUMP_TOL_MS && $official - $sMs < 120000) {
            $early = ($official - $sMs) / 1000;
            $msg = sprintf('Possible jump start: car %s crossed the %s start line %.1f s before its start time (GPS). Please check.', $car, $s['section_code'] ?: $s['section_name'], $early);
            $events[] = ['type' => 'jump_start', 'section_id' => $sid, 'early_s' => $early];
            $alert('jump_start', $msg, $cur);
            $log($msg);
        }
    }

    // ---- 2. finish line (or entering the finish circle) ----------------------------------------
    $cands = [];
    foreach ($sections as $s) {
        $t = null; $method = '';
        if (rtl_has_line($s, 'ff_')) {
            [$A, $B] = rtl_line($s, 'ff_');
            $t = rtl_segment_cross($prev, $cur, $A, $B, (float)($s['line_margin_m'] ?? 10));
            $method = 'gps_line';
        } elseif ($s['end_lat'] !== null && $s['end_lng'] !== null) {
            $t = rtl_circle_cross($prev, $cur, (float)$s['end_lat'], (float)$s['end_lng'], (float)(($s['end_radius'] ?? 30) ?: 30), true);
            $method = 'gps_zone';
        }
        if ($t === null) continue;
        $fMs = rtl_time_at($prev, $cur, $t);
        if (!rtl_in_window($s, $fMs)) continue;
        $sid = (int)$s['id'];
        if (($opts['skip_existing'] ?? true) && rtl_has_time($pdo, $deviceId, $sid)) continue;
        // official start from the marshal app, else the car's own start-line crossing
        $startMs = rtl_marshal_start($pdo, $sid, $car); $src = 'marshal';
        if ($startMs === null || $fMs - $startMs < RTL_MIN_STAGE_S * 1000 || $fMs - $startMs > RTL_MAX_STAGE_S * 1000) {
            $startMs = null; $src = 'gps';
            if ($write) {
                $run = $pdo->prepare("SELECT start_exact, start_time FROM active_section_runs WHERE device_id = ? AND section_id = ? AND status = 'in_progress' ORDER BY id DESC LIMIT 1");
                $run->execute([$deviceId, $sid]);
                if ($r = $run->fetch(PDO::FETCH_ASSOC)) $startMs = rtl_local_to_ms($r['start_exact'] ?: $r['start_time']);
            } else {
                $startMs = $opts['gps_starts'][$sid] ?? null;   // re-runs keep their own start-line crossings
            }
        }
        if ($startMs === null) continue;
        $tot = ($fMs - $startMs) / 1000;
        if ($tot < RTL_MIN_STAGE_S || $tot > RTL_MAX_STAGE_S) continue;
        $cands[] = ['s' => $s, 'sid' => $sid, 'fMs' => $fMs, 'startMs' => $startMs, 'src' => $src, 'tot' => $tot, 'method' => $method];
    }
    // stages sharing one finish line: the one this car started most recently is the one it is on
    usort($cands, function ($x, $y) { return [$x['src'] !== 'marshal', -$x['startMs']] <=> [$y['src'] !== 'marshal', -$y['startMs']]; });
    if ($cands) {
        $c = $cands[0]; $s = $c['s'];
        $tot = round($c['tot'], 3);
        $events[] = ['type' => 'finish', 'section_id' => $c['sid'], 'ms' => $c['fMs'], 'start_ms' => $c['startMs'],
                     'start_source' => $c['src'], 'seconds' => $tot, 'method' => $c['method'], 'fix_gap_s' => round($gapS, 2)];
        if ($write) {
            $pdo->prepare("UPDATE active_section_runs SET status = 'completed' WHERE device_id = ? AND section_id = ? AND status = 'in_progress'")
                ->execute([$deviceId, $c['sid']]);
            $pdo->prepare("INSERT INTO section_times (device_id, section_id, event_id, start_time, end_time, total_seconds, status,
                                                      timing_method, start_source, start_exact, finish_exact, fix_gap_s)
                           VALUES (?, ?, ?, ?, ?, ?, 'completed', ?, ?, ?, ?, ?)")
                ->execute([$deviceId, $c['sid'], $s['event_id'],
                           substr(rtl_ms_to_local($c['startMs']), 0, 19), substr(rtl_ms_to_local($c['fMs']), 0, 19), $tot,
                           $c['method'], $c['src'], rtl_ms_to_local($c['startMs']), rtl_ms_to_local($c['fMs']), round($gapS, 2)]);
        }
        $log(sprintf('GPS finish: car %s %s %s (start %s, %s, fixes %.1f s apart)', $car, $s['section_code'] ?: $s['section_name'],
                     rtl_fmt($tot), $c['src'] === 'marshal' ? 'from marshal' : 'from GPS start line', $c['method'], $gapS));
    }
    return $events;
}

/** Has this car already got a stage time on this stage? (one GPS time per car and stage) */
function rtl_has_time(PDO $pdo, int $deviceId, int $sectionId): bool {
    $st = $pdo->prepare("SELECT 1 FROM section_times WHERE device_id = ? AND section_id = ? AND status IN ('completed','notional','dnf','dns') LIMIT 1");
    $st->execute([$deviceId, $sectionId]);
    return (bool)$st->fetchColumn();
}
