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
    return [$sections, $devices, $results];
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
        $tot=0;$pen=0;$st=0;$out=false;$missing=[];
        foreach($secsToUse as $s){
            $r=$byCar[$s["id"]][$n]??null;
            if(!$r||$r["status"]!=="classified"&&!in_array($r["status"],["dnf","dns","dsq"])||($r["status"]==="classified"&&$r["time_seconds"]===null)){$missing[]=$s["section_code"];continue;}
            if(in_array($r["status"],["dnf","dns","dsq"])){$out=true;break;}
            $st++;$tot+=(float)$r["time_seconds"];$pen+=(float)$r["penalty_seconds"];
        }
        $t[]=array_merge($d,["car_number"=>$n,"total"=>$tot,"penalty"=>$pen,"grand_total"=>$tot+$pen,"stages"=>$st,
                             "missing"=>$missing,"out"=>$out||($st===0)]);
    }
    // Complete cars first (by total), then cars with missing stage times (most stages first), out at the end
    usort($t,fn($a,$b)=>$a["out"]<=>$b["out"]?:(count($a["missing"])>0)<=>(count($b["missing"])>0)?:$b["stages"]<=>$a["stages"]?:$a["grand_total"]<=>$b["grand_total"]);
    return $t;
}
