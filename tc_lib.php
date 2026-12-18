<?php
/**
 * tc_lib.php — time controls (TC) and road-section penalties, 2026 FMU NCR.
 *
 * Itinerary: rally_time_controls (one row per control, in order, per leg).
 *   target_seconds  allowed time from the reference before it (NULL = leg start: no due time)
 *   tc_type 'sc'    stage start (section_id = the stage). Not penalised here; it is the
 *                   reference for the next TC (Art. 44.2.6: "special stage start time")
 *   plan_due        first-car time printed in the itinerary (for information only)
 *   early_ok        early check-in allowed without penalty (Art. 44.2.11, only if the SR say so)
 *   classes         who runs this control: '' everyone, 'CRC' only cars of class CRC, '!CRC' everyone except CRC
 *                   (several: 'CRC,HIST' / '!CRC,HIST'). A car simply skips controls it does not run.
 *   class_targets   a different target time for a class, e.g. 'CRC=0:45' (several separated by ';')
 *                   When a leg has class-specific controls, each of those classes starts its own chain at the
 *                   leg start (its own first car), e.g. CRC starting at 9:00 and the main field at 10:00.
 *
 * Due times are NOT taken from the printed itinerary: for each car,
 *   due = its actual time at the previous control (or its actual stage start), to the minute,
 *         + target time,
 * so when the start is delayed every due time moves with it.
 *
 * Actual times, best source first:
 *   1. rally_tc_entries   – typed by the results team from the time cards (admin_results.php)
 *   2. stage start only:  rhl_start_times (marshal app), then section_times.start_time
 *   3. rhl_tc_times       – TC marshal screen (tc_live.php)
 *
 * Penalties (Art. 44.2.10): late 10 s per minute, early 1 min per minute.
 * Maximum lateness (Art. 45.1): over 15 min at one control or over 30 min in total -> retired at that control;
 * lateness penalty counted as 30 min (5 min). The 30-minute total counts over the WHOLE RALLY when
 * RH_TC_TOTAL_WHOLE_RALLY is true (Jinja 2026 itinerary: "30 minutes for the whole rally", confirmed by the
 * organiser), else per leg (NCR: "between two overnight regroups"). A car retired in one leg that restarts
 * the next (Art. 54) starts counting again from zero.
 */

const RH_TC_LATE_PER_MIN   = 10;
const RH_TC_EARLY_PER_MIN  = 60;
const RH_TC_MAX_ONE_MIN    = 15;
const RH_TC_MAX_TOTAL_MIN  = 30;
const RH_TC_TOTAL_WHOLE_RALLY = true;   // 30-min total over the whole rally (false: per leg)

function rh_tc_schema(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $pdo->exec("CREATE TABLE IF NOT EXISTS rally_time_controls (
        id          INT AUTO_INCREMENT PRIMARY KEY,
        event_id    INT NOT NULL,
        tc_code     VARCHAR(20) NOT NULL,
        tc_name     VARCHAR(100) NOT NULL,
        tc_type     ENUM('tc','sc','ff','service','regroup','finish') DEFAULT 'tc',
        leg         INT DEFAULT 1,
        sort_order  INT NOT NULL DEFAULT 0,
        created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_event_code (event_id, tc_code),
        INDEX idx_event (event_id)
    )");
    $have = $pdo->query("SHOW COLUMNS FROM rally_time_controls")->fetchAll(PDO::FETCH_COLUMN);
    $add = ['target_seconds' => 'INT NULL', 'plan_due' => 'TIME NULL', 'early_ok' => 'TINYINT NOT NULL DEFAULT 0',
            'section_id' => 'INT NULL', 'leg_date' => 'DATE NULL', 'start_interval' => 'INT NULL',
            'classes' => "VARCHAR(60) NOT NULL DEFAULT ''", 'class_targets' => "VARCHAR(120) NOT NULL DEFAULT ''"];
    foreach ($add as $c => $def) if (!in_array($c, $have, true)) $pdo->exec("ALTER TABLE rally_time_controls ADD COLUMN `$c` $def");
    $pdo->exec("CREATE TABLE IF NOT EXISTS rally_tc_entries (
        id          INT AUTO_INCREMENT PRIMARY KEY,
        event_id    INT NOT NULL,
        tc_id       INT NOT NULL,
        car_number  VARCHAR(10) NOT NULL,
        actual_time DATETIME NULL,
        waived      TINYINT NOT NULL DEFAULT 0,
        note        VARCHAR(120) NOT NULL DEFAULT '',
        entered_by  VARCHAR(60) NOT NULL DEFAULT '',
        updated_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_tc_car (tc_id, car_number),
        KEY idx_ev (event_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $done = true;
}

/** Controls of an event in itinerary order (leg, sort_order). Each gets 'date' (the leg's day). */
function rh_tc_controls(PDO $pdo, int $eventId): array {
    rh_tc_schema($pdo);
    $q = $pdo->prepare("SELECT * FROM rally_time_controls WHERE event_id = ? ORDER BY leg, sort_order, id");
    $q->execute([$eventId]);
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    $ev = $pdo->prepare("SELECT event_date FROM rally_events WHERE id = ?"); $ev->execute([$eventId]);
    $evDate = $ev->fetchColumn() ?: date('Y-m-d');
    foreach ($rows as &$c) {
        $c['date'] = $c['leg_date'] ?: date('Y-m-d', strtotime($evDate . ' +' . max(0, (int)$c['leg'] - 1) . ' day'));
        $c['is_start'] = $c['tc_type'] !== 'sc' && $c['target_seconds'] === null;
        $c['classes'] = strtoupper(trim((string)($c['classes'] ?? '')));
        $c['class_targets'] = (string)($c['class_targets'] ?? '');
    }
    return $rows;
}

/** Class of every car in the entry list: [car_number => 'CRC', ...] (upper case). */
function rh_tc_car_classes(PDO $pdo): array {
    $o = [];
    try { foreach ($pdo->query("SELECT car_number, class_category FROM cars WHERE status = 'active'")->fetchAll(PDO::FETCH_ASSOC) as $r) $o[trim((string)$r['car_number'])] = strtoupper(trim((string)$r['class_category'])); } catch (Throwable $e) {}
    return $o;
}

/** Classes named in a control's 'classes' field, and whether the list is "everyone except". */
function rh_tc_class_list(array $c): array {
    $s = $c['classes'] ?? ''; $not = $s !== '' && $s[0] === '!';
    $list = array_values(array_filter(array_map('trim', explode(',', ltrim($s, '!')))));
    return [$list, $not];
}

/** Does a car of this class run this control? */
function rh_tc_runs(array $c, string $cls): bool {
    [$list, $not] = rh_tc_class_list($c);
    if (!$list) return true;
    return $not ? !in_array($cls, $list, true) : in_array($cls, $list, true);
}

/** Target time (seconds) for a car of this class: its class target if the control has one, else the control's. */
function rh_tc_target(array $c, string $cls): ?int {
    if ($cls !== '' && ($c['class_targets'] ?? '') !== '') {
        foreach (explode(';', $c['class_targets']) as $part) {
            [$k, $v] = array_pad(array_map('trim', explode('=', $part, 2)), 2, '');
            if (strtoupper($k) === $cls && preg_match('/^(\d+):(\d{2})$/', $v, $m)) return (int)$m[1] * 3600 + (int)$m[2] * 60;
        }
    }
    return $c['target_seconds'] === null ? null : (int)$c['target_seconds'];
}

/** Classes that run their own itinerary in a leg (named in any control's 'classes' of that leg). */
function rh_tc_leg_groups(array $controls, $leg): array {
    $g = [];
    foreach ($controls as $c) if ($c['leg'] == $leg) foreach (rh_tc_class_list($c)[0] as $k) $g[$k] = true;
    return array_keys($g);
}

/** Do two controls share at least one possible class of car (so one can follow the other in a car's chain)? */
function rh_tc_compatible(array $a, array $b): bool {
    [$la, $na] = rh_tc_class_list($a); [$lb, $nb] = rh_tc_class_list($b);
    if (!$la || !$lb) return true;
    if (!$na && !$nb) return (bool)array_intersect($la, $lb);
    if ($na && $nb) return true;
    [$inc, $exc] = $na ? [$lb, $la] : [$la, $lb];
    return (bool)array_diff($inc, $exc);
}

/** The control before $controls[$i] in the same leg that a car running $controls[$i] also ran, or null. */
function rh_tc_prev(array $controls, int $i): ?array {
    $c = $controls[$i];
    for ($j = $i - 1; $j >= 0 && $controls[$j]['leg'] == $c['leg']; $j--) if (rh_tc_compatible($controls[$j], $c)) return $controls[$j];
    return null;
}

/** Actual times: [control_id][car_number] => ['ts' => int|null, 'src' => string, 'waived' => bool, 'note' => string] */
function rh_tc_actuals(PDO $pdo, int $eventId, array $controls): array {
    $out = []; $byId = []; $scBySection = [];
    foreach ($controls as $c) { $byId[(int)$c['id']] = $c; if ($c['tc_type'] === 'sc' && $c['section_id']) $scBySection[(int)$c['section_id']][] = (int)$c['id']; }
    $put = function ($cid, $car, $time, $src) use (&$out) {
        $car = trim((string)$car);
        if ($car === '' || !$time || isset($out[$cid][$car]['ts'])) return;
        $ts = strtotime((string)$time); if (!$ts) return;
        $out[$cid][$car] = ['ts' => $ts, 'src' => $src, 'waived' => $out[$cid][$car]['waived'] ?? false, 'note' => $out[$cid][$car]['note'] ?? ''];
    };
    // 1. typed from the time cards
    $q = $pdo->prepare("SELECT tc_id, car_number, actual_time, waived, note FROM rally_tc_entries WHERE event_id = ?");
    $q->execute([$eventId]);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $cid = (int)$r['tc_id']; $car = trim($r['car_number']);
        $out[$cid][$car] = ['ts' => null, 'src' => '', 'waived' => (bool)$r['waived'], 'note' => (string)$r['note']];
        if ($r['actual_time']) $out[$cid][$car] = ['ts' => strtotime($r['actual_time']), 'src' => 'time card'] + $out[$cid][$car];
    }
    // 2. stage starts captured by the system
    if ($scBySection) {
        $in = implode(',', array_keys($scBySection));
        try {
            foreach ($pdo->query("SELECT rhs.rally_section_id AS sid, s.car_number, s.start_time FROM rhl_start_times s JOIN rhl_sections rhs ON rhs.id = s.section_id WHERE rhs.rally_section_id IN ($in) ORDER BY s.start_time")->fetchAll(PDO::FETCH_ASSOC) as $r)
                foreach ($scBySection[(int)$r['sid']] as $scid) $put($scid, $r['car_number'], $r['start_time'], 'marshal app');
        } catch (Throwable $e) {}
        try {
            $q = $pdo->prepare("SELECT st.section_id AS sid, COALESCE(d.car_number, c.car_number) AS car_number, st.start_time
                FROM section_times st LEFT JOIN devices d ON d.id = st.device_id
                LEFT JOIN cars c ON st.device_id > 10000 AND c.id = st.device_id - 10000
                WHERE st.event_id = ? AND st.section_id IN ($in) AND st.start_time IS NOT NULL");
            $q->execute([$eventId]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) foreach ($scBySection[(int)$r['sid']] as $scid) $put($scid, $r['car_number'], $r['start_time'], 'start app');
        } catch (Throwable $e) {}
    }
    // 3. TC marshal screen
    try {
        $q = $pdo->prepare("SELECT t.tc_id, d.car_number, t.arrival_time, t.departure_time FROM rhl_tc_times t JOIN devices d ON d.id = t.device_id WHERE t.event_id = ?");
        $q->execute([$eventId]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $c = $byId[(int)$r['tc_id']] ?? null; if (!$c) continue;
            $t = $c['tc_type'] === 'sc' ? ($r['departure_time'] ?: $r['arrival_time']) : ($r['arrival_time'] ?: $r['departure_time']);
            $put((int)$r['tc_id'], $r['car_number'], $t, 'TC screen');
        }
    } catch (Throwable $e) {}
    return $out;
}

/** Gap between the TC before a stage and its start: as in the itinerary (e.g. TC1 10:15 -> SS1 10:17 = 2 min), else 3 min (Art. 44.3.1). */
function rh_tc_ss_gap(?array $prev, array $sc): int {
    if ($prev && !empty($prev['plan_due']) && !empty($sc['plan_due'])) {
        $g = strtotime('2000-01-01 ' . $sc['plan_due']) - strtotime('2000-01-01 ' . $prev['plan_due']);
        if ($g > 0 && $g <= 900) return $g;
    }
    return 180;
}

/** Start order (start number / seeding) from the entry list: [car_number => position]. */
function rh_tc_start_order(PDO $pdo): array {
    $o = [];
    try {
        $rows = $pdo->query("SELECT car_number, seeding_number FROM cars WHERE status = 'active' ORDER BY (seeding_number IS NULL OR seeding_number = 0), seeding_number, CAST(car_number AS UNSIGNED)")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $i => $r) $o[trim((string)$r['car_number'])] = $i;
    } catch (Throwable $e) {}
    return $o;
}

/**
 * Start times follow the FIRST CAR'S START AS CAPTURED by the system (time card, TC screen, start marshal app),
 * never the itinerary's 1st-car time. This applies to every start: the leg starts (e.g. TC 0, 4E) and every
 * special stage start (SS1, SS2 ...). A car without its own captured start gets
 *   start of the car captured before it in the running order + the start interval (default 1 min) per car,
 * and, at a stage start, never earlier than its own check-in at the TC before + the itinerary's TC-to-start gap (2 min here; 3 min if none, Art. 44.3.1).
 * Running order: leg start = start order (entry list); stage start = order of check-in at the TC before.
 * A car whose own start is captured always keeps it, and the cars after it follow it.
 */
function rh_tc_fill_leg_starts(PDO $pdo, array $controls, array &$act): void {
    $start = null; $cls = rh_tc_car_classes($pdo);
    foreach ($controls as $i => $c) {
        $isSc = $c['tc_type'] === 'sc';
        if (empty($c['is_start']) && !$isSc) continue;
        $cid = (int)$c['id'];
        $hasCaptured = false; foreach ($act[$cid] ?? [] as $a) if ($a['ts'] !== null) { $hasCaptured = true; break; }
        if (!$hasCaptured) continue;   // nothing captured yet at this start: nothing worked out
        $start ??= rh_tc_start_order($pdo);
        $gap = $c['start_interval'] !== null && $c['start_interval'] !== '' ? max(0, (int)$c['start_interval']) : 60;
        $prev = rh_tc_prev($controls, $i);
        if ($isSc && $prev) {
            // order of check-in at the TC before (ties: start order); cars not checked in there are not worked out
            $pid = (int)$prev['id']; $order = [];
            foreach ($act[$pid] ?? [] as $car => $a) if ($a['ts'] !== null) $order[(string)$car] = [$a['ts'], $start[(string)$car] ?? 9999];
            foreach ($act[$cid] as $car => $a) if ($a['ts'] !== null && !isset($order[(string)$car])) $order[(string)$car] = [$a['ts'] - rh_tc_ss_gap($prev, $c), $start[(string)$car] ?? 9999];
            uasort($order, fn($x, $y) => $x <=> $y);
            $ssGap = rh_tc_ss_gap($prev, $c);
            $cars = array_keys($order); $minStart = fn($car) => intdiv($order[$car][0], 60) * 60 + $ssGap;
        } else {
            if (!$start) continue;
            $cars = array_keys($start); $minStart = fn($car) => null;
        }
        // each class with its own itinerary in this leg (e.g. CRC) is a separate running order with its own first car
        $groups = rh_tc_leg_groups($controls, $c['leg']);
        $grp = fn($car) => in_array($cls[$car] ?? '', $groups, true) ? $cls[$car] : '';
        $last = [];   // start time of the car before in the running order, per group
        foreach ($cars as $car) {
            $car = (string)$car;
            if (!rh_tc_runs($c, $cls[$car] ?? '')) continue;
            $gk = $grp($car);
            $a = $act[$cid][$car] ?? null;
            if ($a && $a['ts'] !== null) { $last[$gk] = $a['ts']; continue; }
            if (!isset($last[$gk])) continue;   // before the first captured car of its group: not worked out
            $ts = $last[$gk] + $gap; $min = $minStart($car); if ($min !== null && $ts < $min) $ts = $min;
            $act[$cid][$car] = ['ts' => $ts, 'src' => 'from 1st car', 'waived' => $a['waived'] ?? false, 'note' => $a['note'] ?? ''];
            $last[$gk] = $ts;
        }
    }
}

/**
 * Bring the TC marshal screen (rhl_tc_times) in line: due times from each car's actual times
 * (leg start = first car's captured start), status and NCR penalty (Art. 44.2.10, whole minutes).
 */
function rh_tc_sync_live(PDO $pdo, int $eventId): void {
    try {
        $dev = [];
        foreach ($pdo->query("SELECT id, car_number FROM devices WHERE status = 'active'")->fetchAll(PDO::FETCH_ASSOC) as $d) $dev[trim((string)$d['car_number'])] = (int)$d['id'];
        if (!$dev) return;
        $TC = rh_tc_compute($pdo, $eventId, array_keys($dev));
        $byId = []; foreach ($TC['controls'] as $c) $byId[(int)$c['id']] = $c;
        $up = $pdo->prepare("INSERT INTO rhl_tc_times (event_id, tc_id, device_id, due_arrival, arrival_status, arrival_penalty_sec) VALUES (?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE due_arrival = VALUES(due_arrival),
                arrival_status = IF(arrival_status IN ('dnf','dsq'), arrival_status, VALUES(arrival_status)),
                arrival_penalty_sec = IF(arrival_status IN ('dnf','dsq'), arrival_penalty_sec, VALUES(arrival_penalty_sec))");
        foreach ($TC['grid'] as $car => $g) {
            $did = $dev[(string)$car] ?? null; if (!$did) continue;
            foreach ($g as $cid => $cell) {
                $c = $byId[$cid] ?? null; if (!$c || $c['tc_type'] === 'sc') continue;
                $due = $c['is_start'] ? $cell['actual'] : $cell['due'];
                if ($due === null) continue;
                $st = 'pending';
                if ($cell['actual'] !== null && !$c['is_start']) $st = $cell['diff'] > 0 ? 'late' : ($cell['diff'] < 0 && !$c['early_ok'] ? 'early' : 'ok');
                elseif ($c['is_start'] && $cell['src'] !== 'from 1st car') $st = 'ok';
                $up->execute([$eventId, $cid, $did, date('Y-m-d H:i:s', $due), $st, (int)$cell['pen']]);
            }
        }
    } catch (Throwable $e) { error_log('[tc sync] ' . $e->getMessage()); }
}

/** Stage a control's penalty is filed under: the next stage of the same leg, else the stage before it. */
function rh_tc_attach_sections(array $controls, ?string $cls = null): array {
    $map = [];
    // with a class: only stages that class runs (a CRC penalty at 2A goes under SS2, not SS3)
    $ok = fn($x, $c) => $cls === null ? rh_tc_compatible($x, $c) : rh_tc_runs($x, $cls);
    foreach ($controls as $i => $c) {
        $sid = null;
        for ($j = $i + 1; $j < count($controls) && $controls[$j]['leg'] == $c['leg']; $j++) if ($controls[$j]['tc_type'] === 'sc' && $controls[$j]['section_id'] && $ok($controls[$j], $c)) { $sid = (int)$controls[$j]['section_id']; break; }
        if (!$sid) for ($j = $i - 1; $j >= 0 && $controls[$j]['leg'] == $c['leg']; $j--) if ($controls[$j]['tc_type'] === 'sc' && $controls[$j]['section_id'] && $ok($controls[$j], $c)) { $sid = (int)$controls[$j]['section_id']; break; }
        $map[(int)$c['id']] = $sid;
    }
    return $map;
}

/**
 * Works out every car's due time, lateness and penalty at every control.
 * $cars: car numbers to include (others with a recorded time are added).
 * Returns ['controls'=>[], 'grid'=>[car][control_id]=>cell, 'penalties'=>[], 'maxlate'=>[car=>cell]]
 * cell: ref, due, actual, src, waived, note, diff (minutes, + late / - early), pen (s), rule, flag
 */
function rh_tc_compute(PDO $pdo, int $eventId, array $cars = []): array {
    $controls = rh_tc_controls($pdo, $eventId);
    $res = ['controls' => $controls, 'grid' => [], 'penalties' => [], 'maxlate' => [], 'maxlate_all' => []];
    if (!$controls) return $res;
    $act = rh_tc_actuals($pdo, $eventId, $controls);
    rh_tc_fill_leg_starts($pdo, $controls, $act);
    foreach ($act as $cid => $rows) foreach ($rows as $car => $a) if (!in_array((string)$car, $cars, true)) $cars[] = (string)$car;
    $cls = rh_tc_car_classes($pdo);
    $attachBy = [];
    foreach ($cars as $car) {
        $car = (string)$car; $ref = null; $leg = null; $lateTotal = 0; $latePen = 0; $out = false; $k = $cls[$car] ?? '';
        $attach = $attachBy[$k] ??= rh_tc_attach_sections($controls, $k);
        foreach ($controls as $c) {
            $cid = (int)$c['id'];
            if (!rh_tc_runs($c, $k)) continue;   // not in this car's itinerary (e.g. CRC's shorter Leg 1)
            $tgt = rh_tc_target($c, $k);
            // New leg: the chain restarts. The 30-minute total carries on (whole rally) unless counted per leg,
            // or the car was retired in the leg before and restarts (Art. 54).
            if ($leg !== $c['leg']) {
                if (!RH_TC_TOTAL_WHOLE_RALLY || $out) { $lateTotal = 0; $latePen = 0; }
                $leg = $c['leg']; $ref = null; $out = false;
            }
            $a = $act[$cid][$car] ?? ['ts' => null, 'src' => '', 'waived' => false, 'note' => ''];
            $due = null;
            if ($c['tc_type'] !== 'sc' && $tgt !== null && $ref !== null)
                $due = intdiv($ref, 60) * 60 + $tgt;
            $cell = ['ref' => $ref, 'due' => $due, 'actual' => $a['ts'], 'src' => $a['src'], 'waived' => $a['waived'], 'note' => $a['note'],
                     'diff' => null, 'pen' => 0, 'rule' => '', 'flag' => ''];
            if ($due !== null && $a['ts'] !== null) {
                $diff = intdiv($a['ts'], 60) - intdiv($due, 60);   // whole minutes (Art. 44.2.6, 44.2.9)
                $cell['diff'] = $diff;
                if ($diff > 0) {
                    $lateTotal += $diff;
                    $cell['rule'] = 'tc_late';
                    $cell['pen'] = $diff * RH_TC_LATE_PER_MIN;
                    if (!$out && ($diff > RH_TC_MAX_ONE_MIN || $lateTotal > RH_TC_MAX_TOTAL_MIN)) {
                        $out = true;
                        $cell['flag'] = $diff > RH_TC_MAX_ONE_MIN ? "over 15 min late here" : (RH_TC_TOTAL_WHOLE_RALLY ? "over 30 min late in total for the rally" : "over 30 min late in total this leg");
                        $cell['pen'] = max(0, RH_TC_MAX_TOTAL_MIN * RH_TC_LATE_PER_MIN - $latePen);   // lateness counted as 30 min (Art. 45.1)
                        $res['maxlate'][$car] = $cell + ['control' => $c];
                        if (!$cell['waived']) $res['maxlate_all'][] = ['car_number' => $car, 'control' => $c, 'flag' => $cell['flag']];
                    } elseif ($out) $cell['pen'] = 0;
                } elseif ($diff < 0 && !$c['early_ok']) {
                    $cell['rule'] = 'tc_early';
                    $cell['pen'] = -$diff * RH_TC_EARLY_PER_MIN;
                }
                if ($cell['waived']) $cell['pen'] = 0;
                if ($cell['rule'] === 'tc_late') $latePen += $cell['pen'];
                if ($cell['pen'] > 0) $res['penalties'][] = ['car_number' => $car, 'control_id' => $cid, 'code' => $c['tc_code'], 'leg' => (int)$c['leg'],
                    'rule' => $cell['rule'], 'minutes' => abs($diff), 'seconds' => $cell['pen'], 'section_id' => $attach[$cid], 'flag' => $cell['flag']];
            }
            $res['grid'][$car][$cid] = $cell;
            // Reference for the next control: this control's actual time
            $ref = $a['ts'];
        }
    }
    return $res;
}

/** "13:05" or "13:05:30" on the control's day -> 'Y-m-d H:i:s', or null. */
function rh_tc_parse_time(string $s, string $date): ?string {
    $s = trim(str_replace(['.', 'h', 'H'], ':', $s));
    if (!preg_match('/^(\d{1,2}):?(\d{2})(?::?(\d{2}))?$/', $s, $m)) return null;
    if ((int)$m[1] > 23 || (int)$m[2] > 59 || (int)($m[3] ?? 0) > 59) return null;
    return sprintf('%s %02d:%02d:%02d', $date, $m[1], $m[2], $m[3] ?? 0);
}

function rh_tc_hm(?int $ts, bool $sec = false): string { return $ts === null ? '' : date($sec ? 'H:i:s' : 'H:i', $ts); }
function rh_tc_dur(?int $s): string { return $s === null ? '' : sprintf('%d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60)); }
