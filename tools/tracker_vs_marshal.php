<?php
/**
 * Read-only: tracker (GPS) times against marshal-app times, car by car and stage by stage. Changes nothing.
 * For each car on each stage: the tracker's start, finish and stage time (section_times), the marshal
 * app's start, flying finish and time (rhl_start_times / rhl_ff_times), the differences, and which
 * one the results use. A summary per stage follows (how many cars have both, typical and largest gap).
 *   php tools/tracker_vs_marshal.php --event=jinja                 # event by id or part of its name
 *   php tools/tracker_vs_marshal.php --event=14 --stage=SS3        # one stage
 *   php tools/tracker_vs_marshal.php --event=jinja --csv > /root/tracker_vs_marshal_jinja.csv
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(__DIR__ . '/..');
require_once 'rh_db.php'; require_once 'results_lib.php';
$pdo = rh_new_pdo([PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$o = getopt('', ['event:', 'stage:', 'csv']);
$CSV = isset($o['csv']);
$evArg = trim((string)($o['event'] ?? ''));
if ($evArg === '') { fwrite(STDERR, "Use: --event=ID or --event=part-of-name [--stage=SS1] [--csv]\n"); exit(1); }
if (ctype_digit($evArg)) { $q = $pdo->prepare("SELECT id, event_name FROM rally_events WHERE id = ?"); $q->execute([(int)$evArg]); }
else { $q = $pdo->prepare("SELECT id, event_name FROM rally_events WHERE event_name LIKE ? ORDER BY id DESC"); $q->execute(['%' . $evArg . '%']); }
$evs = $q->fetchAll();
if (!$evs) { fwrite(STDERR, "No event matches \"$evArg\".\n"); exit(1); }
if (count($evs) > 1) { fwrite(STDERR, "Several events match; use the id:\n"); foreach ($evs as $e) fwrite(STDERR, "  --event={$e['id']}  {$e['event_name']}\n"); exit(1); }
$eid = (int)$evs[0]['id']; $ename = $evs[0]['event_name'];

$norm = fn($n) => ltrim(trim((string)$n), '0') ?: trim((string)$n);
$ts = function ($s) { if ($s === null || $s === '') return null; $d = DateTime::createFromFormat('Y-m-d H:i:s.u', (string)$s) ?: DateTime::createFromFormat('Y-m-d H:i:s', (string)$s); return $d ? (float)$d->format('U.u') : null; };
$clock = fn($s) => $s === null || $s === '' ? '-' : substr((string)$s, 11, 12);
$fmt = function ($s) { if ($s === null) return '-'; $neg = $s < 0; $s = abs($s); $m = (int)floor($s / 60); return ($neg ? '-' : '') . sprintf('%d:%06.3f', $m, $s - $m * 60); };
$dif = fn($a, $b) => ($a === null || $b === null) ? null : round($a - $b, 3);

// Stages (cancelled ones included, marked)
$q = $pdo->prepare("SELECT id, section_code, section_name, status FROM rally_sections WHERE event_id = ? ORDER BY day_number, sort_order, id"); $q->execute([$eid]);
$stages = $q->fetchAll();
if (isset($o['stage'])) $stages = array_values(array_filter($stages, fn($s) => strcasecmp($s['section_code'], (string)$o['stage']) === 0));
if (!$stages) { fwrite(STDERR, "No stages.\n"); exit(1); }

// Which source the results use for each car and stage
[$secR, , $results] = rh_results_load($pdo, $eid);
$used = [];
foreach ($results as $sid => $rows) foreach ($rows as $r) $used[$sid][$norm($r['car_number'] ?? '')] = ['completed' => 'TRACKER', 'notional' => 'TRACKER (notional)', 'manual' => 'MANUAL', 'rhl' => 'MARSHAL APP'][$r['time_source'] ?? ''] ?? (string)($r['time_source'] ?? '');

$out = []; $summary = [];
// exact (thousandths) start and finish from GPS line timing, when tools/tracker_timing_setup.php has added them
$exactCols = $pdo->query("SHOW COLUMNS FROM section_times LIKE 'finish_exact'")->fetch()
    ? 'COALESCE(st.start_exact, st.start_time) AS start_time, COALESCE(st.finish_exact, st.end_time) AS end_time'
    : 'st.start_time, st.end_time';
foreach ($stages as $s) {
    $sid = (int)$s['id'];
    // Tracker
    $q = $pdo->prepare("SELECT d.car_number, d.driver_name, $exactCols, st.total_seconds, st.status, st.notional_reason
                        FROM section_times st JOIN devices d ON d.id = st.device_id WHERE st.event_id = ? AND st.section_id = ?
                        ORDER BY FIELD(st.status,'completed','notional','dnf','dns'), st.total_seconds");
    $q->execute([$eid, $sid]);
    $trk = []; foreach ($q->fetchAll() as $r) { $c = $norm($r['car_number']); if ($c !== '' && !isset($trk[$c])) $trk[$c] = $r; }
    // Marshal app (newest finish per car), with the start for that car
    $q = $pdo->prepare("SELECT f.car_number, f.ff_time, f.elapsed_seconds, f.is_dnf, f.is_jump_start, st.start_time
                        FROM rhl_ff_times f JOIN rhl_sections rhs ON rhs.id = f.section_id
                        LEFT JOIN rhl_start_times st ON st.section_id = f.section_id AND st.car_number = f.car_number
                        WHERE rhs.rally_section_id = ? AND f.status != 'cancelled' ORDER BY f.id DESC");
    $q->execute([$sid]);
    $mar = []; foreach ($q->fetchAll() as $r) { $c = $norm($r['car_number']); if ($c !== '' && !isset($mar[$c])) $mar[$c] = $r; }
    // Marshal starts for cars with no finish
    $q = $pdo->prepare("SELECT st.car_number, st.start_time FROM rhl_start_times st JOIN rhl_sections rhs ON rhs.id = st.section_id WHERE rhs.rally_section_id = ? ORDER BY st.id DESC");
    $q->execute([$sid]);
    foreach ($q->fetchAll() as $r) { $c = $norm($r['car_number']); if ($c !== '' && !isset($mar[$c])) $mar[$c] = ['car_number' => $r['car_number'], 'start_time' => $r['start_time'], 'ff_time' => null, 'elapsed_seconds' => null, 'is_dnf' => 0, 'is_jump_start' => 0]; }

    $cars = array_unique(array_merge(array_keys($trk), array_keys($mar)));
    usort($cars, 'strnatcmp');
    $gaps = []; $both = 0;
    foreach ($cars as $c) {
        $t = $trk[$c] ?? null; $m = $mar[$c] ?? null;
        $tTime = $t && in_array($t['status'], ['completed', 'notional'], true) ? (float)$t['total_seconds'] : null;
        $mTime = null;
        if ($m && empty($m['is_dnf'])) {
            if ($m['elapsed_seconds'] !== null) $mTime = (float)$m['elapsed_seconds'];
            elseif ($m['start_time'] && $m['ff_time']) { $a = $ts($m['start_time']); $b = $ts($m['ff_time']); if ($a !== null && $b !== null) $mTime = round($b - $a, 3); }
        }
        $dStart = $t && $m ? $dif($ts($t['start_time']), $ts($m['start_time'])) : null;
        $dFin   = $t && $m ? $dif($ts($t['end_time']), $ts($m['ff_time'])) : null;
        $dTime  = $dif($tTime, $mTime);
        if ($dTime !== null) { $both++; $gaps[] = $dTime; }
        $out[] = [
            'stage' => $s['section_code'] . ($s['status'] === 'cancelled' ? ' (cancelled)' : ''), 'car' => $c,
            'driver' => trim(explode('/', (string)($t['driver_name'] ?? ''))[0]),
            'trk_start' => $t['start_time'] ?? null, 'trk_finish' => $t['end_time'] ?? null, 'trk_time' => $tTime,
            'trk_status' => $t ? $t['status'] . ($t['notional_reason'] ? ' (' . $t['notional_reason'] . ')' : '') : 'no tracker time',
            'mar_start' => $m['start_time'] ?? null, 'mar_finish' => $m['ff_time'] ?? null, 'mar_time' => $mTime,
            'mar_status' => !$m ? 'no marshal time' : (!empty($m['is_dnf']) ? 'DNF' : ($m['ff_time'] || $m['elapsed_seconds'] !== null ? 'finished' : 'started only')) . (!empty($m['is_jump_start']) ? ', jump start' : ''),
            'd_start' => $dStart, 'd_finish' => $dFin, 'd_time' => $dTime,
            'results_use' => $used[$sid][$c] ?? '-',
        ];
    }
    $abs = array_map('abs', $gaps); sort($abs);
    $summary[] = [$s['section_code'] . ($s['status'] === 'cancelled' ? ' (cancelled)' : ''), count($trk), count($mar), $both,
        $abs ? (count($abs) % 2 ? $abs[intdiv(count($abs), 2)] : ($abs[count($abs) / 2 - 1] + $abs[count($abs) / 2]) / 2) : null, $abs ? array_sum($abs) / count($abs) : null, $abs ? end($abs) : null,
        count(array_filter($abs, fn($x) => $x <= 1)), count(array_filter($abs, fn($x) => $x > 5))];
}

if ($CSV) {
    $f = fopen('php://output', 'w');
    fputcsv($f, ['Stage', 'Car', 'Driver', 'Tracker start', 'Tracker finish', 'Tracker time (s)', 'Tracker status', 'Marshal start', 'Marshal finish', 'Marshal time (s)', 'Marshal status',
                 'Start diff (s, tracker - marshal)', 'Finish diff (s)', 'Time diff (s)', 'Results use']);
    foreach ($out as $r) fputcsv($f, array_values($r));
    exit;
}
echo "TRACKER vs MARSHAL APP: $ename (event $eid)\nDifferences are tracker minus marshal app: + means the tracker's time is longer. Read-only: nothing was changed.\n";
$cur = null;
foreach ($out as $r) {
    if ($r['stage'] !== $cur) {
        $cur = $r['stage'];
        echo "\n== $cur\n";
        printf("  %-4s %-20s | %-12s %-12s %-10s | %-12s %-12s %-10s | %8s %8s %8s | %s\n", 'CAR', 'DRIVER', 'TRK START', 'TRK FINISH', 'TRK TIME', 'APP START', 'APP FINISH', 'APP TIME', 'd START', 'd FINISH', 'd TIME', 'RESULTS USE');
    }
    $sg = fn($x) => $x === null ? '-' : sprintf('%+.3f', $x);
    printf("  %-4s %-20s | %-12s %-12s %-10s | %-12s %-12s %-10s | %8s %8s %8s | %s%s\n", $r['car'], mb_substr($r['driver'] ?: '', 0, 20),
        $clock($r['trk_start']), $clock($r['trk_finish']), $r['trk_time'] !== null ? $fmt($r['trk_time']) : strtoupper(explode(' ', $r['trk_status'])[0]),
        $clock($r['mar_start']), $clock($r['mar_finish']), $r['mar_time'] !== null ? $fmt($r['mar_time']) : strtoupper(explode(' ', $r['mar_status'])[0]),
        $sg($r['d_start']), $sg($r['d_finish']), $sg($r['d_time']), $r['results_use'],
        ($r['trk_time'] === null && str_contains($r['trk_status'], '(') ? '  [' . $r['trk_status'] . ']' : '')
        . ($r['d_time'] !== null && abs($r['d_time']) > 1 ? '  CHECK (more than 1 s apart)' : ''));
}
echo "\nSUMMARY (time difference, ignoring sign)\n";
printf("  %-16s %8s %8s %6s %10s %10s %10s %8s %8s\n", 'STAGE', 'TRACKER', 'APP', 'BOTH', 'MEDIAN', 'AVERAGE', 'LARGEST', '<=1 s', '>5 s');
foreach ($summary as $s) printf("  %-16s %8d %8d %6d %10s %10s %10s %8d %8d\n", $s[0], $s[1], $s[2], $s[3],
    $s[4] === null ? '-' : sprintf('%.3f s', $s[4]), $s[5] === null ? '-' : sprintf('%.3f s', $s[5]), $s[6] === null ? '-' : sprintf('%.3f s', $s[6]), $s[7], $s[8]);
echo "\nTRACKER/APP = cars with a time from each; BOTH = cars with both, compared.\n";
