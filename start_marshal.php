<?php
session_start();
if(isset($_GET['logout'])){session_destroy();header('Location: start_marshal.php');exit;}
require_once __DIR__ . '/rh_db.php';
$pdo=rh_new_pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$eventId=rh_active_event_id($pdo,13);$PIN='2026';
// Signed-in staff (admin, COC, organiser, marshal) don't need the PIN.
if(!empty($_SESSION['logged_in'])&&in_array($_SESSION['role']??'',['admin','coc','organiser','marshal'],true))$_SESSION['sm_auth']=true;
if($_SERVER['REQUEST_METHOD']==='POST'&&isset($_POST['pin'])){
  if($_POST['pin']===$PIN)$_SESSION['sm_auth']=true;else $err='Wrong PIN';}
if(($_SESSION['sm_auth']??false)&&($_POST['action']??'')==='save_start'){
  header('Content-Type: application/json');
  $carId=intval($_POST['car_id']??0);$sId=intval($_POST['section_id']??0);$ts=intval($_POST['ts']??0);
  if(!$carId||!$sId||!$ts){echo json_encode(['ok'=>false,'msg'=>'Missing data']);exit;}
  $car=$pdo->query("SELECT id,car_number,device_id FROM cars WHERE id=$carId")->fetch(PDO::FETCH_ASSOC);
  if(!$car){echo json_encode(['ok'=>false,'msg'=>'Car not found']);exit;}
  $did=$car['device_id']?(int)$car['device_id']:(10000+(int)$car['id']);
  $dt=new DateTime('@'.$ts);$dt->setTimezone(new DateTimeZone('Africa/Kampala'));
  $ex=$pdo->prepare("SELECT id FROM section_times WHERE device_id=? AND section_id=? AND event_id=?");
  $ex->execute([$did,$sId,$eventId]);
  if($ex->fetch())$pdo->prepare("UPDATE section_times SET start_time=?,status='started',updated_at=NOW() WHERE device_id=? AND section_id=? AND event_id=?")->execute([$dt->format('Y-m-d H:i:s'),$did,$sId,$eventId]);
  else $pdo->prepare("INSERT INTO section_times(device_id,section_id,event_id,start_time,end_time,total_seconds,penalty_seconds,status,created_at,updated_at)VALUES(?,?,?,?,NULL,0,0,'started',NOW(),NOW())")->execute([$did,$sId,$eventId,$dt->format('Y-m-d H:i:s')]);
  echo json_encode(['ok'=>true,'car'=>$car['car_number'],'time'=>$dt->format('H:i:s')]);exit;}
$authed=$_SESSION['sm_auth']??false;
if($authed){
  $sections=$pdo->query("SELECT id,section_code,section_name FROM rally_sections WHERE event_id=$eventId AND status IN('active','completed') ORDER BY section_code")->fetchAll(PDO::FETCH_ASSOC);
  $cars=$pdo->query("SELECT id,car_number,driver_name FROM cars ORDER BY car_number+0")->fetchAll(PDO::FETCH_ASSOC);}
?><!DOCTYPE html>
<html><head><meta charset=utf-8><meta name=viewport content="width=device-width,initial-scale=1,user-scalable=no"><title>Start Marshal — Rally Hub</title><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;700;800;900&family=Barlow:wght@400;500;600&family=JetBrains+Mono:wght@600;700&display=swap" rel="stylesheet">
<style>
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:'Barlow',system-ui,sans-serif;background:#F0EDE6;color:#1A1D23;min-height:100vh}
.hdr{background:#fff;padding:10px 16px;display:flex;align-items:center;justify-content:space-between;gap:12px;position:sticky;top:0;z-index:10;border-bottom:3px solid #1E9E5A;box-shadow:0 1px 8px rgba(0,0,0,.05)}
.hdr-logo{height:30px;width:auto;display:block}
.hdr-title{font-family:'Barlow Condensed',sans-serif;font-weight:800;font-size:1.05rem;letter-spacing:.06em;text-transform:uppercase;color:#111318}
.hdr-sub{font-size:.72rem;color:#6B7280;margin-top:1px}
.btn-sm{background:#fff;color:#4B5563;border:1px solid rgba(0,0,0,.12);padding:6px 14px;border-radius:6px;font-family:'Barlow Condensed',sans-serif;font-weight:700;letter-spacing:.05em;text-transform:uppercase;font-size:.8rem;cursor:pointer;text-decoration:none}
.sec-bar{background:#fff;padding:10px 14px;position:sticky;top:57px;z-index:9;border-bottom:1px solid rgba(0,0,0,.08)}
select{width:100%;background:#fff;color:#1A1D23;border:1px solid rgba(0,0,0,.15);padding:11px 12px;border-radius:8px;font-size:.95rem;font-family:inherit;-webkit-appearance:none}
.clock-bar{text-align:center;padding:12px;font-size:1.6rem;font-weight:700;color:#1E9E5A;letter-spacing:3px;font-family:'JetBrains Mono',monospace}
.cars{display:grid;grid-template-columns:repeat(3,1fr);gap:10px;padding:12px}
.car{background:#fff;border:2px solid rgba(0,0,0,.08);border-radius:12px;padding:14px 8px;text-align:center;cursor:pointer;-webkit-tap-highlight-color:transparent;user-select:none;transition:border-color .1s,background .1s;box-shadow:0 1px 4px rgba(0,0,0,.04)}
.car:active,.car.fl{background:#E8F5EE;border-color:#1E9E5A}
.car-num{font-family:'Barlow Condensed',sans-serif;font-size:2rem;font-weight:900;color:#1E9E5A;line-height:1}
.car-drv{font-size:.65rem;color:#6B7280;margin-top:4px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.recent{padding:14px 14px 80px}
.rh{font-family:'Barlow Condensed',sans-serif;font-size:.8rem;font-weight:700;color:#6B7280;text-transform:uppercase;letter-spacing:1px;margin-bottom:8px}
.r-row{background:#fff;border:1px solid rgba(0,0,0,.08);border-radius:8px;padding:9px 12px;margin-bottom:6px;display:flex;justify-content:space-between;align-items:center;font-size:.85rem}
.r-car{font-weight:700;color:#1E9E5A}
.r-time{font-family:'JetBrains Mono',monospace;color:#111318}
.toast{position:fixed;bottom:24px;left:50%;transform:translateX(-50%);padding:12px 22px;border-radius:10px;font-weight:700;font-size:.95rem;opacity:0;transition:opacity .25s;white-space:nowrap;z-index:200;pointer-events:none;box-shadow:0 6px 20px rgba(0,0,0,.15)}
.toast.on{opacity:1}
.pin-wrap{display:flex;flex-direction:column;align-items:center;justify-content:center;min-height:100vh;gap:18px;padding:28px}
.pin-wrap h2{font-family:'Barlow Condensed',sans-serif;font-size:1.6rem;color:#111318;font-weight:800;letter-spacing:.06em}
.pin-wrap input{background:#fff;border:1px solid rgba(0,0,0,.15);color:#1A1D23;padding:14px;border-radius:8px;font-size:1.3rem;width:100%;max-width:260px;text-align:center;letter-spacing:6px}
.pin-btn{background:#1E9E5A;color:#fff;font-family:'Barlow Condensed',sans-serif;font-weight:800;letter-spacing:.06em;text-transform:uppercase;border:none;padding:14px;border-radius:8px;font-size:1rem;cursor:pointer;width:100%;max-width:260px}
.err{color:#D7263D;font-size:.9rem}
</style>
</head><body>
<?php if(!$authed):?>
<div class=pin-wrap>
  <img src="uploads/rallyhublogo.png" alt="Rally Hub" style="height:64px;width:auto"><h2>START MARSHAL</h2>
  <p style="color:#6B7280;font-size:.85rem;text-align:center">KCB NRC 7 &#8212; Hoima 2026</p>
  <form method=post style="display:contents">
    <input type=password name=pin placeholder="PIN" autocomplete=off autofocus>
    <?php if(isset($err)):?><div class=err><?=htmlspecialchars($err)?></div><?php endif?>
    <button type=submit class=pin-btn>ENTER</button>
  </form>
</div>
<?php else:?>
<div class=hdr>
  <img class=hdr-logo src="uploads/rallyhublogo.png" alt="Rally Hub"><div style="flex:1"><div class=hdr-title>Start Marshal</div><div class=hdr-sub>KCB NRC 7 &#8212; Hoima 2026</div></div>
  <a href="?logout=1" class=btn-sm>Logout</a>
</div>
<div class=sec-bar>
  <select id=sec onchange="try{localStorage.setItem('sm_sec',this.value)}catch(e){}">
    <option value="">&#8212; Choose Section / Stage &#8212;</option>
    <?php foreach($sections as $s):?>
    <option value="<?=$s['id']?>"><?=htmlspecialchars($s['section_code'].' - '.$s['section_name'])?></option>
    <?php endforeach?>
  </select>
</div>
<div class=clock-bar id=clk>00:00:00</div>
<div class=cars>
<?php foreach($cars as $c):$fn=explode(' ',$c['driver_name']);$short=($fn[0]??'').((isset($fn[1])&&$fn[1])?' '.substr($fn[1],0,1).'.':'');?>
<div class=car id="c<?=$c['id']?>" onclick="tap(<?=$c['id']?>,<?=$c['car_number']?>,'<?=htmlspecialchars(addslashes($short),ENT_QUOTES)?>')">
  <div class=car-num><?=$c['car_number']?></div>
  <div class=car-drv><?=htmlspecialchars($short)?></div>
</div>
<?php endforeach?>
</div>
<div class=recent><div class=rh>Recent Starts</div><div id=rl><div style="color:#9CA3AF;font-size:.85rem">No starts yet</div></div></div>
<div class=toast id=toast></div>
<script>
var rec=[];
function tick(){var n=new Date();document.getElementById('clk').textContent=String(n.getHours()).padStart(2,'0')+':'+String(n.getMinutes()).padStart(2,'0')+':'+String(n.getSeconds()).padStart(2,'0');}
setInterval(tick,100);tick();
try{var sv=localStorage.getItem('sm_sec');if(sv)document.getElementById('sec').value=sv;}catch(e){}
function tap(id,num,drv){
  var sId=document.getElementById('sec').value;
  if(!sId){toast('Choose a section first!','#f59e0b','#000');return;}
  var ts=Math.floor(Date.now()/1000);
  var el=document.getElementById('c'+id);
  if(el){el.classList.add('fl');setTimeout(function(){el.classList.remove('fl');},500);}
  var fd=new FormData();fd.append('action','save_start');fd.append('car_id',id);fd.append('section_id',sId);fd.append('ts',ts);
  fetch('',{method:'POST',body:fd}).then(function(r){return r.json();}).then(function(d){
    if(d.ok){toast('Car #'+d.car+' \u2713 '+d.time,'#1E9E5A','#fff');rec.unshift({car:d.car,drv:drv,time:d.time});render();}
    else toast(d.msg,'#ef4444','#fff');
  }).catch(function(){toast('Network error','#ef4444','#fff');});
}
function toast(msg,bg,fg){var t=document.getElementById('toast');t.textContent=msg;t.style.background=bg;t.style.color=fg;t.classList.add('on');clearTimeout(t._t);t._t=setTimeout(function(){t.classList.remove('on');},2500);}
function render(){document.getElementById('rl').innerHTML=rec.slice(0,10).map(function(r){return '<div class=r-row><span><span class=r-car>#'+r.car+'</span> '+r.drv+'</span><span class=r-time>'+r.time+'</span></div>';}).join('')||'<div style="color:#9CA3AF;font-size:.85rem">No starts yet</div>';}
</script>
<?php endif?>
</body></html>