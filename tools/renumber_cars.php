<?php
/**
 * Gives crews new car numbers during an event. Their recorded times, penalties and time-control
 * entries on this event move with them, so no time ends up on the wrong crew. Steps run in order,
 * so one crew can take a number another crew gives up earlier in the list.
 *
 *   php tools/renumber_cars.php --event=15 --map="24:27,13:24"            preview, nothing changed
 *   php tools/renumber_cars.php --event=15 --map="24:27,13:24" --apply    back up, then renumber
 *
 * --map: old:new pairs, in the order to apply. The preview shows each crew's name: check them.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../rh_db.php';
$pdo = rh_new_pdo([PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$opt = getopt('', ['event:', 'map:', 'apply']);
$eid = (int)($opt['event'] ?? 0); $APPLY = isset($opt['apply']);
$steps = [];
foreach (explode(',', (string)($opt['map'] ?? '')) as $p) {
    if (!preg_match('/^\s*(\w+)\s*[:=>]+\s*(\w+)\s*$/', $p, $m)) continue;
    $steps[] = [$m[1], $m[2]];
}
if (!$eid || !$steps) { fwrite(STDERR, "Usage: --event=15 --map=\"OLD:NEW,OLD:NEW\" [--apply]\n"); exit(1); }

$secs = $pdo->prepare("SELECT s.id FROM rhl_sections s JOIN rally_sections rs ON rs.id = s.rally_section_id WHERE rs.event_id = ?");
$secs->execute([$eid]); $rhl = array_map('intval', $secs->fetchAll(PDO::FETCH_COLUMN));
$inS = $rhl ? implode(',', $rhl) : '0';
// table => where (this event only)
$TABLES = [
    'rhl_start_times'  => "section_id IN ($inS)",
    'rhl_ff_times'     => "section_id IN ($inS)",
    'rhl_alerts'       => "section_id IN ($inS)",
    'rhl_wa_log'       => "section_id IN ($inS)",
    'rally_penalties'  => "event_id = $eid",
    'rally_tc_entries' => "event_id = $eid",
];
$exists = fn($t) => (bool)$pdo->query("SHOW TABLES LIKE " . $pdo->quote($t))->fetchColumn();
$TABLES = array_filter($TABLES, fn($w, $t) => $exists($t), ARRAY_FILTER_USE_BOTH);

$activeByNum = function () use ($pdo) { $a = []; foreach ($pdo->query("SELECT * FROM cars WHERE status='active'") as $r) $a[(string)$r['car_number']] = $r; return $a; };
$active = $activeByNum();
$num = function ($n) use (&$active) {   // "3" also finds "03"
    if (isset($active[$n])) return $n;
    foreach ($active as $k => $r) if (ctype_digit((string)$k) && ctype_digit($n) && (int)$k === (int)$n) return (string)$k;
    return null;
};

echo $APPLY ? "=== RENUMBERING ===\n" : "=== PREVIEW: nothing is changed. Add --apply ===\n";
$sim = $active; $problems = []; $plan = [];
foreach ($steps as [$old, $new]) {
    $o = null; foreach ($sim as $k => $r) if ($k === $old || (ctype_digit((string)$k) && ctype_digit($old) && (int)$k === (int)$old)) { $o = (string)$k; break; }
    if ($o === null) { $problems[] = "No car #$old on the entry list"; continue; }
    foreach ($sim as $k => $r) if ($k === $new || (ctype_digit((string)$k) && ctype_digit($new) && (int)$k === (int)$new)) { $problems[] = "#$new is still used by {$r['driver_name']} at that step"; continue 2; }
    $r = $sim[$o]; unset($sim[$o]); $sim[$new] = $r;
    $counts = [];
    foreach ($TABLES as $t => $w) { $q = $pdo->prepare("SELECT COUNT(*) FROM $t WHERE $w AND car_number = ?"); $q->execute([$o]); if ($c = (int)$q->fetchColumn()) $counts[] = "$c $t"; }
    printf("  #%-4s -> #%-4s %-24s %s\n", $o, $new, $r['driver_name'], $counts ? 'moves: ' . implode(', ', $counts) : '(no times yet)');
    $plan[] = [$r['id'], $o, $new];
}
if ($problems) { echo "\nNOT CHANGED:\n  - " . implode("\n  - ", $problems) . "\n"; exit(1); }
if (!$APPLY) { echo "\nNothing changed. Run again with --apply.\n"; exit; }

$backup = ['cars' => array_values($active), 'rows' => []];
foreach ($plan as [, $o]) foreach ($TABLES as $t => $w) { $q = $pdo->prepare("SELECT * FROM $t WHERE $w AND car_number = ?"); $q->execute([$o]); $backup['rows'][$t][$o] = $q->fetchAll(); }
$file = '/root/rallyhub_renumber_backup_' . date('Ymd_His') . '.json';
if (@file_put_contents($file, json_encode($backup, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) === false) { fwrite(STDERR, "Could not write backup; nothing changed.\n"); exit(1); }

$pdo->beginTransaction();
try {
    foreach ($plan as [$id, $o, $new]) {
        // an inactive row holding the new number is renamed out of the way
        $pdo->prepare("UPDATE cars SET car_number = CONCAT('old', id) WHERE status <> 'active' AND car_number = ?")->execute([$new]);
        $pdo->prepare("UPDATE cars SET car_number = ? WHERE id = ?")->execute([$new, $id]);
        foreach ($TABLES as $t => $w) $pdo->prepare("UPDATE $t SET car_number = ? WHERE $w AND car_number = ?")->execute([$new, $o]);
    }
    $pdo->commit();
} catch (Throwable $ex) { $pdo->rollBack(); fwrite(STDERR, "Error, nothing changed: " . $ex->getMessage() . "\n"); exit(1); }
echo "\nDone. Backup: $file\nMarshal apps show the new numbers on their next refresh.\n";
