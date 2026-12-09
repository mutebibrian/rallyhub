<?php
/**
 * Sets up the Jinja rally (KCB National Rally Championship) in Rally Hub:
 *   - stages SS1–SS6 (Leg 1, Fri 11 Dec 2026) and SS7–SS9 (Leg 2, Sat 12 Dec 2026)
 *   - the itinerary (time controls + target times) from the new "Draft Itinerary" Leg One + Leg Two (9 Dec)
 *     and "Draft Itinerary 2 CRC - Leg One" (CRC: SS1-SS2 only on Leg 1; full Leg 2 like NRC, confirmed 8 Dec)
 *   - the entry list (31 crews, division and class, start order = entry no.) from the official ENTRY LIST
 *     signed by the Clerk of the Course (generated 7 Dec 2026)
 *   - a "no tracker" record for every crew without a tracker or phone app, so it can still be timed
 *     (TC times, stage starts and finishes, results). It is switched off by itself once a real
 *     tracker is given that car number in Devices.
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
    ['SS3', 'Yaobai Cement 2', 19.40, 1, 3], ['SS4', 'Kcb 1', 12.20, 1, 4],
    ['SS5', 'Yaobai Cement 3', 19.40, 1, 5], ['SS6', 'Walts Auto 3', 23.20, 1, 6],
    ['SS7', 'IUEA 1', 1.80, 2, 1], ['SS8', 'IUEA 2', 1.80, 2, 2],
    ['SS9', 'Kcb Power Stage', 12.00, 2, 3],
];
// leg, code, name, type, target (h:mm, '' = leg start / stage start), 1st car in itinerary, stage code, who runs it, class targets
// who runs it: '' everyone, 'CRC' only CRC, '!CRC' everyone except CRC.
// Source: new "Draft Itinerary" Leg One + Leg Two (received 9 Dec). Assumptions until the Clerk of the Course confirms:
//   6B  target 0:45 (sheet prints 16:29, 15:42 + 0:45 = 16:27)
//   8A  target 1:50 (sheet prints 0:45 but 13:55, and 8B-9B follow from 13:55)
//   9B  target 1:10 (sheet prints 0:10 but 16:52)
//   Kcb Power Stage numbered SS9 / TC 9 (sheet prints SS10 / TC 10, its own footer says SS7-SS9)
//   6D, 6G, 7B have no printed target: taken from the 1st car times (0:02, 0:23, 0:10)
//   CRC: Leg 1 SS1-SS2 then overnight parc ferme at 2D (CRC sheet), Leg 2 everything like NRC (confirmed 8 Dec)
$ITIN = [
    [1, '0',   'Start - Across The Nile Resort',          'tc',      '',     '09:00', null,  '',     ''],
    [1, '1',   'Yaobai Cement 1',                         'tc',      '0:15', '09:15', null,  '',     ''],
    [1, 'SS1', 'Yaobai Cement 1',                         'sc',      '',     '09:17', 'SS1', '',     ''],
    [1, '2',   'Walts Auto 1',                            'tc',      '0:40', '09:57', null,  '',     ''],
    [1, 'SS2', 'Walts Auto 1',                            'sc',      '',     '09:59', 'SS2', '',     ''],
    [1, '2A',  'Regroup - In',                            'regroup', '0:45', '10:44', null,  '',     ''],
    [1, '2B',  'Regroup - OUT / Service D - In',          'service', '0:15', '10:59', null,  '',     ''],
    [1, '2C',  'Service D - Out',                         'service', '0:30', '11:29', null,  '',     'CRC=0:45'],
    [1, '2D',  'Overnight Parc Ferme - In',               'finish',  '0:05', '11:49', null,  'CRC',  ''],
    [1, '3',   'Yaobai Cement 2',                         'tc',      '0:15', '11:44', null,  '!CRC', ''],
    [1, 'SS3', 'Yaobai Cement 2',                         'sc',      '',     '11:46', 'SS3', '!CRC', ''],
    [1, '4',   'Kcb 1',                                   'tc',      '0:40', '12:26', null,  '!CRC', ''],
    [1, 'SS4', 'Kcb 1',                                   'sc',      '',     '12:28', 'SS4', '!CRC', ''],
    [1, '4A',  'Regroup - In',                            'regroup', '0:45', '13:13', null,  '!CRC', ''],
    [1, '4B',  'Regroup - OUT / Service E - In',          'service', '0:15', '13:28', null,  '!CRC', ''],
    [1, '4C',  'Service E - Out',                         'service', '0:30', '13:58', null,  '!CRC', ''],
    [1, '5',   'Yaobai Cement 3',                         'tc',      '0:15', '14:13', null,  '!CRC', ''],
    [1, 'SS5', 'Yaobai Cement 3',                         'sc',      '',     '14:15', 'SS5', '!CRC', ''],
    [1, '6',   'Walts Auto 3',                            'tc',      '0:40', '14:55', null,  '!CRC', ''],
    [1, 'SS6', 'Walts Auto 3',                            'sc',      '',     '14:57', 'SS6', '!CRC', ''],
    [1, '6A',  'Service F - In',                          'service', '0:45', '15:42', null,  '!CRC', ''],
    [1, '6B',  'Service Out / Overnight Parc Ferme - In', 'finish',  '0:45', '16:27', null,  '!CRC', ''],
    [2, '6C',  'Start - Across The Nile Resort',          'tc',      '',     '09:00', null,  '',     ''],
    [2, '6D',  'Service F - In',                          'service', '0:02', '09:02', null,  '',     ''],
    [2, '6E',  'Service F - Out',                         'service', '0:15', '09:17', null,  '',     ''],
    [2, '6F',  'Parc Ferme 1 - Regroup - In',             'regroup', '0:20', '09:37', null,  '',     ''],
    [2, '6G',  'Regroup - Out',                           'regroup', '0:23', '10:00', null,  '',     ''],
    [2, '7',   'IUEA 1',                                  'tc',      '0:03', '10:03', null,  '',     ''],
    [2, 'SS7', 'IUEA 1',                                  'sc',      '',     '10:05', 'SS7', '',     ''],
    [2, '7A',  'Parc Ferme 1 - Regroup - In',             'regroup', '1:45', '11:50', null,  '',     ''],
    [2, '7B',  'Regroup - Out',                           'regroup', '0:10', '12:00', null,  '',     ''],
    [2, '8',   'IUEA 2',                                  'tc',      '0:03', '12:03', null,  '',     ''],
    [2, 'SS8', 'IUEA 2',                                  'sc',      '',     '12:05', 'SS8', '',     ''],
    [2, '8A',  'Regroup - In',                            'regroup', '1:50', '13:55', null,  '',     ''],
    [2, '8B',  'Regroup - Out / Service H - In',          'service', '0:15', '14:10', null,  '',     ''],
    [2, '8C',  'Service H - Out',                         'service', '0:30', '14:40', null,  '',     ''],
    [2, '9',   'Kcb Power Stage',                         'tc',      '0:15', '14:55', null,  '',     ''],
    [2, 'SS9', 'Kcb Power Stage',                         'sc',      '',     '14:57', 'SS9', '',     ''],
    [2, '9A',  'Service I - In',                          'service', '0:45', '15:42', null,  '',     ''],
    [2, '9B',  'Service I - Out / End Parc Ferme',        'finish',  '1:10', '16:52', null,  '',     ''],
];
// start no., team, car no., driver, co-driver, make, model, division, class
$ENTRY = [   // official ENTRY LIST, Clerk of the Course, generated 7 Dec 2026 (31 crews); entry no. = start order (CRC first)
    [1,  '',                           '110', 'Mustapha KANAKULYA',     'TBA',                        'Subaru',     'Impreza',                '',      'CRC'],
    [2,  'Asiimwe Doreen',             '72',  'Doreen ASIIMWE',         'Isabirye EDGAR',             'Toyota',     'Corolla FX',             '',      'CRC'],
    [3,  '',                           '64',  'Samuel SEKANDI',         'Shainah KOBUSINGYE BOONA',   'Toyota',     'Celica',                 '',      'CRC'],
    [4,  'Serenity Resort Rally Team', '62',  'Mubiru Bernard SANDE',   'Hassan KATEREGGA',           'Toyota',     'FX',                     '',      'CRC'],
    [5,  'Munyegera',                  '63',  'Geofrey MUYENGERA',      'Saul MUKOSE',                'Subaru',     'Impreza',                '',      'CRC'],
    [6,  'Segamu 14 Racing',           '69',  'Sharif Hussein MUYANJA', 'Edward KIYINGI',             'Mitsubishi', 'Lancer',                 '',      'CRC'],
    [7,  'Bigbangracing',              '67',  'Dennis Karenzi BAHIZI',  'Shaun BAHIZI',               'Subaru',     'GC8',                    '',      'CRC'],
    [8,  'TUKO PAMOJA',                '28',  'Ismael LULE',            'Nabira DOREEN',              'VW',         'Polo Protol',            'Div 2', 'SPV'],
    [9,  'HAJJ RALLY TEAM',            '96',  'Hajj Ahmed SENYONJO',    'Keneth KAVUMA',              'Toyota',     'Corolla',                'Div 2', '2WD'],
    [10, 'Black Yellow Red',           '26',  'Odeon Niwagaba TUMWEBAZE','Mukuye HUSSEIN',            'Toyota',     'Altezza',                'Div 2', '2WD'],
    [11, 'GASEMBA RALLY TEAM',         '75',  'Salim Gasemba WAISWA',   'Prosperous NAMARA',          'Subaru',     'Impreza WRX',            'Div 2', 'S'],
    [12, '',                           '23',  'Edward KIRUMIRA',        'Ronald BUKENYA',             'Toyota',     'Runx',                   'Prem',  '2WD'],
    [13, 'Nagawa Dianah',              '11',  'Julius SEMAMBO',         'Nagawa DIANA',               'Toyota',     'Corolla Sprinter',       'Prem',  '2WD'],
    [14, '',                           '19',  'Ibrahim LUBEGA',         'TBA',                        'Toyota',     'Corolla FX',             'Div 1', '2WD'],
    [15, 'RTM FONG',                   '38',  'Godfrey NSEREKO',        'Johnbosco MUSISI',           'Toyota',     'Etios',                  'Div 2', '2WD'],
    [16, 'Team 444',                   '45',  'Ahmed Kinobe KATEETE',   'Morgan SSERUGGA',            'Subaru',     'N12B',                   'Div 2', 'N'],
    [17, 'Ali Motorsports',            '58',  'Muhammed Ali ASHRAF',    'Muhammed ANEES',             'Subaru',     'Impreza',                'Div 2', 'RC2'],
    [18, 'BISANYIRIZO',                '24',  'Isaac SSOZI',            'Jafari LUKENGE',             'Subaru',     'Impreza (GD)',           'Div 1', '4WD'],
    [19, 'Walts Rally Team',           '44',  'Walter KIBANDE',         'Duncan KATUMBA',             'Subaru',     'Impreza',                'Div 2', 'N'],
    [20, 'KAWUNYEMU Rally team',       '15',  'Samuel Kasozi BWETE',    'Uarban MULINDWA',            'Subaru',     'Wagon',                  'Div 1', 'RC2'],
    [21, 'HK Rally Team',              '9',   'Haruna KATAZZA',         'David Kent Dave MWESIGWA',   'Subaru',     'Impreza',                'Prem',  'N'],
    [22, 'KCB RALLY TEAM',             '25',  'Oscar NTAMBI',           'Luggya PIUS',                'Mitsubishi', 'Evo X',                  'Div 1', 'RC2'],
    [23, '',                           '50',  'Byron RUGOMOKA',         'Mawanda HAKIM',              'Mitsubishi', 'Lancer Evo X',           'Prem',  'N'],
    [24, 'KCB Nash rally team',        '21',  'Nasser MUTEBI',          'Emmanuel MUGULUSI',          'Mitsubishi', 'Lancer Evolution IX',    'Prem',  'SPV'],
    [25, 'MATAYO RALLY TEAM',          '100', 'Jonas Matayo KANSIIME',  'Eva Louise WEIKAMP',         'Mitsubishi', 'Evo VIII',               'Div 1', 'S'],
    [26, 'segamu14racing',             '14',  'Musa SSEGAABWE',         'Mathias KIYEGGA',            'Skoda',      'Fabia RS',               'Prem',  'SPV'],
    [27, 'MOIL RALLY TEAM',            '17',  'Yasin NASSER',           'Ali KATUMBA',                'Ford',       'Fiesta',                 'Prem',  'RC2'],
    [28, '',                           '108', 'Moses LUMALA',           'Moses MATOVU',               'Ford',       'Fiesta',                 'Prem',  'SPV'],
    [29, 'Mafu mafu',                  '4',   'Ponsiano LWAKATAKA',     'Paul MUSAAZI',               'VW',         'Polo 2018',              'Prem',  'SPV'],
    [30, '',                           '03',  'Duncan MUBIRU',          'Lwanga HAMUZA',              'Ford',       'Fiesta',                 'Prem',  'SPV'],
    [31, 'IUEA',                       '20',  'Hassan ALWI',            'Nsubuga MUSA',               'Ford',       'ERM Fiesta Proto',       'Div 1', 'SPV'],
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
        $wasCancelled = ($r['status'] ?? '') === 'cancelled';
        $same = !$wasCancelled && $r['section_name'] === $name && abs((float)$r['distance_km'] - $km) < 0.001 && (int)$r['day_number'] === $leg && (int)$r['sort_order'] === $ord;
        say(($same ? '= ' : '~ ') . "$code $name, $km km, leg $leg" . ($same ? '' : "  (was: {$r['section_name']}, {$r['distance_km']} km, leg {$r['day_number']}, order {$r['sort_order']}" . ($wasCancelled ? ', cancelled -> back in' : '') . ")"));
        if (!$same && $APPLY) {
            $pdo->prepare("UPDATE rally_sections SET section_name = ?, distance_km = ?, day_number = ?, sort_order = ? WHERE id = ?")->execute([$name, $km, $leg, $ord, $r['id']]);
            if ($wasCancelled) $pdo->prepare("UPDATE rally_sections SET status = 'active' WHERE id = ?")->execute([$r['id']]);
        }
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
    [$leg, $code, $name, $type, $tg, $plan, $ss, $who, $ctg] = $row; $ord++;
    $tgs = $tg === '' ? null : ((int)explode(':', $tg)[0] * 3600 + (int)explode(':', $tg)[1] * 60);
    $sid = $ss ? ($secId[$ss] ?? null) : null;
    $r = $curTc[$code] ?? null;
    $want = ['tc_name' => $name, 'tc_type' => $type, 'leg' => $leg, 'sort_order' => $ord * 10, 'target_seconds' => $tgs, 'plan_due' => $plan . ':00', 'section_id' => $sid, 'leg_date' => $LEG_DATE[$leg], 'classes' => $who, 'class_targets' => $ctg];
    $k = !$r ? '+' : '=';
    if ($r) foreach ($want as $f => $v) if ((string)($r[$f] ?? '') !== (string)$v) { $k = '~'; break; }
    $n[$k]++;
    if ($k !== '=') say("$k $code $name" . ($tg !== '' ? " (target $tg" . ($ctg ? ", $ctg" : '') . ")" : '') . " — 1st car $plan" . ($who ? "  [" . ($who[0] === '!' ? 'all except ' . substr($who, 1) : "only $who") . "]" : ''));
    if ($APPLY && $k !== '=') {
        if ($r) $pdo->prepare("UPDATE rally_time_controls SET tc_name=?, tc_type=?, leg=?, sort_order=?, target_seconds=?, plan_due=?, section_id=?, leg_date=?, classes=?, class_targets=? WHERE id=?")->execute(array_merge(array_values($want), [$r['id']]));
        else $pdo->prepare("INSERT INTO rally_time_controls (event_id, tc_code, tc_name, tc_type, leg, sort_order, target_seconds, plan_due, section_id, leg_date, classes, class_targets) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)")->execute(array_merge([$eid, $code], array_values($want)));
    }
}
say("  {$n['+']} new, {$n['~']} changed, {$n['=']} unchanged");
// controls from an older itinerary (e.g. 4D-4G): removed, unless times were recorded at them
foreach ($curTc as $code => $r) {
    if (in_array((string)$code, array_map('strval', array_column($ITIN, 1)), true)) continue;
    $tid = (int)$r['id'];
    $nt = $hasT("SELECT COUNT(*) FROM rally_tc_entries WHERE tc_id = ? AND actual_time IS NOT NULL", $tid) + $hasT("SELECT COUNT(*) FROM rhl_tc_times WHERE tc_id = ? AND (arrival_time IS NOT NULL OR departure_time IS NOT NULL)", $tid);
    if ($nt && !isset($opt['force-remove'])) { say("! TC $code {$r['tc_name']} is not in this itinerary but has $nt recorded time(s) — kept. Add --force-remove to remove it anyway."); continue; }
    say("- TC $code {$r['tc_name']} removed (not in this itinerary" . ($nt ? "; its $nt recorded time(s) are removed too" : '') . ")");
    if ($APPLY) {
        foreach (["DELETE FROM rally_tc_entries WHERE tc_id = ?", "DELETE FROM rhl_tc_times WHERE tc_id = ?", "DELETE FROM rally_time_controls WHERE id = ?"] as $sql) { try { $pdo->prepare($sql)->execute([$tid]); } catch (Throwable $e) {} }
    }
}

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
    // Crews without a tracker: a "no tracker" record (IMEI NOTRACKER-<car>) so they are listed for timing and results.
    // When a real tracker or phone app has the car number, the no-tracker record is switched off (no double entries).
    if ($devCols) {
        foreach ($ENTRY as [$no, $team, $car, $drv, $co, $make, $model, $div, $cls]) {
            $ph = "NOTRACKER-$car";
            $q = $pdo->prepare("SELECT id, imei, status FROM devices WHERE car_number = ?"); $q->execute([$car]);
            $real = 0; $phRow = null;
            foreach ($q->fetchAll() as $d) { if ($d['imei'] === $ph) $phRow = $d; elseif ($d['status'] === 'active') $real++; }
            if ($real) {
                if ($phRow && $phRow['status'] === 'active') { say("~ #$car has a tracker now: its no-tracker record is switched off"); if ($APPLY) $pdo->prepare("UPDATE devices SET status = 'inactive' WHERE id = ?")->execute([$phRow['id']]); }
                continue;
            }
            $f = array_filter(['imei' => $ph, 'driver_name' => $drv, 'co_driver' => $co, 'vehicle_name' => trim("$make $model"), 'car_model' => trim("$make $model"),
                               'car_number' => $car, 'team_name' => $team, 'class' => $cls, 'nationality' => 'UG', 'status' => 'active'],
                              fn($k) => in_array($k, $devCols, true), ARRAY_FILTER_USE_KEY);
            if ($phRow) {
                if ($phRow['status'] !== 'active') say("+ #$car no tracker: listed for timing again");
                if ($APPLY) $pdo->prepare("UPDATE devices SET " . implode(', ', array_map(fn($k) => "`$k` = ?", array_keys($f))) . " WHERE id = ?")->execute(array_merge(array_values($f), [$phRow['id']]));
            } else {
                say("+ #$car $drv: no tracker yet — added for timing (stage and TC times can be captured)");
                if ($APPLY) {
                    if (in_array('created_at', $devCols, true)) $f['created_at'] = date('Y-m-d H:i:s');
                    $idCol = $pdo->query("SHOW COLUMNS FROM devices LIKE 'id'")->fetch();
                    if ($idCol && stripos((string)$idCol['Extra'], 'auto_increment') === false) $f = ['id' => (int)$pdo->query("SELECT COALESCE(MAX(id), 0) + 1 FROM devices")->fetchColumn()] + $f;
                    $pdo->prepare("INSERT INTO devices (`" . implode('`,`', array_keys($f)) . "`) VALUES (" . rtrim(str_repeat('?,', count($f)), ',') . ")")->execute(array_values($f));
                }
            }
        }
        // no-tracker records of cars no longer on the entry list
        foreach ($pdo->query("SELECT id, car_number FROM devices WHERE imei LIKE 'NOTRACKER-%' AND status = 'active'")->fetchAll() as $d)
            if (!in_array((string)$d['car_number'], $listed, true)) { say("- #{$d['car_number']} no-tracker record switched off (not on the entry list)"); if ($APPLY) $pdo->prepare("UPDATE devices SET status = 'inactive' WHERE id = ?")->execute([$d['id']]); }
    }
    $others = [];
    foreach ($curCars as $car => $rows) foreach ($rows as $r) if (!in_array((string)$car, $listed, true) && $r['status'] === 'active') $others[] = "#$car {$r['driver_name']}";
    if ($others) {
        if (isset($opt['keep-other-cars'])) say("= left active (not in this entry list): " . implode(', ', $others));
        else { say("~ set inactive (not in this entry list): " . implode(', ', $others)); if ($APPLY) $pdo->exec("UPDATE cars SET status = 'inactive' WHERE status = 'active' AND car_number NOT IN ('" . implode("','", $listed) . "')"); }
    }
}

say("\n" . ($APPLY ? "Done." : "Dry run only. Run again with --apply to make these changes."));
say("Itinerary: new Draft Itinerary Leg One + Leg Two (9 Dec). CRC runs SS1-SS2 on Leg 1 (2C target 0:45, finish at 2D), then the full Leg 2.");
say("Capture the first CRC car's start at TC 0 separately: CRC and the main field each follow their own first car.");
say("To confirm with the Clerk of the Course: 6B 0:45 (sheet 16:29), 8A 1:50 (sheet prints 0:45), 9B 1:10 (sheet prints 0:10), Power Stage = SS9 (sheet SS10).");
say("Stage roads changed (SS4 = Kcb, SS6 = Walts Auto): run tools/set_stage_route.php again for SS2/SS6 and SS4/SS9.");
