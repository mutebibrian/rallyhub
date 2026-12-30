<?php
/**
 * Load an event's official start list (order, start times, lanes) for the fan site.
 *
 *   php tools/fan_start_order.php 15 tools/data/boxing_day_2026_start_list.csv            preview
 *   php tools/fan_start_order.php 15 tools/data/boxing_day_2026_start_list.csv --apply    load it
 *   php tools/fan_start_order.php 15 --clear --apply                                     back to seeding order
 *
 * CSV columns: start,time,lane,car,driver,co_driver,vehicle (header row first).
 * The fan site shows each crew from the Cars list when the car is there (so crew changes show),
 * otherwise the names in the CSV. Publish or hide with tools/fan_start_list.php.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../rh_fan_start_list.php';
$pdo = rh_new_pdo([PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$args = array_values(array_filter(array_slice($argv, 1), fn($a) => strpos($a, '--') !== 0));
$apply = in_array('--apply', $argv, true); $clear = in_array('--clear', $argv, true);
$eid = (int)($args[0] ?? 0); $file = $args[1] ?? '';
if ($eid <= 0 || (!$clear && $file === '')) exit("Usage: php tools/fan_start_order.php <event_id> <file.csv> [--apply]   or   <event_id> --clear --apply\n");
rh_fsl_schema($pdo);
$ev = $pdo->prepare("SELECT event_name FROM rally_events WHERE id=?"); $ev->execute([$eid]);
$name = $ev->fetchColumn(); if (!$name) exit("No event $eid.\n");
echo "Event $eid $name\n";
$old = rh_fsl_official($pdo, $eid);
if ($old) {
    $bk = '/root/rallyhub_fan_start_order_backup_' . date('Ymd_His') . '.json';
    if ($apply && @file_put_contents($bk, json_encode($old, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE))) echo "Backup of the current order: $bk\n";
}
if ($clear) {
    if ($apply) { $pdo->prepare("DELETE FROM rhl_fan_start_order WHERE event_id=?")->execute([$eid]); echo "Official order removed: the fan site uses seeding order again.\n"; }
    else echo "Would remove " . count($old) . " rows. Add --apply.\n";
    exit;
}
if (!is_readable($file)) exit("Cannot read $file\n");
$fh = fopen($file, 'r'); $head = array_map(fn($h) => strtolower(trim($h)), fgetcsv($fh) ?: []);
foreach (['start', 'time', 'lane', 'car'] as $need) if (!in_array($need, $head, true)) exit("The CSV needs a '$need' column.\n");
$rows = []; $seen = []; $err = [];
while (($l = fgetcsv($fh)) !== false) {
    if (!array_filter($l, fn($x) => trim((string)$x) !== '')) continue;
    $r = array_combine($head, array_pad(array_map('trim', $l), count($head), ''));
    $car = ltrim($r['car'], '0') ?: $r['car'];
    if ($car === '' || !ctype_digit((string)$r['start'])) { $err[] = 'bad row: ' . implode(',', $l); continue; }
    if ($r['time'] !== '' && !preg_match('/^\d{1,2}:\d{2}$/', $r['time'])) { $err[] = "car $car: time '{$r['time']}' should look like 14:15"; continue; }
    if (isset($seen[$car])) $err[] = "car $car is listed twice";
    $seen[$car] = 1;
    $rows[] = ['start' => (int)$r['start'], 'time' => $r['time'] ? sprintf('%05s', $r['time']) : '', 'lane' => strtoupper($r['lane']), 'car' => $car,
               'driver' => $r['driver'] ?? '', 'co' => $r['co_driver'] ?? '', 'veh' => $r['vehicle'] ?? ''];
}
if ($err) exit("Not loaded:\n  " . implode("\n  ", $err) . "\n");
$cars = []; foreach (rh_entry_list($pdo) as $k => $c) $cars[ltrim((string)$k, '0') ?: (string)$k] = $c;
$last = 0; $notCars = 0; $diff = 0;
foreach ($rows as $r) {
    if ($r['start'] !== $last) { echo "Start {$r['start']}  {$r['time']}\n"; $last = $r['start']; }
    $c = $cars[$r['car']] ?? null;
    $shown = $c ? $c['driver_name'] . ' / ' . $c['co_driver'] : $r['driver'] . ($r['co'] ? ' / ' . $r['co'] : '');
    $note = '';
    if (!$c) { $note = '  (not in the Cars list: start list names used)'; $notCars++; }
    elseif ($r['driver'] !== '' && strcasecmp(preg_replace('/\W+/', '', $c['driver_name']), preg_replace('/\W+/', '', $r['driver'])) !== 0) { $note = "  (start list says {$r['driver']})"; $diff++; }
    echo sprintf("   Lane %-2s #%-4s %s%s\n", $r['lane'], $r['car'], $shown, $note);
}
echo "\n" . count($rows) . " crews in " . $last . " starts. $notCars not in the Cars list; $diff with a different name in the Cars list (the Cars list name is shown).\n";
if (!$apply) { echo "Preview only. Add --apply to load it.\n"; exit; }
$pdo->beginTransaction();
$pdo->prepare("DELETE FROM rhl_fan_start_order WHERE event_id=?")->execute([$eid]);
$ins = $pdo->prepare("INSERT INTO rhl_fan_start_order (event_id,pos,start_no,start_time,lane,car_number,driver,co_driver,vehicle) VALUES (?,?,?,?,?,?,?,?,?)");
foreach ($rows as $i => $r) $ins->execute([$eid, $i + 1, $r['start'], $r['time'], $r['lane'], $r['car'], $r['driver'], $r['co'], $r['veh']]);
$pdo->commit();
$set = rh_fsl_settings($pdo, $eid);
echo "Loaded. Fan site start list is " . ($set['published'] ? 'PUBLISHED' : 'hidden: publish it with php tools/fan_start_list.php ' . $eid . ' --publish') . ".\n";
