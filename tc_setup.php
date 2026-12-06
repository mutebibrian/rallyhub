<?php
require_once __DIR__ . '/rh_guard.php'; rh_require_staff(['admin','organiser','coc'], false);
require_once 'config/database.php';

// ── Auto-create all TC tables ────────────────────────────────────────────────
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

$pdo->exec("CREATE TABLE IF NOT EXISTS rally_road_sections (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    event_id        INT NOT NULL,
    from_tc_id      INT NOT NULL,
    to_tc_id        INT NOT NULL,
    min_time_seconds INT NOT NULL DEFAULT 0,
    INDEX idx_event (event_id)
)");

$pdo->exec("CREATE TABLE IF NOT EXISTS rally_start_list (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    event_id    INT NOT NULL,
    device_id   INT NOT NULL,
    start_order INT NOT NULL,
    due_time    TIME NOT NULL,
    UNIQUE KEY uq_event_device (event_id, device_id)
)");

$pdo->exec("CREATE TABLE IF NOT EXISTS rhl_tc_times (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    event_id            INT NOT NULL,
    tc_id               INT NOT NULL,
    device_id           INT NOT NULL,
    arrival_time        DATETIME NULL,
    departure_time      DATETIME NULL,
    due_arrival         DATETIME NULL,
    due_departure       DATETIME NULL,
    arrival_status      ENUM('pending','ok','early','late','dnf','dsq') DEFAULT 'pending',
    arrival_penalty_sec INT DEFAULT 0,
    marshal_note        VARCHAR(255),
    recorded_by         VARCHAR(100),
    created_at          TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at          TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_tc_device (tc_id, device_id),
    INDEX idx_event_tc (event_id, tc_id)
)");

$pdo->exec("CREATE TABLE IF NOT EXISTS rally_penalty_rules (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    event_id            INT NOT NULL UNIQUE,
    grace_seconds       INT DEFAULT 15,
    early_penalty_per_min INT DEFAULT 10,
    late_penalty_per_min  INT DEFAULT 10,
    max_lateness_sec    INT DEFAULT 1800
)");

// ── Handle POST actions ───────────────────────────────────────────────────────
$msg = ''; $err = '';
$action = $_POST['action'] ?? '';
$eventId = intval($_POST['event_id'] ?? $_GET['event_id'] ?? 0);
if(!$eventId){$ev=$pdo->query("SELECT id FROM rally_events WHERE status='active' ORDER BY event_date DESC LIMIT 1")->fetch();$eventId=$ev['id']??0;}

if($action === 'add_tc' && $eventId){
    $code = trim($_POST['tc_code']??'');
    $name = trim($_POST['tc_name']??'');
    $type = $_POST['tc_type']??'tc';
    $leg  = intval($_POST['leg']??1);
    $ord  = intval($_POST['sort_order']??0);
    if($code && $name){
        $s=$pdo->prepare("INSERT INTO rally_time_controls (event_id,tc_code,tc_name,tc_type,leg,sort_order) VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE tc_name=VALUES(tc_name),tc_type=VALUES(tc_type),leg=VALUES(leg),sort_order=VALUES(sort_order)");
        $s->execute([$eventId,$code,$name,$type,$leg,$ord]);
        $msg = "TC $code saved.";
    } else { $err = "Code and name required."; }
}

if($action === 'del_tc'){
    $id=intval($_POST['tc_id']??0);
    $pdo->prepare("DELETE FROM rally_time_controls WHERE id=? AND event_id=?")->execute([$id,$eventId]);
    $pdo->prepare("DELETE FROM rally_road_sections WHERE from_tc_id=? OR to_tc_id=?")->execute([$id,$id]);
    $msg = "TC deleted.";
}

if($action === 'save_road'){
    $from=intval($_POST['from_tc']??0);$to=intval($_POST['to_tc']??0);
    $mins=intval($_POST['mins']??0);$secs=intval($_POST['secs']??0);
    $total=$mins*60+$secs;
    if($from && $to && $from!==$to){
        $s=$pdo->prepare("INSERT INTO rally_road_sections (event_id,from_tc_id,to_tc_id,min_time_seconds) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE min_time_seconds=VALUES(min_time_seconds)");
        $pdo->exec("ALTER TABLE rally_road_sections ADD UNIQUE KEY uq_from_to(from_tc_id,to_tc_id)") ;
        $s->execute([$eventId,$from,$to,$total]);
        $msg = "Road section saved.";
    }
}

if($action === 'del_road'){
    $pdo->prepare("DELETE FROM rally_road_sections WHERE id=?")->execute([intval($_POST['rs_id']??0)]);
    $msg = "Road section deleted.";
}

if($action === 'save_start'){
    $did=intval($_POST['device_id']??0);$ord=intval($_POST['start_order']??0);$due=trim($_POST['due_time']??'');
    if($did && $due){
        $s=$pdo->prepare("INSERT INTO rally_start_list (event_id,device_id,start_order,due_time) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE start_order=VALUES(start_order),due_time=VALUES(due_time)");
        $s->execute([$eventId,$did,$ord,$due]);
        $msg = "Start entry saved.";
    }
}

if($action === 'del_start'){
    $pdo->prepare("DELETE FROM rally_start_list WHERE id=?")->execute([intval($_POST['sl_id']??0)]);
    $msg = "Start entry deleted.";
}

if($action === 'save_penalty'){
    $grace=intval($_POST['grace']??15);$ep=intval($_POST['ep']??10);$lp=intval($_POST['lp']??10);$ml=intval($_POST['max_late']??1800);
    $s=$pdo->prepare("INSERT INTO rally_penalty_rules (event_id,grace_seconds,early_penalty_per_min,late_penalty_per_min,max_lateness_sec) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE grace_seconds=VALUES(grace_seconds),early_penalty_per_min=VALUES(early_penalty_per_min),late_penalty_per_min=VALUES(late_penalty_per_min),max_lateness_sec=VALUES(max_lateness_sec)");
    $s->execute([$eventId,$grace,$ep,$lp,$ml]);
    $msg = "Penalty rules saved.";
}

if($action === 'compute_dues' && $eventId){
    // Compute due arrival/departure for all cars at all TCs based on start list + road sections
    $tcs=$pdo->prepare("SELECT * FROM rally_time_controls WHERE event_id=? ORDER BY sort_order");
    $tcs->execute([$eventId]); $tcs=$tcs->fetchAll();
    $starts=$pdo->prepare("SELECT sl.*,d.car_number FROM rally_start_list sl JOIN devices d ON d.id=sl.device_id WHERE sl.event_id=? ORDER BY sl.start_order");
    $starts->execute([$eventId]); $starts=$starts->fetchAll();
    $rules=$pdo->prepare("SELECT * FROM rally_penalty_rules WHERE event_id=?");
    $rules->execute([$eventId]); $rules=$rules->fetch();
    $roadSecs=$pdo->prepare("SELECT * FROM rally_road_sections WHERE event_id=?");
    $roadSecs->execute([$eventId]); $roads=[];
    foreach($roadSecs->fetchAll() as $r) $roads[$r['from_tc_id']][$r['to_tc_id']]=$r['min_time_seconds'];
    // first TC is the start TC
    if($tcs && $starts){
        $firstTc=$tcs[0];
        $ins=$pdo->prepare("INSERT INTO rhl_tc_times (event_id,tc_id,device_id,due_arrival,arrival_status) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE due_arrival=VALUES(due_arrival)");
        foreach($starts as $s){
            // TC1 due = due_time from start list
            $date=date('Y-m-d');
            $due1=date('Y-m-d H:i:s',strtotime("$date {$s['due_time']}"));
            $ins->execute([$eventId,$firstTc['id'],$s['device_id'],$due1,'pending']);
            // propagate through subsequent TCs using road section times
            $prevTc=$firstTc; $prevDue=$due1;
            for($i=1;$i<count($tcs);$i++){
                $curTc=$tcs[$i];
                $rs=$roads[$prevTc['id']][$curTc['id']]??null;
                if($rs!==null){
                    $dueTs=strtotime($prevDue)+$rs;
                    $dueStr=date('Y-m-d H:i:s',$dueTs);
                    $ins->execute([$eventId,$curTc['id'],$s['device_id'],$dueStr,'pending']);
                    $prevDue=$dueStr;
                }
                $prevTc=$curTc;
            }
        }
        $msg = "Due times computed for all cars.";
    } else { $err = "Need TCs and start list first."; }
}

// ── Fetch current data ────────────────────────────────────────────────────────
$events=$pdo->query("SELECT id,event_name FROM rally_events ORDER BY event_date DESC")->fetchAll();
$tcs=[]; $roads=[]; $startList=[]; $penRules=null;
if($eventId){
    $q=$pdo->prepare("SELECT * FROM rally_time_controls WHERE event_id=? ORDER BY sort_order");$q->execute([$eventId]);$tcs=$q->fetchAll();
    $q=$pdo->prepare("SELECT rs.*,f.tc_code AS from_code,t.tc_code AS to_code,f.tc_name AS from_name,t.tc_name AS to_name FROM rally_road_sections rs JOIN rally_time_controls f ON f.id=rs.from_tc_id JOIN rally_time_controls t ON t.id=rs.to_tc_id WHERE rs.event_id=? ORDER BY f.sort_order");$q->execute([$eventId]);$roads=$q->fetchAll();
    $q=$pdo->prepare("SELECT sl.*,d.car_number,d.driver_name FROM rally_start_list sl JOIN devices d ON d.id=sl.device_id WHERE sl.event_id=? ORDER BY sl.start_order");$q->execute([$eventId]);$startList=$q->fetchAll();
    $q=$pdo->prepare("SELECT * FROM rally_penalty_rules WHERE event_id=?");$q->execute([$eventId]);$penRules=$q->fetch();
    $devices=$pdo->query("SELECT id,car_number,driver_name FROM devices WHERE status='active' ORDER BY CAST(car_number AS UNSIGNED)")->fetchAll();
}
$tcTypes=['tc'=>'Time Control (TC)','sc'=>'Start Control (SC)','ff'=>'Flying Finish (FF)','service'=>'Service Park','regroup'=>'Regrouping','finish'=>'Finish Control'];
$tab=$_GET['tab']??'tcs';
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>TC Setup — <?=htmlspecialchars($events[array_search($eventId,array_column($events,'id'))]['event_name']??'Event')?> — Rally Hub</title><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;700;800;900&family=Barlow:wght@400;500;600&display=swap" rel="stylesheet">
<style>
:root{--p:#D9831E;--s:#111318;--red:#D7263D;--green:#1E9E5A;--amber:#92400e;--bd:rgba(0,0,0,.10);--bg:#F0EDE6;}
*{box-sizing:border-box;margin:0;padding:0;}
body{background:var(--bg);font-family:Barlow,sans-serif;font-size:14px;color:#1A1D23;}
.top{background:#fff;color:var(--s);padding:10px 16px;display:flex;align-items:center;gap:12px;flex-wrap:wrap;border-bottom:1px solid var(--bd);box-shadow:0 1px 8px rgba(0,0,0,.05);}
.top h1{font-family:"Barlow Condensed",sans-serif;font-weight:900;font-size:1.3rem;text-transform:uppercase;letter-spacing:.04em;display:flex;align-items:center;gap:12px;}
.top h1 img{height:32px;width:auto;}
.top select{padding:7px 10px;border-radius:8px;border:1px solid var(--bd);background:#fff;color:var(--s);font-size:0.85rem;font-weight:700;}
.tabs{background:#fff;border-bottom:2px solid var(--bd);display:flex;overflow-x:auto;}
.tab{padding:10px 18px;font-family:"Barlow Condensed",sans-serif;font-weight:700;font-size:0.8rem;text-transform:uppercase;color:#666;text-decoration:none;border-bottom:3px solid transparent;white-space:nowrap;margin-bottom:-2px;}
.tab.act{color:var(--p);border-bottom-color:var(--p);}
.wrap{max-width:900px;margin:16px auto;padding:0 12px;}
.card{background:#fff;border:1px solid var(--bd);border-radius:12px;margin-bottom:16px;box-shadow:0 1px 8px rgba(0,0,0,.04);overflow:hidden;}
.ch{background:#fff;border-top:3px solid var(--p);border-bottom:1px solid var(--bd);padding:10px 14px;font-family:"Barlow Condensed",sans-serif;font-weight:800;font-size:0.85rem;text-transform:uppercase;color:var(--s);display:flex;justify-content:space-between;align-items:center;}
.cb{padding:14px;}
.form-row{display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end;margin-bottom:10px;}
.fg{display:flex;flex-direction:column;gap:4px;}
.fg label{font-size:0.7rem;font-weight:700;text-transform:uppercase;color:#666;}
.fg input,.fg select{padding:8px 10px;border:1px solid rgba(0,0,0,.15);border-radius:8px;font-size:0.85rem;min-width:120px;}
.btn{padding:8px 16px;border:none;border-radius:8px;font-family:"Barlow Condensed",sans-serif;font-weight:800;font-size:0.8rem;text-transform:uppercase;cursor:pointer;white-space:nowrap;}
.btn-p{background:var(--p);color:#fff;}
.btn-r{background:var(--red);color:#fff;}
.btn-g{background:var(--green);color:#fff;}
.btn-sm{padding:4px 10px;font-size:0.72rem;}
table.tbl{width:100%;border-collapse:collapse;}
.tbl th{background:#F7F4EF;padding:7px 10px;font-family:"Barlow Condensed",sans-serif;font-weight:800;font-size:0.68rem;text-transform:uppercase;color:#6B7280;border-bottom:1px solid var(--bd);text-align:left;}
.tbl td{padding:7px 10px;border-bottom:1px solid #f0f0f0;vertical-align:middle;}
.tbl tr:last-child td{border-bottom:none;}
.badge{display:inline-block;padding:2px 7px;border-radius:3px;font-family:"Barlow Condensed",sans-serif;font-weight:800;font-size:0.65rem;text-transform:uppercase;}
.badge-tc{background:#dbeafe;color:#1d4ed8;}
.badge-sc{background:#dcfce7;color:#166534;}
.badge-ff{background:#fef3c7;color:#92400e;}
.badge-svc{background:#f3f4f6;color:#374151;}
.msg{padding:10px 14px;border-radius:4px;margin-bottom:14px;font-weight:600;font-size:0.85rem;}
.msg-ok{background:#dcfce7;color:#166534;border:1px solid #bbf7d0;}
.msg-err{background:#fee2e2;color:#991b1b;border:1px solid #fecaca;}
.info{font-size:0.78rem;color:#666;padding:10px 14px;}
.links{display:flex;gap:8px;flex-wrap:wrap;padding:10px 0 0;}
</style>
</head>
<body>
<div class="top">
  <h1><a href="index.php"><img src="uploads/rallyhublogo.png" alt="Rally Hub"></a>TC Setup</h1>
  <form method="get" style="display:flex;gap:8px;align-items:center">
    <select name="event_id" onchange="this.form.submit()">
      <?php foreach($events as $e):?><option value="<?=$e['id']?>" <?=$e['id']==$eventId?'selected':''?>><?=htmlspecialchars($e['event_name'])?></option><?php endforeach;?>
    </select>
    <input type="hidden" name="tab" value="<?=htmlspecialchars($tab)?>">
  </form>
  <div class="links">
    <a href="tc_live.php?event_id=<?=$eventId?>" style="color:#4B5563;font-size:0.8rem;font-weight:700;text-decoration:none;background:#F7F4EF;border:1px solid rgba(0,0,0,.10);padding:5px 10px;border-radius:4px;">📱 Marshal Live</a>
    <a href="results_public.php?event_id=<?=$eventId?>" style="color:#4B5563;font-size:0.8rem;font-weight:700;text-decoration:none;background:#F7F4EF;border:1px solid rgba(0,0,0,.10);padding:5px 10px;border-radius:4px;">🏁 Results</a>
  </div>
</div>

<div class="tabs">
  <?php foreach(['tcs'=>'Time Controls','roads'=>'Road Sections','startlist'=>'Start List','penalty'=>'Penalty Rules'] as $k=>$v):?>
  <a href="?event_id=<?=$eventId?>&tab=<?=$k?>" class="tab <?=$tab===$k?'act':''?>"><?=$v?></a>
  <?php endforeach;?>
</div>

<div class="wrap">
<?php if($msg):?><div class="msg msg-ok">✓ <?=htmlspecialchars($msg)?></div><?php endif;?>
<?php if($err):?><div class="msg msg-err">✗ <?=htmlspecialchars($err)?></div><?php endif;?>

<?php if($tab==='tcs'):?>
<!-- ── TIME CONTROLS ── -->
<div class="card">
  <div class="ch">Add Time Control</div>
  <div class="cb">
    <form method="post">
    <input type="hidden" name="action" value="add_tc"><input type="hidden" name="event_id" value="<?=$eventId?>">
    <div class="form-row">
      <div class="fg"><label>Code</label><input name="tc_code" placeholder="TC1" required></div>
      <div class="fg"><label>Name</label><input name="tc_name" placeholder="Time Control 1" required style="min-width:200px"></div>
      <div class="fg"><label>Type</label><select name="tc_type"><?php foreach($tcTypes as $k=>$v):?><option value="<?=$k?>"><?=$v?></option><?php endforeach;?></select></div>
      <div class="fg"><label>Leg</label><input name="leg" type="number" value="1" min="1" style="width:60px"></div>
      <div class="fg"><label>Order</label><input name="sort_order" type="number" value="<?=count($tcs)+1?>" style="width:70px"></div>
      <button class="btn btn-p" type="submit">Add TC</button>
    </div>
    </form>
  </div>
</div>
<?php if($tcs):?>
<div class="card">
  <div class="ch">Time Controls for this Event <span style="font-size:0.75rem;font-weight:600"><?=count($tcs)?> defined</span></div>
  <table class="tbl">
  <thead><tr><th>#</th><th>Code</th><th>Name</th><th>Type</th><th>Leg</th><th></th></tr></thead>
  <tbody>
  <?php foreach($tcs as $tc):?>
  <tr>
    <td style="color:#999"><?=$tc['sort_order']?></td>
    <td><strong><?=htmlspecialchars($tc['tc_code'])?></strong></td>
    <td><?=htmlspecialchars($tc['tc_name'])?></td>
    <td><span class="badge badge-<?=$tc['tc_type']==='sc'?'sc':($tc['tc_type']==='ff'?'ff':($tc['tc_type']==='service'?'svc':'tc'))?>"><?=$tcTypes[$tc['tc_type']]??$tc['tc_type']?></span></td>
    <td><?=$tc['leg']?></td>
    <td><form method="post" onsubmit="return confirm('Delete TC?')"><input type="hidden" name="action" value="del_tc"><input type="hidden" name="event_id" value="<?=$eventId?>"><input type="hidden" name="tc_id" value="<?=$tc['id']?>"><button class="btn btn-r btn-sm" type="submit">Delete</button></form></td>
  </tr>
  <?php endforeach;?>
  </tbody></table>
</div>
<?php else:?><div class="info">No TCs defined yet. Add your first time control above. Add them in order (TC1, SS1-Start, SS1-Finish, TC2, …)</div><?php endif;?>

<?php elseif($tab==='roads'):?>
<!-- ── ROAD SECTIONS ── -->
<div class="card">
  <div class="ch">Add Road Section (Minimum Travel Time)</div>
  <div class="cb">
    <?php if(count($tcs)<2):?><div class="info">⚠ Define at least 2 TCs first.</div>
    <?php else:?>
    <form method="post">
    <input type="hidden" name="action" value="save_road"><input type="hidden" name="event_id" value="<?=$eventId?>">
    <div class="form-row">
      <div class="fg"><label>From TC</label><select name="from_tc"><?php foreach($tcs as $t):?><option value="<?=$t['id']?>"><?=htmlspecialchars($t['tc_code'])?> — <?=htmlspecialchars($t['tc_name'])?></option><?php endforeach;?></select></div>
      <div class="fg"><label>To TC</label><select name="to_tc"><?php foreach($tcs as $t):?><option value="<?=$t['id']?>"><?=htmlspecialchars($t['tc_code'])?> — <?=htmlspecialchars($t['tc_name'])?></option><?php endforeach;?></select></div>
      <div class="fg"><label>Min Time (mins)</label><input name="mins" type="number" value="20" min="0" style="width:80px"></div>
      <div class="fg"><label>+ Secs</label><input name="secs" type="number" value="0" min="0" max="59" style="width:70px"></div>
      <button class="btn btn-p" type="submit">Save</button>
    </div>
    </form>
    <?php endif;?>
  </div>
</div>
<?php if($roads):?>
<div class="card">
  <div class="ch">Road Sections Defined</div>
  <table class="tbl"><thead><tr><th>From</th><th>To</th><th>Min Time</th><th></th></tr></thead><tbody>
  <?php foreach($roads as $r):$m=floor($r['min_time_seconds']/60);$s=$r['min_time_seconds']%60;?>
  <tr>
    <td><strong><?=htmlspecialchars($r['from_code'])?></strong> <span style="color:#666;font-size:0.8rem"><?=htmlspecialchars($r['from_name'])?></span></td>
    <td><strong><?=htmlspecialchars($r['to_code'])?></strong> <span style="color:#666;font-size:0.8rem"><?=htmlspecialchars($r['to_name'])?></span></td>
    <td><?=$m?>m <?=$s?>s</td>
    <td><form method="post" onsubmit="return confirm('Delete?')"><input type="hidden" name="action" value="del_road"><input type="hidden" name="event_id" value="<?=$eventId?>"><input type="hidden" name="rs_id" value="<?=$r['id']?>"><button class="btn btn-r btn-sm">Delete</button></form></td>
  </tr>
  <?php endforeach;?></tbody></table>
</div>
<?php else:?><div class="info">No road sections defined yet.</div><?php endif;?>

<?php elseif($tab==='startlist'):?>
<!-- ── START LIST ── -->
<div class="card">
  <div class="ch">Add Car to Start List</div>
  <div class="cb">
    <form method="post">
    <input type="hidden" name="action" value="save_start"><input type="hidden" name="event_id" value="<?=$eventId?>">
    <div class="form-row">
      <div class="fg"><label>Car</label><select name="device_id"><?php foreach($devices as $d):?><option value="<?=$d['id']?>">#<?=htmlspecialchars($d['car_number'])?> — <?=htmlspecialchars($d['driver_name'])?></option><?php endforeach;?></select></div>
      <div class="fg"><label>Start Order</label><input name="start_order" type="number" value="<?=count($startList)+1?>" min="1" style="width:80px"></div>
      <div class="fg"><label>Due Time at TC1 (HH:MM:SS)</label><input name="due_time" type="time" step="1" required value="09:00:00" style="min-width:140px"></div>
      <button class="btn btn-p">Save</button>
    </div>
    </form>
    <p class="info" style="margin-top:8px">Set the official due time for each car at the first TC. Road section times will propagate the due times through all subsequent TCs automatically.</p>
  </div>
</div>
<?php if($startList):?>
<div class="card">
  <div class="ch">Start List <span style="font-size:0.75rem;font-weight:600"><?=count($startList)?> cars</span>
    <?php if($tcs && $roads):?>
    <form method="post" style="display:inline"><input type="hidden" name="action" value="compute_dues"><input type="hidden" name="event_id" value="<?=$eventId?>"><button class="btn btn-g btn-sm" type="submit">⚡ Compute All Due Times</button></form>
    <?php endif;?>
  </div>
  <table class="tbl"><thead><tr><th>Order</th><th>Car</th><th>Driver</th><th>Due at TC1</th><th></th></tr></thead><tbody>
  <?php foreach($startList as $r):?>
  <tr>
    <td><?=$r['start_order']?></td>
    <td><strong>#<?=htmlspecialchars($r['car_number'])?></strong></td>
    <td><?=htmlspecialchars($r['driver_name'])?></td>
    <td><?=$r['due_time']?></td>
    <td><form method="post" onsubmit="return confirm('Remove?')"><input type="hidden" name="action" value="del_start"><input type="hidden" name="event_id" value="<?=$eventId?>"><input type="hidden" name="sl_id" value="<?=$r['id']?>"><button class="btn btn-r btn-sm">Remove</button></form></td>
  </tr>
  <?php endforeach;?></tbody></table>
</div>
<?php else:?><div class="info">No cars in start list yet.</div><?php endif;?>

<?php elseif($tab==='penalty'):?>
<!-- ── PENALTY RULES ── -->
<div class="card">
  <div class="ch">Penalty Rules</div>
  <div class="cb">
    <form method="post">
    <input type="hidden" name="action" value="save_penalty"><input type="hidden" name="event_id" value="<?=$eventId?>">
    <div class="form-row">
      <div class="fg"><label>Grace Period (seconds)</label><input name="grace" type="number" value="<?=$penRules['grace_seconds']??15?>" min="0" style="width:90px"><small style="color:#666;font-size:0.7rem;margin-top:3px">No penalty if within this window</small></div>
      <div class="fg"><label>Early Penalty (sec/min)</label><input name="ep" type="number" value="<?=$penRules['early_penalty_per_min']??10?>" min="0" style="width:90px"></div>
      <div class="fg"><label>Late Penalty (sec/min)</label><input name="lp" type="number" value="<?=$penRules['late_penalty_per_min']??10?>" min="0" style="width:90px"></div>
      <div class="fg"><label>Max Lateness (sec)</label><input name="max_late" type="number" value="<?=$penRules['max_lateness_sec']??1800?>" min="0" style="width:90px"><small style="color:#666;font-size:0.7rem;margin-top:3px">After this → exclusion (default 30min)</small></div>
      <button class="btn btn-p">Save Rules</button>
    </div>
    </form>
    <div class="info" style="margin-top:12px;background:#f8f8f8;padding:10px;border-radius:4px">
      <strong>How it works:</strong><br>
      Penalty = ⌈(|arrival − due| − grace) / 60⌉ × rate (seconds)<br>
      e.g. car arrives 2 min 30 sec early, grace=15s, rate=10s/min → ⌈(150−15)/60⌉ × 10 = 3 × 10 = <strong>30 sec penalty</strong>
    </div>
  </div>
</div>
<?php endif;?>
</div>
</body></html>
