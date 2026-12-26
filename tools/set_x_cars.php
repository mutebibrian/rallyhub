<?php
// Marks crews as FIA X Cars (buggies): class "FIA X Cars", make "Buggy" (buggy logo on results), found by driver name.
//   php tools/set_x_cars.php            preview
//   php tools/set_x_cars.php --apply    set
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../rh_db.php';
$pdo = rh_new_pdo([PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$APPLY = in_array('--apply', $argv, true);
// driver => other spellings
// (Moses Lumala drives a Ford Fiesta Proto: not a buggy)
$CREWS = ['Ramathan Mubiru' => ['Ramadhan Mubiru', 'Ramathan Mubiru'], 'Baale Sky' => ['Baale Sky']];
echo $APPLY ? "=== SETTING FIA X CARS ===\n" : "=== PREVIEW: nothing is changed. Add --apply ===\n";
$find = $pdo->prepare("SELECT id, car_number, driver_name, car_make, car_model, class_category FROM cars WHERE status='active' AND LOWER(TRIM(driver_name)) = LOWER(?)");
$set = $pdo->prepare("UPDATE cars SET class_category='FIA X Cars', car_make='Buggy', car_model=IF(COALESCE(car_model,'')='', NULL, car_model) WHERE id=?");
$missing = 0;
foreach ($CREWS as $name => $alts) {
    $row = null;
    foreach ($alts as $a) { $find->execute([$a]); if ($row = $find->fetch()) break; }
    if (!$row) { echo "  NOT FOUND on the entry list: $name (load the contact sheet crews first)\n"; $missing++; continue; }
    printf("  #%-4s %-18s class: %-10s -> FIA X Cars   make: %-10s -> Buggy\n", $row['car_number'], $row['driver_name'], $row['class_category'] ?: '-', $row['car_make'] ?: '-');
    if ($APPLY) $set->execute([$row['id']]);
}
echo $APPLY ? "Done.\n" : "Nothing changed. Run again with --apply.\n";
exit($missing ? 1 : 0);
