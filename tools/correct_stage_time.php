<?php
/**
 * Shows and corrects one car's start / finish time on a stage (from the paper time sheets).
 * The time taken is worked out again from start and finish.
 *
 *   php tools/correct_stage_time.php --event=15 --stage=SS1A --first=6
 *        list the first 6 cars that started that stage, with their times now (changes nothing)
 *   php tools/correct_stage_time.php --event=15 --stage=SS1A --car=31 --finish=14:26:32.500
 *        preview: the finish changes, the start stays, the time taken is worked out again
 *   php tools/correct_stage_time.php --event=15 --stage=SS1A --car=31 --start=14:23:00 --finish=14:26:32.500 --apply
 *        back up, then change
 *   php tools/correct_stage_time.php --event=15 --stage=SS1A --car=3 --time=2:31.700 --apply
 *        keep the start, set the time taken (the finish becomes start + time)
 * Times are clock times on the day of the stage (EAT), HH:MM:SS or HH:MM:SS.mmm.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../rh_db.php';
date_default_timezone_set('Africa/Kampala');
$pdo = rh_new_pdo([PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);

/** marshal_id for rows typed in by the office: an admin marshal account (the marshals' recent-times board needs a real one) */
function rh_office_marshal_id(PDO $pdo): int {
    static $id = null; if ($id !== null) return $id;
    try { $id = (int)($pdo->query("SELECT id FROM rhl_marshal_users ORDER BY (role = 'admin') DESC, (checkpoint_type = 'admin') DESC, id LIMIT 1")->fetchColumn() ?: 0); }
    catch (Throwable $e) { $id = 0; }
    return $id;
}
$o = getopt('', ['event:', 'stage:', 'car:', 'start:', 'finish:', 'first:', 'time:', 'apply']);
$eid = (int)($o['event'] ?? 0); $code = strtoupper(trim((string)($o['stage'] ?? '')));
if (!$eid || $code === '') { fwrite(STDERR, "Give --event=15 --stage=SS1A, then --first=N or --car=N\n"); exit(1); }

$q = $pdo->prepare("SELECT s.id, rs.section_code, rs.section_name FROM rhl_sections s JOIN rally_sections rs ON rs.id = s.rally_section_id
                    WHERE rs.event_id = ? AND UPPER(rs.section_code) = ? ORDER BY s.id DESC LIMIT 1");
$q->execute([$eid, $code]); $sec = $q->fetch();
if (!$sec) {
    $l = $pdo->prepare("SELECT rs.section_code FROM rhl_sections s JOIN rally_sections rs ON rs.id = s.rally_section_id WHERE rs.event_id = ?");
    $l->execute([$eid]); fwrite(STDERR, "No stage $code on event $eid. Stages: " . implode(', ', $l->fetchAll(PDO::FETCH_COLUMN)) . "\n"); exit(1);
}
$sid = (int)$sec['id'];
$fmt = function ($dt) { return $dt ? substr((string)$dt, 11, 12) : '-'; };
$el  = function ($s) { if ($s === null || $s === '') return '-'; $s = (float)$s; return sprintf('%d:%06.3f', intdiv((int)floor($s), 60), fmod($s, 60)); };
$row = function (string $car) use ($pdo, $sid) {
    $st = $pdo->prepare("SELECT * FROM rhl_start_times WHERE section_id = ? AND car_number = ?"); $st->execute([$sid, $car]);
    $ff = $pdo->prepare("SELECT * FROM rhl_ff_times WHERE section_id = ? AND car_number = ?");   $ff->execute([$sid, $car]);
    return [$st->fetch() ?: null, $ff->fetch() ?: null];
};
$driver = function (string $car) use ($pdo) { $d = $pdo->prepare("SELECT driver_name FROM cars WHERE car_number = ? AND status='active' LIMIT 1"); $d->execute([$car]); return (string)($d->fetchColumn() ?: '?'); };
echo "Stage {$sec['section_code']} {$sec['section_name']}\n";

if (isset($o['first'])) {
    $n = max(1, (int)$o['first']);
    $l = $pdo->prepare("SELECT car_number FROM rhl_start_times WHERE section_id = ? ORDER BY start_time, id LIMIT $n"); $l->execute([$sid]);
    printf("  %-3s %-5s %-24s %-13s %-13s %s\n", '#', 'CAR', 'DRIVER', 'START', 'FINISH', 'TIME TAKEN');
    foreach ($l->fetchAll(PDO::FETCH_COLUMN) as $i => $car) {
        [$st, $ff] = $row((string)$car);
        printf("  %-3d %-5s %-24s %-13s %-13s %s%s\n", $i + 1, $car, $driver((string)$car), $fmt($st['start_time'] ?? null), $fmt($ff['ff_time'] ?? null),
               $el($ff['elapsed_seconds'] ?? null), !empty($ff['is_dnf']) ? '  DNF' : '');
    }
    exit;
}

$car = trim((string)($o['car'] ?? ''));
if ($car === '' || (!isset($o['start']) && !isset($o['finish']) && !isset($o['time']))) { fwrite(STDERR, "Give --car and --start and/or --finish, or --time\n"); exit(1); }
[$st, $ff] = $row($car);
if (!$st && !$ff && ctype_digit($car)) { foreach ([sprintf('%02d', (int)$car), (string)(int)$car] as $alt) { [$st, $ff] = $row($alt); if ($st || $ff) { $car = $alt; break; } } }
$day = substr((string)($st['start_time'] ?? $ff['ff_time'] ?? ''), 0, 10) ?: date('Y-m-d');
$parse = function ($t) use ($day) {
    if (!preg_match('/^(\d{1,2}):(\d{2}):(\d{2})(?:[.,](\d{1,3}))?$/', trim($t), $m)) { fwrite(STDERR, "Time '$t' must be HH:MM:SS or HH:MM:SS.mmm\n"); exit(1); }
    return sprintf('%s %02d:%02d:%02d.%03d', $day, $m[1], $m[2], $m[3], (int)str_pad($m[4] ?? '0', 3, '0'));
};
$newStart  = isset($o['start'])  ? $parse($o['start'])  : ($st['start_time'] ?? null);
$newFinish = isset($o['finish']) ? $parse($o['finish']) : ($ff['ff_time'] ?? null);
if (!$newStart) { fwrite(STDERR, "Car $car has no start time on {$sec['section_code']}: give --start too.\n"); exit(1); }
if (isset($o['time'])) {
    if (isset($o['finish'])) { fwrite(STDERR, "Give --finish or --time, not both.\n"); exit(1); }
    if (!preg_match('/^(?:(\d{1,2}):)?(\d{1,2})(?:[.,](\d{1,3}))?$/', trim($o['time']), $m)) { fwrite(STDERR, "Time taken '{$o['time']}' must be M:SS.mmm, e.g. 2:31.700\n"); exit(1); }
    $secs = (int)$m[1] * 60 + (int)$m[2] + (int)str_pad($m[3] ?? '0', 3, '0') / 1000;
    if ($secs <= 0 || $secs > 3 * 3600) { fwrite(STDERR, "Time taken must be more than 0 and under 3 hours.\n"); exit(1); }
    $sd = DateTime::createFromFormat('Y-m-d H:i:s.v', substr(strlen($newStart) === 19 ? $newStart . '.000' : $newStart, 0, 23));
    $ms = (int)round(((float)$sd->format('U.v') + $secs) * 1000);
    $newFinish = date('Y-m-d H:i:s', intdiv($ms, 1000)) . sprintf('.%03d', $ms % 1000);
}
$elapsed = null;
if ($newFinish) {
    $toS = fn($d) => (float)DateTime::createFromFormat('Y-m-d H:i:s.v', substr(strlen($d) === 19 ? $d . '.000' : $d, 0, 23))->format('U.v');
    $elapsed = round($toS($newFinish) - $toS($newStart), 3);
    if ($elapsed <= 0) { fwrite(STDERR, "Finish is not after start ($elapsed s): check the times.\n"); exit(1); }
}
echo $APPLY = isset($o['apply']) ? "=== CORRECTING ===\n" : "=== PREVIEW: nothing is changed. Add --apply ===\n";
printf("  Car %s %s\n", $car, $driver($car));
printf("    start       %-13s -> %s\n", $fmt($st['start_time'] ?? null), $fmt($newStart));
printf("    finish      %-13s -> %s\n", $fmt($ff['ff_time'] ?? null), $fmt($newFinish));
printf("    time taken  %-13s -> %s\n", $el($ff['elapsed_seconds'] ?? null), $el($elapsed));
if (!empty($ff['is_dnf']) && $newFinish) echo "    (was marked DNF: now finished)\n";
if (!$APPLY) { echo "Nothing changed. Run again with --apply.\n"; exit; }

$file = '/root/rallyhub_time_fix_backup_' . date('Ymd_His') . "_{$code}_{$car}.json";
if (@file_put_contents($file, json_encode(['section_id' => $sid, 'car' => $car, 'start' => $st, 'ff' => $ff], JSON_PRETTY_PRINT)) === false) { fwrite(STDERR, "Could not write backup; nothing changed.\n"); exit(1); }
$pdo->beginTransaction();
try {
    if ($st) $pdo->prepare("UPDATE rhl_start_times SET start_time = ? WHERE id = ?")->execute([$newStart, $st['id']]);
    else     $pdo->prepare("INSERT INTO rhl_start_times (section_id, car_number, marshal_id, start_time) VALUES (?,?,?,?)")->execute([$sid, $car, rh_office_marshal_id($pdo), $newStart]);
    if ($newFinish) {
        if ($ff) $pdo->prepare("UPDATE rhl_ff_times SET ff_time = ?, elapsed_seconds = ?, is_dnf = 0 WHERE id = ?")->execute([$newFinish, $elapsed, $ff['id']]);
        else     $pdo->prepare("INSERT INTO rhl_ff_times (section_id, car_number, marshal_id, ff_time, elapsed_seconds, is_dnf, is_jump_start) VALUES (?,?,?,?,?,0,0)")->execute([$sid, $car, rh_office_marshal_id($pdo), $newFinish, $elapsed]);
    }
    $pdo->commit();
} catch (Throwable $ex) { $pdo->rollBack(); fwrite(STDERR, "Error, nothing changed: " . $ex->getMessage() . "\n"); exit(1); }
echo "Done. Backup: $file\nResults update on their next refresh.\n";
