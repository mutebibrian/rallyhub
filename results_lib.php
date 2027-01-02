<?php
/**
 * results_lib.php — stage results and overall standings, shared by the public
 * results page (results_public.php) and the Race Control leaderboard
 * (get_stage_leaderboard.php), so both always show the same numbers.
 */

/**
 * Loads an event's stages, cars and every stage result.
 * Returns [$sections, $devices, $results] where $results[section_id][key] is one row
 * (tracker times first, then manual entries, then marshal-app times).
 */
function rh_results_load(PDO $pdo, int $eventId): array {
    $sections=$pdo->prepare("SELECT * FROM rally_sections WHERE event_id=? AND COALESCE(status,'')<>'cancelled' ORDER BY day_number,sort_order,CAST(SUBSTRING(section_code,3) AS UNSIGNED),section_code");
    $sections->execute([$eventId]);$sections=$sections->fetchAll();
    // Who runs each stage, from its stage-start control in the itinerary ('' everyone, 'CRC' only CRC, '!CRC' all except CRC)
    try{$q=$pdo->prepare("SELECT section_id, classes FROM rally_time_controls WHERE event_id=? AND tc_type='sc' AND section_id IS NOT NULL");$q->execute([$eventId]);
        $_rc=[];foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r)$_rc[(int)$r['section_id']]=(string)($r['classes']??'');
        foreach($sections as &$_s)$_s['run_classes']=$_rc[(int)$_s['id']]??'';unset($_s);
    }catch(Throwable $e){}
    $devices=$pdo->query("SELECT * FROM devices WHERE status='active' ORDER BY CAST(car_number AS UNSIGNED)")->fetchAll();
    $results=[];
    if($sections){
        $sids=array_column($sections,'id');
        $in=implode(',',array_fill(0,count($sids),'?'));

        // -- 1. AUTO times from section_times (most accurate first) --------------
        // Priority within section_times: notional > completed (a notional time is set on purpose by the
        // Clerk of the Course for a stopped stage and replaces any other time of that crew, see blocked_stage.php)
        // GPS line-timing rows (timing_method set) are a backup: a marshal-app time for the same car replaces them (step 3)
        static $hasMethod=null;
        if($hasMethod===null){try{$hasMethod=(bool)$pdo->query("SHOW COLUMNS FROM section_times LIKE 'timing_method'")->fetch();}catch(Throwable $e){$hasMethod=false;}}
        $methodCol=$hasMethod?"COALESCE(st.timing_method,'')":"''";
        $autoRes=$pdo->prepare("
            SELECT st.device_id, st.section_id, $methodCol AS timing_method,
                   st.total_seconds   AS time_seconds,
                   st.penalty_seconds,
                   st.status          AS st_status,
                   st.notional_reason,
                   d.driver_name, d.co_driver, d.car_number, d.class,
                   d.car_model, d.vehicle_name, d.nationality, d.team_name
            FROM section_times st
            JOIN devices d ON d.id = st.device_id
            WHERE st.event_id = ? AND st.section_id IN ($in)
              AND st.status IN ('completed','notional','dnf','dns')
              AND d.car_number NOT IN ('44', '100')   -- set on the server: tracker stage times of these cars are not used
            ORDER BY st.section_id, st.device_id,
                     FIELD(st.status,'notional','completed','dnf','dns'),
                     st.total_seconds ASC
        ");
        $autoRes->execute(array_merge([$eventId],$sids));
        foreach($autoRes->fetchAll() as $r){
            $sid=$r['section_id']; $did=$r['device_id'];
            if(isset($results[$sid][$did])) continue;
            $st=$r['st_status'];
            $r['status'] = ($st==='completed'||$st==='notional') ? 'classified' : $st;
            $r['time_source'] = $st;
            $results[$sid][$did]=$r;
        }

        // -- 2. MANUAL backup — only fills gaps where auto has no entry ----------
        $manRes=$pdo->prepare("
            SELECT r.*, r.time_seconds, r.penalty_seconds, r.status,
                   d.driver_name, d.co_driver, d.car_number, d.class,
                   d.car_model, d.vehicle_name, d.nationality, d.team_name
            FROM results_manual r
            JOIN devices d ON d.id=r.device_id
            WHERE r.event_id=? AND r.section_id IN ($in)
        ");
        $manRes->execute(array_merge([$eventId],$sids));
        foreach($manRes->fetchAll() as $r){
            $sid=$r['section_id']; $did=$r['device_id'];
            if(!isset($results[$sid][$did]) || ($results[$sid][$did]['timing_method']??'')!==''){
                $r['time_source']='manual';
                $results[$sid][$did]=$r;
            }
        }

        // -- 3. RallyHub Live marshal times (rhl_ff_times) — fills remaining gaps --
        $rhlRes=$pdo->prepare("
            SELECT rs.id                AS section_id,
                   d.id                AS device_id,
                   f.car_number        AS car_number_raw,
                   CASE WHEN f.is_dnf=1 THEN NULL
                        WHEN f.elapsed_seconds IS NOT NULL THEN f.elapsed_seconds
                        WHEN st.start_time IS NOT NULL AND f.ff_time IS NOT NULL
                             THEN TIMESTAMPDIFF(SECOND, st.start_time, f.ff_time)
                        ELSE NULL
                   END AS time_seconds,
                   0                   AS penalty_seconds,
                   CASE WHEN f.is_dnf=1 THEN 'dnf' ELSE 'completed' END AS st_status,
                   COALESCE(d.driver_name, CONCAT('Car ',f.car_number)) AS driver_name,
                   d.co_driver,
                   COALESCE(d.car_number, f.car_number) AS car_number,
                   d.class, d.car_model, d.vehicle_name, d.nationality, d.team_name
            FROM rhl_ff_times f
            JOIN rhl_sections rhs ON rhs.id = f.section_id
            JOIN rally_sections rs  ON rs.id = rhs.rally_section_id AND rs.event_id = ?
            LEFT JOIN devices d     ON d.car_number = f.car_number
            LEFT JOIN rhl_start_times st ON st.section_id = f.section_id AND st.car_number = f.car_number
            WHERE rs.id IN ($in)
              AND f.status != 'cancelled'
              AND (f.is_dnf=1 OR f.elapsed_seconds IS NOT NULL OR (st.start_time IS NOT NULL AND f.ff_time IS NOT NULL))
            ORDER BY (rhs.rally_section_id = rs.id) DESC, f.car_number, f.id DESC
        ");
        $rhlRes->execute(array_merge([$eventId], $sids));
        $rhlSeen=[];
        foreach($rhlRes->fetchAll() as $r){
            $sid=$r['section_id'];
            $did=$r['device_id'] ?? ('car_'.$r['car_number_raw']);
            // one finish per car and stage (the newest row comes first); keyed by the car number only:
            // a tracker id and another car's number must never be taken for the same car
            $carKey=$sid.'_car_'.trim((string)$r['car_number_raw']);
            if(isset($rhlSeen[$carKey])) continue;
            $rhlSeen[$carKey]=true;
            if(!$r['device_id']){
                $r['device_id']  = 'rhl_'.$r['car_number_raw'];
                $r['driver_name']= $r['driver_name'] ?? ('Car '.$r['car_number_raw']);
                $r['co_driver']  = '';
                $r['class']      = '';
                $r['car_model']  = '';
                $r['vehicle_name']='';
                $r['nationality']='';
                $r['team_name']  = '';
            }
            $did=$r['device_id'];
            $gpsOnly=isset($results[$sid][$did]) && ($results[$sid][$did]['timing_method']??'')!=='';
            if(!isset($results[$sid][$did]) || $gpsOnly){
                $st=$r['st_status'];
                $r['status']     = ($st==='completed') ? 'classified' : $st;
                $r['time_source']= 'rhl';
                if($gpsOnly) $r['gps_check_seconds']=$results[$sid][$did]['time_seconds'];   // kept for comparison
                $results[$sid][$did]=$r;
            }
        }
    }
    // Entry list (cars table): crew, car and class for every entered car, also cars without a tracker
    $entry = rh_entry_list($pdo);
    if ($entry) {
        $over = function (array $row) use ($entry) {
            $e = $entry[(string)($row['car_number'] ?? '')] ?? null;
            if (!$e) return $row;
            foreach ($e as $k => $v) if ($v !== '' && $v !== null && $k !== 'car_number') $row[$k] = $v;
            return $row;
        };
        $byCar = [];
        foreach ($devices as $d) { $n = (string)$d['car_number']; if (isset($entry[$n]) && !isset($byCar[$n])) $byCar[$n] = $over($d); }
        foreach ($entry as $n => $e) if (!isset($byCar[$n])) $byCar[$n] = $e + ['id' => 'car_' . $n];
        uasort($byCar, fn($a, $b) => ($a['seeding'] ?: 999) <=> ($b['seeding'] ?: 999) ?: strnatcmp($a['car_number'], $b['car_number']));
        $devices = array_values($byCar);
        foreach ($results as $sid => $rows) foreach ($rows as $k => $r) $results[$sid][$k] = $over($r);
    }
    $orphans = rh_apply_penalties($pdo, $eventId, $sections, $devices, $results);
    return [$sections, $devices, $results, $orphans];
}

/** Active entry list from the cars table: car_number => crew/car/class fields named like devices. */
function rh_entry_list(PDO $pdo): array {
    static $cache = null;
    if ($cache !== null) return $cache;
    $cache = [];
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM cars")->fetchAll(PDO::FETCH_COLUMN);
        $div = in_array('division', $cols, true) ? 'division' : "''";
        $conat = in_array('co_driver_nationality', $cols, true) ? 'co_driver_nationality' : "''";
        $drv = in_array('drivetrain', $cols, true) ? 'drivetrain' : "''";
        $cup = in_array('cup', $cols, true) ? 'cup' : "''";
        foreach ($pdo->query("SELECT car_number, driver_name, co_driver_name, team_name, car_make, car_model, class_category, nationality, seeding_number, $div AS division, $conat AS co_nationality, $drv AS drivetrain, $cup AS cup FROM cars WHERE status = 'active'")->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $n = trim((string)$c['car_number']); if ($n === '') continue;
            $cache[$n] = ['car_number' => $n, 'driver_name' => trim((string)$c['driver_name']), 'co_driver' => trim((string)$c['co_driver_name']),
                'team_name' => trim((string)$c['team_name']), 'car_model' => trim($c['car_make'] . ' ' . $c['car_model']),
                'class' => trim((string)$c['class_category']), 'nationality' => trim((string)$c['nationality']),
                'division' => trim((string)$c['division']), 'co_nationality' => strtoupper(trim((string)$c['co_nationality'])), 'seeding' => (int)$c['seeding_number'], 'drivetrain' => strtoupper(trim((string)$c['drivetrain'])), 'cup' => trim((string)$c['cup'])];
        }
    } catch (Throwable $e) {}
    return $cache;
}

// ── Penalties (2026 FMU National Competition Rules) ─────────────────────────

/** Penalty catalogue: key => [label, NCR article, how it is worked out]. */
function rh_penalty_rules(): array {
    return [
        'tc_late'     => ['label' => 'Late at time control',            'art' => 'Art. 44.2.10 a)', 'unit' => 'min late',  'per' => 10,  'help' => '10 s per minute or part of a minute late', 'road' => true],
        'tc_early'    => ['label' => 'Early at time control',           'art' => 'Art. 44.2.10 b)', 'unit' => 'min early', 'per' => 60,  'help' => '1 min per minute or part of a minute early', 'road' => true],
        'max_late'    => ['label' => 'Maximum lateness exceeded',       'art' => 'Art. 45.1',       'fixed' => 300,                       'help' => 'Retired; penalty = 30 min lateness (5 min). Restart under Art. 54', 'road' => true],
        'start_delay' => ['label' => 'Stage start delayed by crew',     'art' => 'Art. 48.4.1',     'unit' => 'min late',  'per' => 60,  'help' => '1 min per minute or part of a minute'],
        'false_start' => ['label' => 'False start',                     'art' => 'Art. 48.6',       'offence' => [1 => 10, 2 => 60, 3 => 180], 'help' => '1st 10 s, 2nd 1 min, 3rd 3 min; more: Stewards'],
        'speeding'    => ['label' => 'Speeding (competition)',          'art' => 'Art. 34.3.4',     'unit' => 'km/h over',     'offence_per' => [1 => 60, 2 => 120, 3 => 180], 'help' => '1st 1 min, 2nd 2 min, 3rd 3 min per km/h over; 4th: disqualification', 'road' => true],
        'route_dev'   => ['label' => 'Off route on liaison section',    'art' => 'Art. 53.6.1',     'fixed' => 300,                       'help' => '5 min (more than 10 m off the route)', 'road' => true],
        'shortcut'    => ['label' => 'Shortcut / deviation on a stage', 'art' => 'Art. 53.6.2 b)',  'unit' => 'incidents',     'per' => 600, 'help' => '10 min per incident'],
        'engine'      => ['label' => 'Engine replacement',              'art' => 'Art. 16.1.1',     'fixed' => 900,                       'help' => '15 min', 'road' => true],
        'restart_ss'  => ['label' => 'Restart after retirement (stage)',         'art' => 'Art. 54.2', 'fixed' => 600, 'restart' => true, 'help' => 'Stage time = fastest time of the category on this stage + 10 min'],
        'restart_sss' => ['label' => 'Restart after retirement (super special)', 'art' => 'Art. 54.2', 'fixed' => 300, 'restart' => true, 'help' => 'Stage time = fastest time of the category on this stage + 5 min'],
        'stewards'    => ['label' => "Stewards' / Clerk of Course decision", 'art' => '',           'free' => true,                       'help' => 'Enter the time given in the decision', 'road' => true],
        'coc_comp'    => ['label' => 'CoC compensation', 'art' => '', 'free' => true, 'help' => 'Time taken off the stage by a Clerk of Course decision (enter as negative seconds)'],
        'retired'     => ['label' => 'Retired (DNF) on this stage',      'art' => 'Art. 45 / 54',    'status' => 'dnf',                    'help' => 'Car is out from this stage on, unless it restarts (Art. 54)'],
        'dsq'         => ['label' => 'Disqualified',                     'art' => 'Art. 34.3.4 / Stewards', 'status' => 'dsq',             'help' => "Stewards' decision; car is out from this stage on"],
    ];
}

/** Public results categories, in the order shown: All, NRC, Prem, Div.1, Div.2, 2WD, CRC, X Cars. */
function rh_result_categories(): array { return ['All','NRC','Prem','Div.1','Div.2','2WD','CRC','X Cars']; }
/** FIA X Cars (buggies): class "FIA X Cars". They are not NRC / CRC cars and are ranked on their own. */
function rh_is_xcar($class): bool { return stripos((string)$class, 'X Car') !== false; }
/** In a cup (Entry List "Cup" column, e.g. CRC): "CRC", "CRC, Ladies" */
function rh_in_cup(array $d, string $cup): bool { return in_array(strtoupper($cup), array_map('strtoupper', array_map('trim', preg_split('/[,;\/]+/', (string)($d['cup'] ?? '')))), true); }
function rh_in_category(array $d, string $cat): bool {
    if (rh_is_xcar($d['class'] ?? '')) return $cat === 'All' || $cat === 'X Cars';
    $crc = stripos(trim((string)($d['class'] ?? '')), 'CRC') === 0;
    $div = strtolower(preg_replace('/[^a-z0-9]/i', '', (string)($d['division'] ?? '')));   // "Div 1" / "Div.1" -> div1
    switch ($cat) {
        case 'All':   return true;
        case 'NRC':   return !$crc;                                   // championship cars (every division)
        case 'Prem':  return !$crc && strpos($div, 'prem') === 0;
        case 'Div.1': return !$crc && $div === 'div1';
        case 'Div.2': return !$crc && $div === 'div2';
        case '2WD':   return !$crc && rh_penalty_category($d['class'] ?? '', $d['drivetrain'] ?? '') === '2WD';
        case 'CRC':   return $crc || rh_in_cup($d, 'CRC');   // CRC class, or CRC cup on top of its class
        case 'X Cars': return false;
    }
    return true;
}

/** Category for Art. 54.2.2 (fastest time of the 4WD, 2WD or CRC category). */
function rh_penalty_category(?string $class, ?string $drive = ''): string {
    // The car's drivetrain from the entry list (cars.drivetrain), when the officials have set it
    $d = strtoupper(trim((string)$drive));
    if (in_array($d, ['4WD', '2WD', 'CRC'], true)) return $d;
    $c = strtoupper(trim((string)$class));
    if (strpos($c, 'CRC') !== false) return 'CRC';
    if (strpos($c, '4WD') !== false) return '4WD';
    if (preg_match('/\b2WD\b/', $c)) return '2WD';
    // 2026 NCR Art. 7 & 12: Prem, Div 1, Div 2, SPV are not drivetrains: unknown, the officials must set it
    return '';
}

function rh_penalty_schema(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $pdo->exec("CREATE TABLE IF NOT EXISTS rally_penalties (
        id INT AUTO_INCREMENT PRIMARY KEY,
        event_id INT NOT NULL,
        section_id INT NOT NULL,
        car_number VARCHAR(10) NOT NULL,
        rule VARCHAR(20) NOT NULL,
        quantity DECIMAL(8,2) NULL,
        seconds DECIMAL(8,1) NOT NULL,
        reason VARCHAR(255) NOT NULL DEFAULT '',
        decision_ref VARCHAR(60) NOT NULL DEFAULT '',
        entered_by VARCHAR(60) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        voided_at DATETIME NULL,
        voided_by VARCHAR(60) NULL,
        KEY idx_ev (event_id, section_id, car_number)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $done = true;
}

/**
 * Adds the event's penalties (rally_penalties) to $results, in place:
 *  - time penalties are added to the car's penalty on that stage (penalty_items
 *    lists them for the sheets);
 *  - a restart (Art. 54.2) gives the car the fastest stage time of its category
 *    on that stage, classified, plus 10 min (5 min on a super special).
 * Returns the penalties that could not be applied (car has no result on that stage).
 */
function rh_apply_penalties(PDO $pdo, int $eventId, array $sections, array $devices, array &$results): array {
    $pens = [];
    try {
        rh_penalty_schema($pdo);
        $q = $pdo->prepare("SELECT * FROM rally_penalties WHERE event_id = ? AND voided_at IS NULL ORDER BY id");
        $q->execute([$eventId]);
        $pens = $q->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {}
    // Time-control penalties worked out from the TC times (tc_lib.php)
    $tcRes = null;
    try {
        require_once __DIR__ . '/tc_lib.php';
        $tcRes = rh_tc_compute($pdo, $eventId);
        foreach ($tcRes['penalties'] as $t) {
            if (!$t['section_id']) continue;
            $pens[] = ['id' => 0, 'section_id' => $t['section_id'], 'car_number' => $t['car_number'], 'rule' => $t['rule'], 'seconds' => $t['seconds'],
                       'reason' => 'TC ' . $t['code'] . ': ' . $t['minutes'] . ' min ' . ($t['rule'] === 'tc_late' ? 'late' : 'early') . ($t['flag'] ? ' — maximum lateness (Art. 45.1): ' . $t['flag'] : ''),
                       'decision_ref' => '', 'tc' => $t['code']];
        }
    } catch (Throwable $e) { error_log('[tc] ' . $e->getMessage()); }
    $legOf = [];
    foreach ($sections as $s) $legOf[(int)$s['id']] = (int)($s['day_number'] ?: 1);
    $rules = rh_penalty_rules();
    $secIds = array_map('intval', array_column($sections, 'id'));
    $devByCar = [];
    foreach ($devices as $d) { $n = (string)$d['car_number']; if ($n !== '' && !isset($devByCar[$n])) $devByCar[$n] = $d; }
    $find = function (int $sid, string $car) use (&$results) {
        foreach ($results[$sid] ?? [] as $k => $r) if ((string)($r['car_number'] ?? '') === $car) return $k;
        return null;
    };
    // Maximum lateness (Art. 45.1) = retired at that control (Art. 54.1.3): stage times after it are not counted
    $ownFastest = $tcRes ? rh_maxlate_retire($tcRes, $sections, $devices, $results) : [];
    // Clerk of the Course compensations (negative seconds) give the crew its official stage time
    $comp = [];
    foreach ($pens as $p) if (($p['rule'] ?? '') === 'coc_comp' && (float)$p['seconds'] < 0)
        $comp[(int)$p['section_id']][(string)$p['car_number']] = ($comp[(int)$p['section_id']][(string)$p['car_number']] ?? 0) + (float)$p['seconds'];
    // Fastest classified stage time per stage and category, before any restart is applied
    // (a compensated time counts as the crew's stage time, as on the stage results)
    $fastest = [];
    foreach ($results as $sid => $rows) foreach ($rows as $r) {
        if (($r['status'] ?? '') !== 'classified' || $r['time_seconds'] === null) continue;
        $cat = rh_penalty_category($r['class'] ?? '', $r['drivetrain'] ?? '');
        $t = (float)$r['time_seconds'] + ($comp[(int)$sid][(string)($r['car_number'] ?? '')] ?? 0);
        if (!isset($fastest[$sid][$cat]) || $t < $fastest[$sid][$cat]) $fastest[$sid][$cat] = $t;
    }
    // Art. 54.2.3: a crew deemed retired on the last stage before the overnight regroup keeps its own time
    // as the base when it was the fastest of its category there
    foreach ($ownFastest as [$sid, $cat, $t]) if (!isset($fastest[$sid][$cat]) || $t < $fastest[$sid][$cat]) $fastest[$sid][$cat] = $t;
    $orphans = [];
    foreach ($pens as $p) {
        $sid = (int)$p['section_id']; $car = (string)$p['car_number'];
        if (!in_array($sid, $secIds, true)) continue;
        $rule = $rules[$p['rule']] ?? null;
        $item = ['id' => (int)$p['id'], 'rule' => $p['rule'], 'label' => $rule['label'] ?? $p['rule'], 'art' => $rule['art'] ?? '',
                 'seconds' => (float)$p['seconds'], 'reason' => $p['reason'], 'decision_ref' => $p['decision_ref'],
                 'road' => !empty($rule['road']), 'tc' => $p['tc'] ?? ''];
        $k = $find($sid, $car);
        if (!empty($rule['road']) && $k === null) {
            // A road-section penalty only has to land on one of the car's stages in the same leg
            foreach ($sections as $s) if ($legOf[(int)$s['id']] === $legOf[$sid] && ($kk = $find((int)$s['id'], $car)) !== null) { $sid = (int)$s['id']; $k = $kk; break; }
        }
        if (!empty($rule['road'])) {
            if ($k === null) { $orphans[] = $p + ['why' => 'car has no result in this leg']; continue; }
            $results[$sid][$k]['road_penalty_seconds'] = (float)($results[$sid][$k]['road_penalty_seconds'] ?? 0) + (float)$p['seconds'];
            $results[$sid][$k]['penalty_items'][] = $item;
            continue;
        }
        if (!empty($rule['status'])) {
            if ($k === null) {
                $d = $devByCar[$car] ?? [];
                $k = 'pen_' . $car;
                $results[$sid][$k] = $d + ['car_number' => $car, 'driver_name' => 'Car ' . $car, 'device_id' => $k,
                                           'time_seconds' => null, 'penalty_seconds' => 0, 'section_id' => $sid];
            }
            $results[$sid][$k]['status'] = $rule['status'];
            $results[$sid][$k]['penalty_items'][] = $item;
            continue;
        }
        if (!empty($rule['restart'])) {
            $d = $devByCar[$car] ?? null;
            $row = $k !== null ? $results[$sid][$k] : null;
            $cat = rh_penalty_category($row['class'] ?? ($d['class'] ?? ''), $row['drivetrain'] ?? ($d['drivetrain'] ?? ''));
            if ($cat === '') { $orphans[] = $p + ['why' => 'the car\'s drivetrain (4WD / 2WD / CRC) is not set in the entry list (Art. 54.2.2)']; continue; }
            $base = $fastest[$sid][$cat] ?? null;
            if ($base === null) { $orphans[] = $p + ['why' => "no classified $cat time on this stage to base the restart time on"]; continue; }
            if ($row === null) {
                $row = ($d ?: []) + ['car_number' => $car, 'driver_name' => 'Car ' . $car, 'device_id' => 'pen_' . $car];
                $k = 'pen_' . $car;
            }
            $row['section_id'] = $sid;
            $row['status'] = 'classified';
            $row['time_seconds'] = $base;
            $row['penalty_seconds'] = (float)($row['penalty_seconds'] ?? 0) + (float)$p['seconds'];
            $row['time_source'] = 'restart';
            $row['restart'] = true;
            $item['note'] = 'stage time = fastest ' . $cat . ' time';
            $row['penalty_items'][] = $item;
            $results[$sid][$k] = $row;
            continue;
        }
        if ($k === null) { $orphans[] = $p + ['why' => 'car has no result on this stage']; continue; }
        $results[$sid][$k]['penalty_seconds'] = (float)($results[$sid][$k]['penalty_seconds'] ?? 0) + (float)$p['seconds'];
        $results[$sid][$k]['penalty_items'][] = $item;
    }
    rh_auto_restarts($sections, $devices, $results, $fastest, $orphans);
    return $orphans;
}

/**
 * Maximum lateness (Art. 45.1) exceeded at a time control = the crew is retired at that control.
 * Art. 54.1.3: it may restart after the next overnight regroup, so every stage after that control in
 * the same leg is taken as not completed (a time captured there is not counted). When the control comes
 * after the last stage of the leg, the crew is deemed retired on that last stage (Art. 54.2.3).
 * rh_auto_restarts() then gives those stages the restart time if the car comes back in a later leg;
 * on the last leg it stays out (Art. 54.1.4). A lateness waived by the officials does not count.
 * Returns [[section_id, category, own time]] for Art. 54.2.3.
 */
function rh_maxlate_retire(array $tcRes, array $sections, array $devices, array &$results): array {
    $own = [];
    $ctrls = array_values($tcRes['controls'] ?? []);
    $live = array_flip(array_map(fn($s) => (int)$s['id'], $sections));
    $clsOf = []; $drvOf = [];
    foreach ($devices as $d) { $n = (string)($d['car_number'] ?? ''); if ($n !== '' && !isset($clsOf[$n])) { $clsOf[$n] = (string)($d['class'] ?? ''); $drvOf[$n] = (string)($d['drivetrain'] ?? ''); } }
    foreach ($tcRes['maxlate_all'] ?? [] as $m) {
        $car = (string)$m['car_number']; $c = $m['control']; $k = $clsOf[$car] ?? '';
        $idx = null; foreach ($ctrls as $i => $x) if ((int)$x['id'] === (int)$c['id']) { $idx = $i; break; }
        if ($idx === null) continue;
        $after = []; $before = null;
        foreach ($ctrls as $i => $x) {
            if ($x['tc_type'] !== 'sc' || empty($x['section_id']) || $x['leg'] !== $c['leg'] || !isset($live[(int)$x['section_id']])) continue;
            if (function_exists('rh_tc_runs') && !rh_tc_runs($x, $k)) continue;
            if ($i > $idx) $after[] = (int)$x['section_id']; elseif ($i < $idx) $before = (int)$x['section_id'];
        }
        $why = 'Retired: maximum lateness at TC ' . $c['tc_code'] . ' (' . $m['flag'] . ', Art. 45.1 / 54.1.3)';
        $sids = $after;
        if (!$after && $before !== null) {                     // Art. 54.2.3
            $sids = [$before];
            foreach ($results[$before] ?? [] as $r) if ((string)($r['car_number'] ?? '') === $car && ($r['status'] ?? '') === 'classified' && $r['time_seconds'] !== null)
                $own[] = [$before, rh_penalty_category($k, $drvOf[$car] ?? ''), (float)$r['time_seconds']];
            $why = 'Deemed retired on the last stage of the leg: maximum lateness at TC ' . $c['tc_code'] . ' (' . $m['flag'] . ', Art. 54.2.3)';
        }
        foreach ($sids as $sid) {
            $found = false;
            foreach ($results[$sid] ?? [] as $kk => $r) {
                if ((string)($r['car_number'] ?? '') !== $car || !empty($r['restart'])) continue;
                $found = true;
                if (in_array($r['status'] ?? '', ['dsq', 'dns'], true)) continue;
                $results[$sid][$kk]['status'] = 'dnf';
                $results[$sid][$kk]['captured_time'] = $r['time_seconds'];
                $results[$sid][$kk]['time_seconds'] = null;
                $results[$sid][$kk]['maxlate'] = $why;
                $results[$sid][$kk]['penalty_items'][] = ['id' => 0, 'rule' => 'retired', 'label' => 'Retired (maximum lateness)', 'art' => 'Art. 45.1 / 54.1.3',
                    'seconds' => 0.0, 'road' => false, 'tc' => '', 'decision_ref' => 'AUTO', 'auto' => true, 'reason' => $why];
            }
        }
    }
    return $own;
}

/**
 * Restart after retirement, applied automatically (NCR 2026 Art. 54).
 * A car that has no classified time on a stage it is due to run (no time, retired / DNF,
 * did not start the stage) and that has a classified time on a LATER stage has retired and
 * restarted. Every stage it missed until it came back gets, as its stage time, the fastest
 * time of its category (4WD / 2WD / CRC) on that stage plus 10 min (5 min on a super special)
 * (Art. 54.2.1-54.2.2). This also covers the stages of the same section after the one it
 * retired on (Art. 54.1.1: the crew restarts at the start of the next section).
 *  - Only one restart per leg (Art. 54.1.6): a second retirement in the same leg is not filled.
 *  - A car that never comes back is not given anything (retired for good, Art. 54.1.4).
 *  - DSQ: never. Stages already given a restart by hand are left as they are.
 *  - Stages the car's class does not run (CRC on Leg 1) are skipped.
 */
function rh_auto_restarts(array $sections, array $devices, array &$results, array $fastest, array &$orphans): void {
    if (!$sections) return;
    $byCar = [];
    foreach ($results as $sid => $rows) foreach ($rows as $k => $r) { $n = (string)($r['car_number'] ?? ''); if ($n !== '' && !isset($byCar[$sid][$n])) $byCar[$sid][$n] = $k; }
    $seen = [];
    foreach ($devices as $d) {
        $car = (string)($d['car_number'] ?? '');
        if ($car === '' || isset($seen[$car])) continue;
        $seen[$car] = true;
        $runs = array_values(array_filter($sections, fn($s) => rh_section_runs($s, (string)($d['class'] ?? ''))));
        $n = count($runs); $state = []; $keys = [];
        foreach ($runs as $i => $s) {
            $sid = (int)$s['id']; $k = $byCar[$sid][$car] ?? null; $r = $k !== null ? $results[$sid][$k] : null;
            $keys[$i] = $k; $st = (string)($r['status'] ?? '');
            if ($st === 'dsq') continue 2;
            if (!empty($r['restart'])) $state[$i] = 'restart';
            elseif ($r && $st === 'classified' && $r['time_seconds'] !== null) $state[$i] = 'ok';
            else $state[$i] = 'out';
        }
        if (!in_array('ok', $state, true)) continue;          // never ran a stage: not entered / did not start
        $cat = rh_penalty_category((string)($d['class'] ?? ''), (string)($d['drivetrain'] ?? ''));
        $usedLeg = [];
        for ($i = 0; $i < $n; ) {
            if ($state[$i] === 'ok') { $i++; continue; }
            $j = $i; while ($j < $n && $state[$j] !== 'ok') $j++;
            if ($j >= $n) break;                                // did not come back
            $leg = (int)($runs[$i]['day_number'] ?: 1);
            $codes = implode(', ', array_map(fn($s) => $s['section_code'], array_slice($runs, $i, $j - $i)));
            if (isset($usedLeg[$leg])) {
                $orphans[] = ['id' => 0, 'car_number' => $car, 'section_id' => (int)$runs[$i]['id'], 'rule' => 'restart_ss', 'seconds' => 0,
                              'reason' => '', 'decision_ref' => 'AUTO', 'why' => "second retirement in Leg $leg ($codes): only one restart per leg (Art. 54.1.6), so not classified"];
                $i = $j; continue;
            }
            $usedLeg[$leg] = true;
            for ($x = $i; $x < $j; $x++) {
                if ($state[$x] !== 'out') continue;
                $s = $runs[$x]; $sid = (int)$s['id'];
                $base = $cat !== '' ? ($fastest[$sid][$cat] ?? null) : null;
                if ($base === null) {
                    $orphans[] = ['id' => 0, 'car_number' => $car, 'section_id' => $sid, 'rule' => 'restart_ss', 'seconds' => 0, 'reason' => '', 'decision_ref' => 'AUTO',
                                  'why' => $cat === '' ? "automatic restart: the car's drivetrain (4WD / 2WD / CRC) is not set in the entry list (Art. 54.2.2)"
                                                       : "automatic restart: no classified $cat time on this stage to base it on"];
                    continue;
                }
                $sss = rh_is_super_special($s); $sec = $sss ? 300 : 600; $rule = $sss ? 'restart_sss' : 'restart_ss';
                $k = $keys[$x];
                $row = $k !== null ? $results[$sid][$k] : ($d + ['car_number' => $car, 'device_id' => 'pen_' . $car, 'penalty_seconds' => 0]);
                if ($k === null) $k = 'pen_' . $car;
                $row['section_id'] = $sid;
                $row['status'] = 'classified';
                $row['time_seconds'] = $base;
                $row['penalty_seconds'] = (float)($row['penalty_seconds'] ?? 0) + $sec;
                $row['time_source'] = 'restart';
                $row['restart'] = true;
                $row['auto_restart'] = true;
                $row['penalty_items'][] = ['id' => 0, 'rule' => $rule, 'label' => $sss ? 'Restart after retirement (super special)' : 'Restart after retirement (stage)',
                    'art' => 'Art. 54.2', 'seconds' => (float)$sec, 'road' => false, 'tc' => '', 'decision_ref' => 'AUTO', 'auto' => true,
                    'reason' => (!empty($row['maxlate']) ? $row['maxlate'] . '; restarted on ' : 'Automatic: no classified time on ' . $s['section_code'] . ', restarted on ') . $runs[$j]['section_code'],
                    'note' => 'stage time = fastest ' . $cat . ' time'];
                $results[$sid][$k] = $row;
            }
            $i = $j;
        }
    }
}

/**
 * Overall standings after a stage: for every car, the sum of its times (plus
 * penalties) on ALL stages from the first one up to and including $selSid
 * (all stages when $selSid is 0). Results are matched by CAR NUMBER, so a car
 * with two trackers, or a marshal-app time with no tracker, still adds up.
 * Only cars with a time on every one of those stages are ranked; a car with a
 * missing stage time is listed after them ("missing SSx") instead of looking
 * faster than everyone else. DNF / DNS / DSQ on any stage = out.
 */
/** Super special stage: code SSS…, "super special" in the name, or 3 km or less. */
function rh_is_super_special(array $s): bool {
    // also a stage of 3 km or less (the IUEA SSS7/SSS8 are loaded as SS7/SS8, 1.80 km)
    $km = (float)($s["distance_km"]??0);
    return stripos((string)($s["section_code"]??""),"SSS")===0 || stripos((string)($s["section_name"]??""),"super special")!==false || ($km > 0 && $km <= 3.0);
}

/** Does a car of this class run this stage (the stage's itinerary 'run_classes': '', 'CRC', '!CRC', or a list)? */
function rh_section_runs(array $s, string $carClass): bool {
    $c = trim((string)($s['run_classes'] ?? '')); if ($c === '') return true;
    $not = $c[0] === '!'; $list = array_filter(array_map('trim', explode(',', ltrim($c, '!'))));
    $k = strtoupper(trim($carClass)); $hit = false;
    foreach ($list as $x) { $x = strtoupper($x); if ($k === $x || strpos($k, $x . ' ') === 0 || ($x !== '' && strpos($k, $x) === 0)) { $hit = true; break; } }
    return $not ? !$hit : $hit;
}
function overallRows($results,$sections,$devices,$cls,$selSid=0,$requireCurrent=true){
    $secsToUse=[];foreach($sections as $s){$secsToUse[]=$s;if($selSid&&$s["id"]==$selSid)break;}
    // Results by stage and car number
    $byCar=[];
    foreach($results as $sid=>$rows)foreach($rows as $r){
        $n=(string)($r["car_number"]??"");if($n==="")continue;
        $prev=$byCar[$sid][$n]??null;
        // two rows for one car on one stage (two trackers): keep the classified / fastest one
        if(!$prev||($prev["status"]!=="classified"&&$r["status"]==="classified")||($r["status"]==="classified"&&$prev["status"]==="classified"&&($r["time_seconds"]+$r["penalty_seconds"])<($prev["time_seconds"]+$prev["penalty_seconds"])))$byCar[$sid][$n]=$r;
    }
    // One entry per car: its tracker record if it has one, else the result row
    $cars=[];
    foreach($devices as $d){$n=(string)$d["car_number"];if($n!==""&&!isset($cars[$n]))$cars[$n]=$d;}
    foreach($byCar as $rows)foreach($rows as $n=>$r){if(!isset($cars[$n]))$cars[$n]=$r;}
    $t=[];
    foreach($cars as $n=>$d){
        $n=(string)$n;
        // "*" = everyone in one classification (CRC included)
        if($cls!=="*"){
            if($cls&&$cls!=="All"&&($d["class"]??"")!==$cls)continue;
            // CRC cars have their own classification: only in the overall when CRC is the class picked
            if((strpos($d["class"]??"","CRC")===0)!==($cls&&strpos($cls,"CRC")===0))continue;
        }
        if($selSid&&$requireCurrent){$cur=$byCar[$selSid][$n]??null;if(!$cur||in_array($cur["status"],["dnf","dns","dsq"]))continue;}
        $tot=0;$pen=0;$st=0;$out=false;$missing=[];$times=[];$items=[];$outStatus="";$outAt="";$sched=0;
        foreach($secsToUse as $s){
            if(!rh_section_runs($s,(string)($d["class"]??"")))continue;   // not on this car's itinerary (e.g. CRC on SS3-SS5): not missing
            $sched++;
            $r=$byCar[$s["id"]][$n]??null;
            if(!$r||$r["status"]!=="classified"&&!in_array($r["status"],["dnf","dns","dsq"])||($r["status"]==="classified"&&$r["time_seconds"]===null)){$missing[]=$s["section_code"];continue;}
            foreach($r["penalty_items"]??[] as $it)$items[]=$it+["section_code"=>$s["section_code"]];
            if(in_array($r["status"],["dnf","dns","dsq"])){$out=true;$outStatus=$r["status"];$outAt=$s["section_code"];break;}
            $p=(float)$r["penalty_seconds"]+(float)($r["road_penalty_seconds"]??0);   // stage + road-section penalties
            $st++;$tot+=(float)$r["time_seconds"];$pen+=$p;
            $times[$s["id"]]=["time"=>(float)$r["time_seconds"],"penalty"=>$p];
        }
        $t[]=array_merge($d,["car_number"=>$n,"total"=>$tot,"penalty"=>$pen,"grand_total"=>round($tot+$pen, 2),"stages"=>$st,
                             "missing"=>$missing,"out"=>$out||($st===0),"out_status"=>$outStatus,"out_at"=>$outAt,
                             "stage_times"=>$times,"penalty_items"=>$items,"scheduled"=>$sched]);
    }
    // Dead heat (NCR Art. 64.3): best time on the first stage that is not a super special, then the 2nd, ...
    $tieStages=[];foreach($secsToUse as $s)if(!rh_is_super_special($s))$tieStages[]=$s["id"];
    $tie=function($a,$b)use($tieStages){
        foreach($tieStages as $sid){
            $x=$a["stage_times"][$sid]["time"]??null;$y=$b["stage_times"][$sid]["time"]??null;
            if($x===null||$y===null)continue;
            if(abs($x-$y)>0.0001)return $x<=>$y;
        }
        return 0;
    };
    // Complete cars first (by total), then cars with missing stage times (most stages first), out at the end
    // a car whose itinerary has fewer stages (CRC) is ranked after the cars that run them all, when shown together
    usort($t,fn($a,$b)=>$a["out"]<=>$b["out"]?:$b["scheduled"]<=>$a["scheduled"]?:(count($a["missing"])>0)<=>(count($b["missing"])>0)?:$b["stages"]<=>$a["stages"]
        ?:(abs($a["grand_total"]-$b["grand_total"])<0.0001?$tie($a,$b):$a["grand_total"]<=>$b["grand_total"]));
    return $t;
}
