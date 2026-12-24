<?php
/**
 * Loads the FMU Boxing Day Champions Sprint entry list (as received 24 Dec 2026) into the cars table.
 * Every car now on the entry list is taken off first (backup kept), then these crews are put on,
 * numbered 1–22 in the order of the list. A car number that already exists is reused (its old
 * WhatsApp number and photo are cleared, its tracker link is kept); otherwise a new car is added.
 *
 *   php tools/load_entry_list.php            preview: shows the list, changes nothing
 *   php tools/load_entry_list.php --apply    backs up, then loads
 *   Undo: php tools/clear_entry_list.php --apply, then
 *         php tools/clear_entry_list.php --restore=<the backup file this tool printed>
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../rh_db.php';
$pdo = rh_new_pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$APPLY = in_array('--apply', $argv, true);

// number => [driver, co-driver ('' = to be named), make, model, team, note]
$ENTRIES = [
    1  => ['Karenzi Dennis Bahizi', 'Sserunkuma Ivan', 'Subaru', 'Impreza GC8', '', ''],
    2  => ['Kawuki Humphrey', '', 'Subaru', 'Impreza N11', '', ''],
    3  => ['Peter Kalule', 'Shaina Kobusingye', 'Subaru', 'Impreza XV', '', ''],
    4  => ['Mubiru Sande', 'Bbira Akram', 'Toyota', 'FX', '', ''],
    5  => ['Umar Daudi', 'Bunya Steven', 'Mitsubishi', 'Evo X', '', ''],
    6  => ['Edward Mukiibi', 'Banur Nangalama', 'Toyota', 'Vitz', '', ''],
    7  => ['Semambo Julius', 'Nagawa Diana', 'Toyota', 'Corolla Sprinter', '', 'Known as Mukalo'],
    8  => ['Lubega Sulaiman Mansour', 'Kavuma Kenneth', 'Toyota', 'Corolla', '', ''],
    9  => ['Duncan Katumba', 'Mwambazi Lawrence', 'Subaru', 'Impreza', '', ''],
    10 => ['Faizal Kayiira', 'Kateregga Hassan', 'Subaru', 'Impreza GC8', '', ''],
    11 => ['Musoke Andrew', 'Richard Sengendo', 'Mitsubishi', 'Evo 6', '', ''],
    12 => ['Gilbert Balondemu', 'Nabira Doreen', 'Toyota', 'FX', '', ''],
    13 => ['Katabalwa Robert', 'Raymond Muganga', 'Toyota', 'FX', '', ''],
    14 => ['Nasser Mutebi', 'Mulwanyi Waiswa Collins', 'Mitsubishi', 'Evo 9', '', ''],
    15 => ['Denis Tibenda', 'Lumu Isaac', 'Subaru', 'Impreza N8', '', ''],
    16 => ['Ssesanga Nasib', 'Emmanuel Mugulusi', 'Toyota', 'Celica Pickup', '', 'Known as Pro'],
    17 => ['Edison Mungyereza', 'Kabangala Kaliisa', 'Subaru', 'Impreza GVB', '', ''],
    18 => ['Umar Mukiibi', '', 'Mitsubishi', 'Evo 4', '', ''],
    19 => ['Ponsiano Lwakataka', 'Paul Musaazi', 'Volkswagen', 'Polo', '', ''],
    20 => ['Duncan Mubiru Kikankane', 'Lwanga Hamuza', 'Ford', 'Fiesta Proto', '', ''],
    21 => ['Serunjogi Ronald', '', 'Subaru', 'Impreza N10', 'SR Properties', ''],
    22 => ['Ssemudu John', '', 'Subaru', 'Impreza N8', '', ''],
];

echo $APPLY ? "=== LOADING THE ENTRY LIST ===\n" : "=== PREVIEW: nothing is changed. Add --apply ===\n";
foreach ($ENTRIES as $n => $e)
    printf("  #%-3d %-26s %-24s %s %s%s\n", $n, $e[0], $e[1] ?: '(co-driver to be named)', $e[2], $e[3], $e[4] ? "  [{$e[4]}]" : '');
echo count($ENTRIES) . " crews.\n";
$now = $pdo->query("SELECT COUNT(*) FROM cars WHERE status='active'")->fetchColumn();
echo "Cars on the entry list now: $now (they are taken off first).\n";
if (!$APPLY) { echo "Nothing changed. Run again with --apply.\n"; exit; }

$old = $pdo->query("SELECT * FROM cars WHERE status='active'")->fetchAll();
$file = '/root/rallyhub_entry_backup_' . date('Ymd_His') . '.json';
if (@file_put_contents($file, json_encode($old, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) === false) { fwrite(STDERR, "Could not write backup $file; nothing changed.\n"); exit(1); }

$cols = $pdo->query("SHOW COLUMNS FROM cars")->fetchAll(PDO::FETCH_COLUMN);
$has = fn($c) => in_array($c, $cols, true);
$clear = [];   // personal fields of whoever had the number before
foreach (['whatsapp' => 'NULL', 'wa_optout' => '0', 'car_image' => 'NULL', 'co_driver_nationality' => 'NULL', 'engine_cc' => 'NULL', 'seeding_number' => 'NULL', 'nationality' => "'UGA'", 'class_category' => "''"] as $c => $v)
    if ($has($c)) $clear[] = "$c=$v";
$find = $pdo->prepare("SELECT id FROM cars WHERE car_number REGEXP '^[0-9]+$' AND CAST(car_number AS UNSIGNED)=? ORDER BY (car_number=?) DESC, id LIMIT 1");
$upd = $pdo->prepare("UPDATE cars SET car_number=?, driver_name=?, co_driver_name=?, car_make=?, car_model=?, team_name=?, notes=?, status='active'"
    . ($has('updated_at') ? ', updated_at=NOW()' : '') . ($clear ? ', ' . implode(', ', $clear) : '') . " WHERE id=?");
$ins = $pdo->prepare("INSERT INTO cars (car_number, driver_name, co_driver_name, car_make, car_model, team_name, notes, status"
    . ($has('nationality') ? ', nationality' : '') . ") VALUES (?,?,?,?,?,?,?,'active'" . ($has('nationality') ? ",'UGA'" : '') . ")");

$pdo->beginTransaction();
$pdo->exec("UPDATE cars SET status='inactive' WHERE status='active'");
$added = $reused = 0;
foreach ($ENTRIES as $n => $e) {
    $v = [(string)$n, $e[0], $e[1] ?: null, $e[2], $e[3], $e[4] ?: null, $e[5] ?: null];
    $find->execute([$n, (string)$n]);
    if ($id = $find->fetchColumn()) { $upd->execute(array_merge($v, [$id])); $reused++; }
    else { $ins->execute($v); $added++; }
}
$pdo->commit();
echo "Done: " . count($ENTRIES) . " crews on the entry list ($added new, $reused reusing an existing car number).\n";
echo "Previous entry list backed up: $file\n";
