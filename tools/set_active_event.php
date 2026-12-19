<?php
/**
 * Choose which event the marshal app (and the marshal web pages) work on.
 *
 *   php tools/set_active_event.php                 list events and show the active one
 *   php tools/set_active_event.php 15              preview switching to event 15
 *   php tools/set_active_event.php 15 --apply      switch, and load its stages into the app
 *
 * Same as Admin -> "Set active event" in the marshal app.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../rh_db.php';
$pdo = rh_new_pdo([PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);

$eid   = (int)($argv[1] ?? 0);
$apply = in_array('--apply', $argv, true);
$cur   = rh_active_event_id($pdo, 0);

if (!$eid) {
    echo "Events (* = active in the marshal app):\n";
    foreach ($pdo->query("SELECT id, event_name, event_date, status FROM rally_events ORDER BY id DESC LIMIT 15") as $e)
        printf(" %s %3d  %-45s %s  %s\n", $e['id'] == $cur ? '*' : ' ', $e['id'], $e['event_name'], $e['event_date'] ?? '', $e['status']);
    echo "\nRun: php tools/set_active_event.php <id> --apply\n";
    exit;
}

$ev = $pdo->prepare("SELECT id, event_name, status FROM rally_events WHERE id=?");
$ev->execute([$eid]);
$ev = $ev->fetch();
if (!$ev) exit("No event with id $eid\n");

$st = $pdo->prepare("SELECT * FROM rally_sections WHERE event_id=? AND status!='cancelled' ORDER BY day_number, section_code");
$st->execute([$eid]);
$secs = $st->fetchAll();

echo "Marshal app event: " . ($cur ?: 'none') . " -> $eid \"{$ev['event_name']}\" ({$ev['status']})\n";
foreach ($secs as $s) echo "  stage {$s['section_code']} {$s['section_name']} ({$s['distance_km']} km)\n";
if (!$secs) echo "  (no stages yet: add them before the marshals start)\n";
if (!$apply) exit("Preview only. Add --apply to switch.\n");

$pdo->prepare("INSERT INTO rhl_active_event (id, event_id, event_name) VALUES (1, ?, ?)
    ON DUPLICATE KEY UPDATE event_id=VALUES(event_id), event_name=VALUES(event_name)")
    ->execute([$eid, $ev['event_name']]);

// Load the stages into the app's section list (same as the app does on "Set active event")
$up = $pdo->prepare("INSERT INTO rhl_sections (rally_section_id,event_name,section_code,section_name,distance_km,min_time_seconds,leg)
    VALUES (?,?,?,?,?,?,?)
    ON DUPLICATE KEY UPDATE section_name=VALUES(section_name),distance_km=VALUES(distance_km),
    min_time_seconds=IF(VALUES(min_time_seconds)>60,VALUES(min_time_seconds),min_time_seconds),
    leg=VALUES(leg),event_name=VALUES(event_name),section_code=VALUES(section_code)");
foreach ($secs as $s) {
    $min = !empty($s['expected_time_min']) ? (int)($s['expected_time_min'] * 60) : 60;
    $up->execute([$s['id'], $ev['event_name'], $s['section_code'], $s['section_name'] ?: $s['section_code'],
                  $s['distance_km'] ?? 0, $min, $s['day_number'] ?? 1]);
}
echo "Done. The marshal app now shows \"{$ev['event_name']}\" with " . count($secs) . " stage(s). Marshals: pull down / reopen the app.\n";
