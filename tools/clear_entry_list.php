<?php
/**
 * Takes every car off the entry list (cars.status 'active' → 'inactive'), e.g. test or
 * last-season crews, so the real entry list can be loaded. Nothing is deleted: the cars
 * stay in the database and can be put back. Trackers (devices) and times are not touched.
 *
 *   php tools/clear_entry_list.php                       preview: lists the cars, changes nothing
 *   php tools/clear_entry_list.php --apply               backs up, then takes them all off
 *   php tools/clear_entry_list.php --restore=/root/rallyhub_entry_backup_YYYYmmdd_HHMMSS.json
 *                                                        puts those cars back on the entry list
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../rh_db.php';
$pdo = rh_new_pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$opt = getopt('', ['apply', 'restore:']);

if (isset($opt['restore'])) {
    $f = $opt['restore'];
    $rows = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
    if (!is_array($rows)) { fwrite(STDERR, "Cannot read backup $f\n"); exit(1); }
    $u = $pdo->prepare("UPDATE cars SET status = 'active' WHERE id = ?");
    foreach ($rows as $r) $u->execute([(int)$r['id']]);
    echo count($rows) . " car(s) put back on the entry list.\n";
    exit;
}

$cars = $pdo->query("SELECT * FROM cars WHERE status = 'active' ORDER BY CAST(car_number AS UNSIGNED), car_number")->fetchAll();
echo isset($opt['apply']) ? "=== TAKING OFF THE ENTRY LIST ===\n" : "=== PREVIEW: nothing is changed. Add --apply ===\n";
foreach ($cars as $c) printf("  #%-4s %-28s %-28s %s\n", $c['car_number'], mb_substr((string)$c['driver_name'], 0, 28), mb_substr((string)($c['co_driver_name'] ?? ''), 0, 28), $c['class_category'] ?? '');
echo count($cars) . " car(s) on the entry list.\n";
if (!isset($opt['apply']) || !$cars) { if (!isset($opt['apply'])) echo "Nothing changed. Run again with --apply.\n"; exit; }

$file = '/root/rallyhub_entry_backup_' . date('Ymd_His') . '.json';
if (@file_put_contents($file, json_encode($cars, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) === false) { fwrite(STDERR, "Could not write backup $file; nothing changed.\n"); exit(1); }
$n = $pdo->exec("UPDATE cars SET status = 'inactive' WHERE status = 'active'");
echo "$n car(s) taken off the entry list. Backup: $file\n";
echo "To put them back: php tools/clear_entry_list.php --restore=$file\n";
