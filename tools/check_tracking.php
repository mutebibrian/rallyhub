<?php
/**
 * Checks that every crew on the entry list can be tracked and timed: for each car on the
 * entry list (cars, status active) it lists its tracker records (devices) and says what is wrong.
 * Read only: it changes nothing.
 *
 * Usage (on the server, from /var/www/html):
 *   php tools/check_tracking.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../rh_db.php';
$pdo = rh_new_pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

$cars = $pdo->query("SELECT car_number, driver_name, class_category, status FROM cars")->fetchAll();
$entry = []; foreach ($cars as $c) if ($c['status'] === 'active') $entry[trim((string)$c['car_number'])] = $c;
$devs = $pdo->query("SELECT d.id, d.imei, d.car_number, d.driver_name, d.status,
                            (SELECT MAX(g.`timestamp`) FROM gps_data g WHERE g.device_id = d.id) AS last_gps
                     FROM devices d ORDER BY CAST(d.car_number AS UNSIGNED), d.car_number, d.id")->fetchAll();
foreach ($devs as &$d) if (is_numeric($d['last_gps'])) $d['last_gps'] = date('Y-m-d H:i', (int)$d['last_gps']); unset($d);
$byCar = []; foreach ($devs as $d) $byCar[trim((string)$d['car_number'])][] = $d;
$kind = fn($d) => strpos((string)$d['imei'], 'NOTRACKER-') === 0 ? 'no tracker (timing only)' : (preg_match('/^0{6,}/', (string)$d['imei']) ? 'made-up IMEI' : 'tracker');

echo "Entry list (cars, active): " . count($entry) . " crews\n";
echo "Tracker records (devices): " . count($devs) . " in total, " . count(array_filter($devs, fn($d) => $d['status'] === 'active')) . " active\n\n";

$problems = 0; $ok = 0;
uksort($entry, fn($a, $b) => (int)$a <=> (int)$b ?: strcmp($a, $b));
foreach ($entry as $car => $c) {
    $rows = $byCar[$car] ?? [];
    // same number written differently (03 / 3)
    if (!$rows && ctype_digit($car)) foreach ($byCar as $k => $r) if ($k !== $car && ctype_digit((string)$k) && ltrim((string)$k, '0') === ltrim($car, '0')) { $rows = $r; $alt = $k; }
    $act = array_values(array_filter($rows, fn($d) => $d['status'] === 'active'));
    $msg = '';
    if (!$rows) $msg = 'NO tracker record at all';
    elseif (isset($alt)) $msg = "tracker record has car number \"$alt\", entry list has \"$car\"";
    elseif (!$act) $msg = 'tracker record exists but is INACTIVE';
    elseif (count($act) > 1) $msg = count($act) . ' active records (counted twice on some screens)';
    unset($alt);
    if ($msg) $problems++; else $ok++;
    printf("%s #%-4s %-28s %-4s %s\n", $msg ? '!!' : 'ok', $car, mb_strimwidth((string)$c['driver_name'], 0, 28), $c['class_category'],
        $msg ?: $kind($act[0]) . ($act[0]['last_gps'] ? ', last GPS ' . $act[0]['last_gps'] : ''));
    if ($msg) foreach ($rows as $d) printf("      device id %-5s IMEI %-22s %-8s %s\n", $d['id'], $d['imei'], $d['status'], $kind($d) . ($d['last_gps'] ? ', last GPS ' . $d['last_gps'] : ''));
}
echo "\n$ok crews OK, $problems with a problem.\n";

// active tracker records that are not on the entry list (counted by screens that show all devices)
$extra = array_filter($devs, fn($d) => $d['status'] === 'active' && !isset($entry[trim((string)$d['car_number'])]));
if ($extra) {
    echo "\nActive tracker records NOT on the entry list:\n";
    foreach ($extra as $d) printf("   #%-4s %-28s IMEI %-22s %s\n", $d['car_number'], mb_strimwidth((string)$d['driver_name'], 0, 28), $d['imei'], $kind($d));
}
// cars on the entry list twice
$dupe = array_count_values(array_map(fn($c) => trim((string)$c['car_number']), array_filter($cars, fn($c) => $c['status'] === 'active')));
foreach ($dupe as $n => $k) if ($k > 1) echo "\nCar #$n is on the entry list $k times.\n";
echo "\nTo fix missing or inactive cars: php tools/setup_jinja_rally.php (preview), then --apply.\n";
