<?php
/**
 * Read-only "where did each result come from" report for an event. Changes nothing.
 * For every car on every stage the results use, it shows the time the results show and its source:
 *   GPS (tracker)  ·  MANUAL (admin results page)  ·  MARSHAL APP (start + flying finish)
 * and for marshal-app times: who started the car, who finished it, when the finish was saved,
 * whether it was typed in later (paper sheets / Stage Times page), every change logged on the
 * Stage Times page, the correction backups (paper times, time fixes) that name the car, and penalties.
 *
 *   php tools/results_sources.php --event=15                 # full report
 *   php tools/results_sources.php --event=15 --car=38        # one car
 *   php tools/results_sources.php --event=15 --csv > /root/results_sources_15.csv
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(__DIR__ . '/..');
require_once 'rh_db.php'; require_once 'results_lib.php';
$pdo = rh_new_pdo([PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$o = getopt('', ['event:', 'car:', 'csv']);
$ev = (int)($o['event'] ?? 0); $only = isset($o['car']) ? ltrim(trim((string)$o['car']), '0') : null; $CSV = isset($o['csv']);
if (!$ev) { fwrite(STDERR, "Use: --event=15 [--car=38] [--csv]\n"); exit(1); }
$has = fn($t) => (bool)$pdo->query("SHOW TABLES LIKE " . $pdo->quote($t))->fetchColumn();
$norm = fn($n) => ltrim(trim((string)$n), '0') ?: trim((string)$n);
$fmt = function ($s) { if ($s === null || $s === '') return '-'; $s = (float)$s; $m = (int)floor($s / 60); return sprintf('%d:%06.3f', $m, $s - $m * 60); };

$evName = (string)$pdo->query("SELECT event_name FROM rally_events WHERE id = $ev")->fetchColumn();
[$sections, $devices, $results] = rh_results_load($pdo, $ev);
$entry = rh_entry_list($pdo);

// marshal accounts
$marshal = [];
if ($has('rhl_marshal_users')) foreach ($pdo->query("SELECT id, name, username, role FROM rhl_marshal_users") as $m) $marshal[(int)$m['id']] = trim($m['name'] ?: $m['username']) . ($m['role'] === 'admin' ? ' (admin)' : '');
$who = fn($id) => $id === null ? '-' : ($marshal[(int)$id] ?? "marshal id $id");

// marshal-app stages linked to each results stage
$rhlOf = [];
foreach ($pdo->query("SELECT s.id, s.rally_section_id FROM rhl_sections s") as $x) $rhlOf[(int)$x['rally_section_id']][] = (int)$x['id'];

// correction backups left on the server by the correction tools: file => cars it names
$backups = [];
foreach (glob('/root/rallyhub_*backup*.json') ?: [] as $f) {
    if (preg_match('/event(\d+)_/', basename($f), $m) && (int)$m[1] !== $ev) continue;   // another event's backup
    $kind = preg_replace(['#^/root/rallyhub_#', '#_?backup_.*$#'], '', $f) ?: 'backup';
    $j = json_decode((string)@file_get_contents($f), true); $cars = [];
    $walk = function ($a) use (&$walk, &$cars, $norm) { if (!is_array($a)) return; foreach ($a as $k => $v) { if ($k === 'car_number' && is_scalar($v)) $cars[$norm($v)] = true; elseif (is_string($k) && preg_match('/^\d{1,3}$/', $k) && is_array($v)) $cars[$norm($k)] = true; $walk($v); } };
    $walk($j);
    if (preg_match('/_SS\w*?_(\d+)\.json$/', $f, $m)) $cars[$norm($m[1])] = true;
    $backups[$f] = ['kind' => $kind, 'when' => date('Y-m-d H:i', (int)@filemtime($f)), 'cars' => $cars];
}
$timeKinds = ['paper_times', 'time_fix', 'put_stage_times', ''];   // backups of time changes ('' = rallyhub_backup_*)

$rows = []; $count = [];
foreach ($sections as $s) {
    $sid = (int)$s['id']; $code = trim($s['section_code'] . ' ' . ($s['section_name'] ?? ''));
    $rhlIds = $rhlOf[$sid] ?? []; $inR = $rhlIds ? implode(',', $rhlIds) : '0';
    foreach ($results[$sid] ?? [] as $did => $r) {
        $car = $norm($r['car_number'] ?? $r['car_number_raw'] ?? '');
        if ($car === '' || ($only !== null && $car !== $only)) continue;
        $src = $r['time_source'] ?? 'completed';
        $label = ['completed' => 'GPS tracker', 'dnf' => 'GPS tracker', 'dns' => 'GPS tracker', 'notional' => 'GPS tracker (notional time)',
                  'manual' => 'MANUAL (admin results page)', 'rhl' => 'MARSHAL APP',
                  'restart' => 'RESTART RULE (Art. 54.2)'][$src] ?? strtoupper($src);
        $notes = [];
        $start = $finish = null; $nFinish = 0;
        if ($has('rhl_start_times')) {
            $q = $pdo->query("SELECT * FROM rhl_start_times WHERE section_id IN ($inR) ORDER BY id DESC");
            foreach ($q as $x) if ($norm($x['car_number']) === $car) { $start = $start ?? $x; }
        }
        if ($has('rhl_ff_times')) {
            $q = $pdo->query("SELECT * FROM rhl_ff_times WHERE section_id IN ($inR) ORDER BY id DESC");
            foreach ($q as $x) if ($norm($x['car_number']) === $car) { $nFinish++; $finish = $finish ?? $x; }
        }
        if ($src === 'restart') $notes[] = 'restarted after retirement: stage time = fastest time of its category on this stage, plus the penalty below';
        if ($finish) {
            if ($finish && !empty($finish['created_at']) && !empty($finish['ff_time'])) {
                $late = strtotime($finish['created_at']) - strtotime(substr($finish['ff_time'], 0, 19));
                if ($late > 600) $notes[] = 'finish typed in ' . round($late / 60) . ' min after the finish time (paper sheet / Stage Times page / correction)';
                else $notes[] = 'finish tapped live at the flying finish';
            }
            if ($finish && (string)($finish['status'] ?? '') !== '' && $finish['status'] !== 'provisional') $notes[] = 'finish status: ' . $finish['status'];
            if ($nFinish > 1) $notes[] = "$nFinish finish rows saved, the newest is used";
            if (!$start) $notes[] = 'no start time: stage time saved directly (elapsed)';
        }
        if ($src !== 'rhl' && $finish) $notes[] = 'its marshal-app time (' . $fmt($finish['elapsed_seconds']) . ') is not the one used: ' . $label . ' comes first';
        // Stage Times page log
        if ($has('rhl_time_edits')) {
            $q = $pdo->query("SELECT * FROM rhl_time_edits WHERE section_id IN ($inR) ORDER BY id");
            foreach ($q as $x) if ($norm($x['car_number']) === $car)
                $notes[] = 'Stage Times page ' . substr($x['edited_at'], 0, 16) . ' by ' . ($x['edited_by'] ?: '?') . ': ' . $fmt($x['old_elapsed']) . ' -> ' . $fmt($x['new_elapsed']);
        }
        // correction backups naming this car (time changes only)
        foreach ($backups as $f => $b) if (isset($b['cars'][$car]) && in_array($b['kind'], $timeKinds, true) && (strpos($f, '_SS') === false || stripos($f, '_' . $s['section_code'] . '_') !== false))
            $notes[] = 'correction backup ' . basename($f) . ' (' . $b['when'] . ')';
        $pen = 0.0;
        if ($has('rally_penalties')) {
            $q = $pdo->prepare("SELECT seconds, rule, reason FROM rally_penalties WHERE event_id = ? AND section_id = ? AND voided_at IS NULL AND (car_number = ? OR car_number = ?)");
            $q->execute([$ev, $sid, $car, str_pad($car, 2, '0', STR_PAD_LEFT)]);
            foreach ($q->fetchAll() as $p) { $pen += (float)$p['seconds']; $notes[] = 'penalty +' . $fmt($p['seconds']) . ' ' . $p['rule'] . ($p['reason'] ? ' (' . $p['reason'] . ')' : ''); }
        }
        $time = ($r['status'] ?? '') === 'dnf' || $r['time_seconds'] === null ? 'DNF' : $fmt($r['time_seconds']);
        $rows[] = ['stage' => $s['section_code'], 'car' => $car, 'driver' => $entry[$car]['driver_name'] ?? ($r['driver_name'] ?? ''),
                   'time' => $time, 'source' => $label,
                   'start' => $start ? substr($start['start_time'], 11, 12) . ' by ' . $who($start['marshal_id']) : '-',
                   'finish' => $finish ? substr((string)$finish['ff_time'], 11, 12) . ' by ' . $who($finish['marshal_id']) . (!empty($finish['created_at']) ? ', saved ' . substr($finish['created_at'], 11, 5) : '') : '-',
                   'notes' => $notes];
        $count[$label] = ($count[$label] ?? 0) + 1;
    }
}
usort($rows, fn($a, $b) => strcmp($a['stage'], $b['stage']) ?: ((int)$a['car'] <=> (int)$b['car']));

if ($CSV) {
    $f = fopen('php://stdout', 'w'); fputcsv($f, ['Stage', 'Car', 'Driver', 'Time', 'Source', 'Start', 'Finish', 'Notes']);
    foreach ($rows as $r) fputcsv($f, [$r['stage'], $r['car'], $r['driver'], $r['time'], $r['source'], $r['start'], $r['finish'], implode(' | ', $r['notes'])]);
    exit;
}
echo "WHERE THE RESULTS CAME FROM: $evName (event $ev)\n";
echo "Stages in the results: " . implode(', ', array_map(fn($s) => $s['section_code'], $sections)) . " (cancelled stages are left out)\n\n";
echo "SUMMARY\n"; foreach ($count as $k => $n) printf("  %-30s %3d times\n", $k, $n);
$typed = count(array_filter($rows, fn($r) => preg_grep('/typed in/', $r['notes'])));
$fixed = count(array_filter($rows, fn($r) => preg_grep('/^(correction backup|Stage Times page)/', $r['notes'])));
$pens = count(array_filter($rows, fn($r) => preg_grep('/^penalty/', $r['notes'])));
echo "  of those: typed in after the stage $typed, corrected / with a correction backup $fixed, with a penalty $pens\n";
if ($backups) { echo "\nCORRECTION AND BACKUP FILES ON THIS SERVER\n"; foreach ($backups as $f => $b) printf("  %-16s %s  %s  (cars: %s)\n", $b['when'], str_pad($b['kind'] ?: 'backup', 18), basename($f), implode(',', array_slice(array_keys($b['cars']), 0, 15)) . (count($b['cars']) > 15 ? ',…' : '')); }
$cur = '';
foreach ($rows as $r) {
    if ($r['stage'] !== $cur) { $cur = $r['stage']; echo "\n== $cur ==\n"; }
    printf("  #%-3s %-26s %-9s %s\n", $r['car'], mb_substr($r['driver'], 0, 26), $r['time'], $r['source']);
    if ($r['start'] !== '-' || $r['finish'] !== '-') echo "        start  {$r['start']}\n        finish {$r['finish']}\n";
    foreach ($r['notes'] as $n) echo "        - $n\n";
}
echo "\nRead-only: nothing was changed.\n";
