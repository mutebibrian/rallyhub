<?php
/**
 * tracker_recompute.php: works out stage times again from the saved GPS data, with the start and
 * finish lines drawn on timing_lines.php, and compares them with the marshal-app times.
 *
 *   php tools/tracker_recompute.php --event=ID [--stage=SS1]              preview (read-only)
 *   php tools/tracker_recompute.php --event=ID [--stage=SS1] --csv        same as a spreadsheet
 *   php tools/tracker_recompute.php --event=ID [--stage=SS1] --apply      save the GPS times
 *        add --replace-old to also replace tracker times from the old circle method
 *
 * Saved GPS data has whole-second times, so re-runs are a little less exact than live timing,
 * which gets the tracker's milliseconds. Cars are matched by their CURRENT car number in devices.
 * --apply saves a JSON backup in /root (or the system temp folder) of every row it replaces.
 */
require_once __DIR__ . '/../rh_guard.php'; rh_cli_only();
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../tracker_timing_lib.php';
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
date_default_timezone_set(RTL_TZ);

$o = getopt('', ['event:', 'stage:', 'apply', 'replace-old', 'csv']);
$eid = (int)($o['event'] ?? 0);
if (!$eid) { fwrite(STDERR, "Usage: php tools/tracker_recompute.php --event=ID [--stage=SS1] [--csv] [--apply [--replace-old]]\n"); exit(1); }
if (!rtl_schema_ready($pdo)) { fwrite(STDERR, "Run first: php tools/tracker_timing_setup.php --apply\n"); exit(1); }
$apply = isset($o['apply']); $replaceOld = isset($o['replace-old']); $csv = isset($o['csv']);
$only = isset($o['stage']) ? strtoupper(trim($o['stage'])) : '';

$ev = $pdo->prepare("SELECT event_name FROM rally_events WHERE id = ?"); $ev->execute([$eid]);
$evName = $ev->fetchColumn() ?: "event $eid";
$q = $pdo->prepare("SELECT * FROM rally_sections WHERE event_id = ? AND COALESCE(status,'') <> 'cancelled' ORDER BY day_number, sort_order, section_code, id");
$q->execute([$eid]);
$stages = array_values(array_filter($q->fetchAll(PDO::FETCH_ASSOC), function ($s) use ($only) {
    return $only === '' || strtoupper($s['section_code']) === $only;
}));
$devices = [];
foreach ($pdo->query("SELECT id, car_number, driver_name FROM devices")->fetchAll(PDO::FETCH_ASSOC) as $d) $devices[(int)$d['id']] = $d;

/** marshal-app start and time for every car on a stage: [car => ['start'=>ms,'secs'=>float|null,'dnf'=>bool]] */
function marshal_times(PDO $pdo, int $sid): array {
    $out = [];
    $st = $pdo->prepare("SELECT TRIM(s.car_number) car, s.start_time FROM rhl_start_times s JOIN rhl_sections h ON h.id = s.section_id WHERE h.rally_section_id = ? ORDER BY s.id");
    $st->execute([$sid]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[ltrim($r['car'], '0')]['start'] = rtl_local_to_ms($r['start_time']);
    $ff = $pdo->prepare("SELECT TRIM(f.car_number) car, f.ff_time, f.elapsed_seconds, f.is_dnf FROM rhl_ff_times f JOIN rhl_sections h ON h.id = f.section_id
                          WHERE h.rally_section_id = ? AND f.status <> 'cancelled' ORDER BY f.id");
    $ff->execute([$sid]);
    foreach ($ff->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $k = ltrim($r['car'], '0'); $out[$k]['dnf'] = (bool)$r['is_dnf'];
        $secs = $r['elapsed_seconds'] !== null ? (float)$r['elapsed_seconds'] : null;
        if ($secs === null && $r['ff_time'] && isset($out[$k]['start'])) $secs = (rtl_local_to_ms($r['ff_time']) - $out[$k]['start']) / 1000;
        $out[$k]['secs'] = $r['is_dnf'] ? null : $secs;
    }
    return $out;
}

$rowsOut = []; $toSave = [];
if (!$csv) {
    echo "GPS LINE TIMING RE-RUN: $evName (event $eid)\n";
    echo $apply ? "=== APPLYING ===\n" : "Preview: nothing is changed. Add --apply to save the GPS times.\n";
    echo "Difference = GPS minus marshal app. CHECK = more than 1 s apart.\n";
}
foreach ($stages as $s) {
    $sid = (int)$s['id']; $code = $s['section_code'] ?: $s['section_name'];
    $mt = marshal_times($pdo, $sid);
    $starts = array_filter(array_column($mt, 'start'));
    $from = rtl_local_to_ms($s['window_start']); $to = rtl_local_to_ms($s['window_end']);
    if ($from === null && $starts) $from = min($starts) - 600000;
    if ($to === null && $starts) $to = max($starts) + RTL_MAX_STAGE_S * 1000;
    if (!$csv) echo "\n== $code " . (rtl_has_line($s, 'ff_') ? '(finish line)' : '(no finish line drawn: finish circle used)') . "\n";
    if ($from === null || $to === null) { if (!$csv) echo "  skipped: no marshal start times and no time window, so the GPS data to use is unknown\n"; continue; }

    $g = $pdo->prepare("SELECT device_id, latitude, longitude, speed, `timestamp` FROM gps_data
                         WHERE `timestamp` BETWEEN ? AND ? ORDER BY device_id, `timestamp`, id");
    $g->execute([intdiv($from, 1000), intdiv($to, 1000) + 1]);
    $byDev = [];
    foreach ($g->fetchAll(PDO::FETCH_ASSOC) as $r)
        $byDev[(int)$r['device_id']][] = ['lat' => (float)$r['latitude'], 'lng' => (float)$r['longitude'], 'speed' => (float)$r['speed'], 'ms' => (int)$r['timestamp'] * 1000];

    if (!$csv) printf("  %-4s %-22s | %-12s %-12s %-10s %-7s %5s | %-10s %8s\n", 'CAR', 'DRIVER', 'START', 'GPS FINISH', 'GPS TIME', 'START', 'GAP', 'APP TIME', 'DIFF');
    $diffs = [];
    foreach ($byDev as $did => $pts) {
        $car = trim((string)($devices[$did]['car_number'] ?? ''));
        $gpsStarts = []; $fin = null;
        for ($i = 1; $i < count($pts) && !$fin; $i++) {
            if ($pts[$i]['ms'] === $pts[$i - 1]['ms']) continue;
            foreach (rtl_handle_move($pdo, $did, $car, $pts[$i - 1], $pts[$i], ['write' => false, 'skip_existing' => false, 'sections' => [$s], 'gps_starts' => $gpsStarts]) as $e) {
                if ($e['type'] === 'start') $gpsStarts[$sid] = $e['ms'];
                if ($e['type'] === 'finish') { $fin = $e; break; }
            }
        }
        if (!$fin) continue;
        $m = $mt[ltrim($car, '0')] ?? [];
        $app = $m['secs'] ?? null;
        $diff = $app !== null ? $fin['seconds'] - $app : null;
        if ($diff !== null) $diffs[] = abs($diff);
        $row = ['stage' => $code, 'car' => $car, 'driver' => $devices[$did]['driver_name'] ?? '', 'start' => rtl_ms_to_local($fin['start_ms']),
                'finish' => rtl_ms_to_local($fin['ms']), 'secs' => $fin['seconds'], 'src' => $fin['start_source'], 'gap' => $fin['fix_gap_s'],
                'method' => $fin['method'], 'app' => $app, 'diff' => $diff, 'did' => $did, 'sid' => $sid, 'event_id' => $s['event_id']];
        $rowsOut[] = $row; $toSave[] = $row;
        if (!$csv) printf("  %-4s %-22s | %-12s %-12s %-10s %-7s %4.1fs | %-10s %8s%s\n", $car, mb_substr($row['driver'], 0, 22),
            substr($row['start'], 11), substr($row['finish'], 11), rtl_fmt($row['secs']), $row['src'], $row['gap'],
            $app !== null ? rtl_fmt($app) : (!empty($m['dnf']) ? 'DNF' : '-'), $diff !== null ? sprintf('%+.3f', $diff) : '-',
            $diff !== null && abs($diff) > 1 ? '  CHECK' : '');
    }
    if (!$csv) {
        if ($diffs) { sort($diffs); $n = count($diffs);
            $med = $n % 2 ? $diffs[intdiv($n, 2)] : ($diffs[$n / 2 - 1] + $diffs[$n / 2]) / 2;
            printf("  Compared %d car(s): typical difference %.3f s, largest %.3f s, within 0.5 s: %d, more than 1 s: %d\n",
                $n, $med, max($diffs), count(array_filter($diffs, function ($d) { return $d <= 0.5; })), count(array_filter($diffs, function ($d) { return $d > 1; })));
        } else echo "  No car has both a GPS time and a marshal-app time.\n";
    }
}

if ($csv) {
    $f = fopen('php://output', 'w');
    fputcsv($f, ['Stage', 'Car', 'Driver', 'Start', 'GPS finish', 'GPS time (s)', 'Start from', 'Fix gap (s)', 'Method', 'Marshal app time (s)', 'Difference (s)']);
    foreach ($rowsOut as $r) fputcsv($f, [$r['stage'], $r['car'], $r['driver'], $r['start'], $r['finish'], $r['secs'], $r['src'], $r['gap'], $r['method'], $r['app'], $r['diff'] !== null ? round($r['diff'], 3) : '']);
    exit(0);
}
if (!$apply) { echo "\nRead-only: nothing was changed.\n"; exit(0); }

// ---- save ----
$backup = []; $saved = 0; $kept = 0;
$pdo->beginTransaction();
try {
    foreach ($toSave as $r) {
        $old = $pdo->prepare("SELECT * FROM section_times WHERE device_id = ? AND section_id = ?");
        $old->execute([$r['did'], $r['sid']]);
        $rows = $old->fetchAll(PDO::FETCH_ASSOC);
        $blocking = array_filter($rows, function ($x) use ($replaceOld) { return ($x['timing_method'] ?? '') === '' && !$replaceOld; });
        if ($blocking) { $kept++; echo "  car {$r['car']} {$r['stage']}: has an old tracker time, kept (add --replace-old to replace it)\n"; continue; }
        foreach ($rows as $x) { $backup[] = $x; $pdo->prepare("DELETE FROM section_times WHERE id = ?")->execute([$x['id']]); }
        $pdo->prepare("INSERT INTO section_times (device_id, section_id, event_id, start_time, end_time, total_seconds, status, timing_method, start_source, start_exact, finish_exact, fix_gap_s)
                       VALUES (?, ?, ?, ?, ?, ?, 'completed', ?, ?, ?, ?, ?)")
            ->execute([$r['did'], $r['sid'], $r['event_id'], substr($r['start'], 0, 19), substr($r['finish'], 0, 19), $r['secs'],
                       $r['method'], $r['src'], $r['start'], $r['finish'], $r['gap']]);
        $saved++;
    }
    $dir = is_writable('/root') ? '/root' : sys_get_temp_dir();
    $file = $dir . '/rallyhub_tracker_recompute_backup_' . date('Ymd_His') . '_' . getmypid() . "_event{$eid}.json";
    file_put_contents($file, json_encode($backup, JSON_PRETTY_PRINT));
    $pdo->commit();
} catch (Throwable $e) { $pdo->rollBack(); fwrite(STDERR, "Error, nothing changed: " . $e->getMessage() . "\n"); exit(1); }
echo "\nSaved $saved GPS time(s)" . ($kept ? ", kept $kept old one(s)" : '') . ". Replaced rows backed up in $file\n";
echo "Marshal-app times stay the official times; GPS times fill gaps.\n";
