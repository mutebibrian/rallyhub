<?php
/**
 * Read-only: runs the results page's own loading for an event and says, for each car given,
 * whether its stage time reaches the results and, if not, where it is lost. Changes nothing.
 *   php tools/why_not_in_results.php --event=15 --cars=16,33,35,36,38,40,31
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(__DIR__ . '/..');
require_once 'rh_db.php'; require_once 'results_lib.php';
$pdo = rh_new_pdo([PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$o = getopt('', ['event:', 'cars:']);
$ev = (int)($o['event'] ?? 0);
$cars = array_values(array_filter(array_map('trim', explode(',', (string)($o['cars'] ?? ''))), 'strlen'));
if (!$ev || !$cars) { fwrite(STDERR, "Use: --event=15 --cars=16,33\n"); exit(1); }
[$sections, $devices, $results] = rh_results_load($pdo, $ev);
echo "Stages the results use: ";
foreach ($sections as $s) echo $s['section_code'], '/', $s['id'], ' ';
echo "\n\n";
$in = implode(',', array_map('intval', array_column($sections, 'id'))) ?: '0';
foreach ($cars as $car) {
    echo "== Car $car\n";
    $d = $pdo->prepare("SELECT id, car_number, status, imei FROM devices WHERE car_number = ? OR car_number REGEXP ?");
    try { $d->execute([$car, '^0*' . (int)$car . '$']); $dv = $d->fetchAll(); } catch (Throwable $e) { $d = $pdo->prepare("SELECT id, car_number, status FROM devices WHERE car_number = ?"); $d->execute([$car]); $dv = $d->fetchAll(); }
    echo "  trackers with this number: " . ($dv ? implode('; ', array_map(fn($x) => "id {$x['id']} '{$x['car_number']}' {$x['status']}", $dv)) : 'none') . "\n";
    foreach ($sections as $s) {
        $sid = (int)$s['id'];
        $raw = $pdo->prepare("SELECT f.id, f.section_id, f.car_number, HEX(f.car_number) AS hx, f.status, f.is_dnf, f.elapsed_seconds, f.ff_time
                              FROM rhl_ff_times f JOIN rhl_sections rhs ON rhs.id = f.section_id
                              WHERE rhs.rally_section_id = ? AND TRIM(f.car_number) REGEXP ?");
        $raw->execute([$sid, '^0*' . (int)$car . '$']); $rr = $raw->fetchAll();
        $got = [];
        foreach ($results[$sid] ?? [] as $k => $r) if (ltrim(trim((string)($r['car_number'] ?? '')), '0') === ltrim($car, '0')) $got[] = "key $k status " . ($r['status'] ?? '?') . ' time ' . ($r['time_seconds'] ?? '-') . ' source ' . ($r['time_source'] ?? 'tracker/manual');
        printf("  %-6s saved: %s\n", $s['section_code'], $rr ? implode('; ', array_map(fn($x) => "row {$x['id']} app-stage {$x['section_id']} car '{$x['car_number']}' (hex {$x['hx']}) status " . var_export($x['status'], true) . " dnf {$x['is_dnf']} elapsed " . var_export($x['elapsed_seconds'], true), $rr)) : 'nothing');
        printf("  %-6s in results: %s\n", '', $got ? implode('; ', $got) : 'NO');
    }
    echo "\n";
}
