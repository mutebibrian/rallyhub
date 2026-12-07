<?php
/**
 * Shows the times captured for one event, readable (stage code / TC code, car, driver, time).
 * Read only: it changes nothing.
 *
 * Usage (on the server, from /var/www/html):
 *   php tools/show_event_times.php --event=14                 # what is in the database now
 *   php tools/show_event_times.php --event=14 --csv > t.csv   # same, as one CSV file
 *   php tools/show_event_times.php --backup=/root/rallyhub_backup_event14_20261207_101500.json
 *        # what clear_event_times.php saved before it deleted (the data captured earlier)
 *   ls -l /root/rallyhub_backup_event*.json                   # list those backups
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../rh_db.php';

$opt = getopt('', ['event:', 'backup:', 'csv']);
$CSV = isset($opt['csv']);
$pdo = rh_new_pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
function has_table(PDO $pdo, string $t): bool { try { $pdo->query("SELECT 1 FROM `$t` LIMIT 0"); return true; } catch (Throwable $e) { return false; } }

// Rows: from a backup file, or from the database
$tables = [];
if (!empty($opt['backup'])) {
    $b = json_decode((string)@file_get_contents($opt['backup']), true);
    if (!is_array($b) || !isset($b['tables'])) { fwrite(STDERR, "Cannot read backup file {$opt['backup']}\n"); exit(1); }
    $eid = (int)$b['event_id'];
    $tables = $b['tables'];
    $from = "backup " . basename($opt['backup']) . " (saved " . ($b['saved_at'] ?? '?') . ")";
} else {
    $eid = intval($opt['event'] ?? 0);
    if (!$eid) { fwrite(STDERR, "Give the event: --event=ID  (or --backup=FILE)\n"); exit(1); }
    $secIds = $pdo->prepare("SELECT id FROM rally_sections WHERE event_id=?"); $secIds->execute([$eid]);
    $secIds = array_map('intval', $secIds->fetchAll(PDO::FETCH_COLUMN));
    $inSec = $secIds ? implode(',', $secIds) : '0';
    $rhl = ($secIds && has_table($pdo, 'rhl_sections')) ? array_map('intval', $pdo->query("SELECT id FROM rhl_sections WHERE rally_section_id IN ($inSec)")->fetchAll(PDO::FETCH_COLUMN)) : [];
    $inRhl = $rhl ? implode(',', $rhl) : '0';
    $where = [
        'rhl_start_times' => "section_id IN ($inRhl)", 'rhl_ff_times' => "section_id IN ($inRhl)",
        'section_times' => "event_id=$eid OR section_id IN ($inSec)", 'results_manual' => "event_id=$eid",
        'rhl_tc_times' => "event_id=$eid", 'rally_tc_entries' => "event_id=$eid", 'rally_penalties' => "event_id=$eid",
    ];
    foreach ($where as $t => $w) if (has_table($pdo, $t)) $tables[$t] = $pdo->query("SELECT * FROM `$t` WHERE $w")->fetchAll();
    $from = "database, " . date('Y-m-d H:i');
}

// Names for ids: stages, live-timing stages, time controls, cars
$ev = $pdo->prepare("SELECT event_name FROM rally_events WHERE id=?"); $ev->execute([$eid]); $evName = $ev->fetchColumn() ?: '?';
$sec = []; foreach ($pdo->query("SELECT id, section_code FROM rally_sections WHERE event_id=" . (int)$eid) as $r) $sec[$r['id']] = $r['section_code'];
$rhlSec = []; if (has_table($pdo, 'rhl_sections')) foreach ($pdo->query("SELECT id, section_code FROM rhl_sections") as $r) $rhlSec[$r['id']] = $r['section_code'];
$tc = []; if (has_table($pdo, 'rally_time_controls')) foreach ($pdo->query("SELECT id, tc_code FROM rally_time_controls WHERE event_id=" . (int)$eid) as $r) $tc[$r['id']] = $r['tc_code'];
$devCar = []; $drv = [];
foreach ($pdo->query("SELECT id, car_number, driver_name FROM devices") as $r) { $devCar[$r['id']] = (string)$r['car_number']; $drv[(string)$r['car_number']] ??= (string)$r['driver_name']; }
function hms($s) { if ($s === null || $s === '') return ''; $s = (float)$s; $h = intdiv((int)$s, 3600); $m = intdiv((int)$s % 3600, 60); return sprintf('%d:%02d:%05.2f', $h, $m, fmod($s, 60)); }

// One list: [what, where, car, time, detail]
$out = [];
$add = function ($what, $where, $car, $time, $detail = '') use (&$out) { $out[] = [$what, (string)$where, (string)$car, (string)$time, trim((string)$detail)]; };
foreach ($tables['rhl_start_times'] ?? [] as $r) $add('Stage start', $rhlSec[$r['section_id']] ?? "stage#{$r['section_id']}", $r['car_number'], $r['start_time']);
foreach ($tables['rhl_ff_times'] ?? [] as $r) $add('Stage finish', $rhlSec[$r['section_id']] ?? "stage#{$r['section_id']}", $r['car_number'], $r['ff_time'], $r['elapsed_seconds'] !== null ? 'stage time ' . hms($r['elapsed_seconds']) : '');
foreach ($tables['section_times'] ?? [] as $r) $add('Tracker stage time', $sec[$r['section_id']] ?? "stage#{$r['section_id']}", $devCar[$r['device_id']] ?? "device#{$r['device_id']}", $r['start_time'] ?? '', trim(($r['end_time'] ? 'finish ' . $r['end_time'] . ' ' : '') . (($r['total_seconds'] ?? 0) > 0 ? 'stage time ' . hms($r['total_seconds']) . ' ' : '') . ($r['status'] ?? '')));
foreach ($tables['results_manual'] ?? [] as $r) $add('Hand-entered result', $sec[$r['section_id']] ?? "stage#{$r['section_id']}", $devCar[$r['device_id']] ?? "device#{$r['device_id']}", hms($r['time_seconds']), trim(($r['penalty_seconds'] ? 'penalty ' . $r['penalty_seconds'] . 's ' : '') . ($r['status'] ?? '')));
foreach ($tables['rally_tc_entries'] ?? [] as $r) $add('TC time (time card)', 'TC ' . ($tc[$r['tc_id']] ?? "#{$r['tc_id']}"), $r['car_number'], $r['actual_time'] ?? '', trim(($r['waived'] ? 'waived ' : '') . ($r['note'] ?? '') . (!empty($r['entered_by']) ? ' by ' . $r['entered_by'] : '')));
foreach ($tables['rhl_tc_times'] ?? [] as $r) $add('TC check-in (TC screen)', 'TC ' . ($tc[$r['tc_id']] ?? "#{$r['tc_id']}"), $devCar[$r['device_id']] ?? "device#{$r['device_id']}", $r['arrival_time'] ?? '', $r['departure_time'] ? 'departed ' . $r['departure_time'] : '');
foreach ($tables['rally_penalties'] ?? [] as $r) $add('Penalty' . (!empty($r['voided_at']) ? ' (voided)' : ''), $sec[$r['section_id']] ?? "stage#{$r['section_id']}", $r['car_number'], $r['seconds'] . 's', $r['rule'] . ' ' . ($r['reason'] ?? ''));

usort($out, fn($a, $b) => [$a[0], $a[1], (int)$a[2], $a[3]] <=> [$b[0], $b[1], (int)$b[2], $b[3]]);

if ($CSV) {
    $f = fopen('php://stdout', 'w');
    fputcsv($f, ['Type', 'Stage/TC', 'Car', 'Driver', 'Time', 'Detail']);
    foreach ($out as $o) fputcsv($f, [$o[0], $o[1], $o[2], $drv[$o[2]] ?? '', $o[3], $o[4]]);
    exit(0);
}
echo "Event $eid: $evName  —  from $from\n";
if (!$out) { echo "No captured times.\n"; exit(0); }
$last = null; $n = 0;
foreach ($out as $o) {
    if ($o[0] !== $last) { echo "\n== {$o[0]} ==\n"; printf("  %-9s %-5s %-26s %-24s %s\n", 'Where', 'Car', 'Driver', 'Time', 'Detail'); $last = $o[0]; }
    printf("  %-9s %-5s %-26s %-24s %s\n", $o[1], $o[2], mb_strimwidth($drv[$o[2]] ?? '', 0, 26), $o[3], $o[4]);
    $n++;
}
echo "\n$n rows.\n";
