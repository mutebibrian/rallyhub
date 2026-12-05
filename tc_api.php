<?php
/**
 * tc_api.php — JSON API for iOS Marshal App
 * Endpoints:
 *   GET  ?action=events            → list active events
 *   GET  ?action=tcs&event_id=N   → list TCs for event
 *   GET  ?action=cars&tc_id=N     → cars + their TC status
 *   POST action=arrive             → record arrival time
 *   POST action=depart             → record departure time
 *   POST action=dnf                → mark car DNF
 */

require_once __DIR__ . '/rh_secrets.php';
define('MARSHAL_SECRET', (string)rh_secret('marshal_token'));   // from config/secrets.php
require_once 'config/database.php';
require_once __DIR__ . '/tc_lib.php';   // NCR due times from actual times (leg start = first car captured)
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, X-Marshal-Token');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
if($_SERVER['REQUEST_METHOD']==='OPTIONS'){http_response_code(204);exit;}

if(!rh_marshal_token_ok()){
    http_response_code(401);
    echo json_encode(['ok'=>false,'error'=>'Unauthorized']);
    exit;
}

function ok($data=[]){echo json_encode(array_merge(['ok'=>true],$data));exit;}
function fail($msg,$code=400){http_response_code($code);echo json_encode(['ok'=>false,'error'=>$msg]);exit;}

function calcPenalty($actualDT, $dueDT, $graceSec, $ratePerMin){
    if(!$actualDT||!$dueDT) return ['status'=>'pending','penalty_sec'=>0,'diff_sec'=>0];
    $diff=strtotime($actualDT)-strtotime($dueDT);
    $abs=abs($diff);
    if($abs<=$graceSec) return ['status'=>'ok','penalty_sec'=>0,'diff_sec'=>$diff];
    $penMins=ceil(($abs-$graceSec)/60);
    return ['status'=>$diff<0?'early':'late','penalty_sec'=>$penMins*$ratePerMin,'diff_sec'=>$diff];
}

// ── Sync TC times → section_times (called after arrive/depart) ───────────────
function syncTcToSectionTimes($pdo, $eventId, $deviceId = null) {
    $secs = $pdo->prepare("SELECT id, section_code FROM rally_sections WHERE event_id=?");
    $secs->execute([$eventId]);
    $sections = $secs->fetchAll(PDO::FETCH_ASSOC);

    foreach ($sections as $sec) {
        $code = $sec['section_code'];

        $scQ = $pdo->prepare("SELECT id FROM rally_time_controls WHERE event_id=? AND tc_code=? AND tc_type='sc'");
        $scQ->execute([$eventId, $code . '-SC']);
        $scTc = $scQ->fetch(PDO::FETCH_ASSOC);

        $ffQ = $pdo->prepare("SELECT id FROM rally_time_controls WHERE event_id=? AND tc_code=? AND tc_type='ff'");
        $ffQ->execute([$eventId, $code . '-FF']);
        $ffTc = $ffQ->fetch(PDO::FETCH_ASSOC);

        if (!$scTc || !$ffTc) continue;

        $params = [$ffTc['id'], $scTc['id']];
        $devFilter = '';
        if ($deviceId) { $devFilter = 'AND sc.device_id=?'; $params[] = $deviceId; }

        $q = $pdo->prepare("
            SELECT sc.device_id,
                   COALESCE(sc.departure_time, sc.arrival_time) AS sc_time,
                   ff.arrival_time AS ff_time
            FROM rhl_tc_times sc
            JOIN rhl_tc_times ff ON ff.tc_id=? AND ff.device_id=sc.device_id
            WHERE sc.tc_id=?
              AND COALESCE(sc.departure_time, sc.arrival_time) IS NOT NULL
              AND ff.arrival_time IS NOT NULL
              $devFilter
        ");
        $q->execute($params);

        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $elapsed = strtotime($r['ff_time']) - strtotime($r['sc_time']);
            if ($elapsed <= 0) continue;

            $penQ = $pdo->prepare("SELECT arrival_penalty_sec FROM rhl_tc_times WHERE tc_id=? AND device_id=?");
            $penQ->execute([$ffTc['id'], $r['device_id']]);
            $penRow = $penQ->fetch(PDO::FETCH_ASSOC);
            $penalty = intval($penRow['arrival_penalty_sec'] ?? 0);

            // Check if row exists
            $chk = $pdo->prepare("SELECT id FROM section_times WHERE event_id=? AND section_id=? AND device_id=?");
            $chk->execute([$eventId, $sec['id'], $r['device_id']]);
            if ($chk->fetch()) {
                $pdo->prepare("
                    UPDATE section_times SET
                        start_time=?, end_time=?,
                        total_seconds=?, penalty_seconds=?, status='completed'
                    WHERE event_id=? AND section_id=? AND device_id=?
                ")->execute([$r['sc_time'], $r['ff_time'], $elapsed, $penalty,
                             $eventId, $sec['id'], $r['device_id']]);
            } else {
                $pdo->prepare("
                    INSERT INTO section_times
                        (event_id, section_id, device_id, start_time, end_time,
                         total_seconds, penalty_seconds, status)
                    VALUES (?,?,?,?,?,?,?,'completed')
                ")->execute([$eventId, $sec['id'], $r['device_id'],
                             $r['sc_time'], $r['ff_time'], $elapsed, $penalty]);
            }
        }
    }
}

$action = $_GET['action'] ?? $_POST['action'] ?? '';

if($action==='events'){
    $rows=$pdo->query("SELECT id,event_name,event_date,location,status FROM rally_events ORDER BY event_date DESC LIMIT 10")->fetchAll();
    ok(['events'=>$rows]);
}

if($action==='tcs'){
    $eid=intval($_GET['event_id']??0); if(!$eid) fail('Missing event_id');
    $rows=$pdo->prepare("SELECT * FROM rally_time_controls WHERE event_id=? ORDER BY sort_order");
    $rows->execute([$eid]); ok(['tcs'=>$rows->fetchAll()]);
}

if($action==='cars'){
    $tcId=intval($_GET['tc_id']??0); if(!$tcId) fail('Missing tc_id');
    $eid=intval($_GET['event_id']??0);
    if(!$eid){$r=$pdo->prepare("SELECT event_id FROM rally_time_controls WHERE id=?");$r->execute([$tcId]);$r=$r->fetch();$eid=$r['event_id']??0;}
    $q=$pdo->prepare("
        SELECT d.id AS device_id, d.car_number, d.driver_name, d.co_driver, d.class, d.car_model,
               t.arrival_time, t.departure_time, t.due_arrival, t.due_departure,
               t.arrival_status, t.arrival_penalty_sec,
               pr.grace_seconds, pr.early_penalty_per_min, pr.late_penalty_per_min, pr.max_lateness_sec
        FROM devices d
        LEFT JOIN rhl_tc_times t ON t.device_id=d.id AND t.tc_id=?
        LEFT JOIN rally_penalty_rules pr ON pr.event_id=?
        WHERE d.status='active'
        ORDER BY t.due_arrival ASC, CAST(d.car_number AS UNSIGNED)
    ");
    if($eid) rh_tc_sync_live($pdo,(int)$eid);
    $q->execute([$tcId,$eid]);
    $cars=$q->fetchAll();
    foreach($cars as &$c){
        if($c['arrival_time'] && $c['due_arrival']){
            $c['live_status']=$c['arrival_status'];
            $c['live_diff_sec']=intdiv(strtotime($c['arrival_time']),60)*60-intdiv(strtotime($c['due_arrival']),60)*60;
        }
    }
    ok(['cars'=>$cars]);
}

if($action==='arrive'){
    $input=json_decode(file_get_contents('php://input'),true)??$_POST;
    $tcId=intval($input['tc_id']??0); if(!$tcId) fail('Missing tc_id');
    $deviceId=intval($input['device_id']??0); if(!$deviceId) fail('Missing device_id');
    $timeStr=$input['time']??date('Y-m-d H:i:s');
    $marshalId=$input['marshal_id']??null;
    $note=$input['note']??null;

    $tc=$pdo->prepare("SELECT * FROM rally_time_controls WHERE id=?");$tc->execute([$tcId]);$tc=$tc->fetch();
    if(!$tc) fail('TC not found');
    $eid=$tc['event_id'];

    $row=$pdo->prepare("SELECT t.*,pr.grace_seconds,pr.early_penalty_per_min,pr.late_penalty_per_min,pr.max_lateness_sec FROM rhl_tc_times t LEFT JOIN rally_penalty_rules pr ON pr.event_id=t.event_id WHERE t.tc_id=? AND t.device_id=?");
    $row->execute([$tcId,$deviceId]); $row=$row->fetch();
    $grace=$row['grace_seconds']??15; $earlyRate=$row['early_penalty_per_min']??10; $lateRate=$row['late_penalty_per_min']??10; $maxLate=$row['max_lateness_sec']??1800;
    $due=$row['due_arrival']??null;

    $pen=calcPenalty($timeStr,$due,$grace,$earlyRate);

    $s=$pdo->prepare("INSERT INTO rhl_tc_times (event_id,tc_id,device_id,arrival_time,due_arrival,arrival_status,arrival_penalty_sec,recorded_by,marshal_note) VALUES (?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE arrival_time=VALUES(arrival_time),arrival_status=VALUES(arrival_status),arrival_penalty_sec=VALUES(arrival_penalty_sec),recorded_by=VALUES(recorded_by),marshal_note=COALESCE(VALUES(marshal_note),marshal_note)");
    $s->execute([$eid,$tcId,$deviceId,$timeStr,$due,$pen['status'],$pen['penalty_sec'],$marshalId,$note]);

    // Sync to results if this is a FF
    if($tc['tc_type']==='ff') syncTcToSectionTimes($pdo, $eid, $deviceId);

    // Due time, status and penalty per the NCR (from the actual times; leg start = first car captured)
    rh_tc_sync_live($pdo,(int)$eid);
    $r=$pdo->prepare("SELECT due_arrival,arrival_status,arrival_penalty_sec FROM rhl_tc_times WHERE tc_id=? AND device_id=?");$r->execute([$tcId,$deviceId]);$r=$r->fetch();
    if($r){$due=$r['due_arrival'];$pen['status']=$r['arrival_status'];$pen['penalty_sec']=(int)$r['arrival_penalty_sec'];$pen['diff_sec']=$due?intdiv(strtotime($timeStr),60)*60-intdiv(strtotime($due),60)*60:0;}
    ok(['status'=>$pen['status'],'penalty_sec'=>$pen['penalty_sec'],'diff_sec'=>$pen['diff_sec'],'due_arrival'=>$due,'arrival_time'=>$timeStr]);
}

if($action==='depart'){
    $input=json_decode(file_get_contents('php://input'),true)??$_POST;
    $tcId=intval($input['tc_id']??0); if(!$tcId) fail('Missing tc_id');
    $deviceId=intval($input['device_id']??0); if(!$deviceId) fail('Missing device_id');
    $timeStr=$input['time']??date('Y-m-d H:i:s');

    $tc=$pdo->prepare("SELECT event_id, tc_type FROM rally_time_controls WHERE id=?");$tc->execute([$tcId]);$tc=$tc->fetch();
    if(!$tc) fail('TC not found');

    $s=$pdo->prepare("INSERT INTO rhl_tc_times (event_id,tc_id,device_id,departure_time) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE departure_time=VALUES(departure_time)");
    $s->execute([$tc['event_id'],$tcId,$deviceId,$timeStr]);

    // Sync to results if this is a SC departure (stage clock started)
    if($tc['tc_type']==='sc') syncTcToSectionTimes($pdo, $tc['event_id'], $deviceId);

    ok(['departure_time'=>$timeStr]);
}

if($action==='dnf'){
    $input=json_decode(file_get_contents('php://input'),true)??$_POST;
    $tcId=intval($input['tc_id']??0); if(!$tcId) fail('Missing tc_id');
    $deviceId=intval($input['device_id']??0); if(!$deviceId) fail('Missing device_id');
    $note=$input['note']??null;

    $tc=$pdo->prepare("SELECT event_id FROM rally_time_controls WHERE id=?");$tc->execute([$tcId]);$tc=$tc->fetch();
    if(!$tc) fail('TC not found');

    $s=$pdo->prepare("INSERT INTO rhl_tc_times (event_id,tc_id,device_id,arrival_status,marshal_note) VALUES (?,?,?,'dnf',?) ON DUPLICATE KEY UPDATE arrival_status='dnf',marshal_note=COALESCE(VALUES(marshal_note),marshal_note)");
    $s->execute([$tc['event_id'],$tcId,$deviceId,$note]);

    // Mark DNF in section_times for any section this TC is an SC/FF of
    $secQ=$pdo->prepare("
        SELECT rs.id FROM rally_sections rs
        JOIN rally_time_controls rtc ON rtc.event_id=rs.event_id
            AND (rtc.tc_code=CONCAT(rs.section_code,'-SC') OR rtc.tc_code=CONCAT(rs.section_code,'-FF'))
        WHERE rtc.id=?
    ");
    $secQ->execute([$tcId]);
    foreach($secQ->fetchAll() as $sec){
        $chk=$pdo->prepare("SELECT id FROM section_times WHERE event_id=? AND section_id=? AND device_id=?");
        $chk->execute([$tc['event_id'],$sec['id'],$deviceId]);
        if($chk->fetch()){
            $pdo->prepare("UPDATE section_times SET status='dnf' WHERE event_id=? AND section_id=? AND device_id=?")->execute([$tc['event_id'],$sec['id'],$deviceId]);
        } else {
            $pdo->prepare("INSERT INTO section_times (event_id,section_id,device_id,start_time,total_seconds,status) VALUES (?,?,?,NOW(),0,'dnf')")->execute([$tc['event_id'],$sec['id'],$deviceId]);
        }
    }

    ok(['message'=>'Car marked DNF']);
}

fail('Unknown action');
