<?php
/**
 * Changes the crew details of a car already on the start list (its times stay as they are).
 *   php tools/set_crew.php --number=7 --driver="JB Musoke"              preview
 *   php tools/set_crew.php --number=7 --driver="JB Musoke" --apply      change
 * Optional: --co="Co-driver"  --make=Subaru  --model="Impreza N8"  --class="..."  --team="..."
 *           --drivetrain=4WD|2WD|CRC  --division="Div 1"  --no-class  --no-division
 * Give only what changes; anything not given stays as it is. --no-co clears the co-driver,
 * --no-team clears the team (also on the car's tracker, where results can pick it up).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../rh_db.php';
$pdo = rh_new_pdo([PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$o = getopt('', ['number:', 'driver:', 'co:', 'make:', 'model:', 'class:', 'team:', 'drivetrain:', 'division:', 'no-co', 'no-team', 'no-class', 'no-division', 'apply']);
if (isset($o['no-class'])) $o['class'] = '';
if (isset($o['no-division'])) $o['division'] = '';
if (isset($o['drivetrain'])) { $o['drivetrain'] = strtoupper(trim((string)$o['drivetrain'])); if (!in_array($o['drivetrain'], ['4WD', '2WD', 'CRC'], true)) { fwrite(STDERR, "--drivetrain must be 4WD, 2WD or CRC\n"); exit(1); } }
if (isset($o['no-co'])) $o['co'] = '';
if (isset($o['no-team'])) $o['team'] = '';
$num = trim((string)($o['number'] ?? '')); $APPLY = isset($o['apply']);
$map = ['driver' => 'driver_name', 'co' => 'co_driver_name', 'make' => 'car_make', 'model' => 'car_model', 'class' => 'class_category', 'team' => 'team_name', 'drivetrain' => 'drivetrain', 'division' => 'division'];
$colInfo = $pdo->query("SHOW COLUMNS FROM cars")->fetchAll();
$cols = array_column($colInfo, 'Field');
$notNull = []; foreach ($colInfo as $ci) $notNull[$ci['Field']] = strtoupper((string)$ci['Null']) === 'NO';
$set = [];
foreach ($map as $k => $c) if (array_key_exists($k, $o) && in_array($c, $cols, true)) { $v = trim((string)$o[$k]); $set[$c] = $v === '' ? ($notNull[$c] ?? false ? '' : null) : $v; }
if ($num === '' || !$set) { fwrite(STDERR, "Give --number and at least one of --driver --co --make --model --class --team --drivetrain --division\n"); exit(1); }
if (array_key_exists('driver_name', $set) && $set['driver_name'] === null) { fwrite(STDERR, "The driver name cannot be empty.\n"); exit(1); }
$q = $pdo->prepare("SELECT * FROM cars WHERE status='active' AND (car_number = ? OR (car_number REGEXP '^[0-9]+$' AND ? REGEXP '^[0-9]+$' AND CAST(car_number AS UNSIGNED) = CAST(? AS UNSIGNED)))");
$q->execute([$num, $num, $num]); $car = $q->fetch();
if (!$car) { fwrite(STDERR, "No car #$num on the start list. Add it with tools/add_crew.php\n"); exit(1); }
echo $APPLY ? "=== CHANGING ===\n" : "=== PREVIEW: nothing is changed. Add --apply ===\n";
echo "  Car #{$car['car_number']}\n"; $changed = false;
foreach ($set as $c => $v) { $old = $car[$c]; if ((string)$old === (string)$v) continue; $changed = true; printf("    %-15s %s -> %s\n", $c, $old ?? '-', $v ?? '-'); }
$devTeam = [];
if (array_key_exists('team', $o)) {
    try {
        $d = $pdo->prepare("SELECT id, team_name FROM devices WHERE car_number = ? AND COALESCE(team_name,'') <> ?");
        $d->execute([$car['car_number'], (string)($set['team_name'] ?? '')]);
        foreach ($d->fetchAll() as $r) { $devTeam[] = (int)$r['id']; $changed = true; printf("    %-15s %s -> %s\n", 'tracker team', $r['team_name'] ?: '-', $set['team_name'] ?? '-'); }
    } catch (Throwable $e) { }
}
if (!$changed) { echo "  Already like that. Nothing to do.\n"; exit; }
if (!$APPLY) { echo "Nothing changed. Run again with --apply.\n"; exit; }
$pdo->prepare("UPDATE cars SET " . implode(', ', array_map(fn($c) => "$c = ?", array_keys($set))) . " WHERE id = ?")->execute([...array_values($set), $car['id']]);
foreach ($devTeam as $id) $pdo->prepare("UPDATE devices SET team_name = ? WHERE id = ?")->execute([$set['team_name'] ?? null, $id]);
echo "Done. Results and marshal apps show it on their next refresh.\n";
