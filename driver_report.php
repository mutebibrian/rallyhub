<?php
/**
 * driver_report.php — Tracking Data Report for one car, for the Stewards / Clerk of the Course.
 *
 * Built like the tracking evidence used in FIA rallies: for each stage the car's start and finish,
 * stage time, average and maximum speed with the exact GPS time and coordinates, the fastest moments,
 * stops, data gaps, every speed-controlled zone (entry, exit, max speed, time and distance over the
 * limit), a speed trace and a plot of the route. Ends with the data source, a fingerprint of the
 * data used and signature boxes. Optional annex: every GPS point.
 *
 *   driver_report.php                                        → form
 *   driver_report.php?event_id=14&device=7                   → every stage the car has a time on
 *   driver_report.php?event_id=14&device=7&section=12        → one stage
 *   driver_report.php?event_id=14&device=7&from=...&to=...   → a time range (local time)
 *   add &pdf=1 to download it as a PDF, &annex=1 to add every GPS point
 */
require_once __DIR__ . '/rh_guard.php';
rh_require_staff(['admin', 'organiser', 'coc'], false);
require_once __DIR__ . '/rh_db.php';
require_once __DIR__ . '/results_lib.php';
$pdo = rh_new_pdo([PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);

const DR_TZ        = 'Africa/Kampala';
const DR_MARGIN_S  = 60;     // GPS shown before the start and after the finish
const DR_STOP_KMH  = 5;      // slower than this = stopped
const DR_STOP_MIN  = 20;     // a stop lasts at least this long (s)
const DR_GAP_S     = 10;     // no point for longer than this = data gap
const DR_ZONE_M    = 75;     // radius around a speed zone's entry / exit point
const DR_PEAKS     = 10;     // fastest moments listed per stage
const DR_PEAK_SEP  = 20;     // s between two listed fastest moments
const DR_ANNEX_MAX = 6000;   // GPS points per stage in the annex

$TZ = new DateTimeZone(DR_TZ);
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function lt(int $unix, string $f = 'H:i:s'): string { global $TZ; return (new DateTime('@' . $unix))->setTimezone($TZ)->format($f); }
function local_to_unix(string $s): ?int { global $TZ; try { return (new DateTime($s, $TZ))->getTimestamp(); } catch (Throwable $e) { return null; } }
function dist_m(float $a, float $b, float $c, float $d): float {
    $r = 6371000; $p1 = deg2rad($a); $p2 = deg2rad($c);
    $x = sin(($p2 - $p1) / 2) ** 2 + cos($p1) * cos($p2) * sin(deg2rad($d - $b) / 2) ** 2;
    return 2 * $r * asin(min(1, sqrt($x)));
}
function dur($s): string {
    if ($s === null) return '—';
    $s = (float)$s; $neg = $s < 0; $s = abs($s);
    $hh = intdiv((int)$s, 3600); $mm = intdiv((int)$s % 3600, 60); $ss = $s - $hh * 3600 - $mm * 60;
    $t = $hh ? sprintf('%d:%02d:%04.1f', $hh, $mm, $ss) : sprintf('%d:%04.1f', $mm, $ss);
    return ($neg ? '-' : '') . $t;
}
function coord($lat, $lng): string { return number_format((float)$lat, 6, '.', '') . ', ' . number_format((float)$lng, 6, '.', ''); }
function maplink($lat, $lng): string {
    return '<a class="ml" href="https://www.google.com/maps?q=' . number_format((float)$lat, 6, '.', '') . ',' . number_format((float)$lng, 6, '.', '') . '">' . coord($lat, $lng) . '</a>';
}
function cols(PDO $pdo, string $t): array {
    $q = $pdo->prepare("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
    $q->execute([$t]); return $q->fetchAll(PDO::FETCH_COLUMN);
}
function img_data(string $file): ?string {
    if (!is_file($file) || filesize($file) > 3000000) return null;
    $m = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp'][strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? null;
    return $m ? "data:$m;base64," . base64_encode(file_get_contents($file)) : null;
}
function svg_img(string $svg, string $alt, string $style = 'width:100%'): string {
    return '<img src="data:image/svg+xml;base64,' . base64_encode($svg) . '" alt="' . h($alt) . '" style="' . $style . '">';
}

// ── Lookups ────────────────────────────────────────────────────────────────
$events  = $pdo->query("SELECT id, event_name, event_date FROM rally_events ORDER BY event_date DESC, id DESC")->fetchAll();
$eventId = (int)($_GET['event_id'] ?? ($events[0]['id'] ?? 0));
$event   = null; foreach ($events as $e) if ((int)$e['id'] === $eventId) $event = $e;
[$sections] = $eventId ? rh_results_load($pdo, $eventId) : [[]];
$secById = array_column($sections, null, 'id');
$devCols = cols($pdo, 'devices');
$devices = $pdo->query("SELECT * FROM devices WHERE car_number IS NOT NULL AND car_number <> '' ORDER BY CAST(car_number AS UNSIGNED), car_number")->fetchAll();
$devById = array_column($devices, null, 'id');
$entry   = rh_entry_list($pdo);

$devId   = (int)($_GET['device'] ?? 0);
$secSel  = (int)($_GET['section'] ?? 0);
$fromIn  = trim((string)($_GET['from'] ?? ''));
$toIn    = trim((string)($_GET['to'] ?? ''));
$annex   = !empty($_GET['annex']);
$asPdf   = !empty($_GET['pdf']);
$error   = '';

// ── Stage windows for the car: [section_id => [from, to, start, finish, time, source]] ──
function stage_windows(PDO $pdo, int $eventId, array $dev, array $sections): array {
    $out = [];
    $stCols = cols($pdo, 'section_times');
    if (in_array('start_time', $stCols, true)) {
        $q = $pdo->prepare("SELECT * FROM section_times WHERE device_id = ? AND event_id = ? AND start_time IS NOT NULL ORDER BY id DESC");
        $q->execute([(int)$dev['id'], $eventId]);
        foreach ($q->fetchAll() as $t) {
            $sid = (int)$t['section_id'];
            if (isset($out[$sid]) || !isset($sections[$sid])) continue;
            $a = strtotime($t['start_time']);
            $b = !empty($t['end_time']) ? strtotime($t['end_time']) : ((float)$t['total_seconds'] > 0 ? $a + (int)ceil($t['total_seconds']) : null);
            $out[$sid] = ['start' => $a, 'finish' => $b, 'time' => (float)$t['total_seconds'] ?: ($b ? $b - $a : null), 'source' => 'Tracker start / finish detection', 'status' => $t['status'] ?? ''];
        }
    }
    // Officials' clock times (start marshal app + flying finish), local wall-clock time
    try {
        $q = $pdo->prepare("SELECT rhs.rally_section_id AS sid, st.start_time, f.ff_time, f.elapsed_seconds, f.is_dnf
            FROM rhl_sections rhs
            LEFT JOIN rhl_start_times st ON st.section_id = rhs.id AND st.car_number = ?
            LEFT JOIN rhl_ff_times f ON f.section_id = rhs.id AND f.car_number = ? AND f.status <> 'cancelled'
            WHERE (st.start_time IS NOT NULL OR f.ff_time IS NOT NULL) ORDER BY f.id DESC");
        $q->execute([(string)$dev['car_number'], (string)$dev['car_number']]);
        foreach ($q->fetchAll() as $r) {
            $sid = (int)$r['sid'];
            if (!isset($sections[$sid]) || isset($out[$sid]) || empty($r['start_time'])) continue;
            $a = local_to_unix($r['start_time']);
            $b = !empty($r['ff_time']) ? local_to_unix($r['ff_time']) : ($r['elapsed_seconds'] !== null ? $a + (int)ceil($r['elapsed_seconds']) : null);
            $out[$sid] = ['start' => $a, 'finish' => $b, 'time' => $r['elapsed_seconds'] !== null ? (float)$r['elapsed_seconds'] : ($b ? $b - $a : null),
                          'source' => 'Start marshal / flying finish times', 'status' => !empty($r['is_dnf']) ? 'dnf' : ''];
        }
    } catch (Throwable $e) {}
    foreach ($out as &$w) { $w['from'] = $w['start'] - DR_MARGIN_S; $w['to'] = ($w['finish'] ?: $w['start'] + 3 * 3600) + DR_MARGIN_S; } unset($w);
    $order = array_flip(array_keys($sections));
    uksort($out, fn($a, $b) => ($order[$a] ?? 0) <=> ($order[$b] ?? 0));
    return $out;
}

// ── GPS points ─────────────────────────────────────────────────────────────
$gpsCols = cols($pdo, 'gps_data');
$gHas = fn($c) => in_array($c, $gpsCols, true);
$tsExpr = $gHas('timestamp') ? "COALESCE(NULLIF(`timestamp`, 0), UNIX_TIMESTAMP(created_at))" : "UNIX_TIMESTAMP(created_at)";
function gps_points(PDO $pdo, int $dev, int $from, int $to, string $tsExpr, callable $has): array {
    $sel = ["$tsExpr AS ts", 'latitude AS lat', 'longitude AS lng', 'speed AS v'];
    $sel[] = $has('angle') ? 'angle AS hd' : 'NULL AS hd';
    $sel[] = $has('satellites') ? 'satellites AS sat' : 'NULL AS sat';
    $q = $pdo->prepare("SELECT " . implode(',', $sel) . " FROM gps_data WHERE device_id = ? AND $tsExpr BETWEEN ? AND ? ORDER BY ts, id");
    $q->execute([$dev, $from, $to]);
    $pts = []; $seen = [];
    foreach ($q->fetchAll() as $p) {
        if (abs((float)$p['lat']) < 0.0001 && abs((float)$p['lng']) < 0.0001) continue;   // no GPS fix
        $k = $p['ts'] . '|' . $p['lat'] . '|' . $p['lng'];
        if (isset($seen[$k])) continue; $seen[$k] = 1;                                     // sent twice
        $pts[] = ['ts' => (int)$p['ts'], 'lat' => (float)$p['lat'], 'lng' => (float)$p['lng'], 'v' => (float)$p['v'],
                  'hd' => $p['hd'] === null ? null : (int)$p['hd'], 'sat' => $p['sat'] === null ? null : (int)$p['sat']];
    }
    return $pts;
}

/** Everything worked out from the points of one window. */
function analyse(array $pts, ?int $start, ?int $finish, array $zones): array {
    $n = count($pts); $A = ['n' => $n];
    if (!$n) return $A;
    $cum = 0; $max = null; $gapMax = 0; $gaps = 0; $sats = []; $inStage = [];
    foreach ($pts as $i => &$p) {
        if ($i) {
            $prev = $pts[$i - 1]; $dt = $p['ts'] - $prev['ts'];
            $d = dist_m($prev['lat'], $prev['lng'], $p['lat'], $p['lng']);
            if ($dt > 0 && $d / $dt < 90) $cum += $d;           // ignore impossible jumps (> 324 km/h)
            if ($dt > DR_GAP_S) { $gaps++; $gapMax = max($gapMax, $dt); }
        }
        $p['km'] = $cum / 1000;
        if ($p['sat'] !== null) $sats[] = $p['sat'];
        $on = (!$start || $p['ts'] >= $start) && (!$finish || $p['ts'] <= $finish);
        if ($on) { $inStage[] = $i; if (!$max || $p['v'] > $max['v']) $max = $p + ['i' => $i]; }
    }
    unset($p);
    $A['pts'] = $pts;
    $A['max'] = $max;
    $A['gaps'] = $gaps; $A['gapMax'] = $gapMax;
    $A['satMin'] = $sats ? min($sats) : null; $A['satAvg'] = $sats ? array_sum($sats) / count($sats) : null;
    $A['interval'] = $n > 1 ? ($pts[$n - 1]['ts'] - $pts[0]['ts']) / ($n - 1) : null;
    // GPS distance and average while on the stage
    if ($inStage) {
        $f = $pts[$inStage[0]]; $l = $pts[end($inStage)];
        $A['gpsKm'] = $l['km'] - $f['km']; $A['stageN'] = count($inStage);
        $A['gpsAvg'] = $l['ts'] > $f['ts'] ? $A['gpsKm'] / (($l['ts'] - $f['ts']) / 3600) : null;
        $A['kmBase'] = $f['km'];
    }
    // Fastest moments, at least DR_PEAK_SEP s apart
    $idx = $inStage ?: array_keys($pts);
    usort($idx, fn($a, $b) => $pts[$b]['v'] <=> $pts[$a]['v'] ?: $pts[$a]['ts'] <=> $pts[$b]['ts']);
    $peaks = [];
    foreach ($idx as $i) {
        foreach ($peaks as $j) if (abs($pts[$j]['ts'] - $pts[$i]['ts']) < DR_PEAK_SEP) continue 2;
        $peaks[] = $i; if (count($peaks) >= DR_PEAKS) break;
    }
    $A['peaks'] = $peaks;
    // Stops while on the stage
    $stops = []; $s0 = null;
    foreach ($pts as $i => $p) {
        $on = (!$start || $p['ts'] >= $start) && (!$finish || $p['ts'] <= $finish);
        if ($on && $p['v'] < DR_STOP_KMH) { if ($s0 === null) $s0 = $i; continue; }
        if ($s0 !== null) { $d = $pts[$i - 1]['ts'] - $pts[$s0]['ts']; if ($d >= DR_STOP_MIN) $stops[] = [$s0, $i - 1, $d]; $s0 = null; }
    }
    if ($s0 !== null) { $d = $pts[$n - 1]['ts'] - $pts[$s0]['ts']; if ($d >= DR_STOP_MIN) $stops[] = [$s0, $n - 1, $d]; }
    $A['stops'] = $stops;
    // Speed-controlled zones: first pass near the entry, then near the exit
    $Z = [];
    foreach ($zones as $z) {
        if ($z['entry_lat'] === null || $z['exit_lat'] === null) continue;
        // every pass near the entry and the exit (closest point of each pass); the zone is the
        // shortest entry -> exit pair, so a route that crosses itself near a zone point is not mistaken
        $passes = function (float $la, float $lo) use ($pts, $n): array {
            $res = []; $best = null; $bd = INF;
            for ($i = 0; $i <= $n; $i++) {
                $d = $i < $n ? dist_m($pts[$i]['lat'], $pts[$i]['lng'], $la, $lo) : INF;
                if ($d <= DR_ZONE_M) { if ($d < $bd) { $bd = $d; $best = $i; } }
                elseif ($best !== null) { $res[] = $best; $best = null; $bd = INF; }
            }
            return $res;
        };
        $ins = $passes((float)$z['entry_lat'], (float)$z['entry_lon']); $outs = $passes((float)$z['exit_lat'], (float)$z['exit_lon']);
        $in = $ins[0] ?? null; $out = null; $bestDt = INF;
        foreach ($ins as $a) foreach ($outs as $b) if ($b > $a && $pts[$b]['ts'] - $pts[$a]['ts'] < $bestDt) { $bestDt = $pts[$b]['ts'] - $pts[$a]['ts']; $in = $a; $out = $b; }
        $r = ['zone' => $z, 'in' => $in, 'out' => $out];
        if ($in !== null && $out !== null) {
            $lim = (float)$z['speed_limit_kph']; $mx = null; $over = 0; $overM = 0;
            for ($i = $in; $i <= $out; $i++) {
                if (!$mx || $pts[$i]['v'] > $pts[$mx]['v']) $mx = $i;
                if ($i > $in && $pts[$i]['v'] > $lim) {
                    $over += $pts[$i]['ts'] - $pts[$i - 1]['ts'];
                    $overM += dist_m($pts[$i - 1]['lat'], $pts[$i - 1]['lng'], $pts[$i]['lat'], $pts[$i]['lng']);
                }
            }
            $r += ['max' => $mx, 'over_s' => $over, 'over_m' => $overM, 'excess' => $pts[$mx]['v'] - $lim];
        }
        $Z[] = $r;
    }
    $A['zones'] = $Z;
    // Time spent in speed bands (on the stage)
    $bands = [0 => 0, 60 => 0, 100 => 0, 140 => 0];
    for ($k = 1; $k < count($inStage); $k++) {
        $i = $inStage[$k]; $dt = min(DR_GAP_S, $pts[$i]['ts'] - $pts[$i - 1]['ts']);
        $b = 0; foreach (array_keys($bands) as $lo) if ($pts[$i]['v'] >= $lo) $b = $lo;
        $bands[$b] += $dt;
    }
    $A['bands'] = $bands;
    return $A;
}

// ── Charts (SVG, work in the browser and in the PDF) ──────────────────────
function speed_colour(float $v): string {
    return $v < 40 ? '#2e7d32' : ($v < 80 ? '#9e9d24' : ($v < 120 ? '#ef6c00' : '#c62828'));
}
function speed_chart(array $A, ?int $start, ?int $finish, array $zones): string {
    $pts = $A['pts']; $W = 1000; $H = 250; $L = 46; $R = 14; $T = 14; $B = 30;
    $t0 = $pts[0]['ts']; $t1 = max($t0 + 1, end($pts)['ts']);
    $vmax = max(40, ceil(max(array_column($pts, 'v')) / 20) * 20);
    foreach ($zones as $z) $vmax = max($vmax, (float)$z['zone']['speed_limit_kph'] + 20);
    $x = fn($t) => $L + ($t - $t0) / ($t1 - $t0) * ($W - $L - $R);
    $y = fn($v) => $T + (1 - $v / $vmax) * ($H - $T - $B);
    $s = "<svg xmlns='http://www.w3.org/2000/svg' width='$W' height='$H' viewBox='0 0 $W $H' font-family='Helvetica,Arial,sans-serif'>";
    $s .= "<rect x='0' y='0' width='$W' height='$H' fill='#ffffff'/>";
    $step = $vmax > 160 ? 40 : 20;
    for ($v = 0; $v <= $vmax; $v += $step) { $yy = round($y($v), 1); $s .= "<line x1='$L' y1='$yy' x2='" . ($W - $R) . "' y2='$yy' stroke='#e3e5e8' stroke-width='1'/><text x='" . ($L - 6) . "' y='" . ($yy + 4) . "' font-size='11' fill='#6b7280' text-anchor='end'>$v</text>"; }
    $span = $t1 - $t0; $tick = $span > 3600 ? 600 : ($span > 1200 ? 300 : ($span > 300 ? 60 : 30));
    for ($t = ceil($t0 / $tick) * $tick; $t <= $t1; $t += $tick) { $xx = round($x($t), 1); $s .= "<line x1='$xx' y1='$T' x2='$xx' y2='" . ($H - $B) . "' stroke='#f0f1f3' stroke-width='1'/><text x='$xx' y='" . ($H - $B + 16) . "' font-size='11' fill='#6b7280' text-anchor='middle'>" . lt((int)$t, 'H:i') . "</text>"; }
    foreach ($zones as $z) if ($z['in'] !== null && $z['out'] !== null) {
        $x1 = round($x($pts[$z['in']]['ts']), 1); $x2 = round($x($pts[$z['out']]['ts']), 1); $ly = round($y((float)$z['zone']['speed_limit_kph']), 1);
        $s .= "<rect x='$x1' y='$T' width='" . max(1, $x2 - $x1) . "' height='" . ($H - $T - $B) . "' fill='#fff4d6'/><line x1='$x1' y1='$ly' x2='$x2' y2='$ly' stroke='#b45309' stroke-width='2' stroke-dasharray='5,3'/>";
    }
    foreach ([[$start, 'START', '#2e7d32'], [$finish, 'FINISH', '#111318']] as [$t, $lbl, $c]) if ($t && $t >= $t0 && $t <= $t1) {
        $xx = round($x($t), 1); $s .= "<line x1='$xx' y1='$T' x2='$xx' y2='" . ($H - $B) . "' stroke='$c' stroke-width='1.5' stroke-dasharray='4,3'/><text x='" . ($xx + 4) . "' y='" . ($T + 11) . "' font-size='10' font-weight='bold' fill='$c'>$lbl</text>";
    }
    $line = []; $prevT = null;
    foreach ($pts as $p) { $line[] = (($prevT !== null && $p['ts'] - $prevT > DR_GAP_S) ? 'M' : 'L') . round($x($p['ts']), 1) . ',' . round($y($p['v']), 1); $prevT = $p['ts']; }
    $line[0] = 'M' . substr($line[0], 1);
    $s .= "<path d='" . implode(' ', $line) . "' fill='none' stroke='#1f2329' stroke-width='1.6'/>";
    if ($A['max']) { $m = $A['max']; $mx = round($x($m['ts']), 1); $my = round($y($m['v']), 1);
        $s .= "<circle cx='$mx' cy='$my' r='5' fill='#c62828' stroke='#fff' stroke-width='1.5'/><text x='" . ($mx + ($mx > $W - 160 ? -8 : 8)) . "' y='" . max($T + 10, $my - 6) . "' font-size='12' font-weight='bold' fill='#c62828' text-anchor='" . ($mx > $W - 160 ? 'end' : 'start') . "'>MAX " . number_format($m['v'], 1) . " km/h · " . lt($m['ts']) . "</text>"; }
    $s .= "<text x='4' y='" . ($T + 4) . "' font-size='10' fill='#6b7280' transform='rotate(-90 10 " . ($H / 2) . ")'></text>";
    $s .= "<line x1='$L' y1='" . ($H - $B) . "' x2='" . ($W - $R) . "' y2='" . ($H - $B) . "' stroke='#9ca3af' stroke-width='1'/>";
    return $s . '</svg>';
}
function route_plot(array $A, ?int $start, ?int $finish, array $zones): string {
    $pts = $A['pts']; $W = 1000; $H = 520; $P = 24;
    $lat0 = array_sum(array_column($pts, 'lat')) / count($pts); $k = cos(deg2rad($lat0));
    $xs = array_map(fn($p) => $p['lng'] * $k, $pts); $ys = array_column($pts, 'lat');
    $minX = min($xs); $maxX = max($xs); $minY = min($ys); $maxY = max($ys);
    $sc = min(($W - 2 * $P) / max(1e-9, $maxX - $minX), ($H - 2 * $P - 30) / max(1e-9, $maxY - $minY));
    $ox = ($W - ($maxX - $minX) * $sc) / 2; $oy = ($H - 30 - ($maxY - $minY) * $sc) / 2;
    $X = fn($p) => round($ox + ($p['lng'] * $k - $minX) * $sc, 1); $Y = fn($p) => round($oy + ($maxY - $p['lat']) * $sc, 1);
    $s = "<svg xmlns='http://www.w3.org/2000/svg' width='$W' height='$H' viewBox='0 0 $W $H' font-family='Helvetica,Arial,sans-serif'><rect x='0' y='0' width='$W' height='$H' fill='#fbfbfa'/>";
    // segments by speed colour, grey outside the stage
    $seg = []; $cur = null; $col = null;
    for ($i = 1; $i < count($pts); $i++) {
        $p = $pts[$i]; $on = (!$start || $p['ts'] >= $start) && (!$finish || $p['ts'] <= $finish);
        $c = $on ? speed_colour($p['v']) : '#b8bcc4';
        if ($p['ts'] - $pts[$i - 1]['ts'] > DR_GAP_S) $c = '#b8bcc4';
        if ($c !== $col) { if ($cur) $seg[] = [$col, $cur]; $cur = [$X($pts[$i - 1]) . ',' . $Y($pts[$i - 1])]; $col = $c; }
        $cur[] = $X($p) . ',' . $Y($p);
    }
    if ($cur) $seg[] = [$col, $cur];
    foreach ($seg as [$c, $xy]) $s .= "<polyline points='" . implode(' ', $xy) . "' fill='none' stroke='$c' stroke-width='3.2' stroke-linecap='round' stroke-linejoin='round'/>";
    foreach ($zones as $z) foreach (['entry', 'exit'] as $e) if ($z['zone'][$e . '_lat'] !== null) {
        $q = ['lat' => (float)$z['zone'][$e . '_lat'], 'lng' => (float)$z['zone'][$e . '_lon']];
        if ($q['lat'] < $minY - .01 || $q['lat'] > $maxY + .01) continue;
        $s .= "<rect x='" . ($X($q) - 5) . "' y='" . ($Y($q) - 5) . "' width='10' height='10' fill='#ffd54a' stroke='#b45309' stroke-width='1.5'/>";
    }
    $mark = function ($p, $c, $lbl) use ($X, $Y, $W) { $x = $X($p); $y = $Y($p); $a = $x > $W - 140 ? 'end' : 'start'; $dx = $a === 'end' ? -10 : 10;
        return "<circle cx='$x' cy='$y' r='7' fill='$c' stroke='#fff' stroke-width='2'/><text x='" . ($x + $dx) . "' y='" . ($y + 4) . "' font-size='13' font-weight='bold' fill='$c' text-anchor='$a'>$lbl</text>"; };
    $first = null; $last = null;
    foreach ($pts as $p) { $on = (!$start || $p['ts'] >= $start) && (!$finish || $p['ts'] <= $finish); if ($on) { $first = $first ?? $p; $last = $p; } }
    if ($first) $s .= $mark($first, '#2e7d32', 'START');
    if ($last && $finish) $s .= $mark($last, '#111318', 'FINISH');
    if ($A['max']) $s .= $mark($A['max'], '#c62828', 'MAX ' . number_format($A['max']['v'], 0) . ' km/h');
    // scale bar
    $m = pow(10, floor(log10(max(1, ($maxX - $minX) / $k * 111320 / 4)))); $px = $m / 111320 * $k * $sc; if ($px > 300) { $m /= 2; $px /= 2; }
    $s .= "<line x1='20' y1='" . ($H - 14) . "' x2='" . round(20 + $px, 1) . "' y2='" . ($H - 14) . "' stroke='#1f2329' stroke-width='3'/><text x='" . round(26 + $px, 1) . "' y='" . ($H - 10) . "' font-size='12' fill='#1f2329'>" . ($m >= 1000 ? ($m / 1000) . ' km' : $m . ' m') . "</text>";
    $lx = $W - 470;
    foreach ([['#2e7d32', '< 40'], ['#9e9d24', '40–80'], ['#ef6c00', '80–120'], ['#c62828', '≥ 120 km/h'], ['#b8bcc4', 'outside stage / gap']] as $j => [$c, $t]) {
        $xx = $lx + [0, 62, 132, 212, 312][$j]; $s .= "<rect x='$xx' y='" . ($H - 22) . "' width='14' height='8' fill='$c'/><text x='" . ($xx + 18) . "' y='" . ($H - 14) . "' font-size='11' fill='#374151'>$t</text>";
    }
    $s .= "<text x='" . ($W - 12) . "' y='22' font-size='12' font-weight='bold' fill='#374151' text-anchor='end'>N ↑</text>";
    return $s . '</svg>';
}

// ── Build the report ──────────────────────────────────────────────────────
$report = null;
if ($devId) {
    $dev = $devById[$devId] ?? null;
    if (!$dev) $error = 'Choose a car.';
    else {
        $crew = array_merge($dev, array_filter($entry[(string)$dev['car_number']] ?? [], fn($v) => $v !== '' && $v !== null));
        $zonesAll = [];
        try {
            $zc = cols($pdo, 'slow_zones');
            $z = $pdo->prepare("SELECT * FROM slow_zones WHERE event_id = ? AND COALESCE(active, 1) = 1");
            $z->execute([$eventId]);
            foreach ($z->fetchAll() as $r) { foreach (['entry_lat', 'entry_lon', 'exit_lat', 'exit_lon'] as $c) $r[$c] = isset($r[$c]) && $r[$c] !== '' ? $r[$c] : null; $zonesAll[(int)($r['section_id'] ?? 0)][] = $r; }
        } catch (Throwable $e) {}
        $infr = [];
        try {
            $q = $pdo->prepare("SELECT i.*, sz.name AS zone_name, sz.speed_limit_kph, sz.section_id FROM slow_zone_infractions i JOIN slow_zones sz ON sz.id = i.slow_zone_id WHERE sz.event_id = ? AND i.device_id = ? ORDER BY i.id");
            $q->execute([$eventId, $devId]); $infr = $q->fetchAll();
        } catch (Throwable $e) {}
        $pens = [];
        try {
            $q = $pdo->prepare("SELECT * FROM rally_penalties WHERE event_id = ? AND car_number = ? AND voided_at IS NULL ORDER BY id");
            $q->execute([$eventId, (string)$dev['car_number']]); $pens = $q->fetchAll();
        } catch (Throwable $e) {}

        $windows = [];
        if ($fromIn !== '' || $toIn !== '') {
            $a = local_to_unix($fromIn); $b = local_to_unix($toIn);
            if (!$a || !$b || $b <= $a) $error = 'Give a valid From and To time.';
            elseif ($b - $a > 12 * 3600) $error = 'A time range can be at most 12 hours.';
            else $windows['range'] = ['from' => $a, 'to' => $b, 'start' => null, 'finish' => null, 'time' => null, 'source' => 'Time range chosen by the user', 'status' => ''];
        } else {
            $all = stage_windows($pdo, $eventId, $dev, $secById);
            $windows = $secSel ? array_intersect_key($all, [$secSel => 1]) : $all;
            if (!$windows) $error = $secSel ? 'This car has no start time on that stage, so its stage data can\'t be cut out. Use a time range instead.' : 'This car has no stage times in this event yet. Use a time range instead.';
        }
        if (!$error) {
            $blocks = []; $hash = hash_init('sha256'); $total = 0;
            foreach ($windows as $sid => $w) {
                $pts = gps_points($pdo, $devId, $w['from'], $w['to'], $tsExpr, $gHas);
                foreach ($pts as $p) hash_update($hash, implode(',', [$p['ts'], $p['lat'], $p['lng'], $p['v']]) . "\n");
                $total += count($pts);
                $zones = $sid === 'range' ? array_merge(...array_values($zonesAll ?: [[]])) : ($zonesAll[$sid] ?? []);
                $blocks[$sid] = ['w' => $w, 'sec' => $secById[$sid] ?? null, 'A' => analyse($pts, $w['start'], $w['finish'], $zones), 'zones' => $zones];
            }
            $now = time();
            $report = ['dev' => $dev, 'crew' => $crew, 'blocks' => $blocks, 'infr' => $infr, 'pens' => $pens, 'points' => $total,
                       'hash' => hash_final($hash), 'ref' => sprintf('RH-TDR-%d-%s-%s', $eventId, preg_replace('/\W/', '', (string)$dev['car_number']), lt($now, 'ymd-Hi')),
                       'at' => $now, 'by' => $_SESSION['name'] ?? ($_SESSION['username'] ?? ($_SESSION['user'] ?? ($_SESSION['role'] ?? 'staff')))];
        }
    }
}

// ── Branding ──────────────────────────────────────────────────────────────
$branding = [];
try { $q = $pdo->prepare("SELECT * FROM rally_branding WHERE event_id = ? LIMIT 1"); $q->execute([$eventId]); $branding = $q->fetch() ?: []; } catch (Throwable $e) {}
function first_logo(array $names): ?string { foreach ($names as $f) if ($f && preg_match('/^[A-Za-z0-9._-]+$/', $f) && ($d = img_data(__DIR__ . '/uploads/' . $f))) return $d; return null; }
$ext = ['png', 'jpg', 'jpeg', 'webp'];
$logoL = first_logo(array_merge([$branding['logo_path'] ?? ''], array_map(fn($e) => "rally_logo_$eventId.$e", $ext)));
$logoR = first_logo(array_merge([$branding['championship_logo_path'] ?? ''], array_map(fn($e) => "champ_logo_$eventId.$e", $ext)));
$logoRH = img_data(__DIR__ . '/uploads/rallyhublogo.png');

// ── Report HTML (one document, used on screen and for the PDF) ────────────
function report_html(array $R, ?array $event, ?string $logoL, ?string $logoR, ?string $logoRH, bool $annex): string {
    $c = $R['crew']; $car = (string)$R['dev']['car_number'];
    $nat = fn($v) => strtoupper(trim((string)$v));
    ob_start(); ?>
<div class="doc">
  <table class="hdr"><tr>
    <td class="hl"><?php if ($logoL): ?><img src="<?= $logoL ?>" style="height:56px"><?php endif; ?></td>
    <td class="hc" style="text-align:center">
      <div style="font-size:9pt;font-weight:bold;letter-spacing:1px;text-transform:uppercase;color:#4b5563"><?= h($event['event_name'] ?? '') ?></div>
      <div style="font-size:18pt;font-weight:bold;text-transform:uppercase;letter-spacing:1px;color:#1f2329;margin:2px 0">Tracking Data Report</div>
      <div style="font-size:11pt;font-weight:bold;color:#c62828">Car #<?= h($car) ?> · <?= h($c['driver_name'] ?? '') ?></div>
    </td>
    <td class="hr"><?php if ($logoR): ?><img src="<?= $logoR ?>" style="height:56px"><?php endif; ?></td>
  </tr></table>

  <table class="memo">
    <tr><th>Document</th><td><?= h($R['ref']) ?></td><th>Issued</th><td><?= lt($R['at'], 'd/m/Y H:i') ?> (EAT)</td></tr>
    <tr><th>From</th><td>Rally Hub tracking system (prepared by <?= h($R['by']) ?>)</td><th>To</th><td>The Stewards of the Meeting · Clerk of the Course</td></tr>
    <tr><th>Subject</th><td colspan="3">GPS tracking data of car #<?= h($car) ?>: speeds, positions and times<?= count($R['blocks']) === 1 && ($b = reset($R['blocks']))['sec'] ? ' on ' . h($b['sec']['section_code'] . ' ' . $b['sec']['section_name']) : '' ?></td></tr>
  </table>

  <h2>1. Crew and vehicle</h2>
  <table class="kv">
    <tr><th>Car number</th><td><b>#<?= h($car) ?></b></td><th>Class</th><td><?= h(trim(($c['class'] ?? '') . ' ' . ($c['division'] ?? ''))) ?: '—' ?></td></tr>
    <tr><th>Driver</th><td><b><?= h($c['driver_name'] ?? '') ?></b> <?= $nat($c['nationality'] ?? '') ? '(' . h($nat($c['nationality'])) . ')' : '' ?></td><th>Co-driver</th><td><b><?= h($c['co_driver'] ?? '') ?: '—' ?></b> <?= $nat(($c['co_nationality'] ?? '') ?: ($c['nationality'] ?? '')) && !empty($c['co_driver']) ? '(' . h($nat(($c['co_nationality'] ?? '') ?: $c['nationality'])) . ')' : '' ?></td></tr>
    <tr><th>Car</th><td><?= h(trim(($c['car_make'] ?? '') . ' ' . ($c['car_model'] ?? ''))) ?: h($c['vehicle_name'] ?? '—') ?></td><th>Team / entrant</th><td><?= h($c['team_name'] ?? '') ?: '—' ?></td></tr>
    <tr><th>Tracker</th><td>Device <?= (int)$R['dev']['id'] ?><?= !empty($R['dev']['imei']) ? ' · IMEI …' . h(substr((string)$R['dev']['imei'], -6)) : '' ?></td><th>Data</th><td><?= number_format($R['points']) ?> GPS points</td></tr>
  </table>

  <h2>2. Summary</h2>
  <table class="grid">
    <thead><tr><th>Stage</th><th class="r">Length</th><th>Start</th><th>Finish</th><th class="r">Stage time</th><th class="r">Avg speed</th><th class="r">Max speed</th><th>At (time)</th><th>Max speed position (lat, lng)</th></tr></thead>
    <tbody>
    <?php foreach ($R['blocks'] as $sid => $B): $A = $B['A']; $w = $B['w']; $s = $B['sec'];
        $len = $s ? (float)$s['distance_km'] : 0;
        $avg = ($len > 0 && $w['time'] > 0) ? $len / ($w['time'] / 3600) : ($A['gpsAvg'] ?? null); ?>
      <tr>
        <td><b><?= $s ? h($s['section_code']) : 'Range' ?></b><?= $s ? ' <span class="mut">' . h($s['section_name']) . '</span>' : '' ?></td>
        <td class="r"><?= $len ? number_format($len, 2) . ' km' : '—' ?></td>
        <td class="mono"><?= $w['start'] ? lt($w['start']) : lt($w['from']) ?></td>
        <td class="mono"><?= $w['finish'] ? lt($w['finish']) : ($w['start'] ? '<span class="bad">' . (strtoupper($w['status']) ?: 'NO FINISH') . '</span>' : lt($w['to'])) ?></td>
        <td class="r mono"><?= $w['time'] ? dur($w['time']) : '—' ?></td>
        <td class="r mono"><?= $avg ? number_format($avg, 1) . ' km/h' : '—' ?></td>
        <td class="r mono"><b><?= !empty($A['max']) ? number_format($A['max']['v'], 1) . ' km/h' : '—' ?></b></td>
        <td class="mono"><?= !empty($A['max']) ? lt($A['max']['ts']) : '—' ?></td>
        <td class="mono"><?= !empty($A['max']) ? maplink($A['max']['lat'], $A['max']['lng']) : '<span class="mut">no GPS data</span>' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <p class="note">Average speed = stage length ÷ stage time (GPS distance ÷ time where the length is not known). Positions link to Google Maps.</p>

  <?php $hasPen = $R['pens'] || $R['infr']; if ($hasPen): ?>
  <h2>3. Penalties and recorded infringements</h2>
  <table class="grid">
    <thead><tr><th>Stage</th><th>Type</th><th>Detail</th><th class="r">Penalty</th></tr></thead>
    <tbody>
    <?php foreach ($R['pens'] as $p): $s = $GLOBALS['secById'][(int)($p['section_id'] ?? 0)] ?? null; ?>
      <tr><td><?= $s ? h($s['section_code']) : '—' ?></td><td><?= h(ucwords(str_replace('_', ' ', (string)$p['rule']))) ?></td><td><?= h($p['reason'] ?? '') ?></td><td class="r mono"><?= (int)$p['seconds'] ? '+' . dur((int)$p['seconds']) : '—' ?></td></tr>
    <?php endforeach; foreach ($R['infr'] as $i): $s = $GLOBALS['secById'][(int)$i['section_id']] ?? null; $at = is_numeric($i['entry_time']) ? lt((int)$i['entry_time']) : (string)$i['entry_time']; ?>
      <tr><td><?= $s ? h($s['section_code']) : '—' ?></td><td>Speed zone (tracker)</td><td><?= h($i['zone_name']) ?>: max <?= number_format((float)$i['max_speed_kph'], 1) ?> km/h, limit <?= (int)$i['speed_limit_kph'] ?> km/h, entry <?= h($at) ?></td><td class="r">—</td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>

  <?php $n = $hasPen ? 4 : 3; foreach ($R['blocks'] as $sid => $B): $A = $B['A']; $w = $B['w']; $s = $B['sec']; ?>
  <div class="stage">
    <h2><?= $n++ ?>. <?= $s ? h($s['section_code'] . ' — ' . $s['section_name']) : 'Time range ' . lt($w['from'], 'd/m/Y H:i:s') . ' – ' . lt($w['to'], 'H:i:s') ?></h2>
    <?php if (!$A['n']): ?>
      <p class="warn">No GPS data was received from this car's tracker between <?= lt($w['from'], 'd/m H:i:s') ?> and <?= lt($w['to'], 'H:i:s') ?>.</p>
    <?php else: $base = $A['kmBase'] ?? 0; ?>
    <table class="kv">
      <tr><th>Start</th><td class="mono"><?= $w['start'] ? lt($w['start'], 'd/m/Y H:i:s') : '—' ?></td><th>Finish</th><td class="mono"><?= $w['finish'] ? lt($w['finish'], 'd/m/Y H:i:s') : '—' ?></td></tr>
      <tr><th>Time source</th><td><?= h($w['source']) ?></td><th>Stage time</th><td class="mono"><?= $w['time'] ? dur($w['time']) : '—' ?></td></tr>
      <tr><th>Maximum speed</th><td><b class="big"><?= number_format($A['max']['v'] ?? 0, 1) ?> km/h</b> at <span class="mono"><?= isset($A['max']) ? lt($A['max']['ts']) : '—' ?></span></td><th>Position</th><td class="mono"><?= isset($A['max']) ? maplink($A['max']['lat'], $A['max']['lng']) . ' · ' . number_format($A['max']['km'] - $base, 2) . ' km into the stage' : '—' ?></td></tr>
      <tr><th>GPS distance</th><td class="mono"><?= isset($A['gpsKm']) ? number_format($A['gpsKm'], 2) . ' km' : '—' ?></td><th>GPS average</th><td class="mono"><?= !empty($A['gpsAvg']) ? number_format($A['gpsAvg'], 1) . ' km/h' : '—' ?></td></tr>
      <tr><th>Data quality</th><td colspan="3"><?= number_format($A['n']) ?> points (shown from <?= DR_MARGIN_S ?> s before the start to <?= DR_MARGIN_S ?> s after the finish), one every <?= $A['interval'] ? number_format($A['interval'], 1) : '—' ?> s on average;
        <?= $A['gaps'] ? $A['gaps'] . ' gap' . ($A['gaps'] > 1 ? 's' : '') . ' over ' . DR_GAP_S . ' s (longest ' . $A['gapMax'] . ' s)' : 'no gaps over ' . DR_GAP_S . ' s' ?><?= $A['satMin'] !== null ? '; satellites min ' . $A['satMin'] . ', average ' . number_format($A['satAvg'], 1) : '' ?>.</td></tr>
    </table>

    <h3>Speed trace</h3>
    <div class="fig"><?= svg_img(speed_chart($A, $w['start'], $w['finish'], $A['zones']), 'Speed against time') ?></div>
    <p class="note">Speed (km/h) against time of day (EAT). Dashed lines: start and finish. Yellow: speed-controlled zone with its limit. Breaks in the line: no data for over <?= DR_GAP_S ?> s.</p>

    <h3>Route</h3>
    <div class="fig"><?= svg_img(route_plot($A, $w['start'], $w['finish'], $A['zones']), 'Route driven, coloured by speed') ?></div>
    <p class="note">Route driven from the GPS positions, coloured by speed, north up. Yellow squares: speed-zone entry and exit points.</p>

    <h3>Fastest moments</h3>
    <table class="grid">
      <thead><tr><th>#</th><th>Time (EAT)</th><th class="r">Speed</th><th class="r">Heading</th><th class="r">Km into stage</th><th>Position (lat, lng)</th><th class="r">Satellites</th></tr></thead>
      <tbody>
      <?php foreach ($A['peaks'] as $k => $i): $p = $A['pts'][$i]; ?>
        <tr<?= $k === 0 ? ' class="top"' : '' ?>><td><?= $k + 1 ?></td><td class="mono"><?= lt($p['ts']) ?></td><td class="r mono"><b><?= number_format($p['v'], 1) ?> km/h</b></td><td class="r mono"><?= $p['hd'] !== null ? $p['hd'] . '°' : '—' ?></td><td class="r mono"><?= number_format($p['km'] - $base, 2) ?></td><td class="mono"><?= maplink($p['lat'], $p['lng']) ?></td><td class="r mono"><?= $p['sat'] ?? '—' ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <p class="note">The <?= DR_PEAKS ?> highest speeds on the stage, at least <?= DR_PEAK_SEP ?> s apart.</p>

    <?php $b = $A['bands']; $bt = array_sum($b); if ($bt > 0): ?>
    <h3>Time in speed bands</h3>
    <table class="grid bands"><thead><tr><th>Under 60 km/h</th><th>60–100 km/h</th><th>100–140 km/h</th><th>140 km/h and over</th></tr></thead>
      <tbody><tr><?php foreach ($b as $v): ?><td class="mono"><?= dur($v) ?> <span class="mut">(<?= round($v / $bt * 100) ?>%)</span></td><?php endforeach; ?></tr></tbody></table>
    <?php endif; ?>

    <?php if ($A['zones']): ?>
    <h3>Speed-controlled zones</h3>
    <table class="grid">
      <thead><tr><th>Zone</th><th class="r">Limit</th><th>Entry</th><th>Exit</th><th class="r">Max speed</th><th>Max at</th><th class="r">Over limit</th><th>Result</th></tr></thead>
      <tbody>
      <?php foreach ($A['zones'] as $z): $Z = $z['zone']; ?>
        <tr>
          <td><b><?= h($Z['name'] ?? 'Zone') ?></b></td><td class="r mono"><?= (int)$Z['speed_limit_kph'] ?> km/h</td>
          <?php if ($z['in'] === null || $z['out'] === null): ?>
            <td colspan="5" class="mut"><?= $z['in'] === null ? 'The car\'s GPS did not pass within ' . DR_ZONE_M . ' m of the zone entry.' : 'Entered at ' . lt($A['pts'][$z['in']]['ts']) . '; no GPS point near the zone exit.' ?></td><td>Not assessed</td>
          <?php else: $mp = $A['pts'][$z['max']]; ?>
            <td class="mono"><?= lt($A['pts'][$z['in']]['ts']) ?> · <?= number_format($A['pts'][$z['in']]['v'], 0) ?> km/h</td>
            <td class="mono"><?= lt($A['pts'][$z['out']]['ts']) ?> · <?= number_format($A['pts'][$z['out']]['v'], 0) ?> km/h</td>
            <td class="r mono"><b><?= number_format($mp['v'], 1) ?> km/h</b></td>
            <td class="mono"><?= lt($mp['ts']) ?><br><?= maplink($mp['lat'], $mp['lng']) ?></td>
            <td class="r mono"><?= $z['over_s'] ? $z['over_s'] . ' s · ' . round($z['over_m']) . ' m' : '—' ?></td>
            <td><?= $z['excess'] > 0 ? '<span class="bad">EXCEEDED +' . floor($z['excess']) . ' km/h</span>' : '<span class="ok">Within limit</span>' ?></td>
          <?php endif; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <p class="note">Assessed from the GPS points between the car's pass closest to the zone entry and its next pass closest to the exit (within <?= DR_ZONE_M ?> m). Excess counted in whole km/h, rounded down in the crew's favour.</p>
    <?php endif; ?>

    <h3>Stops on the stage</h3>
    <?php if (!$A['stops']): ?><p class="note">No stop of <?= DR_STOP_MIN ?> s or more (speed under <?= DR_STOP_KMH ?> km/h) between the start and the finish.</p>
    <?php else: ?>
    <table class="grid">
      <thead><tr><th>From</th><th>To</th><th class="r">Duration</th><th class="r">Km into stage</th><th>Position (lat, lng)</th></tr></thead>
      <tbody><?php foreach ($A['stops'] as [$i, $j, $d]): $p = $A['pts'][$i]; ?>
        <tr><td class="mono"><?= lt($p['ts']) ?></td><td class="mono"><?= lt($A['pts'][$j]['ts']) ?></td><td class="r mono"><b><?= dur($d) ?></b></td><td class="r mono"><?= number_format($p['km'] - $base, 2) ?></td><td class="mono"><?= maplink($p['lat'], $p['lng']) ?></td></tr>
      <?php endforeach; ?></tbody>
    </table>
    <?php endif; ?>
    <?php endif; ?>
  </div>
  <?php endforeach; ?>

  <h2 class="keep"><?= $n ?>. Data source and declaration</h2>
  <table class="kv">
    <tr><th>Source</th><td colspan="3">GPS tracker fitted to the car (Teltonika, FIA Regional Rally Tracking specification), received and stored by the Rally Hub server without change. Positions are WGS 84 decimal degrees; speeds are the tracker's GPS speed in km/h; times are GPS time shown in East Africa Time (UTC+3).</td></tr>
    <tr><th>Accuracy</th><td colspan="3">GPS speed is normally within ±2 km/h and position within ±5 m with a good satellite fix. Readings are taken once per logging interval, so the true peak may fall between two points.</td></tr>
    <tr><th>Raw data</th><td colspan="3">The complete log of every point (DateTime, Latitude, Longitude, Velocity, Bearing …) is available as CSV from Tracking Log Export<?= $annex ? ' and is listed in the annex' : '' ?>.</td></tr>
    <tr><th>Data fingerprint</th><td colspan="3" class="mono small">SHA-256 <?= h($R['hash']) ?> (<?= number_format($R['points']) ?> points). Running this report again on the same data gives the same fingerprint.</td></tr>
  </table>
  <table class="sign">
    <tr><td>Prepared by (tracking / data officer)<div class="line"></div>Name, signature, time</td>
        <td>Received by (Clerk of the Course)<div class="line"></div>Name, signature, time</td>
        <td>Stewards of the Meeting<div class="line"></div>Name, signature, time</td></tr>
  </table>

  <?php if ($annex) foreach ($R['blocks'] as $sid => $B): $A = $B['A']; if (!$A['n']) continue; $s = $B['sec']; ?>
  <div class="annex">
    <h2>Annex — GPS log <?= $s ? h($s['section_code']) : '' ?> · car #<?= h($car) ?></h2>
    <table class="grid log">
      <thead><tr><th>Date / time (EAT)</th><th class="r">Latitude</th><th class="r">Longitude</th><th class="r">Speed km/h</th><th class="r">Heading</th><th class="r">Sats</th><th class="r">Km</th></tr></thead>
      <tbody><?php foreach (array_slice($A['pts'], 0, DR_ANNEX_MAX) as $p): ?>
        <tr><td><?= lt($p['ts'], 'd/m/Y H:i:s') ?></td><td class="r"><?= number_format($p['lat'], 6, '.', '') ?></td><td class="r"><?= number_format($p['lng'], 6, '.', '') ?></td><td class="r"><?= number_format($p['v'], 1) ?></td><td class="r"><?= $p['hd'] ?? '' ?></td><td class="r"><?= $p['sat'] ?? '' ?></td><td class="r"><?= number_format($p['km'], 3) ?></td></tr>
      <?php endforeach; ?></tbody>
    </table>
    <?php if ($A['n'] > DR_ANNEX_MAX): ?><p class="note">First <?= number_format(DR_ANNEX_MAX) ?> of <?= number_format($A['n']) ?> points; the CSV export has all of them.</p><?php endif; ?>
  </div>
  <?php endforeach; ?>
</div>
<?php return ob_get_clean();
}

$CSS = <<<CSS
.doc{font-family:Helvetica,Arial,'DejaVu Sans',sans-serif;color:#1a1d23;font-size:9.5pt;line-height:1.35}
.doc table{border-collapse:collapse;width:100%}
.hdr td{vertical-align:middle;border-bottom:3px solid #1f2329;padding-bottom:8px}
.hdr .hl{width:22%;text-align:left}.hdr .hr{width:22%;text-align:right}.hdr .hc{text-align:center}
.hdr .ev{font-size:9pt;font-weight:bold;letter-spacing:1px;text-transform:uppercase;color:#4b5563}
.hdr .ttl{font-size:18pt;font-weight:bold;text-transform:uppercase;letter-spacing:1px;color:#1f2329;margin:2px 0}
.hdr .sub{font-size:11pt;font-weight:bold;color:#c62828}
.memo{margin:10px 0 4px}.memo th,.memo td{border:1px solid #cfd3d9;padding:4px 7px;text-align:left;font-size:8.5pt}
.memo th{background:#eef0f3;width:12%;white-space:nowrap;text-transform:uppercase;font-size:7.5pt;letter-spacing:.5px;color:#374151}
.doc h2{font-size:11pt;text-transform:uppercase;letter-spacing:.8px;color:#fff;background:#1f2329;padding:5px 8px;margin:16px 0 6px}
.doc h3{font-size:9.5pt;text-transform:uppercase;letter-spacing:.6px;color:#1f2329;border-bottom:1.5px solid #1f2329;padding-bottom:2px;margin:12px 0 5px}
.kv th,.kv td{border:1px solid #d9dce1;padding:4px 7px;text-align:left;vertical-align:top}
.kv th{background:#f3f4f6;width:15%;font-size:7.5pt;text-transform:uppercase;letter-spacing:.4px;color:#4b5563}
.grid th{background:#e9ebee;color:#1f2329;font-size:7.5pt;text-transform:uppercase;letter-spacing:.4px;text-align:left;padding:4px 6px;border-bottom:1.5px solid #1f2329}
.grid td{padding:4px 6px;border-bottom:1px solid #e3e5e8;vertical-align:top}
.grid tr.top td{background:#fdecea}
.grid .r,.kv .r{text-align:right}
.bands td{width:25%}
.mono{font-family:'DejaVu Sans Mono',Menlo,Consolas,monospace;font-size:8.5pt}
.small{font-size:7.5pt;word-break:break-all}
.mut{color:#6b7280;font-size:8pt}
.big{font-size:12pt;color:#c62828}
.bad{color:#c62828;font-weight:bold}.ok{color:#2e7d32;font-weight:bold}
.warn{background:#fff4d6;border:1px solid #f1c76b;padding:6px 8px}
.note{color:#4b5563;font-size:7.8pt;margin:3px 0 0}
.fig{border:1px solid #d9dce1;padding:2px;background:#fff}
a.ml{color:#1a4fa0;text-decoration:none}
.sign{margin-top:14px}.sign td{width:33%;padding:0 10px 0 0;font-size:7.5pt;color:#4b5563;vertical-align:bottom}
.sign .line{border-bottom:1px solid #1a1d23;height:44px;margin-bottom:3px}
.log td{font-family:'DejaVu Sans Mono',Menlo,Consolas,monospace;font-size:7pt;padding:1px 5px}
CSS;

// ── PDF download ──────────────────────────────────────────────────────────
if ($report && $asPdf) {
    if (!is_file(__DIR__ . '/vendor/autoload.php')) { $error = 'The PDF library (mPDF) is not installed on this server. Use the Print button and choose "Save as PDF".'; }
    else {
        require_once __DIR__ . '/vendor/autoload.php';
        @set_time_limit(180); @ini_set('memory_limit', '512M');
        $mpdf = new \Mpdf\Mpdf(['format' => 'A4', 'default_font' => 'dejavusans', 'default_font_size' => 9, 'margin_left' => 12, 'margin_right' => 12, 'margin_top' => 12, 'margin_bottom' => 16, 'tempDir' => sys_get_temp_dir() . '/mpdf']);
        $mpdf->SetTitle('Tracking Data Report - Car ' . $report['dev']['car_number']);
        $mpdf->SetAuthor('Rally Hub');
        $mpdf->SetHTMLFooter('<table width="100%" style="font-family:Helvetica;font-size:7pt;color:#6b7280;border-top:1px solid #cfd3d9"><tr><td>' . h($report['ref']) . ' · Car #' . h($report['dev']['car_number']) . ' · ' . h($event['event_name'] ?? '') . '</td><td style="text-align:right">Page {PAGENO} of {nbpg}</td></tr></table>');
        $mpdf->WriteHTML('<style>' . $CSS . ' .stage{page-break-before:always} .annex{page-break-before:always}</style>', \Mpdf\HTMLParserMode::HEADER_CSS);
        $mpdf->WriteHTML(report_html($report, $event, $logoL, $logoR, $logoRH, $annex), \Mpdf\HTMLParserMode::HTML_BODY);
        $name = preg_replace('/[^A-Za-z0-9_-]+/', '_', 'Tracking_Report_Car' . $report['dev']['car_number'] . '_' . ($event['event_name'] ?? '') . '_' . lt($report['at'], 'Ymd_Hi'));
        $mpdf->Output(substr($name, 0, 120) . '.pdf', \Mpdf\Output\Destination::DOWNLOAD);
        exit;
    }
}
$q = $_GET; unset($q['pdf']);
$pdfUrl = 'driver_report.php?' . http_build_query($q + ['pdf' => 1]);
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= $report ? 'Tracking Report — Car #' . h($report['dev']['car_number']) : 'Driver Tracking Report' ?> — Rally Hub</title>
<link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;700;800;900&family=Barlow:wght@400;500;600&display=swap" rel="stylesheet">
<style>
body{margin:0;background:#e9e7e2;color:#1A1D23;font-family:'Barlow',system-ui,sans-serif}
.wrap{max-width:1000px;margin:0 auto;padding:22px 16px 60px}
.pg-h{font-family:'Barlow Condensed',sans-serif;font-weight:900;font-size:1.8rem;text-transform:uppercase;letter-spacing:.03em;margin:0}
.pg-s{color:#6B7280;margin:4px 0 16px}
.card{background:#fff;border:1px solid rgba(0,0,0,.08);border-radius:12px;padding:18px;box-shadow:0 1px 8px rgba(0,0,0,.04);margin-bottom:16px}
.f{display:grid;grid-template-columns:1.4fr 1fr 1fr;gap:12px}
.f2{display:grid;grid-template-columns:1fr 1fr auto;gap:12px;align-items:end;margin-top:12px}
label.l{display:block;font-family:'Barlow Condensed',sans-serif;font-weight:700;font-size:.78rem;letter-spacing:.06em;text-transform:uppercase;color:#6B7280;margin-bottom:4px}
select,input[type=datetime-local]{width:100%;box-sizing:border-box;padding:9px 11px;border:1px solid rgba(0,0,0,.15);border-radius:8px;font:inherit;background:#fff}
.or{font-family:'Barlow Condensed',sans-serif;font-weight:700;font-size:.8rem;letter-spacing:.06em;text-transform:uppercase;color:#9ca3af;margin-top:12px}
.btn{display:inline-block;background:#1f2329;color:#fff;border:0;border-radius:8px;padding:10px 18px;font-family:'Barlow Condensed',sans-serif;font-weight:800;font-size:.95rem;letter-spacing:.05em;text-transform:uppercase;cursor:pointer;text-decoration:none}
.btn.red{background:#c62828}.btn.ghost{background:#fff;color:#1f2329;border:1px solid #1f2329}
.acts{display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin:14px 0 0}
.chk{display:inline-flex;gap:6px;align-items:center;font-size:.9rem;color:#374151}
.err{background:#FDECEA;color:#A61B2E;border:1px solid #f5c2c0;border-radius:8px;padding:10px 14px;margin-bottom:14px}
.bar{display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:12px}
.paper{background:#fff;box-shadow:0 2px 14px rgba(0,0,0,.12);padding:28px 30px;border-radius:4px}
<?= $CSS ?>
.doc .fig img{display:block}
@media(max-width:700px){.f,.f2{grid-template-columns:1fr}.paper{padding:14px 10px}.doc{font-size:8.5pt}.doc .grid{display:block;overflow-x:auto}.hdr img{height:36px !important}.hdr .ttl{font-size:13pt}}
@media print{
  @page{size:A4;margin:12mm}
  body{background:#fff}.rh-topbar,.no-print{display:none !important}.wrap{max-width:none;padding:0}.paper{box-shadow:none;padding:0}
  .stage,.annex{break-before:page}.doc h2,.doc h3{break-after:avoid}.grid tr,.fig{break-inside:avoid}
  .doc h2{-webkit-print-color-adjust:exact;print-color-adjust:exact}.grid th,.kv th,.memo th,.grid tr.top td{-webkit-print-color-adjust:exact;print-color-adjust:exact}
}
</style>
</head>
<body>
<?php $rh_title = 'Driver Report'; include __DIR__ . '/rh_topbar.php'; ?>
<div class="wrap">
  <div class="no-print">
    <h1 class="pg-h">Driver Tracking Report</h1>
    <p class="pg-s">One car's GPS evidence for the Stewards: best speeds with time and coordinates, speed zones, stops — downloadable as a PDF.</p>
    <?php if ($error): ?><div class="err"><?= h($error) ?></div><?php endif; ?>
    <form class="card" method="get">
      <div class="f">
        <div><label class="l">Event</label>
          <select name="event_id" onchange="location='driver_report.php?event_id='+this.value">
            <?php foreach ($events as $e): ?><option value="<?= (int)$e['id'] ?>" <?= (int)$e['id'] === $eventId ? 'selected' : '' ?>><?= h($e['event_name']) ?></option><?php endforeach; ?>
          </select></div>
        <div><label class="l">Car</label>
          <select name="device" required>
            <option value="">Choose…</option>
            <?php foreach ($devices as $d): ?><option value="<?= (int)$d['id'] ?>" <?= (int)$d['id'] === $devId ? 'selected' : '' ?>>#<?= h($d['car_number']) ?> <?= h(($entry[(string)$d['car_number']]['driver_name'] ?? '') ?: $d['driver_name']) ?></option><?php endforeach; ?>
          </select></div>
        <div><label class="l">Stage</label>
          <select name="section">
            <option value="0">All stages the car has a time on</option>
            <?php foreach ($sections as $s): ?><option value="<?= (int)$s['id'] ?>" <?= (int)$s['id'] === $secSel ? 'selected' : '' ?>><?= h(trim($s['section_code'] . ' ' . $s['section_name'])) ?></option><?php endforeach; ?>
          </select></div>
      </div>
      <div class="or">or a time range (East Africa Time) — leave empty to use the stages</div>
      <div class="f2">
        <div><label class="l">From</label><input type="datetime-local" step="1" name="from" value="<?= h($fromIn) ?>"></div>
        <div><label class="l">To</label><input type="datetime-local" step="1" name="to" value="<?= h($toIn) ?>"></div>
        <div></div>
      </div>
      <div class="acts">
        <button class="btn" type="submit">Show report</button>
        <label class="chk"><input type="checkbox" name="annex" value="1" <?= $annex ? 'checked' : '' ?>> Add every GPS point (annex)</label>
      </div>
    </form>
  </div>

  <?php if ($report): ?>
  <div class="bar no-print">
    <a class="btn red" href="<?= h($pdfUrl) ?>">Download PDF</a>
    <button class="btn ghost" type="button" onclick="window.print()">Print</button>
    <a class="btn ghost" href="log_export.php?event_id=<?= (int)$eventId ?>">Raw CSV log</a>
  </div>
  <div class="paper"><?= report_html($report, $event, $logoL, $logoR, $logoRH, $annex) ?></div>
  <?php endif; ?>
</div>
</body>
</html>
