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
    $sections=$pdo->prepare("SELECT * FROM rally_sections WHERE event_id=? ORDER BY day_number,sort_order,CAST(SUBSTRING(section_code,3) AS UNSIGNED),section_code");
    $sections->execute([$eventId]);$sections=$sections->fetchAll();
    $devices=$pdo->query("SELECT * FROM devices WHERE status='active' ORDER BY CAST(car_number AS UNSIGNED)")->fetchAll();
    $results=[];
    if($sections){
        $sids=array_column($sections,'id');
        $in=implode(',',array_fill(0,count($sids),'?'));

        // -- 1. AUTO times from section_times (most accurate first) --------------
        // Priority within section_times: completed > notional
        $autoRes=$pdo->prepare("
            SELECT st.device_id, st.section_id,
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
            ORDER BY st.section_id, st.device_id,
                     FIELD(st.status,'completed','notional','dnf','dns'),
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
            if(!isset($results[$sid][$did])){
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
            $carKey=$sid.'_'.($r['device_id']??$r['car_number_raw']);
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
            if(!isset($results[$sid][$did])){
                $st=$r['st_status'];
                $r['status']     = ($st==='completed') ? 'classified' : $st;
                $r['time_source']= 'rhl';
                $results[$sid][$did]=$r;
            }
        }
    }
    $orphans = rh_apply_penalties($pdo, $eventId, $sections, $devices, $results);
    return [$sections, $devices, $results, $orphans];
}

// ── Penalties (2026 FMU National Competition Rules) ─────────────────────────

/** Penalty catalogue: key => [label, NCR article, how it is worked out]. */
function rh_penalty_rules(): array {
    return [
        'tc_late'     => ['label' => 'Late at time control',            'art' => 'Art. 44.2.10 a)', 'unit' => 'minutes late',  'per' => 10,  'help' => '10 s per minute or part of a minute late'],
        'tc_early'    => ['label' => 'Early at time control',           'art' => 'Art. 44.2.10 b)', 'unit' => 'minutes early', 'per' => 60,  'help' => '1 min per minute or part of a minute early'],
        'max_late'    => ['label' => 'Maximum lateness exceeded',       'art' => 'Art. 45.1',       'fixed' => 300,                       'help' => 'Retired; penalty = 30 min lateness (5 min). Restart under Art. 54'],
        'start_delay' => ['label' => 'Stage start delayed by crew',     'art' => 'Art. 48.4.1',     'unit' => 'minutes late',  'per' => 60,  'help' => '1 min per minute or part of a minute'],
        'false_start' => ['label' => 'False start',                     'art' => 'Art. 48.6',       'offence' => [1 => 10, 2 => 60, 3 => 180], 'help' => '1st 10 s, 2nd 1 min, 3rd 3 min; more: Stewards'],
        'speeding'    => ['label' => 'Speeding (competition)',          'art' => 'Art. 34.3.4',     'unit' => 'km/h over',     'offence_per' => [1 => 60, 2 => 120, 3 => 180], 'help' => '1st 1 min, 2nd 2 min, 3rd 3 min per km/h over; 4th: disqualification'],
        'route_dev'   => ['label' => 'Off route on liaison section',    'art' => 'Art. 53.6.1',     'fixed' => 300,                       'help' => '5 min (more than 10 m off the route)'],
        'shortcut'    => ['label' => 'Shortcut / deviation on a stage', 'art' => 'Art. 53.6.2 b)',  'unit' => 'incidents',     'per' => 600, 'help' => '10 min per incident'],
        'engine'      => ['label' => 'Engine replacement',              'art' => 'Art. 16.1.1',     'fixed' => 900,                       'help' => '15 min'],
        'restart_ss'  => ['label' => 'Restart after retirement (stage)',         'art' => 'Art. 54.2', 'fixed' => 600, 'restart' => true, 'help' => 'Stage time = fastest time of the category on this stage + 10 min'],
        'restart_sss' => ['label' => 'Restart after retirement (super special)', 'art' => 'Art. 54.2', 'fixed' => 300, 'restart' => true, 'help' => 'Stage time = fastest time of the category on this stage + 5 min'],
        'stewards'    => ['label' => "Stewards' / Clerk of Course decision", 'art' => '',           'free' => true,                       'help' => 'Enter the time given in the decision'],
        'retired'     => ['label' => 'Retired (DNF) on this stage',      'art' => 'Art. 45 / 54',    'status' => 'dnf',                    'help' => 'Car is out from this stage on, unless it restarts (Art. 54)'],
        'dsq'         => ['label' => 'Disqualified',                     'art' => 'Art. 34.3.4 / Stewards', 'status' => 'dsq',             'help' => "Stewards' decision; car is out from this stage on"],
    ];
}

/** Category for Art. 54.2.2 (fastest time of the 4WD, 2WD or CRC category). */
function rh_penalty_category(?string $class): string {
    $c = strtoupper((string)$class);
    if (strpos($c, 'CRC') === 0) return 'CRC';
    return strpos($c, '2WD') !== false ? '2WD' : '4WD';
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
    try { rh_penalty_schema($pdo); } catch (Throwable $e) { return []; }
    $q = $pdo->prepare("SELECT * FROM rally_penalties WHERE event_id = ? AND voided_at IS NULL ORDER BY id");
    $q->execute([$eventId]);
    $pens = $q->fetchAll(PDO::FETCH_ASSOC);
    if (!$pens) return [];
    $rules = rh_penalty_rules();
    $secIds = array_map('intval', array_column($sections, 'id'));
    $devByCar = [];
    foreach ($devices as $d) { $n = (string)$d['car_number']; if ($n !== '' && !isset($devByCar[$n])) $devByCar[$n] = $d; }
    $find = function (int $sid, string $car) use (&$results) {
        foreach ($results[$sid] ?? [] as $k => $r) if ((string)($r['car_number'] ?? '') === $car) return $k;
        return null;
    };
    // Fastest classified stage time per stage and category, before any restart is applied
    $fastest = [];
    foreach ($results as $sid => $rows) foreach ($rows as $r) {
        if (($r['status'] ?? '') !== 'classified' || $r['time_seconds'] === null) continue;
        $cat = rh_penalty_category($r['class'] ?? '');
        $t = (float)$r['time_seconds'];
        if (!isset($fastest[$sid][$cat]) || $t < $fastest[$sid][$cat]) $fastest[$sid][$cat] = $t;
    }
    $orphans = [];
    foreach ($pens as $p) {
        $sid = (int)$p['section_id']; $car = (string)$p['car_number'];
        if (!in_array($sid, $secIds, true)) continue;
        $rule = $rules[$p['rule']] ?? null;
        $item = ['id' => (int)$p['id'], 'rule' => $p['rule'], 'label' => $rule['label'] ?? $p['rule'], 'art' => $rule['art'] ?? '',
                 'seconds' => (float)$p['seconds'], 'reason' => $p['reason'], 'decision_ref' => $p['decision_ref']];
        $k = $find($sid, $car);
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
            $cat = rh_penalty_category($row['class'] ?? ($d['class'] ?? ''));
            $base = $fastest[$sid][$cat] ?? ($fastest[$sid] ? min($fastest[$sid]) : null);
            if ($base === null) { $orphans[] = $p + ['why' => 'no classified time on this stage to base the restart time on']; continue; }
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
    return $orphans;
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
/** Super special stage: code SSS… or "super special" in the name. */
function rh_is_super_special(array $s): bool {
    return stripos((string)($s["section_code"]??""),"SSS")===0 || stripos((string)($s["section_name"]??""),"super special")!==false;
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
        if($cls&&$cls!=="All"&&($d["class"]??"")!==$cls)continue;
        if(strpos($d["class"]??"","CRC")===0)continue;
        if($selSid&&$requireCurrent){$cur=$byCar[$selSid][$n]??null;if(!$cur||in_array($cur["status"],["dnf","dns","dsq"]))continue;}
        $tot=0;$pen=0;$st=0;$out=false;$missing=[];$times=[];$items=[];$outStatus="";$outAt="";
        foreach($secsToUse as $s){
            $r=$byCar[$s["id"]][$n]??null;
            if(!$r||$r["status"]!=="classified"&&!in_array($r["status"],["dnf","dns","dsq"])||($r["status"]==="classified"&&$r["time_seconds"]===null)){$missing[]=$s["section_code"];continue;}
            foreach($r["penalty_items"]??[] as $it)$items[]=$it+["section_code"=>$s["section_code"]];
            if(in_array($r["status"],["dnf","dns","dsq"])){$out=true;$outStatus=$r["status"];$outAt=$s["section_code"];break;}
            $st++;$tot+=(float)$r["time_seconds"];$pen+=(float)$r["penalty_seconds"];
            $times[$s["id"]]=["time"=>(float)$r["time_seconds"],"penalty"=>(float)$r["penalty_seconds"]];
        }
        $t[]=array_merge($d,["car_number"=>$n,"total"=>$tot,"penalty"=>$pen,"grand_total"=>$tot+$pen,"stages"=>$st,
                             "missing"=>$missing,"out"=>$out||($st===0),"out_status"=>$outStatus,"out_at"=>$outAt,
                             "stage_times"=>$times,"penalty_items"=>$items]);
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
    usort($t,fn($a,$b)=>$a["out"]<=>$b["out"]?:(count($a["missing"])>0)<=>(count($b["missing"])>0)?:$b["stages"]<=>$a["stages"]
        ?:(abs($a["grand_total"]-$b["grand_total"])<0.0001?$tie($a,$b):$a["grand_total"]<=>$b["grand_total"]));
    return $t;
}
