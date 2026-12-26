<?php
/**
 * Puts cars' start and finish times on exactly the stage the results page reads, then checks
 * the results and says whether each car now shows. Any copies of the car's times on other
 * stages with the same code (duplicates, cancelled copies) are removed. Backup first.
 *   php tools/put_stage_times.php --event=15 --times="16 SS1A 16:02:00 16:04:29.300; 16 SS1B 16:06:00 16:09:22.200"
 *   ... --apply      to change (without it: preview only)
 * Each entry: CAR STAGE START FINISH (clock times on the day of the stage).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(__DIR__ . '/..');
require_once 'rh_db.php'; require_once 'results_lib.php';
$pdo = rh_new_pdo([PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$o = getopt('', ['event:', 'times:', 'apply']); $APPLY = isset($o['apply']);
$ev = (int)($o['event'] ?? 0);
if (!$ev || empty($o['times'])) { fwrite(STDERR, "Use: --event=15 --times=\"CAR STAGE START FINISH; ...\" [--apply]\n"); exit(1); }
function office_marshal(PDO $pdo): int { static $id = null; if ($id !== null) return $id;
    try { $id = (int)($pdo->query("SELECT id FROM rhl_marshal_users ORDER BY (role = 'admin') DESC, id LIMIT 1")->fetchColumn() ?: 0); } catch (Throwable $e) { $id = 0; } return $id; }
// status value for a new finish row: never NULL (the results skip rows whose status is empty)
$col = $pdo->query("SHOW COLUMNS FROM rhl_ff_times LIKE 'status'")->fetch();
$STATUS = null;
if ($col) {
    if (preg_match("/^enum\((.*)\)$/i", $col['Type'], $m)) { $vals = str_getcsv($m[1], ',', "'"); $STATUS = in_array('confirmed', $vals, true) ? 'confirmed' : ($col['Default'] ?: $vals[0]); }
    else $STATUS = $col['Default'] !== null && $col['Default'] !== '' ? $col['Default'] : 'confirmed';
}
$plan = [];
foreach (array_filter(array_map('trim', explode(';', $o['times']))) as $e) {
    if (!preg_match('/^(\d+)\s+(\S+)\s+(\d{1,2}:\d{2}:\d{2}(?:\.\d{1,3})?)\s+(\d{1,2}:\d{2}:\d{2}(?:\.\d{1,3})?)$/', preg_replace('/\s+/', ' ', $e), $m)) { fwrite(STDERR, "Cannot read '$e': use CAR STAGE START FINISH\n"); exit(1); }
    [, $car, $code, $st, $fin] = $m; $car = (string)(int)$car; $code = strtoupper($code);
    $q = $pdo->prepare("SELECT id, section_code FROM rally_sections WHERE event_id = ? AND UPPER(section_code) = ? AND COALESCE(status,'') <> 'cancelled'");
    $q->execute([$ev, $code]); $rs = $q->fetchAll();
    if (count($rs) !== 1) { fwrite(STDERR, "Stage $code: " . count($rs) . " active stage(s) with that code on event $ev; need exactly 1.\n"); exit(1); }
    $rsid = (int)$rs[0]['id'];
    $l = $pdo->prepare("SELECT s.id, (SELECT COUNT(*) FROM rhl_ff_times f WHERE f.section_id = s.id) AS n FROM rhl_sections s WHERE s.rally_section_id = ? ORDER BY n DESC, s.id DESC");
    $l->execute([$rsid]); $target = $l->fetch();
    if (!$target) { fwrite(STDERR, "Stage $code ($rsid) has no marshal-app stage linked.\n"); exit(1); }
    // all marshal-app stages of this event whose stage has the same code (the right one and any copies)
    $same = $pdo->prepare("SELECT s.id FROM rhl_sections s JOIN rally_sections rs ON rs.id = s.rally_section_id WHERE rs.event_id = ? AND UPPER(rs.section_code) = ?");
    $same->execute([$ev, $code]); $sameIds = array_map('intval', $same->fetchAll(PDO::FETCH_COLUMN));
    $sameIds = array_values(array_unique(array_merge($sameIds, [(int)$target['id']])));
    $ph = implode(',', $sameIds); $rx = '^0*' . $car . '$';
    $oldS = $pdo->query("SELECT * FROM rhl_start_times WHERE section_id IN ($ph) AND TRIM(car_number) REGEXP " . $pdo->quote($rx))->fetchAll();
    $oldF = $pdo->query("SELECT * FROM rhl_ff_times WHERE section_id IN ($ph) AND TRIM(car_number) REGEXP " . $pdo->quote($rx))->fetchAll();
    $day = substr((string)($oldS[0]['start_time'] ?? $oldF[0]['ff_time'] ?? ''), 0, 10);
    if ($day === '') { $d = $pdo->prepare("SELECT DATE(MIN(start_time)) FROM rhl_start_times WHERE section_id = ?"); $d->execute([$target['id']]); $day = (string)$d->fetchColumn() ?: date('Y-m-d'); }
    $fmt = fn($t) => $day . ' ' . (strlen(explode('.', $t)[0]) === 7 ? '0' : '') . $t . (strpos($t, '.') === false ? '.000' : '');
    $S = $fmt($st); $F = $fmt($fin);
    $el = round((float)DateTime::createFromFormat('Y-m-d H:i:s.u', str_pad($F, 26, '0'))->format('U.u') - (float)DateTime::createFromFormat('Y-m-d H:i:s.u', str_pad($S, 26, '0'))->format('U.u'), 3);
    if ($el <= 0 || $el > 10800) { fwrite(STDERR, "Car $car $code: finish must be after start (got $el s).\n"); exit(1); }
    $plan[] = compact('car', 'code', 'rsid', 'target', 'oldS', 'oldF', 'S', 'F', 'el');
}
echo $APPLY ? "=== WRITING ===\n" : "=== PREVIEW: nothing is changed. Add --apply ===\n";
foreach ($plan as $p) {
    printf("  Car %-4s %-5s -> stage %d (app stage %d): start %s finish %s = %d:%06.3f\n", $p['car'], $p['code'], $p['rsid'], $p['target']['id'], substr($p['S'], 11), substr($p['F'], 11), intdiv((int)$p['el'], 60), fmod($p['el'], 60));
    foreach ($p['oldF'] as $f) printf("       replaces finish row %d on app stage %d (car '%s', status %s, time %s)%s\n", $f['id'], $f['section_id'], $f['car_number'], var_export($f['status'] ?? null, true), $f['elapsed_seconds'] ?? '-', (int)$f['section_id'] !== (int)$p['target']['id'] ? '  <- on another copy of this stage' : '');
}
if (!$APPLY) { echo "Nothing changed. Run again with --apply.\n"; exit; }
$file = '/root/rallyhub_put_stage_times_backup_' . date('Ymd_His') . '.json';
if (@file_put_contents($file, json_encode($plan, JSON_PRETTY_PRINT)) === false) { fwrite(STDERR, "Could not write backup; nothing changed.\n"); exit(1); }
$pdo->beginTransaction();
try {
    foreach ($plan as $p) {
        foreach ($p['oldS'] as $r) $pdo->prepare("DELETE FROM rhl_start_times WHERE id = ?")->execute([$r['id']]);
        foreach ($p['oldF'] as $r) $pdo->prepare("DELETE FROM rhl_ff_times WHERE id = ?")->execute([$r['id']]);
        $pdo->prepare("INSERT INTO rhl_start_times (section_id, car_number, marshal_id, start_time) VALUES (?,?,?,?)")->execute([$p['target']['id'], $p['car'], office_marshal($pdo), $p['S']]);
        if ($STATUS !== null) $pdo->prepare("INSERT INTO rhl_ff_times (section_id, car_number, marshal_id, ff_time, elapsed_seconds, is_dnf, is_jump_start, status) VALUES (?,?,?,?,?,0,0,?)")->execute([$p['target']['id'], $p['car'], office_marshal($pdo), $p['F'], $p['el'], $STATUS]);
        else $pdo->prepare("INSERT INTO rhl_ff_times (section_id, car_number, marshal_id, ff_time, elapsed_seconds, is_dnf, is_jump_start) VALUES (?,?,?,?,?,0,0)")->execute([$p['target']['id'], $p['car'], office_marshal($pdo), $p['F'], $p['el']]);
    }
    $pdo->commit();
} catch (Throwable $ex) { $pdo->rollBack(); fwrite(STDERR, "Error, nothing changed: " . $ex->getMessage() . "\n"); exit(1); }
echo "Written. Backup: $file\n\n=== CHECK: are they in the results now? ===\n";
[$sections, , $results] = rh_results_load($pdo, $ev);
foreach ($plan as $p) {
    $hit = null; foreach ($results[$p['rsid']] ?? [] as $k => $r) if ((string)(int)($r['car_number'] ?? -1) === $p['car']) $hit = [$k, $r];
    if ($hit) printf("  Car %-4s %-5s SHOWS: %s (%s)\n", $p['car'], $p['code'], $hit[1]['time_seconds'] ?? '-', $hit[1]['status'] ?? '');
    else {
        printf("  Car %-4s %-5s STILL MISSING", $p['car'], $p['code']);
        $d = $pdo->prepare("SELECT id, car_number, status FROM devices WHERE TRIM(car_number) REGEXP ?"); $d->execute(['^0*' . $p['car'] . '$']);
        $dv = $d->fetchAll(); echo $dv ? ' - trackers: ' . implode('; ', array_map(fn($x) => "id {$x['id']} '{$x['car_number']}' {$x['status']}", $dv)) : ' - no tracker';
        foreach ($results[$p['rsid']] ?? [] as $k => $r) if ($dv && in_array((string)$k, array_map(fn($x) => (string)$x['id'], $dv), true)) echo " - its tracker slot holds car '{$r['car_number']}'";
        echo "\n";
    }
}
