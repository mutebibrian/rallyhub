<?php
// Adds the next sprint loop to an event: a copy of each Loop 1 stage (same lane, name, route,
// start/finish and length) with the next stage numbers. Two lanes → SS1 Lane A + SS2 Lane B
// become SS3 Lane A + SS4 Lane B (Loop 2). Run again for Loop 3, and so on.
// Safe to run more than once with --loop: nothing is added when that loop is already there.
//   php tools/add_sprint_loop.php --event=15 --loop=2            preview, nothing changed
//   php tools/add_sprint_loop.php --event=15 --loop=2 --apply    add Loop 2's stages
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
chdir(dirname(__DIR__));
require 'rh_db.php';
require 'sprint_lib.php';
$pdo = rh_new_pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$opt = getopt('', ['event:', 'apply', 'loop:']);
$eid = (int)($opt['event'] ?? 0);
$APPLY = isset($opt['apply']);
if (!$eid) { fwrite(STDERR, "Give the event: --event=ID\n"); exit(1); }

$ev = $pdo->prepare("SELECT event_name FROM rally_events WHERE id = ?"); $ev->execute([$eid]);
$name = $ev->fetchColumn();
if ($name === false) { fwrite(STDERR, "No event $eid\n"); exit(1); }
$q = $pdo->prepare("SELECT * FROM rally_sections WHERE event_id = ? AND COALESCE(status,'') <> 'cancelled' ORDER BY day_number, sort_order, CAST(SUBSTRING(section_code,3) AS UNSIGNED), section_code");
$q->execute([$eid]);
$secs = $q->fetchAll();
if (!$secs) { fwrite(STDERR, "Event $eid has no stages\n"); exit(1); }

[$plan, $lanes, $loops] = sprint_plan($secs);
echo ($APPLY ? "=== APPLYING ===" : "=== PREVIEW: nothing is changed. Add --apply ===") . "\n$name (event $eid)\n\nNow:\n";
foreach ($secs as $s) { $p = $plan[(int)$s['id']]; printf("  %-5s %-22s Lane %s  Loop %d  %s km\n", $s['section_code'], $s['section_name'], $p['lane'], $p['loop'], $s['distance_km'] ?: '?'); }

// Loop 1 stages, in running order, are the template
$tpl = array_values(array_filter($secs, fn($s) => $plan[(int)$s['id']]['loop'] === 1));
// a loop is only complete when every lane has a stage in it
foreach ($lanes as $ln) {
    $n = count(array_filter($plan, fn($p) => $p['lane'] === $ln));
    if ($n !== $loops) { fwrite(STDERR, "\nLane $ln has $n stage(s) but other lanes have $loops: finish the current loop first.\n"); exit(1); }
}
$newLoop = $loops + 1;
if (isset($opt['loop'])) {
    $want = (int)$opt['loop'];
    if ($want <= $loops) { echo "\nLoop $want is already there — nothing to add.\n"; exit(0); }
    if ($want !== $newLoop) { fwrite(STDERR, "\nThe next loop is Loop $newLoop; add that first.\n"); exit(1); }
}
$maxNo = 0; foreach ($secs as $s) if (preg_match('/(\d+)/', (string)$s['section_code'], $m)) $maxNo = max($maxNo, (int)$m[1]);
$maxSort = max(array_map(fn($s) => (int)$s['sort_order'], $secs));
$cols = $pdo->query("SHOW COLUMNS FROM rally_sections")->fetchAll(PDO::FETCH_COLUMN);

echo "\nAdd Loop $newLoop:\n";
$k = 0;
foreach ($tpl as $s) {
    $k++;
    $code = 'SS' . ($maxNo + $k);
    $row = [];
    foreach ($cols as $c) if ($c !== 'id' && array_key_exists($c, $s)) $row[$c] = $s[$c];
    $row['section_code'] = $code;
    // second pass named like WRC: "Lane A" → "Lane A 2"
    $base = preg_replace('/\s+\d+$/', '', trim((string)$s['section_name']));
    $row['section_name'] = $base . ' ' . $newLoop;
    $row['sort_order'] = $maxSort + $k;
    if (in_array('status', $cols, true)) $row['status'] = 'active';
    printf("  + %-5s %-22s Lane %s  (copy of %s: route, start/finish, %s km)\n", $code, $row['section_name'], $plan[(int)$s['id']]['lane'], $s['section_code'], $s['distance_km'] ?: '?');
    if ($APPLY) {
        $pdo->prepare("INSERT INTO rally_sections (`" . implode('`,`', array_keys($row)) . "`) VALUES (" . implode(',', array_fill(0, count($row), '?')) . ")")
            ->execute(array_values($row));
    }
}
echo $APPLY
    ? "\nDone. The marshal app shows the new stages on its next refresh; the results sheet shows Loop $newLoop.\n"
    : "\nNothing changed. Run again with --apply.\n";
