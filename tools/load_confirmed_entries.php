<?php
/**
 * Boxing Day Sprint, 26 Dec 2026: crews confirmed on the Driver Contact Sheet (rows 19–36 of page 2
 * and rows 19–24 of the second sheet), with the car numbers and WhatsApp numbers written there.
 *
 *  - A crew already on the entry list under another number is moved to its sheet number (same car row,
 *    tracker link kept); a new crew is added. Names are as written on the sheet.
 *  - Crews NOT on these sheets (page 1) are left exactly as they are.
 *  - Times recorded so far were tests: for every car number this changes (old and new), its stage
 *    start / finish times on this event are deleted. A backup of everything changed is written first.
 *
 *   php tools/load_confirmed_entries.php --event=15            preview, nothing changed
 *   php tools/load_confirmed_entries.php --event=15 --apply    back up, then load
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../rh_db.php';
$pdo = rh_new_pdo([PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$opt = getopt('', ['event:', 'apply']);
$eid = (int)($opt['event'] ?? 0); $APPLY = isset($opt['apply']);
if (!$eid) { fwrite(STDERR, "Give the event: --event=15\n"); exit(1); }

// sheet car no. => [driver, co-driver, make, model, team, WhatsApp, number on the entry list now (null = new crew)]
$ENTRIES = [
    21 => ['Nasser Mutebi',           'Mulwanyi Waiswa Collins', 'Mitsubishi', 'Evo 9',            '',              '0758752888', 14],
    39 => ['Mubiru Sande',            'A.B Tamusuza',            'Toyota',     'FX',               '',              '0758571032', 4],
    11 => ['Semambo Julius',          'P. Namara',               'Toyota',     'Corolla Sprinter', '',              '0755420663', 7],
    35 => ['Edison Mungyereza',       'Kabangala Kaliisa',       'Subaru',     'Impreza GVB',      '',              '0752624868', 17],
    18 => ['Umar Daudi',              'Bunya Steven',            'Mitsubishi', 'Evo X',            '',              '0705896602', 5],
    40 => ['Ssesanga Nasib',          'Emmanuel Mugulusi',       'Toyota',     'Celica Pickup',    '',              '0758026546', 16],
    38 => ['Isaac Mutyaba',           'Jaffar Lukenge',          '',           '',                 '',              '0704650859', null],
    28 => ['Wollule Ismael',          'Doreen Lukaawa',          '',           '',                 '',              '0752699337', null],
    34 => ['Moses Lumala',            'M. Matovu',               '',           '',                 '',              '0748000888', null],
    16 => ['Faizal Kayiira',          'Kateregga Hassan',        'Subaru',     'Impreza GC8',      '',              '0703618787', 10],
    41 => ['Serunjogi Ronald',        'G. Serwoga',              'Subaru',     'Impreza N10',      'SR Properties', '0756371295', 21],
    4  => ['Ponsiano Lwakataka',      'Paul Musaazi',            'Volkswagen', 'Polo',             '',              '0782380771', 19],
    26 => ['John Ssemuddu',           'Banulu Nangalama',        'Subaru',     'Impreza N8',       '',              '0751201428', 22],
    31 => ['Kateete Shadia',          'Kasiye Asiya',            '',           '',                 '',              '0774263515', null],
    30 => ['Kateete Ahmed',           'Jaffar Lukenge',          '',           '',                 '',              '0784680711', null],
    36 => ['Duncan Katumba',          'Mwambazi Lawrence',       'Subaru',     'Impreza',          '',              '0784312396', 9],
    25 => ['Andy Musoke',             'Richard Sengendo',        'Mitsubishi', 'Evo 6',            '',              '0772502094', 11],
    24 => ['Wantendwa Samuel',        'Lugaizi Kevin',           '',           '',                 '',              '0773792995', null],
    32 => ['Kevin Lubambula',         'Akram Tamusuza',          '',           '',                 '',              '0756528986', null],
    37 => ['Ramathan Mubiru',         '',                        '',           '',                 '',              '',           null],
    33 => ['Baale Sky',               '',                        '',           '',                 '',              '',           null],
    42 => ['Umar Mukiibi',            'Nabira Doreen',           'Mitsubishi', 'Evo 4',            '',              '0759848548', 18],
    19 => ['Lubega Ibrahim',          'Akanwa Najibu',           '',           '',                 '',              '0709587531', null],
];
function wa(string $p): string { $d = preg_replace('/\D+/', '', $p); return (strlen($d) === 10 && $d[0] === '0') ? '256' . substr($d, 1) : $d; }

$active = [];
foreach ($pdo->query("SELECT * FROM cars WHERE status='active'") as $r) $active[(string)$r['car_number']] = $r;
$done = array_filter($ENTRIES, fn($e, $n) => isset($active[(string)$n]) && strcasecmp(trim($active[(string)$n]['driver_name']), $e[0]) === 0, ARRAY_FILTER_USE_BOTH);
if (count($done) === count($ENTRIES)) { echo "Already loaded: all " . count($ENTRIES) . " crews are on their sheet numbers. Nothing to do.\n"; exit; }
$moving = [];   // old number => new number
foreach ($ENTRIES as $n => $e) if ($e[6] !== null) $moving[(string)$e[6]] = (string)$n;

// Checks before anything is changed
$problems = [];
foreach ($ENTRIES as $n => $e) {
    if ($e[6] !== null && !isset($active[(string)$e[6]])) $problems[] = "#{$e[6]} ({$e[0]}) is not on the entry list now";
    $holder = $active[(string)$n] ?? null;   // a page-1 crew already using this sheet number?
    if ($holder && !isset($moving[(string)$n])) $problems[] = "No.$n is used now by {$holder['driver_name']} (not on these sheets)";
}

echo $APPLY ? "=== LOADING ===\n" : "=== PREVIEW: nothing is changed. Add --apply ===\n";
foreach ($ENTRIES as $n => $e) {
    $was = $e[6] === null ? 'new crew' : ($e[6] == $n ? "already #$n" : "was #{$e[6]}");
    printf("  No.%-3d %-20s %-24s %-16s %-13s %s\n", $n, $e[0], $e[1] ?: '-', trim("$e[2] $e[3]") ?: '-', $e[5] ?: '-', $was);
}
$keep = array_diff_key($active, $moving);
echo count($ENTRIES) . " crews from the sheets. Left as they are (not on these sheets): " . count($keep) . "\n";
foreach ($keep as $num => $r) echo "    #$num {$r['driver_name']}\n";

// Times that will be deleted (tests): every car number that changes, old and new
$changed = [];
foreach ($ENTRIES as $n => $e) if ($e[6] === null || $e[6] != $n) { $changed[(string)$n] = 1; if ($e[6] !== null) $changed[(string)$e[6]] = 1; }
$changed = array_map('strval', array_keys($changed));
$secs = $pdo->prepare("SELECT s.id FROM rhl_sections s JOIN rally_sections rs ON rs.id = s.rally_section_id WHERE rs.event_id = ?");
$secs->execute([$eid]); $rhl = array_map('intval', $secs->fetchAll(PDO::FETCH_COLUMN));
$del = [];
if ($rhl && $changed) {
    $inS = implode(',', $rhl); $inC = implode(',', array_fill(0, count($changed), '?'));
    foreach (['rhl_start_times', 'rhl_ff_times'] as $t) {
        $q = $pdo->prepare("SELECT * FROM $t WHERE section_id IN ($inS) AND car_number IN ($inC)"); $q->execute($changed);
        $del[$t] = $q->fetchAll();
    }
}
echo "Test times to delete for the renumbered cars: " . count($del['rhl_start_times'] ?? []) . " starts, " . count($del['rhl_ff_times'] ?? []) . " finishes\n";
foreach ($del['rhl_ff_times'] ?? [] as $r) echo "    finish #{$r['car_number']} section {$r['section_id']} " . ($r['is_dnf'] ? 'DNF' : $r['elapsed_seconds'] . ' s') . "\n";

if ($problems) { echo "\nNOT LOADED, fix first:\n  - " . implode("\n  - ", $problems) . "\n"; exit(1); }
if (!$APPLY) { echo "\nNothing changed. Run again with --apply.\n"; exit; }

$file = '/root/rallyhub_confirmed_entries_backup_' . date('Ymd_His') . '.json';
if (@file_put_contents($file, json_encode(['cars_active' => array_values($active), 'deleted' => $del], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) === false) { fwrite(STDERR, "Could not write backup $file; nothing changed.\n"); exit(1); }

$cols = $pdo->query("SHOW COLUMNS FROM cars")->fetchAll(PDO::FETCH_COLUMN);
$has = fn($c) => in_array($c, $cols, true);
$pdo->beginTransaction();
try {
    // 1. Free the numbers: moving crews get a temporary number, and inactive rows holding a sheet number are renamed
    foreach ($ENTRIES as $n => $e) if ($e[6] !== null) $pdo->prepare("UPDATE cars SET car_number = ? WHERE id = ?")->execute(['tmp' . $active[(string)$e[6]]['id'], $active[(string)$e[6]]['id']]);
    $fix = $pdo->prepare("UPDATE cars SET car_number = CONCAT('old', id) WHERE status <> 'active' AND car_number = ?");
    foreach ($ENTRIES as $n => $e) $fix->execute([(string)$n]);
    // 2. Put each crew on its sheet number
    $set = "car_number=?, driver_name=?, co_driver_name=?, car_make=?, car_model=?, team_name=?, status='active'" . ($has('whatsapp') ? ', whatsapp=?' : '') . ($has('updated_at') ? ', updated_at=NOW()' : '');
    $upd = $pdo->prepare("UPDATE cars SET $set WHERE id=?");
    $ins = $pdo->prepare("INSERT INTO cars SET $set" . ($has('nationality') ? ", nationality='UGA'" : ''));
    $added = $moved = 0;
    foreach ($ENTRIES as $n => $e) {
        $v = [(string)$n, $e[0], $e[1] ?: null, $e[2] ?: null, $e[3] ?: null, $e[4] ?: null];
        if ($has('whatsapp')) $v[] = $e[5] !== '' ? wa($e[5]) : null;
        if ($e[6] !== null) { $upd->execute(array_merge($v, [$active[(string)$e[6]]['id']])); $moved++; }
        else { $ins->execute($v); $added++; }
    }
    // 3. Delete the test times of the renumbered cars
    $gone = 0;
    if ($rhl && $changed) foreach (['rhl_start_times', 'rhl_ff_times'] as $t) {
        $q = $pdo->prepare("DELETE FROM $t WHERE section_id IN ($inS) AND car_number IN ($inC)"); $q->execute($changed); $gone += $q->rowCount();
    }
    $pdo->commit();
} catch (Throwable $ex) { $pdo->rollBack(); fwrite(STDERR, "Error, nothing changed: " . $ex->getMessage() . "\n"); exit(1); }
echo "\nDone: $moved crews moved to their sheet number, $added new crews added, $gone test time(s) deleted.\n";
echo "Backup: $file\nMarshal apps show the new list on their next refresh.\n";
