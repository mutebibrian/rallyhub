<?php
/**
 * Clears the captured (test) times of one event: stage starts and finishes, time-control
 * check-ins, manual results, penalties (hand-entered and automatic) and slow-zone speeding
 * records. Stages, the itinerary, cars, crews, trackers, GPS history and logos are kept.
 *
 * Usage (on the server, from /var/www/html):
 *   php tools/clear_event_times.php --event=14            # shows what it would delete, deletes nothing
 *   php tools/clear_event_times.php --event=14 --apply    # backs up, then deletes
 *   Only some of the times:
 *   php tools/clear_event_times.php --event=15 --stage=SS1            # one stage (dry run)
 *   php tools/clear_event_times.php --event=15 --car=03,4             # these cars, every stage
 *   php tools/clear_event_times.php --event=15 --stage=SS2 --car=17 --apply
 *   (with --stage or --car only stage times are deleted: start, finish, tracker and hand-entered
 *    times; penalties, time controls and slow-zone records are kept)
 * Option:
 *   --keep-penalties   leave penalties as they are
 *
 * Before deleting, every row is saved to /root/rallyhub_backup_event<ID>_<date-time>.json
 * (outside the website), so the times can be put back if needed.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../rh_db.php';

$opt = getopt('', ['apply', 'event:', 'keep-penalties', 'stage:', 'car:']);
$list = fn($v) => array_values(array_filter(array_map('trim', explode(',', strtoupper((string)$v))), 'strlen'));
$STAGES = $list($opt['stage'] ?? '');
$CARS = $list($opt['car'] ?? '');
$SOME = $STAGES || $CARS;
$APPLY = isset($opt['apply']);
$eid = intval($opt['event'] ?? 0);
if (!$eid) { fwrite(STDERR, "Give the event: --event=ID\n"); exit(1); }

$pdo = rh_new_pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
function say($s) { echo $s, "\n"; }
function has_table(PDO $pdo, string $t): bool { try { $pdo->query("SELECT 1 FROM `$t` LIMIT 0"); return true; } catch (Throwable $e) { return false; } }

$ev = $pdo->prepare("SELECT id, event_name FROM rally_events WHERE id=?");
$ev->execute([$eid]);
$ev = $ev->fetch();
if (!$ev) { fwrite(STDERR, "No event with id $eid\n"); exit(1); }
say($APPLY ? "=== DELETING ===" : "=== DRY RUN: nothing is deleted. Add --apply to delete ===");
say("Event $eid: {$ev['event_name']}");

// Stage ids of this event, and the live-timing (rhl_) stage ids linked to them
if ($STAGES) {
    $q = $pdo->prepare("SELECT id FROM rally_sections WHERE event_id=? AND UPPER(section_code) IN (" . implode(',', array_fill(0, count($STAGES), '?')) . ")");
    $q->execute(array_merge([$eid], $STAGES));
    $found = $q->fetchAll(PDO::FETCH_COLUMN);
    if (!$found) {
        $codes = $pdo->prepare("SELECT section_code, section_name FROM rally_sections WHERE event_id=? ORDER BY sort_order, id"); $codes->execute([$eid]);
        fwrite(STDERR, "No stage " . implode(', ', $STAGES) . " in this event. Stages: " . implode(', ', array_map(fn($r) => $r['section_code'] . ' ' . $r['section_name'], $codes->fetchAll())) . "\n");
        exit(1);
    }
}
$secIds = $pdo->prepare("SELECT id FROM rally_sections WHERE event_id=?" . ($STAGES ? " AND UPPER(section_code) IN (" . implode(',', array_fill(0, count($STAGES), '?')) . ")" : ''));
$secIds->execute(array_merge([$eid], $STAGES));
$secIds = array_map('intval', $secIds->fetchAll(PDO::FETCH_COLUMN));
$rhlIds = [];
if ($secIds && has_table($pdo, 'rhl_sections')) {
    $rhlIds = array_map('intval', $pdo->query("SELECT id FROM rhl_sections WHERE rally_section_id IN (" . implode(',', $secIds) . ")")->fetchAll(PDO::FETCH_COLUMN));
}
$inSec = $secIds ? implode(',', $secIds) : '0';
$inRhl = $rhlIds ? implode(',', $rhlIds) : '0';

// table => [label, WHERE clause]
$targets = [
    'rhl_start_times'       => ['Stage start times (start app)',      "section_id IN ($inRhl)"],
    'rhl_ff_times'          => ['Stage finish times (flying finish)', "section_id IN ($inRhl)"],
    'section_times'         => ['Stage times from trackers',          "event_id=$eid OR section_id IN ($inSec)"],
    'active_section_runs'   => ['Stages in progress (trackers)',      "section_id IN ($inSec)"],
    'results_manual'        => ['Hand-entered stage results',         "event_id=$eid"],
    'rhl_tc_times'          => ['Time control check-ins (marshals)',  "event_id=$eid"],
    'rally_tc_entries'      => ['Time control times (time cards)',    "event_id=$eid"],
    'slow_zone_infractions' => ['Slow-zone speeding records',         "slow_zone_id IN (SELECT id FROM slow_zones WHERE event_id=$eid)"],
    // WhatsApp / SMS sent for these times (else a real time equal to a test one would be taken as "already sent")
    'rhl_wa_log'            => ['WhatsApp / SMS result messages',     "section_id IN ($inRhl) OR (section_id IS NULL AND (message LIKE '[pos e$eid %' OR message LIKE '[final e$eid %'))"],
    'rhl_alerts'            => ['Jump-start / DNF alerts',            "section_id IN ($inRhl)"],
    // race updates already sent to fans (stage started / complete, Loop complete): sent again for the real times
    'results_push_sent'     => ['Race updates sent to fans',          "event_id=$eid"],
];
if ($SOME) {
    // only stage times of the chosen stages / cars
    $carIn = $CARS ? implode(',', array_map(fn($c) => $pdo->quote($c), $CARS)) : '';
    $byCar = $CARS ? " AND car_number IN ($carIn)" : '';
    $byDev = $CARS ? " AND device_id IN (SELECT id FROM devices WHERE car_number IN ($carIn))" : '';
    $targets = [
        'rhl_start_times'     => ['Stage start times (start app)',      "section_id IN ($inRhl)$byCar"],
        'rhl_ff_times'        => ['Stage finish times (flying finish)', "section_id IN ($inRhl)$byCar"],
        'section_times'       => ['Stage times from trackers',          "section_id IN ($inSec)$byDev"],
        'active_section_runs' => ['Stages in progress (trackers)',      "section_id IN ($inSec)$byDev"],
        'results_manual'      => ['Hand-entered stage results',         "event_id=$eid AND section_id IN ($inSec)$byDev"],
        'rhl_wa_log'          => ['WhatsApp / SMS result messages',     "section_id IN ($inRhl)$byCar"],
        'rhl_alerts'          => ['Jump-start / DNF alerts',            "section_id IN ($inRhl)$byCar"],
        'results_push_sent'   => ['Race updates sent to fans',          "event_id=$eid"],
    ];
    say('Only: ' . ($STAGES ? 'stage ' . implode(', ', $STAGES) : 'every stage') . ($CARS ? ', car #' . implode(', #', $CARS) : ', every car'));
} elseif (!isset($opt['keep-penalties'])) {
    $targets['rally_penalty_auto'] = ['Automatic penalty decisions', "event_id=$eid"];
    $targets['rally_penalties']    = ['Penalties',                   "event_id=$eid"];
}

$backup = ['event_id' => $eid, 'event_name' => $ev['event_name'], 'saved_at' => date('c'), 'tables' => []];
$total = 0;
foreach ($targets as $t => [$label, $where]) {
    if (!has_table($pdo, $t)) continue;
    $rows = $pdo->query("SELECT * FROM `$t` WHERE $where")->fetchAll();
    $backup['tables'][$t] = $rows;
    $total += count($rows);
    say(sprintf("  %-38s %5d", $label, count($rows)));
}
say("  Total rows: $total");
if (!$APPLY) { say("Kept: stages, itinerary, cars, crews, trackers, GPS history, logos."); exit(0); }
if (!$total) { say("Nothing to delete."); exit(0); }

$file = '/root/rallyhub_backup_event' . $eid . '_' . date('Ymd_His') . '.json';
if (@file_put_contents($file, json_encode($backup, JSON_PRETTY_PRINT)) === false) {
    $file = sys_get_temp_dir() . '/' . basename($file);
    if (file_put_contents($file, json_encode($backup, JSON_PRETTY_PRINT)) === false) { fwrite(STDERR, "Could not write the backup; nothing deleted.\n"); exit(1); }
}
@chmod($file, 0600);
say("Backup saved: $file");

$pdo->beginTransaction();
try {
    foreach ($targets as $t => [$label, $where]) {
        if (!empty($backup['tables'][$t])) $pdo->exec("DELETE FROM `$t` WHERE $where");
    }
    $pdo->commit();
    say("Done: $total rows deleted. " . ($SOME ? 'The other times are kept.' : "Event $eid now has no captured times."));
} catch (Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, "Stopped, nothing deleted: " . $e->getMessage() . "\n");
    exit(1);
}
