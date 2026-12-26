<?php
/**
 * Adds one crew to the start list.
 *   php tools/add_crew.php --number=29 --driver="Musa Lumala" --make=Buggy --class="FIA X Cars"            preview
 *   php tools/add_crew.php --number=29 --driver="Musa Lumala" --make=Buggy --class="FIA X Cars" --apply    add
 * Optional: --co="Co-driver" --model="Model" --whatsapp=07XXXXXXXX --drivetrain=2WD
 * Make "Buggy" shows the buggy logo; class "FIA X Cars" ranks the crew in the X Cars tab.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../rh_db.php';
$pdo = rh_new_pdo([PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$o = getopt('', ['number:', 'driver:', 'co:', 'make:', 'model:', 'class:', 'whatsapp:', 'drivetrain:', 'apply']);
$num = trim((string)($o['number'] ?? '')); $drv = trim((string)($o['driver'] ?? ''));
if ($num === '' || $drv === '') { fwrite(STDERR, "Give at least --number and --driver\n"); exit(1); }
$APPLY = isset($o['apply']);
$cols = $pdo->query("SHOW COLUMNS FROM cars")->fetchAll(PDO::FETCH_COLUMN);
$wa = preg_replace('/\D+/', '', (string)($o['whatsapp'] ?? '')); if (strlen($wa) === 10 && $wa[0] === '0') $wa = '256' . substr($wa, 1);
$set = ['car_number' => $num, 'driver_name' => $drv, 'co_driver_name' => trim((string)($o['co'] ?? '')) ?: null,
        'car_make' => trim((string)($o['make'] ?? '')) ?: null, 'car_model' => trim((string)($o['model'] ?? '')) ?: null,
        'class_category' => trim((string)($o['class'] ?? '')) ?: null, 'whatsapp' => $wa ?: null,
        'drivetrain' => strtoupper(trim((string)($o['drivetrain'] ?? ''))) ?: null, 'status' => 'active'];
if (in_array('nationality', $cols, true)) $set['nationality'] = 'UGA';
$set = array_filter($set, fn($v, $c) => in_array($c, $cols, true) && $v !== null, ARRAY_FILTER_USE_BOTH);   // unset fields keep the column default

$q = $pdo->prepare("SELECT * FROM cars WHERE status='active' AND (car_number = ? OR (car_number REGEXP '^[0-9]+$' AND ? REGEXP '^[0-9]+$' AND CAST(car_number AS UNSIGNED) = CAST(? AS UNSIGNED)))");
$q->execute([$num, $num, $num]); $holder = $q->fetch();
echo $APPLY ? "=== ADDING ===\n" : "=== PREVIEW: nothing is changed. Add --apply ===\n";
printf("  #%s %s%s  %s  %s\n", $num, $drv, !empty($set['co_driver_name']) ? ' / ' . $set['co_driver_name'] : '', trim(($set['car_make'] ?? '') . ' ' . ($set['car_model'] ?? '')) ?: '-', $set['class_category'] ?? '');
if ($holder) {
    if (strcasecmp(trim($holder['driver_name']), $drv) === 0) { echo "Already on the start list as #{$holder['car_number']}. Nothing to do.\n"; exit; }
    echo "NOT ADDED: No. $num is used by {$holder['driver_name']}.\n"; exit(1);
}
if (!$APPLY) { echo "Nothing changed. Run again with --apply.\n"; exit; }
$pdo->prepare("UPDATE cars SET car_number = CONCAT('old', id) WHERE status <> 'active' AND car_number = ?")->execute([$num]);
$pdo->prepare("INSERT INTO cars (" . implode(',', array_keys($set)) . ") VALUES (" . implode(',', array_fill(0, count($set), '?')) . ")")->execute(array_values($set));
echo "Done. Marshal apps show the crew on their next refresh.\n";
