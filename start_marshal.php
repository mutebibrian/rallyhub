<?php
session_start();
if(isset($_GET['logout'])){session_destroy();header('Location: start_marshal.php');exit;}
$pdo=new PDO("mysql:host=127.0.0.1;dbname=waltvdzj_timing;charset=utf8mb4","walts_user","WaltsRally2026!");
$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$eventId=13;$PIN='2026';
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
<html><head><meta charset=utf-8><meta name=viewport content="width=device-width,initial-scale=1,user-scalable=no"><title>Start Marshal — Rally Hub</title><link rel="icon" type="image/png" href="favicon.png">
<style>*{box-sizing:border-box;margin:0;padding:0}body{font-family:system-ui,sans-serif;background:#0d0d0d;color:#fff;min-height:100vh}.hdr{background:#111;padding:12px 16px;display:flex;align-items:center;justify-content:space-between;position:sticky;top:0;z-index:10;border-bottom:3px solid #22c55e}.hdr-title{font-weight:800;font-size:1rem;color:#22c55e}.hdr-sub{font-size:.72rem;color:#888;margin-top:1px}.btn-sm{background:#222;color:#aaa;border:1px solid #333;padding:6px 14px;border-radius:6px;font-size:.8rem;cursor:pointer;text-decoration:none}.sec-bar{background:#111;padding:10px 14px;position:sticky;top:57px;z-index:9;border-bottom:1px solid #222}select{width:100%;background:#1a1a1a;color:#fff;border:1px solid #333;padding:11px 12px;border-radius:8px;font-size:.95rem;-webkit-appearance:none}.clock-bar{text-align:center;padding:10px;font-size:1.5rem;font-weight:800;color:#22c55e;letter-spacing:3px;font-family:monospace}.cars{display:grid;grid-template-columns:repeat(3,1fr);gap:10px;padding:12px}.car{background:#1a1a1a;border:2px solid #2a2a2a;border-radius:12px;padding:14px 8px;text-align:center;cursor:pointer;-webkit-tap-highlight-color:transparent;user-select:none;transition:border-color .1s,background .1s}.car:active,.car.fl{background:#052e16;border-color:#22c55e}.car-num{font-size:1.8rem;font-weight:900;color:#22c55e;line-height:1}.car-drv{font-size:.6rem;color:#888;margin-top:4px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.recent{padding:14px 14px 80px}.rh{font-size:.72rem;color:#555;text-transform:uppercase;letter-spacing:1px;margin-bottom:8px}.r-row{background:#1a1a1a;border-radius:8px;padding:9px 12px;margin-bottom:6px;display:flex;justify-content:space-between;align-items:center;font-size:.85rem}.r-car{font-weight:700;color:#22c55e}.r-time{font-family:monospace;color:#a3e635}.toast{position:fixed;bottom:24px;left:50%;transform:translateX(-50%);padding:12px 22px;border-radius:10px;font-weight:700;font-size:.95rem;opacity:0;transition:opacity .25s;white-space:nowrap;z-index:200;pointer-events:none}.toast.on{opacity:1}.pin-wrap{display:flex;flex-direction:column;align-items:center;justify-content:center;min-height:100vh;gap:18px;padding:28px}.pin-wrap h2{font-size:1.4rem;color:#22c55e;font-weight:800}.pin-wrap input{background:#1a1a1a;border:1px solid #333;color:#fff;padding:14px;border-radius:8px;font-size:1.3rem;width:100%;max-width:260px;text-align:center;letter-spacing:6px}.pin-btn{background:#22c55e;color:#000;font-weight:800;border:none;padding:14px;border-radius:8px;font-size:1rem;cursor:pointer;width:100%;max-width:260px}.err{color:#f87171;font-size:.9rem}</style>
</head><body>
<?php if(!$authed):?>
<div class=pin-wrap>
  <div style="font-size:3rem">&#127937;</div><h2>START MARSHAL</h2>
  <p style="color:#666;font-size:.85rem;text-align:center">KCB NRC 7 &#8212; Hoima 2026</p>
  <form method=post style="display:contents">
    <input type=password name=pin placeholder="PIN" autocomplete=off autofocus>
    <?php if(isset($err)):?><div class=err><?=htmlspecialchars($err)?></div><?php endif?>
    <button type=submit class=pin-btn>ENTER</button>
  </form>
</div>
<?php else:?>
<div class=hdr>
  <div><div class=hdr-title>&#127937; START MARSHAL</div><div class=hdr-sub>KCB NRC 7 &#8212; Hoima 2026</div></div>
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
<div class=recent><div class=rh>Recent Starts</div><div id=rl><div style="color:#444;font-size:.85rem">No starts yet</div></div></div>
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
    if(d.ok){toast('Car #'+d.car+' \u2713 '+d.time,'#22c55e','#000');rec.unshift({car:d.car,drv:drv,time:d.time});render();}
    else toast(d.msg,'#ef4444','#fff');
  }).catch(function(){toast('Network error','#ef4444','#fff');});
}
function toast(msg,bg,fg){var t=document.getElementById('toast');t.textContent=msg;t.style.background=bg;t.style.color=fg;t.classList.add('on');clearTimeout(t._t);t._t=setTimeout(function(){t.classList.remove('on');},2500);}
function render(){document.getElementById('rl').innerHTML=rec.slice(0,10).map(function(r){return '<div class=r-row><span><span class=r-car>#'+r.car+'</span> '+r.drv+'</span><span class=r-time>'+r.time+'</span></div>';}).join('')||'<div style="color:#444;font-size:.85rem">No starts yet</div>';}
</script>
<?php endif?>
</body></html>