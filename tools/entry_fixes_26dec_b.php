<?php
/**
 * Entry list corrections, 26 Dec 2026 (second set). Changes names and cars only; no times are touched.
 *  - Lubega Ibrahim and Wantendwa Samuel drive a Toyota FX.
 *  - Wollule Ismael is Lule Ismail; he drives a VW Proto.
 *  - Kateete Ahmed and Kateete Shadia: Subaru Impreza. Kevin Lubambula: Subaru Impreza GC8.
 *    Isaac Mutyaba: Mitsubishi Evo 6.
 *  - Car No. 4: driver Ponsiano Lwakataka, co-driver S Mugisha.
 *  Safe to run again: it only sets these names and cars.
 *
 *   php tools/entry_fixes_26dec_b.php            preview, nothing changed
 *   php tools/entry_fixes_26dec_b.php --apply    change
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../rh_db.php';
$pdo = rh_new_pdo([PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$APPLY = in_array('--apply', $argv, true);
$find = $pdo->prepare("SELECT * FROM cars WHERE status='active' AND LOWER(TRIM(driver_name)) = LOWER(?)");
$get = function (array $names) use ($find) { foreach ($names as $n) { $find->execute([$n]); if ($r = $find->fetch()) return $r; } return null; };

// [names to look for] => [column => new value]
$FIXES = [
    [['Lubega Ibrahim'],                  ['car_make' => 'Toyota', 'car_model' => 'FX']],
    [['Wantendwa Samuel'],                ['car_make' => 'Toyota', 'car_model' => 'FX']],
    [['Wollule Ismael', 'Lule Ismail'],   ['driver_name' => 'Lule Ismail', 'car_make' => 'Volkswagen', 'car_model' => 'Polo Proto']],
    [['Kateete Ahmed'],                   ['car_make' => 'Subaru', 'car_model' => 'Impreza']],
    [['Kateete Shadia'],                  ['car_make' => 'Subaru', 'car_model' => 'Impreza']],
    [['Kevin Lubambula'],                 ['car_make' => 'Subaru', 'car_model' => 'Impreza GC8']],
    [['Isaac Mutyaba'],                   ['car_make' => 'Mitsubishi', 'car_model' => 'Evo 6']],
    // Car No. 4: Ponsiano Lwakataka is the driver, S Mugisha the co-driver (undoes the earlier swap)
    [['S Mugisha', 'Ponsiano Lwakataka'], ['driver_name' => 'Ponsiano Lwakataka', 'co_driver_name' => 'S Mugisha', 'team_name' => null]],
];
echo $APPLY ? "=== APPLYING ===\n" : "=== PREVIEW: nothing is changed. Add --apply ===\n";
$missing = 0;
foreach ($FIXES as [$names, $set]) {
    $r = $get($names);
    if (!$r) { echo "  NOT FOUND on the entry list: {$names[0]}\n"; $missing++; continue; }
    $from = []; $to = [];
    foreach ($set as $c => $v) { $from[] = ($r[$c] ?? '') ?: '-'; $to[] = $v; }
    printf("  #%-4s %-20s %s  ->  %s\n", $r['car_number'], $r['driver_name'], implode(' ', $from), implode(' ', $to));
    if ($APPLY) {
        $cols = implode(', ', array_map(fn($c) => "$c = ?", array_keys($set)));
        $pdo->prepare("UPDATE cars SET $cols WHERE id = ?")->execute(array_merge(array_values($set), [$r['id']]));
    }
}
echo $APPLY ? "Done. Marshal apps show the changes on their next refresh.\n" : "Nothing changed. Run again with --apply.\n";
exit($missing ? 1 : 0);
