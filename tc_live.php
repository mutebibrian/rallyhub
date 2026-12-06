<?php
require_once __DIR__ . '/rh_guard.php';
if (isset($_GET['api']) || ($_SERVER['HTTP_ACCEPT'] ?? '') === 'application/json') {
    if (!rh_marshal_token_ok() && !rh_app_token_ok()) rh_require_staff();
} else {
    rh_require_staff([], false);
}
/**
 * tc_live.php — Marshal TC Live Entry
 * Mobile-optimised page for marshals to record car arrival/departure times at a TC.
 * Also serves as the JSON API endpoint for the iOS app.
 */
require_once 'config/database.php';
require_once __DIR__ . '/tc_lib.php';   // NCR due times from actual times (leg start = first car captured)

// ── Helper: calculate penalty ─────────────────────────────────────────────────
function calcPenalty($actualDT, $dueDT, $graceSec, $ratePerMin) {
    if(!$actualDT || !$dueDT) return ['status'=>'pending','penalty'=>0,'diff'=>0];
    $diff = strtotime($actualDT) - strtotime($dueDT); // positive = late, negative = early
    $absDiff = abs($diff);
    if($absDiff <= $graceSec) return ['status'=>'ok','penalty'=>0,'diff'=>$diff];
    $penMins = ceil(($absDiff - $graceSec) / 60);
    $penalty = $penMins * $ratePerMin;
    return ['status'=>$diff<0?'early':'late','penalty'=>$penalty,'diff'=>$diff];
}

$eventId = intval($_GET['event_id'] ?? $_POST['event_id'] ?? 0);
if(!$eventId){$ev=$pdo->query("SELECT id FROM rally_events WHERE status='active' ORDER BY event_date DESC LIMIT 1")->fetch();$eventId=$ev['id']??0;}

// ── JSON API for iOS app ───────────────────────────────────────────────────────
$isApi = ($_SERVER['HTTP_ACCEPT']??'')==='application/json' || isset($_GET['api']);
if($isApi){
    header('Content-Type: application/json');
    $apiAction = $_POST['action'] ?? $_GET['action'] ?? '';

    if($apiAction === 'record'){
        $tcId     = intval($_POST['tc_id']??0);
        $deviceId = intval($_POST['device_id']??0);
        $type     = $_POST['type']??'arrival'; // 'arrival' or 'departure'
        $timeStr  = $_POST['time']??date('Y-m-d H:i:s');
        if(!$tcId||!$deviceId){echo json_encode(['ok'=>false,'error'=>'Missing tc_id or device_id']);exit;}

        // Get due time and penalty rules
        $row=$pdo->prepare("SELECT t.*,pr.grace_seconds,pr.early_penalty_per_min,pr.late_penalty_per_min,pr.max_lateness_sec FROM rhl_tc_times t LEFT JOIN rally_penalty_rules pr ON pr.event_id=t.event_id WHERE t.tc_id=? AND t.device_id=?");
        $row->execute([$tcId,$deviceId]); $row=$row->fetch();

        $graceSec=$row['grace_seconds']??15;
        $earlyRate=$row['early_penalty_per_min']??10;
        $lateRate=$row['late_penalty_per_min']??10;
        $maxLate=$row['max_lateness_sec']??1800;

        if($type==='arrival'){
            $due=$row['due_arrival']??null;
            $pen=calcPenalty($timeStr,$due,$graceSec,$earlyRate);
            $st=$pen['status'];
            $s=$pdo->prepare("INSERT INTO rhl_tc_times (event_id,tc_id,device_id,arrival_time,due_arrival,arrival_status,arrival_penalty_sec) VALUES (?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE arrival_time=VALUES(arrival_time),arrival_status=VALUES(arrival_status),arrival_penalty_sec=VALUES(arrival_penalty_sec)");
            $s->execute([$eventId,$tcId,$deviceId,$timeStr,$due,$st,$pen['penalty']]);
            rh_tc_sync_live($pdo,$eventId);
            $r=$pdo->prepare("SELECT due_arrival,arrival_status,arrival_penalty_sec FROM rhl_tc_times WHERE tc_id=? AND device_id=?");$r->execute([$tcId,$deviceId]);$r=$r->fetch(PDO::FETCH_ASSOC);
            if($r){$st=$r['arrival_status'];$pen['penalty']=(int)$r['arrival_penalty_sec'];$pen['diff']=$r['due_arrival']?intdiv(strtotime($timeStr),60)*60-intdiv(strtotime($r['due_arrival']),60)*60:0;}
            echo json_encode(['ok'=>true,'status'=>$st,'penalty_sec'=>$pen['penalty'],'diff_sec'=>$pen['diff'],'due_arrival'=>$r['due_arrival']??null]);
        } else {
            $s=$pdo->prepare("INSERT INTO rhl_tc_times (event_id,tc_id,device_id,departure_time) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE departure_time=VALUES(departure_time)");
            $s->execute([$eventId,$tcId,$deviceId,$timeStr]);
            echo json_encode(['ok'=>true,'departure_time'=>$timeStr]);
        }
        exit;
    }

    if($apiAction === 'cars'){
        $tcId=intval($_GET['tc_id']??0);
        if(!$tcId){echo json_encode(['ok'=>false,'error'=>'Missing tc_id']);exit;}
        rh_tc_sync_live($pdo,$eventId);
        $q=$pdo->prepare("
            SELECT d.id AS device_id, d.car_number, d.driver_name, d.co_driver, d.class,
                   t.arrival_time, t.departure_time, t.due_arrival, t.arrival_status, t.arrival_penalty_sec
            FROM devices d
            LEFT JOIN rhl_tc_times t ON t.device_id=d.id AND t.tc_id=?
            WHERE d.status='active'
            ORDER BY CAST(d.car_number AS UNSIGNED)
        ");
        $q->execute([$tcId]);
        echo json_encode(['ok'=>true,'cars'=>$q->fetchAll(PDO::FETCH_ASSOC)]);
        exit;
    }

    if($apiAction === 'tcs'){
        $q=$pdo->prepare("SELECT * FROM rally_time_controls WHERE event_id=? ORDER BY sort_order");
        $q->execute([$eventId]);
        echo json_encode(['ok'=>true,'tcs'=>$q->fetchAll(PDO::FETCH_ASSOC)]);
        exit;
    }

    echo json_encode(['ok'=>false,'error'=>'Unknown action']);
    exit;
}

// ── Handle web POST (from web UI) ─────────────────────────────────────────────
$msg='';$msgType='ok';
$tcId=intval($_POST['tc_id']??$_GET['tc_id']??0);
$webAction=$_POST['web_action']??'';

if($webAction==='record' && $tcId){
    $deviceId=intval($_POST['device_id']??0);
    $type=$_POST['type']??'arrival';
    $timeStr=$_POST['time']??date('Y-m-d H:i:s');

    $row=$pdo->prepare("SELECT t.*,pr.grace_seconds,pr.early_penalty_per_min,pr.late_penalty_per_min,pr.max_lateness_sec FROM rhl_tc_times t LEFT JOIN rally_penalty_rules pr ON pr.event_id=t.event_id WHERE t.tc_id=? AND t.device_id=?");
    $row->execute([$tcId,$deviceId]); $row=$row->fetch();
    $graceSec=$row['grace_seconds']??15; $earlyRate=$row['early_penalty_per_min']??10;
    $lateRate=$row['late_penalty_per_min']??10; $maxLate=$row['max_lateness_sec']??1800;

    if($type==='arrival'){
        $due=$row['due_arrival']??null;
        $pen=calcPenalty($timeStr,$due,$graceSec,$earlyRate);
        $s=$pdo->prepare("INSERT INTO rhl_tc_times (event_id,tc_id,device_id,arrival_time,due_arrival,arrival_status,arrival_penalty_sec) VALUES (?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE arrival_time=VALUES(arrival_time),arrival_status=VALUES(arrival_status),arrival_penalty_sec=VALUES(arrival_penalty_sec)");
        $s->execute([$eventId,$tcId,$deviceId,$timeStr,$due,$pen['status'],$pen['penalty']]);
        $msg="Car #".intval($_POST['car_num']??0)." arrival recorded.";
    } else {
        $s=$pdo->prepare("INSERT INTO rhl_tc_times (event_id,tc_id,device_id,departure_time) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE departure_time=VALUES(departure_time)");
        $s->execute([$eventId,$tcId,$deviceId,$timeStr]);
        $msg="Car #".intval($_POST['car_num']??0)." departure recorded.";
    }
}

if($webAction==='dnf' && $tcId){
    $deviceId=intval($_POST['device_id']??0);
    $s=$pdo->prepare("INSERT INTO rhl_tc_times (event_id,tc_id,device_id,arrival_status) VALUES (?,?,?,'dnf') ON DUPLICATE KEY UPDATE arrival_status='dnf'");
    $s->execute([$eventId,$tcId,$deviceId]);
    $msg="Car #".intval($_POST['car_num']??0)." marked DNF.";
}

// ── Fetch data ────────────────────────────────────────────────────────────────
// Due times per the NCR: from each car's actual time at the previous control; leg start = the first car's
// start as captured (not the itinerary), the others following at the start interval in start order.
if($eventId) rh_tc_sync_live($pdo,$eventId);
$event=$pdo->prepare("SELECT * FROM rally_events WHERE id=?");$event->execute([$eventId]);$event=$event->fetch();
$tcs=$pdo->prepare("SELECT * FROM rally_time_controls WHERE event_id=? ORDER BY sort_order");$tcs->execute([$eventId]);$tcs=$tcs->fetchAll();
$penRules=$pdo->prepare("SELECT * FROM rally_penalty_rules WHERE event_id=?");$penRules->execute([$eventId]);$penRules=$penRules->fetch();
$grace=$penRules['grace_seconds']??15;
$earlyRate=$penRules['early_penalty_per_min']??10;
$lateRate=$penRules['late_penalty_per_min']??10;

$selTc=null;$cars=[];
if($tcId){
    foreach($tcs as $t){if($t['id']==$tcId){$selTc=$t;break;}}
    $q=$pdo->prepare("
        SELECT d.id AS device_id, d.car_number, d.driver_name, d.co_driver, d.class,
               t.arrival_time, t.departure_time, t.due_arrival, t.due_departure,
               t.arrival_status, t.arrival_penalty_sec
        FROM devices d
        LEFT JOIN rhl_tc_times t ON t.device_id=d.id AND t.tc_id=? AND t.event_id=?
        WHERE d.status='active'
        ORDER BY t.due_arrival ASC, CAST(d.car_number AS UNSIGNED)
    ");
    $q->execute([$tcId,$eventId]); $cars=$q->fetchAll();
}

function fmtTime($dt){if(!$dt)return '--';return date('H:i:s',strtotime($dt));}
function diffStr($sec){
    if($sec===0)return 'ON TIME';
    $abs=abs($sec); $m=floor($abs/60); $s=$abs%60;
    $str=($m>0?$m."m ":"")+$s."s";
    return $sec<0?"-{$m}m {$s}s EARLY":"+{$m}m {$s}s LATE";
}
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1,maximum-scale=1,user-scalable=no">
<title>TC Marshal — <?=htmlspecialchars($event['event_name']??'Event')?> — Rally Hub</title><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;700;800;900&family=Barlow:wght@400;500;600&display=swap" rel="stylesheet">
<style>
:root{--p:#D9831E;--s:#111318;--green:#166534;--gbg:#dcfce7;--red:#991b1b;--rbg:#fee2e2;--amber:#92400e;--ambg:#fef3c7;--grey:#374151;--gbg2:#f3f4f6;--bd:rgba(0,0,0,.10);--bg:#F0EDE6;}
*{box-sizing:border-box;margin:0;padding:0;-webkit-tap-highlight-color:transparent;}
body{background:var(--bg);font-family:Barlow,sans-serif;color:#111;min-height:100vh;}
.hdr{background:#fff;color:var(--s);padding:10px 14px 10px;position:sticky;top:0;z-index:10;border-bottom:3px solid var(--p);box-shadow:0 1px 8px rgba(0,0,0,.05);}
.hdr-logo{height:28px;width:auto;display:block;margin-bottom:4px}
.hdr-top{display:flex;align-items:center;justify-content:space-between;margin-bottom:8px;}
.hdr h1{font-family:"Barlow Condensed",sans-serif;font-weight:900;font-size:1.1rem;line-height:1;}
.clock{font-family:"Barlow Condensed",sans-serif;font-weight:900;font-size:1.1rem;letter-spacing:0.05em;background:#F7F4EF;border:1px solid var(--bd);padding:4px 10px;border-radius:6px;font-variant-numeric:tabular-nums;}
.tc-sel{display:flex;gap:6px;overflow-x:auto;padding-bottom:2px;scrollbar-width:none;}
.tc-sel::-webkit-scrollbar{display:none;}
.tc-btn{flex-shrink:0;padding:5px 12px;border-radius:16px;font-family:"Barlow Condensed",sans-serif;font-weight:800;font-size:0.75rem;text-transform:uppercase;background:#F7F4EF;color:#4B5563;text-decoration:none;border:1.5px solid transparent;}
.tc-btn.act{background:var(--p);color:#fff;border-color:var(--p);}
.msg{padding:10px 14px;font-weight:600;font-size:0.85rem;background:#dcfce7;color:#166534;border-bottom:1px solid #bbf7d0;}
/* Car cards */
.list{padding:10px 10px 80px;}
.car-card{background:#fff;border-radius:12px;border:1px solid var(--bd);box-shadow:0 1px 6px rgba(0,0,0,.04);margin-bottom:10px;overflow:hidden;}
.car-top{display:flex;align-items:center;gap:10px;padding:10px 12px 8px;}
.car-num{background:var(--s);color:#fff;font-family:"Barlow Condensed",sans-serif;font-weight:900;font-size:1.3rem;width:44px;height:44px;border-radius:6px;display:flex;align-items:center;justify-content:center;flex-shrink:0;}
.car-info{flex:1;min-width:0;}
.car-name{font-weight:700;font-size:0.95rem;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
.car-class{font-size:0.7rem;font-weight:700;text-transform:uppercase;color:#888;}
.due-row{display:flex;align-items:center;justify-content:space-between;padding:4px 12px 8px;border-bottom:1px solid #f0f0f0;}
.due-label{font-size:0.68rem;text-transform:uppercase;font-weight:700;color:#888;}
.due-time{font-family:"Barlow Condensed",sans-serif;font-weight:900;font-size:1.05rem;}
.status-row{display:flex;align-items:center;justify-content:space-between;padding:6px 12px;background:#F7F4EF;}
.time-block{text-align:center;min-width:80px;}
.time-label{font-size:0.62rem;text-transform:uppercase;font-weight:700;color:#888;margin-bottom:2px;}
.time-val{font-family:"Barlow Condensed",sans-serif;font-weight:800;font-size:0.95rem;}
.diff-badge{font-family:"Barlow Condensed",sans-serif;font-weight:900;font-size:0.75rem;padding:3px 8px;border-radius:12px;text-align:center;}
.diff-ok{background:var(--gbg);color:var(--green);}
.diff-early{background:var(--ambg);color:var(--amber);}
.diff-late,.diff-dsq{background:var(--rbg);color:var(--red);}
.diff-pending{background:#f3f4f6;color:#666;}
.pen-row{padding:4px 12px 2px;text-align:center;}
.pen-val{font-family:"Barlow Condensed",sans-serif;font-weight:900;font-size:0.85rem;color:var(--red);}
/* Action buttons */
.actions{display:flex;gap:6px;padding:8px 10px;background:#F7F4EF;border-top:1px solid var(--bd);}
.act-btn{flex:1;padding:12px 6px;border:none;border-radius:8px;font-family:"Barlow Condensed",sans-serif;font-weight:900;font-size:0.85rem;text-transform:uppercase;cursor:pointer;letter-spacing:0.03em;}
.btn-arrive{background:var(--p);color:#fff;}
.btn-depart{background:#166534;color:#fff;}
.btn-dnf{background:#9f1239;color:#fff;flex:0 0 auto;padding:12px 10px;}
.btn-done{background:#e0e7ff;color:#3730a3;flex:1;}
.btn-disabled{background:#e5e7eb;color:#9ca3af;cursor:not-allowed;}
/* Modal for time override */
.modal-bg{display:none;position:fixed;inset:0;background:rgba(0,0,0,0.5);z-index:100;align-items:flex-end;}
.modal-bg.show{display:flex;}
.modal{background:#fff;border-radius:16px 16px 0 0;padding:20px 16px 32px;width:100%;max-height:60vh;}
.modal h3{font-family:"Barlow Condensed",sans-serif;font-weight:900;font-size:1.1rem;margin-bottom:12px;}
.modal input[type=time]{width:100%;padding:12px;font-size:1.3rem;font-family:"Barlow Condensed",sans-serif;font-weight:700;border:2px solid var(--p);border-radius:8px;margin-bottom:12px;text-align:center;}
.modal-btns{display:flex;gap:8px;}
.modal-btns button{flex:1;padding:12px;border:none;border-radius:8px;font-family:"Barlow Condensed",sans-serif;font-weight:900;font-size:0.9rem;cursor:pointer;}
.btn-cancel{background:#f3f4f6;color:#374151;}
.btn-confirm{background:var(--p);color:#fff;}
/* Empty state */
.empty{text-align:center;padding:40px 20px;color:#999;}
.empty .icon{font-size:2.5rem;margin-bottom:8px;}
/* DNF overlay */
.card-dnf{opacity:0.6;}
.dnf-badge{background:var(--rbg);color:var(--red);font-family:"Barlow Condensed",sans-serif;font-weight:900;font-size:0.85rem;padding:3px 10px;border-radius:4px;}
/* Stats bar */
.stats-bar{background:#fff;border-bottom:1px solid var(--bd);padding:8px 12px;display:flex;gap:12px;overflow-x:auto;}
.stat{text-align:center;min-width:60px;}
.stat-val{font-family:"Barlow Condensed",sans-serif;font-weight:900;font-size:1.1rem;}
.stat-lbl{font-size:0.6rem;text-transform:uppercase;font-weight:700;color:#888;}
.s-green{color:var(--green);}
.s-amber{color:#D97706;}
.s-red{color:#dc2626;}
.s-grey{color:#6b7280;}
</style>
</head>
<body>
<div class="hdr">
  <div class="hdr-top">
    <div>
      <img class="hdr-logo" src="uploads/rallyhublogo.png" alt="Rally Hub">
      <div style="font-size:0.68rem;color:#6B7280;text-transform:uppercase;letter-spacing:0.07em"><?=htmlspecialchars($event['event_name']??'')?></div>
      <h1><?=$selTc?htmlspecialchars($selTc['tc_code'].' — '.$selTc['tc_name']):'Select a TC below'?></h1>
    </div>
    <div class="clock" id="clock">00:00:00</div>
  </div>
  <div class="tc-sel">
    <?php foreach($tcs as $t):
      $icons=['tc'=>'📍','sc'=>'🚦','ff'=>'🏁','service'=>'🔧','regroup'=>'⏸','finish'=>'🏆'];
      $ic=$icons[$t['tc_type']]??'📍';
    ?>
    <a href="?event_id=<?=$eventId?>&tc_id=<?=$t['id']?>" class="tc-btn <?=$t['id']==$tcId?'act':''?>"><?=$ic?> <?=htmlspecialchars($t['tc_code'])?></a>
    <?php endforeach;?>
  </div>
</div>

<?php if($msg):?><div class="msg">✓ <?=htmlspecialchars($msg)?></div><?php endif;?>

<?php if(!$tcId||!$selTc):?>
<div class="empty"><div class="icon">📍</div><p>Select a Time Control above to start recording.</p></div>

<?php else:
// Compute stats
$arrived=0;$departed=0;$earlyC=0;$lateC=0;$dnfC=0;$pending=0;
foreach($cars as $c){
    if($c['arrival_status']==='dnf'){$dnfC++;continue;}
    if($c['arrival_time']){$arrived++;if($c['arrival_status']==='early')$earlyC++;if($c['arrival_status']==='late')$lateC++;}else{$pending++;}
    if($c['departure_time'])$departed++;
}
?>
<div class="stats-bar">
  <div class="stat"><div class="stat-val s-grey"><?=$pending?></div><div class="stat-lbl">Waiting</div></div>
  <div class="stat"><div class="stat-val s-green"><?=$arrived?></div><div class="stat-lbl">Arrived</div></div>
  <div class="stat"><div class="stat-val" style="color:#3b82f6"><?=$departed?></div><div class="stat-lbl">Departed</div></div>
  <div class="stat"><div class="stat-val s-amber"><?=$earlyC?></div><div class="stat-lbl">Early</div></div>
  <div class="stat"><div class="stat-val s-red"><?=$lateC?></div><div class="stat-lbl">Late</div></div>
  <div class="stat"><div class="stat-val s-red"><?=$dnfC?></div><div class="stat-lbl">DNF</div></div>
</div>

<div class="list">
<?php if(!$cars):?><div class="empty"><div class="icon">🚗</div><p>No cars found. Add devices in the admin panel.</p></div>
<?php else: foreach($cars as $c):
    $isDnf = $c['arrival_status']==='dnf';
    $hasArrived = !empty($c['arrival_time']);
    $hasDeparted = !empty($c['departure_time']);
    // compute live penalty info
    $penInfo=['status'=>$c['arrival_status']??'pending','penalty'=>$c['arrival_penalty_sec']??0,'diff'=>0];
    if($hasArrived && $c['due_arrival']){
        // status and penalty already worked out per the NCR (whole minutes, Art. 44.2.10); diff for display
        $penInfo['diff']=intdiv(strtotime($c['arrival_time']),60)*60-intdiv(strtotime($c['due_arrival']),60)*60;
    }
?>
<div class="car-card <?=$isDnf?'card-dnf':''?>">
  <div class="car-top">
    <div class="car-num"><?=htmlspecialchars($c['car_number'])?></div>
    <div class="car-info">
      <div class="car-name"><?=htmlspecialchars($c['driver_name'])?></div>
      <div class="car-class"><?=htmlspecialchars($c['class']??'')?><?=!empty($c['co_driver'])?' · '.htmlspecialchars($c['co_driver']):'';?></div>
    </div>
    <?php if($isDnf):?><span class="dnf-badge">DNF</span><?php endif;?>
  </div>

  <div class="due-row">
    <div><div class="due-label">Due Arrival</div><div class="due-time"><?=$c['due_arrival']?date('H:i:s',strtotime($c['due_arrival'])):'--:--:--'?></div></div>
    <div class="diff-badge diff-<?=htmlspecialchars($penInfo['status'])?>">
      <?php if($penInfo['status']==='ok'):?>✓ ON TIME
      <?php elseif($penInfo['status']==='early'):?>▲ <?=abs(floor($penInfo['diff']/60))?>m <?=abs($penInfo['diff'])%60?>s EARLY
      <?php elseif($penInfo['status']==='late'):?>▼ <?=floor($penInfo['diff']/60)?>m <?=$penInfo['diff']%60?>s LATE
      <?php elseif($penInfo['status']==='dsq'):?>⛔ EXCLUDED
      <?php else:?>— WAITING<?php endif;?>
    </div>
  </div>

  <div class="status-row">
    <div class="time-block"><div class="time-label">Arrival</div><div class="time-val <?=$hasArrived?'s-green':'s-grey'?>"><?=fmtTime($c['arrival_time']??null)?></div></div>
    <div class="time-block"><div class="time-label">Departure</div><div class="time-val <?=$hasDeparted?'s-green':'s-grey'?>"><?=fmtTime($c['departure_time']??null)?></div></div>
  </div>

  <?php if($penInfo['penalty']>0):?>
  <div class="pen-row"><span class="pen-val">⚠ +<?=$penInfo['penalty']?>s TC penalty</span></div>
  <?php endif;?>

  <?php if(!$isDnf):?>
  <div class="actions">
    <?php if(!$hasArrived):?>
    <button class="act-btn btn-arrive" onclick="quickRecord(<?=$c['device_id']?>,<?=$tcId?>,'arrival','<?=htmlspecialchars($c['car_number'])?>',this)">🟢 ARRIVE</button>
    <button class="act-btn btn-arrive" style="background:#1e40af;flex:0 0 auto;padding:12px 10px" onclick="manualRecord(<?=$c['device_id']?>,<?=$tcId?>,'arrival','<?=htmlspecialchars($c['car_number'])?>')">✏</button>
    <?php elseif(!$hasDeparted):?>
    <button class="act-btn btn-done btn-disabled" disabled>✓ Arrived <?=fmtTime($c['arrival_time'])?></button>
    <button class="act-btn btn-depart" onclick="quickRecord(<?=$c['device_id']?>,<?=$tcId?>,'departure','<?=htmlspecialchars($c['car_number'])?>',this)">🚦 DEPART</button>
    <button class="act-btn btn-depart" style="background:#14532d;flex:0 0 auto;padding:12px 10px" onclick="manualRecord(<?=$c['device_id']?>,<?=$tcId?>,'departure','<?=htmlspecialchars($c['car_number'])?>')">✏</button>
    <?php else:?>
    <button class="act-btn btn-done btn-disabled" disabled>✓ Done — departed <?=fmtTime($c['departure_time'])?></button>
    <?php endif;?>
    <button class="act-btn btn-dnf" onclick="markDnf(<?=$c['device_id']?>,<?=$tcId?>,'<?=htmlspecialchars($c['car_number'])?>',this)">DNF</button>
  </div>
  <?php endif;?>
</div>
<?php endforeach; endif; ?>
</div>

<!-- Manual time modal -->
<div class="modal-bg" id="modal">
  <div class="modal">
    <h3 id="modal-title">Record Time</h3>
    <input type="time" id="modal-time" step="1">
    <div class="modal-btns">
      <button class="btn-cancel" onclick="closeModal()">Cancel</button>
      <button class="btn-confirm" id="modal-confirm" onclick="confirmManual()">Confirm</button>
    </div>
  </div>
</div>
<?php endif;?>

<script>
// Live clock
function tick(){
    const now=new Date();
    document.getElementById('clock').textContent=
        String(now.getHours()).padStart(2,'0')+':'+
        String(now.getMinutes()).padStart(2,'0')+':'+
        String(now.getSeconds()).padStart(2,'0');
}
tick(); setInterval(tick,1000);

let _pendingDeviceId,_pendingTcId,_pendingType,_pendingCarNum;

function quickRecord(deviceId,tcId,type,carNum,btn){
    const now=new Date();
    const pad=n=>String(n).padStart(2,'0');
    const timeStr=now.getFullYear()+'-'+pad(now.getMonth()+1)+'-'+pad(now.getDate())+' '+pad(now.getHours())+':'+pad(now.getMinutes())+':'+pad(now.getSeconds());
    btn.textContent='⏳ Saving…'; btn.disabled=true;
    const form=document.createElement('form');
    form.method='post';form.action='';
    const fields={web_action:'record',event_id:<?=$eventId?>,tc_id:tcId,device_id:deviceId,type:type,time:timeStr,car_num:carNum};
    for(const[k,v] of Object.entries(fields)){
        const i=document.createElement('input');i.type='hidden';i.name=k;i.value=v;form.appendChild(i);
    }
    document.body.appendChild(form);form.submit();
}

function manualRecord(deviceId,tcId,type,carNum){
    _pendingDeviceId=deviceId;_pendingTcId=tcId;_pendingType=type;_pendingCarNum=carNum;
    const now=new Date();
    const pad=n=>String(n).padStart(2,'0');
    document.getElementById('modal-time').value=pad(now.getHours())+':'+pad(now.getMinutes())+':'+pad(now.getSeconds());
    document.getElementById('modal-title').textContent=(type==='arrival'?'🟢 Arrival':'🚦 Departure')+' — Car #'+carNum;
    document.getElementById('modal').classList.add('show');
}

function confirmManual(){
    const timeInput=document.getElementById('modal-time').value;
    const now=new Date();
    const pad=n=>String(n).padStart(2,'0');
    const dateStr=now.getFullYear()+'-'+pad(now.getMonth()+1)+'-'+pad(now.getDate());
    const timeStr=dateStr+' '+timeInput+(timeInput.length===5?':00':'');
    const form=document.createElement('form');form.method='post';form.action='';
    const fields={web_action:'record',event_id:<?=$eventId?>,tc_id:_pendingTcId,device_id:_pendingDeviceId,type:_pendingType,time:timeStr,car_num:_pendingCarNum};
    for(const[k,v] of Object.entries(fields)){const i=document.createElement('input');i.type='hidden';i.name=k;i.value=v;form.appendChild(i);}
    document.body.appendChild(form);form.submit();
}

function closeModal(){document.getElementById('modal').classList.remove('show');}

function markDnf(deviceId,tcId,carNum,btn){
    if(!confirm('Mark Car #'+carNum+' as DNF at this TC?'))return;
    btn.textContent='⏳'; btn.disabled=true;
    const form=document.createElement('form');form.method='post';form.action='';
    const fields={web_action:'dnf',event_id:<?=$eventId?>,tc_id:tcId,device_id:deviceId,car_num:carNum};
    for(const[k,v] of Object.entries(fields)){const i=document.createElement('input');i.type='hidden';i.name=k;i.value=v;form.appendChild(i);}
    document.body.appendChild(form);form.submit();
}

// Auto-refresh every 30s to pick up other marshals' updates
setTimeout(()=>location.reload(),30000);
</script>
</body>
</html>
