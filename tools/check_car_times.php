<?php
/**
 * Read-only: shows every time saved for some cars on an event, from each source,
 * so you can see why a car is missing from the results. Changes nothing.
 *   php tools/check_car_times.php --event=15 --cars=16,33,35,36,38,40
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../rh_db.php';
$pdo = rh_new_pdo([PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$o = getopt('', ['event:', 'cars:']);
$ev = (int)($o['event'] ?? 0);
$cars = array_values(array_filter(array_map('trim', explode(',', (string)($o['cars'] ?? ''))), 'strlen'));
if (!$ev || !$cars) { fwrite(STDERR, "Use: --event=15 --cars=16,33\n"); exit(1); }
$secs = $pdo->prepare("SELECT id, section_code, section_name, COALESCE(status,'') AS status FROM rally_sections WHERE event_id = ? ORDER BY id"); $secs->execute([$ev]);
$code = [];
echo "== Stages of event $ev (the results use only the ones not cancelled)\n";
foreach ($secs->fetchAll() as $r) {
    $code[$r['id']] = $r['section_code'] . '/' . $r['id'] . ($r['status'] === 'cancelled' ? '(X)' : '');
    $l = $pdo->prepare("SELECT id FROM rhl_sections WHERE rally_section_id = ?"); $l->execute([$r['id']]);
    printf("  stage %-5s %-6s %-30s %-10s marshal-app stage(s): %s\n", $r['id'], $r['section_code'], mb_substr((string)$r['section_name'], 0, 30), $r['status'] ?: 'active', implode(', ', $l->fetchAll(PDO::FETCH_COLUMN)) ?: '-');
}
echo "\n";
$rx = '^0*(' . implode('|', array_map(fn($c) => preg_quote(ltrim($c, '0') ?: '0'), $cars)) . ')$';
$t = fn($s) => $s === null ? '-' : sprintf('%d:%06.3f', floor($s / 60), fmod((float)$s, 60));
$q = function ($sql, $a) use ($pdo) { try { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchAll(); } catch (Throwable $e) { echo "  (not readable: " . $e->getMessage() . ")\n"; return []; } };

echo "== Cars on the start list\n";
foreach ($q("SELECT car_number, driver_name, status FROM cars WHERE car_number REGEXP ? ORDER BY CAST(car_number AS UNSIGNED), status", [$rx]) as $r)
    printf("  #%-4s %-28s %s\n", $r['car_number'], $r['driver_name'], $r['status']);

echo "\n== Tracker (GPS) stage times  [these come FIRST in the results]\n";
$rows = $q("SELECT st.section_id, d.car_number, st.status, st.total_seconds AS time_seconds, d.status AS dev_status
            FROM section_times st JOIN devices d ON d.id = st.device_id
            WHERE st.event_id = ? AND d.car_number REGEXP ? ORDER BY st.section_id, CAST(d.car_number AS UNSIGNED)", [$ev, $rx]);
foreach ($rows as $r) printf("  %-6s #%-4s %-10s %-12s tracker %s\n", $code[$r['section_id']] ?? $r['section_id'], $r['car_number'], $r['status'], $t($r['time_seconds']), $r['dev_status']);
if (!$rows) echo "  none\n";

echo "\n== Results Entry page times  [second]\n";
$rows = $q("SELECT r.section_id, d.car_number, r.status, r.time_seconds FROM results_manual r JOIN devices d ON d.id = r.device_id
            WHERE r.event_id = ? AND d.car_number REGEXP ? ORDER BY r.section_id", [$ev, $rx]);
foreach ($rows as $r) printf("  %-6s #%-4s %-10s %s\n", $code[$r['section_id']] ?? $r['section_id'], $r['car_number'], $r['status'], $t($r['time_seconds']));
if (!$rows) echo "  none\n";

echo "\n== Marshal app / Stage Times page / paper  [fills the gaps]\n";
$rows = $q("SELECT rs.id AS sid, f.section_id AS rhl, f.car_number, s.start_time, f.ff_time, f.elapsed_seconds, f.is_dnf, f.status
            FROM rhl_ff_times f JOIN rhl_sections rhs ON rhs.id = f.section_id JOIN rally_sections rs ON rs.id = rhs.rally_section_id AND rs.event_id = ?
            LEFT JOIN rhl_start_times s ON s.section_id = f.section_id AND s.car_number = f.car_number
            WHERE f.car_number REGEXP ? ORDER BY rs.id, CAST(f.car_number AS UNSIGNED)", [$ev, $rx]);
foreach ($rows as $r) printf("  %-12s app %-4s #%-4s start %-12s finish %-12s time %-10s %s%s\n", $code[$r['sid']] ?? $r['sid'], $r['rhl'], $r['car_number'],
    $r['start_time'] ? substr($r['start_time'], 11) : '-', $r['ff_time'] ? substr($r['ff_time'], 11) : '-', $t($r['elapsed_seconds']),
    $r['is_dnf'] ? 'DNF ' : '', $r['status'] === null ? 'NO STATUS' : ($r['status'] === 'cancelled' ? 'CANCELLED' : ''));
if (!$rows) echo "  none\n";
$rows = $q("SELECT rs.id AS sid, s.car_number, s.start_time FROM rhl_start_times s JOIN rhl_sections rhs ON rhs.id = s.section_id
            JOIN rally_sections rs ON rs.id = rhs.rally_section_id AND rs.event_id = ?
            LEFT JOIN rhl_ff_times f ON f.section_id = s.section_id AND f.car_number = s.car_number
            WHERE s.car_number REGEXP ? AND f.id IS NULL", [$ev, $rx]);
foreach ($rows as $r) printf("  %-6s #%-4s start %s, no finish\n", $code[$r['sid']] ?? $r['sid'], $r['car_number'], substr($r['start_time'], 11));
