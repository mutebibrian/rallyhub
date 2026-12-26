<?php
/**
 * Entry list corrections, 26 Dec 2026 (Boxing Day Sprint):
 *  1. Moses Lumala drives a Ford Fiesta Proto: not a buggy (class cleared, no buggy logo).
 *  2. Duncan Mubiru Kikankane becomes car No. 3, co-driver Hamza Lwanga. Peter Kalule (No. 3 now)
 *     is not racing: taken off the start list. Test times of car numbers 3 and Duncan's old number
 *     on this event are deleted.
 *  3. Car No. 4: driver S Mugisha (co-driver Paul Musaazi); Ponsiano Lwakataka is the team / entrant.
 *
 *   php tools/entry_fixes_26dec.php --event=15            preview, nothing changed
 *   php tools/entry_fixes_26dec.php --event=15 --apply    back up, then change
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../rh_db.php';
$pdo = rh_new_pdo([PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$opt = getopt('', ['event:', 'apply']); $eid = (int)($opt['event'] ?? 0); $APPLY = isset($opt['apply']);
if (!$eid) { fwrite(STDERR, "Give the event: --event=15\n"); exit(1); }

$byName = function (array $names) use ($pdo) {
    $q = $pdo->prepare("SELECT * FROM cars WHERE status='active' AND LOWER(TRIM(driver_name)) = LOWER(?)");
    foreach ($names as $n) { $q->execute([$n]); if ($r = $q->fetch()) return $r; }
    return null;
};
$byNum = function (int $n) use ($pdo) {
    $q = $pdo->prepare("SELECT * FROM cars WHERE status='active' AND car_number REGEXP '^[0-9]+$' AND CAST(car_number AS UNSIGNED) = ?");
    $q->execute([$n]); return $q->fetchAll();
};
$moses   = $byName(['Moses Lumala', 'Musa Lumala']);
$duncan  = $byName(['Duncan Mubiru Kikankane', 'Duncan Mubiru']);
$three   = array_values(array_filter($byNum(3), fn($r) => !$duncan || $r['id'] != $duncan['id']));
$car4    = $byName(['Ponsiano Lwakataka', 'S Mugisha']);

echo $APPLY ? "=== APPLYING ===\n" : "=== PREVIEW: nothing is changed. Add --apply ===\n";
$problems = [];
if ($moses) echo "1. #{$moses['car_number']} {$moses['driver_name']}: " . trim($moses['car_make'] . ' ' . $moses['car_model']) . " / " . ($moses['class_category'] ?: '-') . "  ->  Ford Fiesta Proto, not FIA X Cars\n";
else $problems[] = 'Moses Lumala is not on the entry list';
if ($duncan) {
    echo "2. #{$duncan['car_number']} {$duncan['driver_name']} / " . ($duncan['co_driver_name'] ?: '-') . "  ->  No. 3, co-driver Hamza Lwanga\n";
    foreach ($three as $r) echo "   #{$r['car_number']} {$r['driver_name']}: taken off the start list (not racing)\n";
} else $problems[] = 'Duncan Mubiru is not on the entry list';
if ($car4) echo "3. #{$car4['car_number']} driver {$car4['driver_name']}  ->  driver S Mugisha, co-driver " . ($car4['co_driver_name'] ?: '-') . ", team Ponsiano Lwakataka\n";
else $problems[] = 'Ponsiano Lwakataka (car No. 4) is not on the entry list';

// test times of the car numbers that change hands
$nums = ['3', '03']; if ($duncan) { $nums[] = (string)$duncan['car_number']; }
$nums = array_values(array_unique($nums));
$secs = $pdo->prepare("SELECT s.id FROM rhl_sections s JOIN rally_sections rs ON rs.id = s.rally_section_id WHERE rs.event_id = ?");
$secs->execute([$eid]); $rhl = array_map('intval', $secs->fetchAll(PDO::FETCH_COLUMN));
$del = [];
if ($rhl) {
    $inS = implode(',', $rhl); $inC = implode(',', array_fill(0, count($nums), '?'));
    foreach (['rhl_start_times', 'rhl_ff_times'] as $t) { $q = $pdo->prepare("SELECT * FROM $t WHERE section_id IN ($inS) AND car_number IN ($inC)"); $q->execute($nums); $del[$t] = $q->fetchAll(); }
}
echo "Test times to delete (car numbers " . implode(', ', $nums) . "): " . count($del['rhl_start_times'] ?? []) . " starts, " . count($del['rhl_ff_times'] ?? []) . " finishes\n";

if ($problems) { echo "\nNOT CHANGED:\n  - " . implode("\n  - ", $problems) . "\n"; exit(1); }
if (!$APPLY) { echo "\nNothing changed. Run again with --apply.\n"; exit; }

$file = '/root/rallyhub_entry_fixes_backup_' . date('Ymd_His') . '.json';
if (@file_put_contents($file, json_encode(['moses' => $moses, 'duncan' => $duncan, 'three' => $three, 'car4' => $car4, 'deleted' => $del], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) === false) { fwrite(STDERR, "Could not write backup; nothing changed.\n"); exit(1); }
$pdo->beginTransaction();
try {
    $pdo->prepare("UPDATE cars SET car_make='Ford', car_model='Fiesta Proto', class_category=NULL WHERE id=?")->execute([$moses['id']]);
    foreach ($three as $r) $pdo->prepare("UPDATE cars SET status='inactive', car_number=CONCAT('old', id) WHERE id=?")->execute([$r['id']]);
    $pdo->prepare("UPDATE cars SET car_number='3', co_driver_name='Hamza Lwanga' WHERE id=?")->execute([$duncan['id']]);
    $pdo->prepare("UPDATE cars SET driver_name='S Mugisha', team_name='Ponsiano Lwakataka' WHERE id=?")->execute([$car4['id']]);
    $gone = 0;
    if ($rhl) foreach (['rhl_start_times', 'rhl_ff_times'] as $t) { $q = $pdo->prepare("DELETE FROM $t WHERE section_id IN ($inS) AND car_number IN ($inC)"); $q->execute($nums); $gone += $q->rowCount(); }
    $pdo->commit();
} catch (Throwable $ex) { $pdo->rollBack(); fwrite(STDERR, "Error, nothing changed: " . $ex->getMessage() . "\n"); exit(1); }
echo "\nDone. $gone test time(s) deleted. Backup: $file\nMarshal apps show the changes on their next refresh.\n";
