<?php
require_once __DIR__ . '/rh_guard.php'; rh_require_staff([], false);
require_once 'config/database.php';
$msg = '';
$eventId = intval($_GET['event_id'] ?? 0);
if (!$eventId) {
    $first = $pdo->query("SELECT id FROM rally_events WHERE status='active' ORDER BY event_date DESC LIMIT 1")->fetch();
    $eventId = $first['id'] ?? 0;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'checkin') {
    $deviceId = intval($_POST['device_id']);
    $tcId = intval($_POST['tc_id']);
    $manualTime = $_POST['manual_time'] ?? null;
    $marshalName = trim($_POST['marshal_name'] ?? '');
    $actualCheckin = $manualTime ? date('Y-m-d ').$manualTime.':00' : date('Y-m-d H:i:s');
    try {
        $tc = $pdo->prepare("SELECT * FROM time_controls WHERE id=?"); $tc->execute([$tcId]); $tc = $tc->fetch(PDO::FETCH_ASSOC);
        $prevTC = $pdo->prepare("SELECT ci.*,tc.order_number FROM tc_checkins ci JOIN time_controls tc ON tc.id=ci.tc_id WHERE ci.device_id=? AND ci.event_id=? AND tc.order_number<(SELECT order_number FROM time_controls WHERE id=?) ORDER BY tc.order_number DESC LIMIT 1");
        $prevTC->execute([$deviceId,$eventId,$tcId]); $prevCheckin=$prevTC->fetch(PDO::FETCH_ASSOC);
        $roadSecs=$allocSecs=$diffSecs=null;$penaltySecs=0;$penaltyReason=null;
        if ($prevCheckin) {
            $roadSecs = strtotime($actualCheckin)-strtotime($prevCheckin['actual_checkin']);
            $allocSecs = $tc['allocated_minutes'] ? $tc['allocated_minutes']*60 : null;
            if ($allocSecs) {
                $diffSecs=$roadSecs-$allocSecs;
                if($diffSecs>0){$minsLate=ceil($diffSecs/60);$penaltySecs=$minsLate*$tc['late_penalty_per_min'];$penaltyReason="Late by {$minsLate} min +{$penaltySecs}s";}
                elseif($diffSecs<-30){$minsEarly=ceil(abs($diffSecs)/60);$penaltySecs=$minsEarly*$tc['early_penalty_per_min'];$penaltyReason="Early by {$minsEarly} min +{$penaltySecs}s";}
            }
        }
        $pdo->prepare("INSERT INTO tc_checkins (device_id,event_id,tc_id,actual_checkin,checkin_method,prev_checkin_id,road_section_seconds,allocated_seconds,time_diff_seconds,penalty_seconds,penalty_reason,marshal_name,is_confirmed) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,1) ON DUPLICATE KEY UPDATE actual_checkin=VALUES(actual_checkin),checkin_method=VALUES(checkin_method),prev_checkin_id=VALUES(prev_checkin_id),road_section_seconds=VALUES(road_section_seconds),allocated_seconds=VALUES(allocated_seconds),time_diff_seconds=VALUES(time_diff_seconds),penalty_seconds=VALUES(penalty_seconds),penalty_reason=VALUES(penalty_reason),marshal_name=VALUES(marshal_name),is_confirmed=1")
            ->execute([$deviceId,$eventId,$tcId,$actualCheckin,'manual',$prevCheckin['id']??null,$roadSecs,$allocSecs,$diffSecs,$penaltySecs,$penaltyReason,$marshalName]);
        $dev=$pdo->prepare("SELECT * FROM devices WHERE id=?");$dev->execute([$deviceId]);$dev=$dev->fetch(PDO::FETCH_ASSOC);
        $msg=json_encode(['success'=>true,'driver'=>$dev['driver_name']??'Car '.$deviceId,'car'=>$dev['car_number']??'','tc'=>$tc['tc_code']??'TC','time'=>date('H:i:s',strtotime($actualCheckin)),'penalty'=>$penaltySecs,'reason'=>$penaltyReason]);
    } catch(PDOException $e){$msg=json_encode(['success'=>false,'error'=>$e->getMessage()]);}
}
$events=$pdo->query("SELECT id,event_name FROM rally_events ORDER BY event_date DESC")->fetchAll();
$tcs=$eventId?$pdo->prepare("SELECT * FROM time_controls WHERE event_id=? ORDER BY order_number")->execute([$eventId])&&($s=$pdo->prepare("SELECT * FROM time_controls WHERE event_id=? ORDER BY order_number"))&&$s->execute([$eventId])?$s->fetchAll():[]  :[];
$devices=$pdo->query("SELECT id,driver_name,car_number FROM devices WHERE status='active' ORDER BY car_number")->fetchAll();
$selectedTcId=intval($_GET['tc_id']??($tcs[0]['id']??0));
$recentCheckins=[];
if($selectedTcId){$s=$pdo->prepare("SELECT ci.*,d.driver_name,d.car_number FROM tc_checkins ci JOIN devices d ON d.id=ci.device_id WHERE ci.tc_id=? AND ci.event_id=? ORDER BY ci.actual_checkin DESC LIMIT 20");$s->execute([$selectedTcId,$eventId]);$recentCheckins=$s->fetchAll();}
$selectedTC=null;foreach($tcs as $tc){if($tc['id']==$selectedTcId){$selectedTC=$tc;break;}}
$checkedInIds=array_column($recentCheckins,'device_id');
function fmtS($s){if($s===null)return'--';$a=abs($s);return($s<0?'-':'+').sprintf('%d:%02d',floor($a/60),$a%60);}
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0,maximum-scale=1.0,user-scalable=no">
<title>TC Check-in - Rally Hub</title><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@700;800;900&family=Barlow:wght@400;500&family=JetBrains+Mono:wght@500;700&display=swap" rel="stylesheet">
<style>
:root{--bg:#F0EDE6;--surface:#FFF;--surface2:#F7F4EF;--border:rgba(0,0,0,0.08);--amber:#D9831E;--amber-lt:#FEF3E2;--green:#1E9E5A;--green-lt:#E8F5EE;--red:#D7263D;--red-lt:#FDECEA;--mist:#6B7280;--text:#1A1D23;--heading:#111318;}
*{box-sizing:border-box;margin:0;padding:0;-webkit-tap-highlight-color:transparent;}
body{background:var(--bg);color:var(--text);font-family:Barlow,sans-serif;min-height:100vh;}
.header{background:var(--heading);padding:10px 16px;display:flex;align-items:center;justify-content:space-between;}
.brand{font-family:"Barlow Condensed",sans-serif;font-size:1rem;font-weight:800;text-transform:uppercase;color:#fff;display:flex;align-items:center;gap:6px;text-decoration:none;}
.brand i{color:var(--amber);}
.clock{font-family:"JetBrains Mono",monospace;font-size:1.6rem;font-weight:700;color:var(--amber);}
.wrap{padding:12px;max-width:900px;margin:0 auto;}
.selectors{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:12px;}
.sel-label{font-family:"Barlow Condensed",sans-serif;font-weight:700;text-transform:uppercase;font-size:0.7rem;color:var(--mist);margin-bottom:3px;display:block;}
.sel-select{background:var(--surface2);border:1px solid var(--border);color:var(--text);padding:9px 12px;border-radius:8px;font-family:Barlow,sans-serif;font-size:0.9rem;width:100%;outline:none;}
.active-tc{background:var(--surface);border:2px solid var(--amber);border-radius:10px;padding:12px 16px;margin-bottom:12px;display:flex;align-items:center;gap:14px;}
.tc-badge{background:var(--amber);color:#fff;font-family:"Barlow Condensed",sans-serif;font-weight:900;font-size:1.4rem;padding:8px 16px;border-radius:8px;}
.tc-detail-name{font-family:"Barlow Condensed",sans-serif;font-weight:700;font-size:1rem;text-transform:uppercase;}
.tc-detail-alloc{font-family:"JetBrains Mono",monospace;font-size:0.78rem;color:var(--amber);margin-top:2px;}
.result-flash{border-radius:10px;padding:14px;margin-bottom:12px;}
.result-flash.ok{background:var(--green-lt);border:2px solid var(--green);}
.result-flash.warn{background:var(--amber-lt);border:2px solid var(--amber);}
.result-flash.err{background:var(--red-lt);border:2px solid var(--red);}
.rf-driver{font-family:"Barlow Condensed",sans-serif;font-weight:900;font-size:1.1rem;text-transform:uppercase;}
.rf-time{font-family:"JetBrains Mono",monospace;font-size:1.4rem;font-weight:700;color:var(--green);}
.rf-pen{font-family:"JetBrains Mono",monospace;font-size:0.9rem;color:var(--red);}
.sec-title{font-family:"Barlow Condensed",sans-serif;font-weight:700;text-transform:uppercase;font-size:0.78rem;color:var(--mist);margin-bottom:8px;}
.car-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(90px,1fr));gap:8px;margin-bottom:14px;}
.car-btn{background:var(--surface);border:2px solid var(--border);border-radius:10px;padding:14px 8px;text-align:center;cursor:pointer;touch-action:manipulation;position:relative;}
.car-btn.sel{border-color:var(--amber);background:var(--amber-lt);}
.car-btn.done{border-color:var(--green);background:var(--green-lt);}
.car-num{font-family:"JetBrains Mono",monospace;font-weight:700;font-size:1.4rem;color:var(--amber);display:block;}
.car-btn.done .car-num{color:var(--green);}
.car-name{font-size:0.65rem;color:var(--mist);display:block;margin-top:2px;}
.chk-icon{position:absolute;top:4px;right:4px;font-size:0.65rem;color:var(--green);}
.checkin-form{background:var(--surface);border:1px solid var(--border);border-radius:10px;padding:14px;margin-bottom:14px;}
.sel-driver{font-family:"Barlow Condensed",sans-serif;font-weight:700;font-size:0.9rem;color:var(--mist);margin-bottom:10px;text-transform:uppercase;}
.form-row{display:grid;grid-template-columns:1fr 1fr auto;gap:10px;align-items:end;}
.field-label{font-family:"Barlow Condensed",sans-serif;font-weight:700;text-transform:uppercase;font-size:0.7rem;color:var(--mist);margin-bottom:4px;display:block;}
.time-input{background:var(--surface2);border:1px solid var(--border);color:var(--text);padding:12px 14px;border-radius:8px;font-family:"JetBrains Mono",monospace;font-size:1.1rem;font-weight:700;width:100%;outline:none;text-align:center;}
.marshal-input{background:var(--surface2);border:1px solid var(--border);color:var(--text);padding:12px 14px;border-radius:8px;font-family:Barlow,sans-serif;font-size:0.9rem;width:100%;outline:none;}
.btn-checkin{background:var(--green);color:#fff;border:none;padding:13px 24px;border-radius:8px;font-family:"Barlow Condensed",sans-serif;font-weight:900;text-transform:uppercase;font-size:1.1rem;cursor:pointer;white-space:nowrap;touch-action:manipulation;}
.btn-checkin:disabled{background:var(--mist);cursor:not-allowed;}
.btn-now{background:var(--surface2);border:1px solid var(--border);color:var(--amber);padding:12px 14px;border-radius:8px;font-family:"Barlow Condensed",sans-serif;font-weight:700;text-transform:uppercase;font-size:0.82rem;cursor:pointer;white-space:nowrap;}
.recent-table{width:100%;border-collapse:collapse;}
.recent-table thead th{background:var(--surface2);padding:8px 12px;font-family:"Barlow Condensed",sans-serif;text-transform:uppercase;font-size:0.7rem;color:var(--mist);border-bottom:1px solid var(--border);text-align:left;}
.recent-table tbody td{padding:9px 12px;border-bottom:1px solid var(--border);font-size:0.82rem;}
.mono{font-family:"JetBrains Mono",monospace;}
.pen-cell{color:var(--red);font-family:"JetBrains Mono",monospace;font-weight:700;}
.ok-cell{color:var(--green);font-family:"JetBrains Mono",monospace;font-weight:700;}
</style>
</head>
<body>
<div class="header">
<a class="brand" href="index.php"><img src="uploads/rallyhublogo.png" alt="Rally Hub" class="rh-logo" style="height:32px;width:auto;vertical-align:middle;background:#fff;border-radius:6px;padding:2px 6px;"> TC CHECK-IN</a>
<div class="clock" id="clock">--:--:--</div>
</div>
<div class="wrap">
<div class="selectors">
<div><span class="sel-label">Event</span><select class="sel-select" onchange="location='tc_checkin.php?event_id='+this.value"><?php foreach($events as $ev):?><option value="<?=$ev['id']?>" <?=$ev['id']==$eventId?'selected':''?>><?=htmlspecialchars($ev['event_name'])?></option><?php endforeach;?></select></div>
<div><span class="sel-label">Checkpoint</span><select class="sel-select" onchange="location='tc_checkin.php?event_id=<?=$eventId?>&tc_id='+this.value"><option value="">- Select TC -</option><?php foreach($tcs as $tc):?><option value="<?=$tc['id']?>" <?=$tc['id']==$selectedTcId?'selected':''?>><?=htmlspecialchars($tc['tc_code'].' - '.$tc['tc_name'])?></option><?php endforeach;?></select></div>
</div>
<?php if($selectedTC):?>
<div class="active-tc">
<div class="tc-badge"><?=htmlspecialchars($selectedTC['tc_code'])?></div>
<div><div class="tc-detail-name"><?=htmlspecialchars($selectedTC['tc_name']??'')?></div><?php if($selectedTC['allocated_minutes']):?><div class="tc-detail-alloc"><?=$selectedTC['allocated_minutes']?> min road section - <?=$selectedTC['late_penalty_per_min']?>s/min penalty</div><?php endif;?><?php if($selectedTC['opens_at']):?><div style="font-size:0.72rem;color:var(--mist);">Opens <?=$selectedTC['opens_at']?><?=$selectedTC['closes_at']?' - Closes '.$selectedTC['closes_at']:''?></div><?php endif;?></div>
</div>
<?php endif;?>
<?php if($msg):$r=json_decode($msg,true);$cls=$r['success']?($r['penalty']>0?'warn':'ok'):'err';?>
<div class="result-flash <?=$cls?>">
<?php if(!$r['success']):?><div class="rf-driver" style="color:var(--red);">Error: <?=htmlspecialchars($r['error']??'')?></div>
<?php else:?><div class="rf-driver">✓ <?=htmlspecialchars($r['driver'])?> <?=$r['car']?'(#'.$r['car'].')':''?> - <?=htmlspecialchars($r['tc'])?></div>
<div class="rf-time"><?=htmlspecialchars($r['time'])?></div>
<?php if($r['penalty']>0):?><div class="rf-pen"><i class="fas fa-triangle-exclamation"></i> <?=htmlspecialchars($r['reason']??'')?></div><?php endif;?>
<?php endif;?>
</div>
<?php endif;?>
<form method="POST" id="ciForm">
<input type="hidden" name="action" value="checkin">
<input type="hidden" name="event_id" value="<?=$eventId?>">
<input type="hidden" name="tc_id" value="<?=$selectedTcId?>">
<input type="hidden" name="device_id" id="fDev" value="">
<div class="sec-title">Tap car number</div>
<div class="car-grid">
<?php foreach($devices as $d):$done=in_array($d['id'],$checkedInIds);?>
<div class="car-btn <?=$done?'done':''?>" onclick="selCar(<?=$d['id']?>,'<?=htmlspecialchars(addslashes($d['driver_name']))?>',this)" id="cb_<?=$d['id']?>">
<?php if($done):?><i class="fas fa-check chk-icon"></i><?php endif;?>
<span class="car-num"><?=$d['car_number']?:$d['id']?></span>
<span class="car-name"><?=htmlspecialchars(explode(' ',$d['driver_name'])[0])?></span>
</div>
<?php endforeach;?>
</div>
<div class="checkin-form">
<div class="sel-driver" id="selDriver">No driver selected</div>
<div class="form-row">
<div><label class="field-label">Time (blank=NOW)</label><div style="display:flex;gap:6px;"><input type="time" name="manual_time" id="mTime" class="time-input" step="1"><button type="button" class="btn-now" onclick="setNow()">NOW</button></div></div>
<div><label class="field-label">Marshal Name</label><input type="text" name="marshal_name" class="marshal-input" placeholder="Your name"></div>
<div><button type="submit" class="btn-checkin" id="subBtn" disabled><i class="fas fa-clock"></i> CHECK IN</button></div>
</div>
</div>
</form>
<?php if(!empty($recentCheckins)):?>
<div class="sec-title"><i class="fas fa-history" style="color:var(--amber);margin-right:6px;"></i>Recent at <?=htmlspecialchars($selectedTC['tc_code']??'')?></div>
<div style="background:var(--surface);border:1px solid var(--border);border-radius:10px;overflow:hidden;overflow-x:auto;">
<table class="recent-table">
<thead><tr><th>Car</th><th>Driver</th><th>Check-in</th><th>Road Time</th><th>Allocated</th><th>Diff</th><th>Penalty</th></tr></thead>
<tbody>
<?php foreach($recentCheckins as $ci):?>
<tr>
<td><strong class="mono">#<?=htmlspecialchars($ci['car_number']??'--')?></strong></td>
<td><?=htmlspecialchars($ci['driver_name'])?></td>
<td class="mono"><?=date('H:i:s',strtotime($ci['actual_checkin']))?></td>
<td class="mono"><?=$ci['road_section_seconds']!==null?fmtS($ci['road_section_seconds']):'--'?></td>
<td class="mono"><?=$ci['allocated_seconds']!==null?fmtS($ci['allocated_seconds']):'--'?></td>
<td class="<?=($ci['time_diff_seconds']??0)>0?'pen-cell':'ok-cell'?>"><?=$ci['time_diff_seconds']!==null?(($ci['time_diff_seconds']>=0?'+':'').fmtS($ci['time_diff_seconds'])):'--'?></td>
<td class="<?=($ci['penalty_seconds']??0)>0?'pen-cell':'ok-cell'?>"><?=($ci['penalty_seconds']??0)>0?'+'.intval($ci['penalty_seconds']).'s':'✓'?></td>
</tr>
<?php endforeach;?>
</tbody>
</table>
</div>
<?php endif;?>
</div>
<script>
let prev=null;
function updateClock(){const n=new Date();document.getElementById('clock').textContent=String(n.getHours()).padStart(2,'0')+':'+String(n.getMinutes()).padStart(2,'0')+':'+String(n.getSeconds()).padStart(2,'0');}
setInterval(updateClock,1000);updateClock();
function selCar(id,name,el){if(prev)prev.classList.remove('sel');el.classList.add('sel');prev=el;document.getElementById('fDev').value=id;document.getElementById('selDriver').textContent='→ '+name;document.getElementById('selDriver').style.color='var(--amber)';document.getElementById('subBtn').disabled=false;}
function setNow(){const n=new Date();document.getElementById('mTime').value=String(n.getHours()).padStart(2,'0')+':'+String(n.getMinutes()).padStart(2,'0')+':'+String(n.getSeconds()).padStart(2,'0');}
document.getElementById('ciForm').addEventListener('submit',function(){document.getElementById('subBtn').disabled=true;document.getElementById('subBtn').textContent='Saving...';});
</script>
</body>
</html>