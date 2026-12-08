<?php
/**
 * Driver PINs (driver login in the marshal app: car number + PIN) to match the official entry list:
 *   - every crew on the entry list without a PIN gets a new 4-digit PIN
 *   - crews that already have a PIN keep it (names and class are updated from the entry list)
 *   - PINs of cars that are not on the entry list are switched off (kept, can be switched on again)
 *
 * Usage (on the server, from /var/www/html):
 *   php tools/sync_driver_pins.php              # shows what it would change, changes nothing
 *   php tools/sync_driver_pins.php --apply      # makes the changes and prints the new PINs
 *   php tools/sync_driver_pins.php --list       # prints every crew's PIN (to hand out), changes nothing
 *   php tools/sync_driver_pins.php --list --csv > /root/driver_pins.csv
 *   php tools/sync_driver_pins.php --new-weak --apply   # also replaces guessable PINs (same as the car number,
 *                                                       # or shorter than 4 digits) with new random 4-digit PINs
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../rh_db.php';
$opt = getopt('', ['apply', 'list', 'csv', 'new-weak']);
$APPLY = isset($opt['apply']);
$WEAK = isset($opt['new-weak']);
/** A PIN anyone could guess: the car number itself (03 / 3), or fewer than 4 digits. */
function weak_pin(string $pin, string $car): bool { return strlen($pin) < 4 || ltrim($pin, '0') === ltrim($car, '0'); }
$pdo = rh_new_pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$pdo->exec("CREATE TABLE IF NOT EXISTS rhl_driver_pins (id INT AUTO_INCREMENT PRIMARY KEY, car_number VARCHAR(10) NOT NULL UNIQUE,
    driver_name VARCHAR(100) NOT NULL, co_driver_name VARCHAR(100) DEFAULT '', car_class VARCHAR(50) DEFAULT '', pin VARCHAR(10) NOT NULL,
    is_active TINYINT(1) DEFAULT 1, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");

$entry = $pdo->query("SELECT car_number, driver_name, co_driver_name, class_category, seeding_number FROM cars WHERE status = 'active'
                      ORDER BY COALESCE(NULLIF(seeding_number, 0), 9999), car_number + 0, car_number")->fetchAll();
$pins = []; foreach ($pdo->query("SELECT * FROM rhl_driver_pins") as $p) $pins[trim((string)$p['car_number'])] = $p;
$listed = array_map(fn($c) => trim((string)$c['car_number']), $entry);

if (isset($opt['list'])) {
    if (isset($opt['csv'])) { $f = fopen('php://stdout', 'w'); fputcsv($f, ['Car', 'Driver', 'Co-driver', 'Class', 'PIN']); }
    else echo "Driver PINs (entry list, start order)\n";
    foreach ($entry as $c) {
        $p = $pins[trim((string)$c['car_number'])] ?? null; $pin = $p && $p['is_active'] ? $p['pin'] : '(none — run --apply)';
        if ($p && $p['is_active'] && weak_pin((string)$p['pin'], trim((string)$c['car_number'])) && !isset($opt['csv'])) $pin .= '   <- guessable, replace with --new-weak --apply';
        if (isset($opt['csv'])) fputcsv($f, [$c['car_number'], $c['driver_name'], $c['co_driver_name'], $c['class_category'], $pin]);
        else printf("  #%-4s %-28s %-4s PIN %s\n", $c['car_number'], mb_strimwidth((string)$c['driver_name'], 0, 28), $c['class_category'], $pin);
    }
    exit(0);
}

echo $APPLY ? "=== CHANGING ===\n" : "=== DRY RUN: nothing is changed. Add --apply to make the changes ===\n";
$used = array_flip(array_map(fn($p) => (string)$p['pin'], $pins));
$new = []; $upd = 0; $off = 0;
foreach ($entry as $c) {
    $car = trim((string)$c['car_number']); $p = $pins[$car] ?? null;
    $f = [trim((string)$c['driver_name']), trim((string)$c['co_driver_name']), trim((string)$c['class_category'])];
    if ($p && $WEAK && weak_pin((string)$p['pin'], $car)) {
        do { $pin = (string)random_int(1000, 9999); } while (isset($used[$pin]));
        $used[$pin] = 1; $new[] = [$car, $f[0], $pin];
        echo "* #$car {$f[0]}: guessable PIN {$p['pin']} replaced" . ($APPLY ? " by $pin" : '') . "\n";
        if ($APPLY) $pdo->prepare("UPDATE rhl_driver_pins SET driver_name = ?, co_driver_name = ?, car_class = ?, pin = ?, is_active = 1 WHERE id = ?")->execute([...$f, $pin, $p['id']]);
        continue;
    }
    if ($p) {
        $same = $p['is_active'] && $p['driver_name'] === $f[0] && (string)$p['co_driver_name'] === $f[1] && (string)$p['car_class'] === $f[2];
        if (!$same) {
            $upd++; echo "~ #$car {$f[0]}: keeps PIN, " . ($p['is_active'] ? 'name/class updated' : 'switched on again') . "\n";
            if ($APPLY) $pdo->prepare("UPDATE rhl_driver_pins SET driver_name = ?, co_driver_name = ?, car_class = ?, is_active = 1 WHERE id = ?")->execute([...$f, $p['id']]);
        }
        continue;
    }
    do { $pin = (string)random_int(1000, 9999); } while (isset($used[$pin]));   // different from every other crew's PIN
    $used[$pin] = 1;
    $new[] = [$car, $f[0], $pin];
    echo "+ #$car {$f[0]}: new PIN" . ($APPLY ? " $pin" : '') . "\n";
    if ($APPLY) $pdo->prepare("INSERT INTO rhl_driver_pins (car_number, driver_name, co_driver_name, car_class, pin, is_active) VALUES (?, ?, ?, ?, ?, 1)")->execute([$car, ...$f, $pin]);
}
foreach ($pins as $car => $p) {
    if ($p['is_active'] && !in_array((string)$car, $listed, true)) {
        $off++; echo "- #$car {$p['driver_name']}: not on the entry list, PIN switched off\n";
        if ($APPLY) $pdo->prepare("UPDATE rhl_driver_pins SET is_active = 0 WHERE id = ?")->execute([$p['id']]);
    }
}
echo "\n" . count($new) . " new PINs, $upd updated, $off switched off, " . (count($entry) - count($new) - $upd) . " unchanged.\n";
echo $APPLY ? "Done. Print every crew's PIN with: php tools/sync_driver_pins.php --list\n" : "Run again with --apply to make these changes.\n";
