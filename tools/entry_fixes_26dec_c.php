<?php
/**
 * Entry list corrections, 26 Dec 2026 (third set). Run after the earlier tools
 * (load_confirmed_entries, entry_fixes_26dec, entry_fixes_26dec_b, renumber_cars).
 *  - Taken off the start list: Karenzi Dennis Bahizi, Lubega Sulaiman Mansour, Gilbert Balondemu.
 *    Their times / penalties on this event are deleted (backup kept).
 *  - Edward Mukiibi -> No. 20, Denis Tibenda -> No. 22 (their times move with them).
 *  - Peter Kalule back on the start list as No. 5.
 *
 *   php tools/entry_fixes_26dec_c.php --event=15            preview, nothing changed
 *   php tools/entry_fixes_26dec_c.php --event=15 --apply    back up, then change
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../rh_db.php';
$pdo = rh_new_pdo([PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$opt = getopt('', ['event:', 'apply']); $eid = (int)($opt['event'] ?? 0); $APPLY = isset($opt['apply']);
if (!$eid) { fwrite(STDERR, "Give the event: --event=15\n"); exit(1); }

$REMOVE = ['Karenzi Dennis Bahizi', 'Lubega Sulaiman Mansour', 'Gilbert Balondemu'];
$MOVE   = ['Edward Mukiibi' => '20', 'Denis Tibenda' => '22', 'Peter Kalule' => '5'];   // Peter: back on the list

$secs = $pdo->prepare("SELECT s.id FROM rhl_sections s JOIN rally_sections rs ON rs.id = s.rally_section_id WHERE rs.event_id = ?");
$secs->execute([$eid]); $inS = implode(',', array_map('intval', $secs->fetchAll(PDO::FETCH_COLUMN))) ?: '0';
$TABLES = ['rhl_start_times' => "section_id IN ($inS)", 'rhl_ff_times' => "section_id IN ($inS)", 'rhl_alerts' => "section_id IN ($inS)",
           'rhl_wa_log' => "section_id IN ($inS)", 'rally_penalties' => "event_id = $eid", 'rally_tc_entries' => "event_id = $eid"];
$TABLES = array_filter($TABLES, fn($w, $t) => (bool)$pdo->query("SHOW TABLES LIKE " . $pdo->quote($t))->fetchColumn(), ARRAY_FILTER_USE_BOTH);
$rowsOf = function (string $car) use ($pdo, $TABLES) { $o = []; foreach ($TABLES as $t => $w) { $q = $pdo->prepare("SELECT * FROM $t WHERE $w AND car_number = ?"); $q->execute([$car]); if ($r = $q->fetchAll()) $o[$t] = $r; } return $o; };
$desc = fn(array $rows) => $rows ? implode(', ', array_map(fn($t) => count($rows[$t]) . " $t", array_keys($rows))) : 'no times';

$active = []; foreach ($pdo->query("SELECT * FROM cars WHERE status='active'") as $r) $active[(string)$r['car_number']] = $r;
$activeByName = function ($n) use (&$active) { foreach ($active as $r) if (strcasecmp(trim($r['driver_name']), $n) === 0) return $r; return null; };

echo $APPLY ? "=== APPLYING ===\n" : "=== PREVIEW: nothing is changed. Add --apply ===\n";
$problems = []; $backup = ['cars' => array_values($active), 'rows' => []];
$removeIds = [];
foreach ($REMOVE as $n) {
    $r = $activeByName($n);
    if (!$r) { echo "  $n: already off the start list\n"; continue; }
    $rows = $rowsOf((string)$r['car_number']); $backup['rows']['removed'][$r['car_number']] = $rows;
    echo "  #{$r['car_number']} $n: taken off the start list; deleted: " . $desc($rows) . "\n";
    $removeIds[] = $r;
    unset($active[(string)$r['car_number']]);
}
$moves = [];
foreach ($MOVE as $n => $new) {
    $r = $activeByName($n);
    if ($r && (string)$r['car_number'] === $new) { echo "  #$new $n: already No. $new\n"; continue; }
    if (!$r) {   // not on the list: bring back the latest row with that name
        $q = $pdo->prepare("SELECT * FROM cars WHERE LOWER(TRIM(driver_name)) = LOWER(?) ORDER BY id DESC LIMIT 1"); $q->execute([$n]);
        $r = $q->fetch();
        if (!$r) { $problems[] = "$n is not in the cars list at all"; continue; }
        $r['_back'] = true;
    }
    $old = (string)$r['car_number'];
    $holder = $active[$new] ?? null;
    if ($holder && $holder['id'] != $r['id']) { $problems[] = "No. $new is used by {$holder['driver_name']}"; continue; }
    $rows = empty($r['_back']) ? $rowsOf($old) : [];
    if (!empty($r['_back'])) echo "  $n: back on the start list as No. $new\n";
    else echo "  #$old -> #$new $n; moves: " . $desc($rows) . "\n";
    $backup['rows']['moved'][$old] = $rows;
    $moves[] = [$r, $old, $new];
    if (empty($r['_back'])) unset($active[$old]);
    $active[$new] = $r;
}
if ($problems) { echo "\nNOT CHANGED:\n  - " . implode("\n  - ", $problems) . "\n"; exit(1); }
if (!$removeIds && !$moves) { echo "\nNothing to do: already done.\n"; exit; }
if (!$APPLY) { echo "\nNothing changed. Run again with --apply.\n"; exit; }

$file = '/root/rallyhub_entry_fixes_c_backup_' . date('Ymd_His') . '.json';
if (@file_put_contents($file, json_encode($backup, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) === false) { fwrite(STDERR, "Could not write backup; nothing changed.\n"); exit(1); }
$pdo->beginTransaction();
try {
    foreach ($removeIds as $r) {
        foreach ($TABLES as $t => $w) $pdo->prepare("DELETE FROM $t WHERE $w AND car_number = ?")->execute([(string)$r['car_number']]);
        $pdo->prepare("UPDATE cars SET status='inactive', car_number=CONCAT('old', id) WHERE id=?")->execute([$r['id']]);
    }
    foreach ($moves as [$r, $old, $new]) {
        $pdo->prepare("UPDATE cars SET car_number = CONCAT('old', id) WHERE status <> 'active' AND car_number = ? AND id <> ?")->execute([$new, $r['id']]);
        $pdo->prepare("UPDATE cars SET car_number = ?, status = 'active' WHERE id = ?")->execute([$new, $r['id']]);
        if (empty($r['_back'])) foreach ($TABLES as $t => $w) $pdo->prepare("UPDATE $t SET car_number = ? WHERE $w AND car_number = ?")->execute([$new, $old]);
    }
    $pdo->commit();
} catch (Throwable $ex) { $pdo->rollBack(); fwrite(STDERR, "Error, nothing changed: " . $ex->getMessage() . "\n"); exit(1); }
echo "\nDone. Backup: $file\nMarshal apps show the changes on their next refresh.\n";
