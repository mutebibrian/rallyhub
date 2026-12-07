<?php
/**
 * Sets up the Jinja rally (KCB National Rally Championship) in Rally Hub:
 *   - stages SS1–SS4 (Leg 1, Fri 11 Dec 2026) and SS6–SS9 (Leg 2, Sat 12 Dec 2026)
 *   - the itinerary (time controls + target times) from "Draft Itinerary 2"
 *   - the entry list (26 crews, division and class)
 *
 * Usage (on the server, from /var/www/html):
 *   php tools/setup_jinja_rally.php                 # shows what it would change, changes nothing
 *   php tools/setup_jinja_rally.php --apply         # makes the changes
 * Options:
 *   --event=ID          use this event (default: the event whose name contains "Jinja")
 *   --create            create the event if there is none
 *   --keep-other-cars   leave other cars in the cars list active (default: set them inactive)
 *   --force-remove      also cancel stages not in the itinerary that already have recorded (test) times
 *
 * Safe to run again: it updates by stage code, TC code and car number. Stages not in this itinerary are marked cancelled (never deleted).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../rh_db.php';
require_once __DIR__ . '/../tc_lib.php';

$opt = getopt('', ['apply', 'event:', 'create', 'keep-other-cars', 'name:', 'force-remove']);
$APPLY = isset($opt['apply']);
$pdo = rh_new_pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
function say($s) { echo $s, "\n"; }
function cols(PDO $pdo, string $t): array { try { return $pdo->query("SHOW COLUMNS FROM `$t`")->fetchAll(PDO::FETCH_COLUMN); } catch (Throwable $e) { return []; } }
say($APPLY ? "=== APPLYING CHANGES ===" : "=== DRY RUN: nothing is changed. Add --apply to make these changes ===");

// ── Data ────────────────────────────────────────────────────────────────────
$LEG_DATE = [1 => '2026-12-11', 2 => '2026-12-12'];
$STAGES = [   // code, name, km, leg, order
    ['SS1', 'Yaobai Cement 1', 19.40, 1, 1], ['SS2', 'Walts Auto 1', 23.20, 1, 2],
    ['SS3', 'Yaobai Cement 2', 19.40, 1, 3], ['SS4', 'Walts Auto 2', 23.20, 1, 4],
    ['SS6', 'Kcb 1', 12.20, 2, 1], ['SS7', 'IUEA 1', 1.80, 2, 2],
    ['SS8', 'IUEA 2', 1.80, 2, 3], ['SS9', 'Kcb Power Stage', 12.00, 2, 4],
];
// leg, code, name, type, target (h:mm, '' = leg start / stage start), 1st car in itinerary, stage code
$ITIN = [
    [1, '0',   'Start - Across The Nile Resort',     'tc',      '',     '10:00'],
    [1, '1',   'Yaobai Cement 1',                    'tc',      '0:15', '10:15'],
    [1, 'SS1', 'Yaobai Cement 1',                    'sc',      '',     '10:17', 'SS1'],
    [1, '2',   'Walts Auto 1',                       'tc',      '0:40', '10:57'],
    [1, 'SS2', 'Walts Auto 1',                       'sc',      '',     '10:59', 'SS2'],
    [1, '2A',  'Regroup - In',                       'regroup', '0:45', '11:44'],
    [1, '2B',  'Regroup - OUT / Service A - In',     'service', '0:15', '11:59'],
    [1, '2C',  'Service D - Out',                    'service', '0:30', '12:29'],
    [1, '3',   'Yaobai Cement 2',                    'tc',      '0:15', '12:44'],
    [1, 'SS3', 'Yaobai Cement 2',                    'sc',      '',     '12:46', 'SS3'],
    [1, '4',   'Walts Auto 2',                       'tc',      '0:40', '13:26'],
    [1, 'SS4', 'Walts Auto 2',                       'sc',      '',     '13:28', 'SS4'],
    [1, '4A',  'Regroup - In',                       'regroup', '0:35', '14:03'],
    [1, '4B',  'Regroup - OUT / Service B - In',     'service', '0:15', '14:18'],
    [1, '4C',  'Service B - Out',                    'service', '0:45', '15:03'],
    [1, '4D',  'Overnight Parc Ferme',               'finish',  '0:02', '15:05'],
    [2, '4E',  'Start - Across The Nile Resort',     'tc',      '',     '10:00'],
    [2, '4F',  'Service C - In',                     'service', '0:02', '10:02'],
    [2, '4G',  'Service C - Out',                    'service', '0:15', '10:17'],
    [2, '6',   'Kcb 1',                              'tc',      '0:20', '10:37'],
    [2, 'SS6', 'Kcb 1',                              'sc',      '',     '10:39', 'SS6'],
    [2, '6A',  'Regroup - In',                       'regroup', '0:20', '10:59'],
    [2, '6B',  'Regroup - OUT / Service D - In',     'service', '0:15', '11:14'],
    [2, '6C',  'Service D - Out',                    'service', '0:30', '11:44'],
    [2, '7',   'IUEA 1',                             'tc',      '0:03', '11:47'],
    [2, 'SS7', 'IUEA 1',                             'sc',      '',     '11:49', 'SS7'],
    [2, '7A',  'Parc Ferme 1 - Regroup - In',        'regroup', '2:00', '13:49'],
    [2, '7B',  'Regroup - Out',                      'regroup', '0:02', '13:51'],
    [2, '8',   'IUEA 2',                             'tc',      '0:03', '13:54'],
    [2, 'SS8', 'IUEA 2',                             'sc',      '',     '13:56', 'SS8'],
    [2, '8A',  'Regroup - In',                       'regroup', '0:05', '14:01'],
    [2, '8B',  'Regroup Out / Service E - In',       'service', '0:15', '14:16'],
    [2, '8C',  'Service E - Out',                    'service', '0:30', '14:46'],
    [2, '9',   'Kcb Power Stage',                    'tc',      '0:10', '14:56'],
    [2, 'SS9', 'Kcb Power Stage',                    'sc',      '',     '14:58', 'SS9'],
    [2, '9A',  'Service F - In',                     'service', '0:20', '15:18'],
    [2, '9B',  'Service F - Out / End Parc Ferme',   'finish',  '0:10', '15:28'],
];
// start no., team, car no., driver, co-driver, make, model, division, class
$ENTRY = [
    [1,  'Mafu mafu',                  '4',   'Ponsiano LWAKATAKA',     'Paul MUSAAZI',               'VW',         'Polo 2018',              'Prem',  'SPV'],
    [2,  'HK Rally Team',              '9',   'Haruna KATAZZA',         'David Kent Dave MWESIGWA',   'Subaru',     'Impreza',                'Prem',  'N'],
    [3,  'Nagawa Dianah',              '11',  'Julius SEMAMBO',         'Nagawa DIANA',               'Toyota',     'Corolla Sprinter',       'Prem',  '2WD'],
    [4,  'segamu14racing',             '14',  'Musa SSEGAABWE',         'Mathias KIYEGGA',            'Skoda',      'Fabia RS',               'Prem',  'SPV'],
    [5,  'KAWUNYEMU Rally team',       '15',  'Samuel BWETE',           'Uarban MULINDWA',            'Subaru',     'Wagon',                  'Div 1', 'RC2'],
    [6,  'MOIL RALLY TEAM',            '17',  'Yasin NASSER',           'Ali KATUMBA',                'Ford',       'Fiesta',                 'Prem',  'RC2'],
    [7,  'IUEA',                       '20',  'Hassan ALWI',            'Nsubuga MUSA',               'Ford',       'ERM Fiesta Proto',       'Div 1', 'SPV'],
    [8,  'KCB Nash rally team',        '21',  'Nasser MUTEBI',          'Emmanuel MUGULUSI',          'Mitsubishi', 'Lancer Evolution IX',    'Prem',  'SPV'],
    [9,  'BISANYIRIZO',                '24',  'Isaac SSOZI',            'Jafari LUKENGE',             'Subaru',     'Impreza (GD)',           'Div 1', '4WD'],
    [10, 'KCB RALLY TEAM',             '25',  'Oscar NTAMBI',           'Luggya PIUS',                'Mitsubishi', 'Evo X',                  'Div 1', 'RC2'],
    [11, 'Black Yellow Red',           '26',  'Odeon Niwagaba TUMWEBAZE','Mukuye HUSSEIN',            'Toyota',     'Altezza',                'Div 2', '2WD'],
    [12, 'TUKO PAMOJA',                '28',  'Ismael LULE',            'Nabira DOREEN',              'VW',         'Polo Protol',            'Div 2', 'SPV'],
    [13, 'RTM FONG',                   '38',  'Godfrey NSEREKO',        'Johnbosco MUSISI',           'Toyota',     'Etios',                  'Div 2', 'RC4'],
    [14, 'Walts Rally Team',           '44',  'Walter KIBANDE',         'Duncan KATUMBA',             'Subaru',     'Impreza',                'Div 2', 'N'],
    [15, 'Team 444',                   '45',  'Ahmed Kinobe KATEETE',   'Morgan SSERUGGA',            'Subaru',     'N12B',                   'Div 2', 'N'],
    [16, 'Ali Motorsports',            '58',  'Muhammed Ali ASHRAF',    'Muhammed ANEES',             'Subaru',     'Impreza',                'Div 2', 'RC2'],
    [17, 'Serenity Resort Rally Team', '62',  'Mubiru Bernard SANDE',   'Hassan KATEREGGA',           'Toyota',     'FX',                     '',      'CRC'],
    [18, 'Munyegera',                  '63',  'Geofrey MUYENGERA',      'Saul MUKOSE',                'Subaru',     'Impreza',                '',      'CRC'],
    [19, 'Bigbangracing',              '67',  'Dennis Karenzi BAHIZI',  'Shaun BAHIZI',               'Subaru',     'GC8',                    '',      'CRC'],
    [20, 'Segamu 14 Racing',           '69',  'Sharif Hussein MUYANJA', 'Edward KIYINGI',             'Mitsubishi', 'Lancer',                 '',      'CRC'],
    [21, 'Asiimwe Doreen',             '72',  'Doreen ASIIMWE',         'Isabirye EDGAR',             'Toyota',     'Corolla FX',             '',      'CRC'],
    [22, 'GASEMBA RALLY TEAM',         '75',  'Salim Gasemba WAISWA',   'Prosperous NAMARA',          'Subaru',     'Impreza WRX',            'Div 2', 'S'],
    [23, 'HAJJ RALLY TEAM',            '96',  'Hajj Ahmed SENYONJO',    'Keneth KAVUMA',              'Toyota',     'Corolla',                'Div 2', '2WD'],
    [24, 'MATAYO RALLY TEAM',          '100', 'Jonas Matayo KANSIIME',  'Eva Louise WEIKAMP',         'Mitsubishi', 'Evo VIII',               'Div 1', 'S'],
    [25, '',                           '108', 'Moses LUMALA',           'Moses MATOVU',               'Ford',       'Fiesta',                 'Prem',  'SPV'],
    [26, '',                           '50',  'Byron RUGOMOKA',         'Kenneth KAVUMA',             'Mitsubishi', 'Evo X',                  'Div 1', 'RC2'],
];

// ── Event ───────────────────────────────────────────────────────────────────
if (!empty($opt['event'])) {
    $q = $pdo->prepare("SELECT * FROM rally_events WHERE id = ?"); $q->execute([(int)$opt['event']]); $ev = $q->fetch();
    if (!$ev) { say("No event with id {$opt['event']}."); exit(1); }
} else {
    $evs = $pdo->query("SELECT * FROM rally_events WHERE event_name LIKE '%jinja%' ORDER BY id DESC")->fetchAll();
    if (count($evs) > 1) { say("More than one event has 'Jinja' in its name — pick one with --event=ID:"); foreach ($evs as $e) say("  {$e['id']}  {$e['event_name']}  {$e['event_date']}  {$e['status']}"); exit(1); }
    $ev = $evs[0] ?? null;
    if (!$ev && !isset($opt['create'])) {
        say("No event named 'Jinja' found. Use --event=ID for an existing event, or --create to make one. Events:");
        foreach ($pdo->query("SELECT id, event_name, event_date, status FROM rally_events ORDER BY event_date DESC LIMIT 15") as $e) say("  {$e['id']}  {$e['event_name']}  {$e['event_date']}  {$e['status']}");
        exit(1);
    }
}
if (!$ev) {
    $name = $opt['name'] ?? 'Jinja Rally 2026';
    say("+ event: create \"$name\" (11 December 2026, Jinja)");
    if ($APPLY) { $pdo->prepare("INSERT INTO rally_events (event_name, event_date, location, status) VALUES (?, '2026-12-11', 'Jinja', 'upcoming')")->execute([$name]); $eid = (int)$pdo->lastInsertId(); }
    else $eid = 0;
} else {
    $eid = (int)$ev['id'];
    say("= event {$eid}: {$ev['event_name']} ({$ev['event_date']}, status {$ev['status']})");
    if (!empty($opt['name']) && $opt['name'] !== $ev['event_name']) { say("~ event name -> {$opt['name']}"); if ($APPLY) $pdo->prepare("UPDATE rally_events SET event_name = ? WHERE id = ?")->execute([$opt['name'], $eid]); }
    if (substr((string)$ev['event_date'], 0, 10) !== '2026-12-11') { say("~ event date -> 2026-12-11 (was " . ($ev['event_date'] ?: 'empty') . ")"); if ($APPLY) $pdo->prepare("UPDATE rally_events SET event_date = '2026-12-11' WHERE id = ?")->execute([$eid]); }
}

// ── Stages ──────────────────────────────────────────────────────────────────
say("\n--- Stages");
$secCols = cols($pdo, 'rally_sections');
$secId = [];
$cur = []; if ($eid) { $q = $pdo->prepare("SELECT * FROM rally_sections WHERE event_id = ?"); $q->execute([$eid]); foreach ($q->fetchAll() as $r) $cur[strtoupper(trim($r['section_code']))] = $r; }
foreach ($STAGES as [$code, $name, $km, $leg, $ord]) {
    $r = $cur[$code] ?? null;
    if ($r) {
        $secId[$code] = (int)$r['id'];
        $same = $r['section_name'] === $name && abs((float)$r['distance_km'] - $km) < 0.001 && (int)$r['day_number'] === $leg && (int)$r['sort_order'] === $ord;
        say(($same ? '= ' : '~ ') . "$code $name, $km km, leg $leg" . ($same ? '' : "  (was: {$r['section_name']}, {$r['distance_km']} km, leg {$r['day_number']}, order {$r['sort_order']})"));
        if (!$same && $APPLY) $pdo->prepare("UPDATE rally_sections SET section_name = ?, distance_km = ?, day_number = ?, sort_order = ? WHERE id = ?")->execute([$name, $km, $leg, $ord, $r['id']]);
    } else {
        say("+ $code $name, $km km, leg $leg");
        if ($APPLY) {
            $f = ['event_id' => $eid, 'section_code' => $code, 'section_name' => $name, 'distance_km' => $km, 'day_number' => $leg, 'sort_order' => $ord];
            if (in_array('status', $secCols, true)) $f['status'] = 'active';
            $pdo->prepare("INSERT INTO rally_sections (`" . implode('`,`', array_keys($f)) . "`) VALUES (" . rtrim(str_repeat('?,', count($f)), ',') . ")")->execute(array_values($f));
            $secId[$code] = (int)$pdo->lastInsertId();
        }
    }
}
// stages in the event that are not in this itinerary (e.g. an old SS5 / SS10): remove them unless times were recorded
$hasT = function (string $sql, int $id) use ($pdo) { try { $q = $pdo->prepare($sql); $q->execute([$id]); return (int)$q->fetchColumn(); } catch (Throwable $e) { return 0; } };
foreach ($cur as $code => $r) {
    if (in_array($code, array_column($STAGES, 0), true)) continue;
    $sid = (int)$r['id'];
    $n = $hasT("SELECT COUNT(*) FROM section_times WHERE section_id = ?", $sid)
       + $hasT("SELECT COUNT(*) FROM rhl_ff_times f JOIN rhl_sections s ON s.id = f.section_id WHERE s.rally_section_id = ?", $sid)
       + $hasT("SELECT COUNT(*) FROM rhl_start_times t JOIN rhl_sections s ON s.id = t.section_id WHERE s.rally_section_id = ?", $sid);
    if (($r['status'] ?? '') === 'cancelled') { say("= $code {$r['section_name']} cancelled (not in this itinerary)"); continue; }
    if ($n && !isset($opt['force-remove'])) { say("! $code {$r['section_name']} is not in this itinerary but has $n recorded time(s) — kept. Add --force-remove to cancel it anyway."); continue; }
    // the database protects sections from deletion, so the stage is marked cancelled (hidden from results, marshal screens and maps); its times are kept
    say("- $code {$r['section_name']} cancelled (not in this itinerary" . ($n ? "; its $n recorded time(s) are kept but no longer shown" : '') . ")");
    if ($APPLY) {
        $pdo->prepare("UPDATE rally_sections SET status = 'cancelled' WHERE id = ?")->execute([$sid]);
        if (cols($pdo, 'rhl_sections')) { try { $pdo->prepare("DELETE FROM rhl_sections WHERE rally_section_id = ?")->execute([$sid]); } catch (Throwable $e) { $pdo->prepare("UPDATE rhl_sections SET status = 'closed' WHERE rally_section_id = ?")->execute([$sid]); } }
    }
}
// marshal app stage list (same as Rally Hub Live "sync")
if ($APPLY && cols($pdo, 'rhl_sections')) {
    $ins = $pdo->prepare("INSERT INTO rhl_sections (rally_section_id, event_name, section_code, section_name, distance_km, min_time_seconds, leg) VALUES (?,?,?,?,?,60,?)
        ON DUPLICATE KEY UPDATE section_name = VALUES(section_name), distance_km = VALUES(distance_km), leg = VALUES(leg), event_name = VALUES(event_name), section_code = VALUES(section_code)");
    $en = $pdo->query("SELECT event_name FROM rally_events WHERE id = $eid")->fetchColumn();
    foreach ($STAGES as [$code, $name, $km, $leg]) if (!empty($secId[$code])) $ins->execute([$secId[$code], $en, $code, $name, $km, $leg]);
    say("= marshal app stage list synced");
}

// ── Itinerary ───────────────────────────────────────────────────────────────
say("\n--- Itinerary (time controls)");
if ($APPLY) rh_tc_schema($pdo);
$tcCols = cols($pdo, 'rally_time_controls');
$curTc = [];
if ($eid && $tcCols) { $q = $pdo->prepare("SELECT * FROM rally_time_controls WHERE event_id = ?"); $q->execute([$eid]); foreach ($q->fetchAll() as $r) $curTc[$r['tc_code']] = $r; }
$ord = 0; $n = ['+' => 0, '~' => 0, '=' => 0];
foreach ($ITIN as $row) {
    [$leg, $code, $name, $type, $tg, $plan] = $row; $ss = $row[6] ?? null; $ord++;
    $tgs = $tg === '' ? null : ((int)explode(':', $tg)[0] * 3600 + (int)explode(':', $tg)[1] * 60);
    $sid = $ss ? ($secId[$ss] ?? null) : null;
    $r = $curTc[$code] ?? null;
    $want = ['tc_name' => $name, 'tc_type' => $type, 'leg' => $leg, 'sort_order' => $ord * 10, 'target_seconds' => $tgs, 'plan_due' => $plan . ':00', 'section_id' => $sid, 'leg_date' => $LEG_DATE[$leg]];
    $k = !$r ? '+' : '=';
    if ($r) foreach ($want as $f => $v) if ((string)($r[$f] ?? '') !== (string)$v) { $k = '~'; break; }
    $n[$k]++;
    if ($k !== '=') say("$k $code $name" . ($tg !== '' ? " (target $tg)" : '') . " — 1st car $plan");
    if ($APPLY && $k !== '=') {
        if ($r) $pdo->prepare("UPDATE rally_time_controls SET tc_name=?, tc_type=?, leg=?, sort_order=?, target_seconds=?, plan_due=?, section_id=?, leg_date=? WHERE id=?")->execute(array_merge(array_values($want), [$r['id']]));
        else $pdo->prepare("INSERT INTO rally_time_controls (event_id, tc_code, tc_name, tc_type, leg, sort_order, target_seconds, plan_due, section_id, leg_date) VALUES (?,?,?,?,?,?,?,?,?,?)")->execute(array_merge([$eid, $code], array_values($want)));
    }
}
say("  {$n['+']} new, {$n['~']} changed, {$n['=']} unchanged");
foreach ($curTc as $code => $r) if (!in_array((string)$code, array_map('strval', array_column($ITIN, 1)), true)) say("! TC $code {$r['tc_name']} is not in this itinerary — left as it is (delete it in TC Setup if it is not used)");

// ── Entry list ──────────────────────────────────────────────────────────────
say("\n--- Entry list");
$carCols = cols($pdo, 'cars');
if (!$carCols) { say("! table 'cars' not found — entry list skipped"); }
else {
    if (!in_array('division', $carCols, true)) { say("+ cars: new column 'division'"); if ($APPLY) $pdo->exec("ALTER TABLE cars ADD COLUMN division VARCHAR(20) NOT NULL DEFAULT ''"); }
    $curCars = []; foreach ($pdo->query("SELECT * FROM cars") as $r) $curCars[trim($r['car_number'])][] = $r;
    $devCols = cols($pdo, 'devices');
    $listed = []; $noTracker = [];
    foreach ($ENTRY as [$no, $team, $car, $drv, $co, $make, $model, $div, $cls]) {
        $listed[] = $car;
        $f = ['car_number' => $car, 'driver_name' => $drv, 'co_driver_name' => $co, 'team_name' => $team, 'car_make' => $make, 'car_model' => $model,
              'class_category' => $cls, 'nationality' => 'UG', 'seeding_number' => $no, 'status' => 'active', 'division' => $div];
        $r = $curCars[$car][0] ?? null;
        if ($r) {
            $diff = []; foreach ($f as $k => $v) if (array_key_exists($k, $r) || $k === 'division') if ((string)($r[$k] ?? '') !== (string)$v) $diff[] = $k;
            say(($diff ? '~ ' : '= ') . "#$car $drv / $co — $div $cls" . ($diff ? '  (' . implode(', ', $diff) . ')' : ''));
            if ($diff && $APPLY) { $set = implode(', ', array_map(fn($k) => "`$k` = ?", array_keys($f))); $pdo->prepare("UPDATE cars SET $set WHERE id = ?")->execute(array_merge(array_values($f), [$r['id']])); }
            if (count($curCars[$car]) > 1) say("! #$car appears " . count($curCars[$car]) . " times in the cars list — only the first was updated");
        } else {
            say("+ #$car $drv / $co — $div $cls");
            if ($APPLY) $pdo->prepare("INSERT INTO cars (`" . implode('`,`', array_keys($f)) . "`) VALUES (" . rtrim(str_repeat('?,', count($f)), ',') . ")")->execute(array_values($f));
        }
        // tracker records with this car number: same crew details (used by tracking, alerts and results)
        if ($devCols) {
            $dset = array_filter(['driver_name' => $drv, 'co_driver' => $co, 'class' => $cls, 'car_model' => trim("$make $model"), 'nationality' => 'UG', 'team_name' => $team],
                                 fn($k) => in_array($k, $devCols, true), ARRAY_FILTER_USE_KEY);
            $q = $pdo->prepare("SELECT id FROM devices WHERE car_number = ? AND status = 'active'"); $q->execute([$car]);
            $ids = $q->fetchAll(PDO::FETCH_COLUMN);
            if ($ids && $APPLY) foreach ($ids as $id) $pdo->prepare("UPDATE devices SET " . implode(', ', array_map(fn($k) => "`$k` = ?", array_keys($dset))) . " WHERE id = ?")->execute(array_merge(array_values($dset), [$id]));
            if (!$ids) $noTracker[] = $car;
        }
    }
    if ($noTracker) say("! no active tracker has these car numbers yet (assign them in Devices): #" . implode(', #', $noTracker));
    $others = [];
    foreach ($curCars as $car => $rows) foreach ($rows as $r) if (!in_array((string)$car, $listed, true) && $r['status'] === 'active') $others[] = "#$car {$r['driver_name']}";
    if ($others) {
        if (isset($opt['keep-other-cars'])) say("= left active (not in this entry list): " . implode(', ', $others));
        else { say("~ set inactive (not in this entry list): " . implode(', ', $others)); if ($APPLY) $pdo->exec("UPDATE cars SET status = 'inactive' WHERE status = 'active' AND car_number NOT IN ('" . implode("','", $listed) . "')"); }
    }
}

say("\n" . ($APPLY ? "Done." : "Dry run only. Run again with --apply to make these changes."));
say("TC codes and names follow Draft Itinerary 2 as printed (TC 2C is 'Service D - Out' on the sheet).");
say("TC 7A target says 1:00:00 but its 1st-car time 13:49 is 2:00 after SS7 (11:49) — set to 2:00. Edit in Results admin → Itinerary if wrong.");
