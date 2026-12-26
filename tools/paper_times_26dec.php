<?php
/**
 * Boxing Day Sprint, 26 Dec 2026, Loop 1: the marshals' paper time sheets checked against the system.
 *   SS1A = paper Lane B (start sheet "Lane B start", flying finish sheet 056)
 *   SS1B = paper Lane A (start sheets 051 + 052, flying finish sheet 085)
 * (The system's SS1A times match the Lane B sheets, and SS1B the Lane A sheets.)
 *
 * For each car on the sheets (start = the minute on the start sheet, finish from the FF sheet):
 *   - no finish in the system            -> filled from paper
 *   - system time more than 1 s off paper -> corrected to paper (start and finish)
 *   - within 1 s                          -> kept (the system's own tap is more precise)
 *
 *   php tools/paper_times_26dec.php --event=15            preview, nothing changed
 *   php tools/paper_times_26dec.php --event=15 --apply    back up, then change
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../rh_db.php';
date_default_timezone_set('Africa/Kampala');
$pdo = rh_new_pdo([PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$o = getopt('', ['event:', 'apply', 'gap:']); $eid = (int)($o['event'] ?? 0); $APPLY = isset($o['apply']);
$GAP = (float)($o['gap'] ?? 1.0);
if (!$eid) { fwrite(STDERR, "Give the event: --event=15\n"); exit(1); }
$DAY = '2026-12-26';

/** marshal_id for rows typed in by the office: an admin marshal account (the marshals' recent-times board needs a real one) */
function rh_office_marshal_id(PDO $pdo): int {
    static $id = null; if ($id !== null) return $id;
    try { $id = (int)($pdo->query("SELECT id FROM rhl_marshal_users ORDER BY (role = 'admin') DESC, (checkpoint_type = 'admin') DESC, id LIMIT 1")->fetchColumn() ?: 0); }
    catch (Throwable $e) { $id = 0; }
    return $id;
}

// car => [start HH:MM, finish HH:MM:SS.mmm or 'DNF']
$PAPER = [
  'SS1A' => [   // paper Lane B
    '31' => ['14:15', '14:17:35.300'], '36' => ['14:23', '14:26:16.700'], '26' => ['14:30', '14:32:32.500'],
    '17' => ['14:37', '14:39:41.400'], '32' => ['14:53', '14:56:01.900'], '38' => ['14:58', '15:00:38.200'],
    '20' => ['15:07', '15:10:00.600'], '40' => ['15:12', '15:16:21.300'], '5'  => ['15:21', '15:23:44.800'],
    '41' => ['15:26', '15:28:49.300'], '27' => ['15:36', '15:38:42.400'], '28' => ['15:52', '15:54:43.900'],
    '24' => ['15:56', '15:58:40.800'], '16' => ['16:02', '16:04:29.300'], '15' => ['16:06', '16:09:07.500'],
    '33' => ['16:17', '16:19:45.500'], '37' => ['16:22', '16:24:36.900'], '30' => ['16:26', '16:28:41.700'],
    '21' => ['16:31', '16:33:50.300'], '29' => ['16:35', '16:37:40.100'], '11' => ['16:40', '16:42:46.100'],
    '19' => ['16:45', '16:48:05.500'], '7'  => ['16:51', '16:57:06.800'], '23' => ['16:58', 'DNF'],
    '22' => ['17:10', '17:14:05.200'], '35' => ['17:22', '17:25:01.800'], '25' => ['17:27', '17:30:23.200'],
  ],
  'SS1B' => [   // paper Lane A (2-digit hundredths on sheet 085 written here as milliseconds)
    '36' => ['14:15', '14:18:14.210'], '31' => ['14:23', '14:26:27.020'], '17' => ['14:30', 'DNF'],
    '26' => ['14:37', '14:39:30.040'], '38' => ['14:53', '14:55:18.070'], '32' => ['14:58', '15:00:35.070'],
    '40' => ['15:07', '15:09:27.070'], '41' => ['15:21', '15:23:18.000'], '5'  => ['15:26', '15:28:15.040'],
    '24' => ['15:52', '15:54:29.100'], '28' => ['15:56', '15:58:56.100'],
    '15' => ['16:02', '16:04:48.600'], '16' => ['16:06', '16:09:22.200'], '30' => ['16:22', '16:24:38.300'],
    '37' => ['16:26', '16:28:23.600'], '29' => ['16:31', '16:33:37.800'], '21' => ['16:35', '16:37:24.600'],
    '19' => ['16:40', '16:43:01.400'], '11' => ['16:45', '16:47:48.200'], '23' => ['16:51', '16:54:13.900'],
    '7'  => ['16:58', '17:00:43.300'], '33' => ['17:10', '17:13:13.700'], '22' => ['17:15', '17:18:26.900'],
    '25' => ['17:22', '17:24:51.400'],
    // not set from paper: 27 (finish 15:47:49 and its written time taken 2:39.06 disagree; the system's 2:38.94 matches the time taken),
    // 35 (milliseconds unreadable; system within a second), 20 and 39 and 42 (no finish on sheet 085)
  ],
];
$ALT = ['SS1A' => ['SS1A', 'SS1'], 'SS1B' => ['SS1B', 'SS2']];

$pdo->exec("CREATE TABLE IF NOT EXISTS rhl_time_edits (
    id INT AUTO_INCREMENT PRIMARY KEY, section_id INT NOT NULL, car_number VARCHAR(10) NOT NULL,
    old_start DATETIME(3) NULL, old_finish DATETIME(3) NULL, old_elapsed DECIMAL(8,3) NULL, old_dnf TINYINT NULL,
    new_start DATETIME(3) NULL, new_finish DATETIME(3) NULL, new_elapsed DECIMAL(8,3) NULL, new_dnf TINYINT NULL,
    edited_by VARCHAR(100) NULL, edited_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY (section_id, car_number))");
$entry = []; foreach ($pdo->query("SELECT car_number, driver_name FROM cars WHERE status='active'") as $c) $entry[ctype_digit((string)$c['car_number']) ? (string)(int)$c['car_number'] : (string)$c['car_number']] = $c;
$toS = fn($dt) => (float)DateTime::createFromFormat('Y-m-d H:i:s.v', substr($dt, 0, 23))->format('U.v');
$el  = fn($s) => $s === null ? '-' : sprintf('%d:%06.3f', intdiv((int)floor($s), 60), fmod($s, 60));

echo $APPLY ? "=== APPLYING ===\n" : "=== PREVIEW: nothing is changed. Add --apply ===\n";
$plan = []; $backup = [];
foreach ($PAPER as $code => $cars) {
    $sec = null;
    foreach ($ALT[$code] as $c) {
        $q = $pdo->prepare("SELECT s.id, rs.section_code, rs.section_name FROM rhl_sections s JOIN rally_sections rs ON rs.id = s.rally_section_id
                            WHERE rs.event_id = ? AND UPPER(rs.section_code) = ? ORDER BY s.id DESC LIMIT 1");
        $q->execute([$eid, $c]); if ($sec = $q->fetch()) break;
    }
    if (!$sec) { fwrite(STDERR, "No stage $code on event $eid: nothing changed.\n"); exit(1); }
    $sid = (int)$sec['id'];
    echo "\n{$sec['section_code']} {$sec['section_name']}\n";
    printf("  %-4s %-24s %-11s %-11s %-8s %s\n", 'CAR', 'DRIVER', 'SYSTEM', 'PAPER', 'GAP', 'ACTION');
    foreach ($cars as $car => [$ps, $pf]) {
        // the car's rows in the system, whatever way the number was typed (5 / 05)
        $st = $pdo->prepare("SELECT * FROM rhl_start_times WHERE section_id = ? AND car_number REGEXP '^0*$car\$' ORDER BY id DESC");
        $st->execute([$sid]); $stRows = $st->fetchAll();
        $ff = $pdo->prepare("SELECT * FROM rhl_ff_times WHERE section_id = ? AND car_number REGEXP '^0*$car\$' ORDER BY id DESC");
        $ff->execute([$sid]); $ffRows = $ff->fetchAll();
        $num = (string)($entry[$car]['car_number'] ?? $ffRows[0]['car_number'] ?? $stRows[0]['car_number'] ?? $car);
        $drv = (string)($entry[$car]['driver_name'] ?? '(not on entry list)');
        $s0 = $stRows[0] ?? null; $f0 = $ffRows[0] ?? null;
        $sysDnf = $f0 && (int)$f0['is_dnf'] === 1;
        $sysEl  = $f0 && !$sysDnf ? ($f0['elapsed_seconds'] !== null ? (float)$f0['elapsed_seconds'] : (($s0 && $f0['ff_time']) ? $toS($f0['ff_time']) - $toS($s0['start_time']) : null)) : null;
        $newStart = "$DAY $ps:00.000";
        $dnf = $pf === 'DNF'; $newFin = $dnf ? null : "$DAY $pf";
        $papEl = $dnf ? null : round($toS($newFin) - $toS($newStart), 3);
        if ($dnf)                 { $act = $sysDnf ? 'keep' : ($f0 ? 'correct' : 'fill'); $gap = '-'; }
        elseif ($sysEl === null)  { $act = 'fill'; $gap = '-'; }
        else { $g = abs($sysEl - $papEl); $gap = sprintf('%.2f', $g); $act = $g > $GAP ? 'correct' : 'keep'; }
        printf("  %-4s %-24s %-11s %-11s %-8s %s\n", $num, mb_substr($drv, 0, 24), $sysDnf ? 'DNF' : $el($sysEl), $dnf ? 'DNF' : $el($papEl), $gap,
               ['keep' => 'keep system', 'fill' => 'FILL from paper', 'correct' => 'CORRECT to paper'][$act] . (isset($entry[$car]) ? '' : '  (car not on entry list)'));
        if ($act === 'keep') continue;
        $plan[] = compact('sid', 'num', 'stRows', 'ffRows', 'newStart', 'newFin', 'papEl', 'dnf', 's0', 'f0');
        $backup[] = ['section_id' => $sid, 'car' => $num, 'start' => $stRows, 'ff' => $ffRows];
    }
}
echo "\n" . count($plan) . " time(s) to change.\n";
if (!$plan) { echo "Nothing to do.\n"; exit; }
if (!$APPLY) { echo "Nothing changed. Run again with --apply.\n"; exit; }

$file = '/root/rallyhub_paper_times_backup_' . date('Ymd_His') . '.json';
if (@file_put_contents($file, json_encode($backup, JSON_PRETTY_PRINT)) === false) { fwrite(STDERR, "Could not write backup; nothing changed.\n"); exit(1); }
$MID = rh_office_marshal_id($pdo);
$pdo->beginTransaction();
try {
    foreach ($plan as $p) {
        $finAt = $p['newFin'] ?? $p['newStart'];   // DNF: the finish column cannot be empty, results ignore it for a DNF
        // one start and one finish row per car: drop duplicates typed as 05 / 5, keep the latest and set it
        foreach (array_slice($p['stRows'], 1) as $r) $pdo->prepare("DELETE FROM rhl_start_times WHERE id = ?")->execute([$r['id']]);
        foreach (array_slice($p['ffRows'], 1) as $r) $pdo->prepare("DELETE FROM rhl_ff_times WHERE id = ?")->execute([$r['id']]);
        if ($p['s0']) $pdo->prepare("UPDATE rhl_start_times SET start_time = ?, car_number = ? WHERE id = ?")->execute([$p['newStart'], $p['num'], $p['s0']['id']]);
        else          $pdo->prepare("INSERT INTO rhl_start_times (section_id, car_number, marshal_id, start_time) VALUES (?,?,?,?)")->execute([$p['sid'], $p['num'], $MID, $p['newStart']]);
        if ($p['f0']) $pdo->prepare("UPDATE rhl_ff_times SET ff_time = ?, elapsed_seconds = ?, is_dnf = ?, car_number = ? WHERE id = ?")
                          ->execute([$finAt, $p['papEl'], $p['dnf'] ? 1 : 0, $p['num'], $p['f0']['id']]);
        else          $pdo->prepare("INSERT INTO rhl_ff_times (section_id, car_number, marshal_id, ff_time, elapsed_seconds, is_dnf, is_jump_start) VALUES (?,?,?,?,?,?,0)")
                          ->execute([$p['sid'], $p['num'], $MID, $finAt, $p['papEl'], $p['dnf'] ? 1 : 0]);
        $pdo->prepare("INSERT INTO rhl_time_edits (section_id, car_number, old_start, old_finish, old_elapsed, old_dnf, new_start, new_finish, new_elapsed, new_dnf, edited_by)
                       VALUES (?,?,?,?,?,?,?,?,?,?,?)")
            ->execute([$p['sid'], $p['num'], $p['s0']['start_time'] ?? null, $p['f0']['ff_time'] ?? null, $p['f0']['elapsed_seconds'] ?? null,
                       $p['f0'] ? (int)$p['f0']['is_dnf'] : null, $p['newStart'], $p['newFin'], $p['papEl'], $p['dnf'] ? 1 : 0, 'paper sheets 26 Dec']);
    }
    $pdo->commit();
} catch (Throwable $ex) { $pdo->rollBack(); fwrite(STDERR, "Error, nothing changed: " . $ex->getMessage() . "\n"); exit(1); }
echo "Done. Backup: $file\nLive results update on their next refresh.\n";
