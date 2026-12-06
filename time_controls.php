<?php
session_start();
if(empty($_SESSION['logged_in'])||!in_array($_SESSION['role']??'',['admin','organiser','coc'])){header('Location: login.php');exit;}
require_once 'config/database.php';
$msg = $_GET['msg'] ?? '';
$error = '';
if (isset($_GET['delete'])) {
    try { $pdo->prepare("DELETE FROM time_controls WHERE id=?")->execute([intval($_GET['delete'])]); header('Location: time_controls.php?event_id='.intval($_GET['event_id']).'&msg=deleted'); exit; }
    catch (PDOException $e) { $error = $e->getMessage(); }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id=$_POST['id']??0; $eventId=intval($_POST['event_id']);
    $data=['event_id'=>$eventId,'tc_code'=>trim($_POST['tc_code']),'tc_name'=>trim($_POST['tc_name']??''),'tc_type'=>$_POST['tc_type']??'tc','order_number'=>intval($_POST['order_number']),'latitude'=>$_POST['latitude']!==''?floatval($_POST['latitude']):null,'longitude'=>$_POST['longitude']!==''?floatval($_POST['longitude']):null,'radius_m'=>intval($_POST['radius_m']??80),'allocated_minutes'=>$_POST['allocated_minutes']!==''?intval($_POST['allocated_minutes']):null,'opens_at'=>$_POST['opens_at']?:null,'closes_at'=>$_POST['closes_at']?:null,'early_penalty_per_min'=>intval($_POST['early_penalty_per_min']??10),'late_penalty_per_min'=>intval($_POST['late_penalty_per_min']??10),'notes'=>trim($_POST['notes']??'')];
    if(empty($data['tc_code'])){$error='TC Code required.';}
    if(!$error){try{if($id){$pdo->prepare("UPDATE time_controls SET tc_code=?,tc_name=?,tc_type=?,order_number=?,latitude=?,longitude=?,radius_m=?,allocated_minutes=?,opens_at=?,closes_at=?,early_penalty_per_min=?,late_penalty_per_min=?,notes=? WHERE id=?")->execute(array_merge(array_values(array_slice($data,1)),[$id]));}else{$pdo->prepare("INSERT INTO time_controls (event_id,tc_code,tc_name,tc_type,order_number,latitude,longitude,radius_m,allocated_minutes,opens_at,closes_at,early_penalty_per_min,late_penalty_per_min,notes) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)")->execute(array_values($data));}header('Location: time_controls.php?event_id='.$eventId.'&msg=saved');exit;}catch(PDOException $e){$error=$e->getMessage();}}
}
$events=$pdo->query("SELECT id,event_name FROM rally_events ORDER BY event_date DESC")->fetchAll();
$eventId=intval($_GET['event_id']??($_POST['event_id']??($events[0]['id']??0)));
$controls=[];if($eventId){$s=$pdo->prepare("SELECT * FROM time_controls WHERE event_id=? ORDER BY order_number");$s->execute([$eventId]);$controls=$s->fetchAll();}
$editing=null;if(isset($_GET['edit'])){$e=$pdo->prepare("SELECT * FROM time_controls WHERE id=?");$e->execute([intval($_GET['edit'])]);$editing=$e->fetch(PDO::FETCH_ASSOC);}
$typeLabels=['tc'=>'Time Control (TC)','service_park'=>'Service Park','ss_start'=>'SS Start','flying_finish'=>'Flying Finish (FF)','halt'=>'Halt Zone','start'=>'Rally Start'];
$typeColors=['tc'=>'#1565C0','service_park'=>'#1E9E5A','ss_start'=>'#D9831E','flying_finish'=>'#D7263D','halt'=>'#6B7280','start'=>'#C9A227'];
$googleKey='AIzaSyDM4WIGpXLJc-hCul4tXMkn1-ZhX5bIcVA';
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>Time Controls - Rally Hub</title><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;700;800;900&family=Barlow:wght@400;500;600&family=JetBrains+Mono:wght@500;700&display=swap" rel="stylesheet">
<style>
:root{--bg:#F0EDE6;--surface:#FFF;--surface2:#F7F4EF;--border:rgba(0,0,0,0.08);--amber:#D9831E;--amber-lt:#FEF3E2;--green:#1E9E5A;--green-lt:#E8F5EE;--red:#D7263D;--red-lt:#FDECEA;--blue:#1565C0;--mist:#6B7280;--text:#1A1D23;--heading:#111318;}
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0;}
body{background:var(--bg);color:var(--text);font-family:Barlow,sans-serif;font-size:14px;min-height:100vh;}
.topbar{background:var(--surface);border-bottom:1px solid var(--border);box-shadow:0 1px 8px rgba(0,0,0,0.05);display:flex;align-items:center;padding:0 24px;height:56px;gap:32px;position:sticky;top:0;z-index:100;}
.topbar-brand{font-family:"Barlow Condensed",sans-serif;font-size:1.2rem;font-weight:800;text-transform:uppercase;letter-spacing:0.05em;color:var(--heading);display:flex;align-items:center;gap:8px;text-decoration:none;}
.topbar-brand i{color:var(--amber);}
.topbar-nav{display:flex;align-items:center;gap:2px;overflow-x:auto;flex:1;}
.topbar-nav a{color:var(--mist);text-decoration:none;padding:0 14px;height:56px;display:flex;align-items:center;font-family:"Barlow Condensed",sans-serif;font-weight:600;font-size:0.8rem;text-transform:uppercase;letter-spacing:0.06em;border-bottom:3px solid transparent;transition:all 0.18s;white-space:nowrap;}
.topbar-nav a:hover{color:var(--amber);background:var(--amber-lt);}
.topbar-nav a.active{color:var(--amber);border-bottom-color:var(--amber);}
.topbar-nav a.nav-cta{background:var(--amber);color:#fff;border-radius:6px;margin-left:6px;height:34px;border-bottom:none;padding:0 16px;}
.page-wrap{padding:20px;max-width:1300px;margin:0 auto;}
.page-title{font-family:"Barlow Condensed",sans-serif;font-weight:900;font-size:1.8rem;text-transform:uppercase;color:var(--heading);margin-bottom:4px;}
.page-title i{color:var(--amber);}
.page-sub{color:var(--mist);font-size:0.85rem;margin-bottom:20px;}
.panel{background:var(--surface);border:1px solid var(--border);border-radius:12px;overflow:hidden;margin-bottom:18px;}
.panel-head{display:flex;align-items:center;justify-content:space-between;padding:12px 18px;border-bottom:1px solid var(--border);background:var(--surface2);flex-wrap:wrap;gap:8px;}
.panel-title{font-family:"Barlow Condensed",sans-serif;font-weight:700;text-transform:uppercase;letter-spacing:0.05em;font-size:0.85rem;color:var(--heading);display:flex;align-items:center;gap:8px;}
.panel-title i{color:var(--amber);}
.panel-body{padding:18px;}
.form-label-hub{font-family:"Barlow Condensed",sans-serif;font-weight:700;text-transform:uppercase;letter-spacing:0.04em;font-size:0.75rem;color:var(--mist);margin-bottom:4px;display:block;}
.form-control-hub,.form-select-hub{border:1px solid var(--border);border-radius:6px;padding:9px 12px;background:var(--surface2);color:var(--text);font-family:Barlow,sans-serif;width:100%;transition:all 0.2s;}
.form-control-hub:focus,.form-select-hub:focus{border-color:var(--amber);box-shadow:0 0 0 3px rgba(217,131,30,0.12);outline:none;background:#fff;}
.btn-save{background:var(--amber);color:#fff;border:none;padding:10px 24px;border-radius:8px;font-family:"Barlow Condensed",sans-serif;font-weight:800;text-transform:uppercase;letter-spacing:0.05em;cursor:pointer;transition:all 0.2s;}
.btn-save:hover{background:#b8691a;}
.btn-cancel{background:var(--surface2);color:var(--text);border:1px solid var(--border);padding:10px 18px;border-radius:8px;font-family:"Barlow Condensed",sans-serif;font-weight:700;text-transform:uppercase;text-decoration:none;display:inline-flex;align-items:center;gap:6px;}
.btn-add{background:var(--amber);color:#fff;border:none;padding:8px 16px;border-radius:7px;font-family:"Barlow Condensed",sans-serif;font-weight:700;text-transform:uppercase;font-size:0.8rem;cursor:pointer;display:inline-flex;align-items:center;gap:6px;text-decoration:none;}
#map{height:380px;border-radius:8px;background:var(--bg);}
.tc-sequence{display:flex;flex-direction:column;gap:0;}
.tc-row{display:flex;align-items:center;gap:0;position:relative;}
.tc-row:not(:last-child)::after{content:"";position:absolute;left:20px;top:46px;width:2px;height:calc(100% - 10px);background:var(--border);z-index:0;}
.tc-dot{width:40px;height:40px;border-radius:50%;display:flex;align-items:center;justify-content:center;color:#fff;font-family:"Barlow Condensed",sans-serif;font-weight:800;font-size:0.78rem;flex-shrink:0;z-index:1;box-shadow:0 2px 6px rgba(0,0,0,0.15);}
.tc-card{flex:1;background:var(--surface2);border:1px solid var(--border);border-radius:8px;padding:10px 14px;margin:4px 0 4px 10px;display:flex;align-items:center;gap:12px;}
.tc-info{flex:1;}
.tc-code{font-family:"Barlow Condensed",sans-serif;font-weight:800;font-size:0.9rem;text-transform:uppercase;}
.tc-name{font-size:0.78rem;color:var(--mist);margin-top:1px;}
.tc-alloc{font-family:"JetBrains Mono",monospace;font-size:0.78rem;color:var(--amber);margin-top:2px;}
.tc-actions{display:flex;gap:6px;}
.tc-btn{display:inline-flex;align-items:center;gap:4px;padding:5px 10px;border-radius:5px;font-family:"Barlow Condensed",sans-serif;font-weight:700;text-transform:uppercase;font-size:0.68rem;text-decoration:none;border:none;cursor:pointer;transition:all 0.15s;}
.tc-edit{background:var(--surface);border:1px solid var(--border);color:var(--text);}
.tc-edit:hover{background:var(--amber-lt);color:var(--amber);}
.tc-del{background:var(--red-lt);color:var(--red);border:1px solid rgba(215,38,61,0.2);}
.tc-del:hover{background:#f8c4cb;}
.type-badge{display:inline-block;padding:2px 8px;border-radius:10px;font-family:"Barlow Condensed",sans-serif;font-weight:700;text-transform:uppercase;font-size:0.66rem;color:#fff;}
.alert-success{background:var(--green-lt);color:var(--green);border-radius:8px;padding:12px 16px;margin-bottom:16px;display:flex;align-items:center;gap:8px;}
.alert-danger{background:var(--red-lt);color:var(--red);border-radius:8px;padding:12px 16px;margin-bottom:16px;display:flex;align-items:center;gap:8px;}
.empty{text-align:center;padding:40px 20px;color:var(--mist);}
.empty i{font-size:2.5rem;color:var(--amber);opacity:0.4;display:block;margin-bottom:12px;}
.help-note{background:var(--amber-lt);border:1px solid rgba(217,131,30,0.25);border-radius:8px;padding:12px 16px;font-size:0.82rem;color:#8a5010;display:flex;gap:10px;align-items:flex-start;margin-bottom:16px;}
.help-note i{color:var(--amber);flex-shrink:0;margin-top:2px;}
</style>
</head>
<body>
<nav class="topbar">
<a class="topbar-brand" href="index.php"><img src="uploads/rallyhublogo.png" alt="Rally Hub" class="rh-logo" style="height:32px;width:auto;vertical-align:middle;background:#fff;border-radius:6px;padding:2px 6px;"></a>
<div class="topbar-nav">
<a href="index.php">Dashboard</a><a href="events.php">Events</a><a href="sections.php">Sections</a>
<a href="time_controls.php" class="active">Time Controls</a><a href="timing_board.php">Timing Board</a>
<a href="tc_checkin.php">TC Check-in</a><a href="results.php">Results</a>
<a href="add_section.php" class="nav-cta"><i class="fas fa-plus"></i> Add Stage</a>
</div>
</nav>
<div class="page-wrap">
<div class="page-title"><i class="fas fa-stopwatch"></i> Time Controls</div>
<div class="page-sub">Set up TC zones, Service Parks, SS Starts and Flying Finishes. Click map to place each checkpoint.</div>
<?php if($msg==='saved'):?><div class="alert-success"><i class="fas fa-check-circle"></i> Saved.</div><?php endif;?>
<?php if($msg==='deleted'):?><div class="alert-success"><i class="fas fa-trash"></i> Deleted.</div><?php endif;?>
<?php if($error):?><div class="alert-danger"><i class="fas fa-triangle-exclamation"></i> <?=htmlspecialchars($error)?></div><?php endif;?>
<div class="help-note"><i class="fas fa-lightbulb"></i><div>Add checkpoints in <strong>order</strong> of the day itinerary. Set <strong>Allocated Minutes</strong> for each road section. System auto-calculates penalties for early or late arrivals.</div></div>
<div class="row g-3">
<div class="col-lg-6">
<div class="panel"><div class="panel-head"><div class="panel-title"><i class="fas fa-calendar"></i> Event</div></div><div class="panel-body"><select class="form-select-hub" onchange="location='time_controls.php?event_id='+this.value"><?php foreach($events as $ev):?><option value="<?=$ev['id']?>" <?=$ev['id']==$eventId?'selected':''?>><?=htmlspecialchars($ev['event_name'])?></option><?php endforeach;?></select></div></div>
<div class="panel">
<div class="panel-head"><div class="panel-title"><i class="fas fa-<?=$editing?'edit':'plus-circle'?>"></i> <?=$editing?'Edit Checkpoint':'Add Checkpoint'?></div></div>
<div class="panel-body">
<form method="POST">
<input type="hidden" name="id" value="<?=$editing['id']??0?>">
<input type="hidden" name="event_id" value="<?=$eventId?>">
<input type="hidden" name="latitude" id="fLat" value="<?=$editing['latitude']??''?>">
<input type="hidden" name="longitude" id="fLng" value="<?=$editing['longitude']??''?>">
<div class="row g-3">
<div class="col-4"><label class="form-label-hub">TC Code *</label><input type="text" name="tc_code" class="form-control-hub" value="<?=htmlspecialchars($editing['tc_code']??'')?>" placeholder="TC1" required style="font-family:JetBrains Mono,monospace;font-weight:700;"></div>
<div class="col-8"><label class="form-label-hub">TC Name</label><input type="text" name="tc_name" class="form-control-hub" value="<?=htmlspecialchars($editing['tc_name']??'')?>" placeholder="e.g. Start Ramp Kampala"></div>
<div class="col-6"><label class="form-label-hub">Type</label><select name="tc_type" class="form-select-hub" id="tcType"><?php foreach($typeLabels as $val=>$lbl):?><option value="<?=$val?>" <?=($editing['tc_type']??'tc')===$val?'selected':''?>><?=$lbl?></option><?php endforeach;?></select></div>
<div class="col-3"><label class="form-label-hub">Order #</label><input type="number" name="order_number" class="form-control-hub" value="<?=$editing['order_number']??''?>" placeholder="1"></div>
<div class="col-3"><label class="form-label-hub">Radius (m)</label><input type="number" name="radius_m" class="form-control-hub" value="<?=$editing['radius_m']??80?>"></div>
<div class="col-12"><label class="form-label-hub">Allocated Minutes (road section to here)</label><input type="number" name="allocated_minutes" class="form-control-hub" value="<?=$editing['allocated_minutes']??''?>" placeholder="e.g. 45"></div>
<div class="col-4"><label class="form-label-hub">Opens</label><input type="time" name="opens_at" class="form-control-hub" value="<?=$editing['opens_at']??''?>"></div>
<div class="col-4"><label class="form-label-hub">Closes</label><input type="time" name="closes_at" class="form-control-hub" value="<?=$editing['closes_at']??''?>"></div>
<div class="col-4"><label class="form-label-hub">Late Penalty (s/min)</label><input type="number" name="late_penalty_per_min" class="form-control-hub" value="<?=$editing['late_penalty_per_min']??10?>"></div>
<div class="col-6"><label class="form-label-hub">Early Penalty (s/min)</label><input type="number" name="early_penalty_per_min" class="form-control-hub" value="<?=$editing['early_penalty_per_min']??10?>"></div>
<div class="col-12"><label class="form-label-hub">GPS Location <span style="color:var(--mist);font-weight:400;text-transform:none;">(click map)</span></label><div id="coordDisplay" style="font-family:JetBrains Mono,monospace;font-size:0.78rem;color:var(--mist);padding:8px;background:var(--surface2);border-radius:6px;border:1px solid var(--border);"><?php if($editing&&$editing['latitude']):?><?=$editing['latitude']?>, <?=$editing['longitude']?><?php else:?>Click on map to place this checkpoint<?php endif;?></div></div>
<div class="col-12"><label class="form-label-hub">Notes</label><input type="text" name="notes" class="form-control-hub" value="<?=htmlspecialchars($editing['notes']??'')?>" placeholder="e.g. Fuel available"></div>
</div>
<div class="d-flex gap-3 align-items-center mt-3">
<button type="submit" class="btn-save"><i class="fas fa-save me-2"></i> Save</button>
<?php if($editing):?><a href="time_controls.php?event_id=<?=$eventId?>" class="btn-cancel"><i class="fas fa-times"></i> Cancel</a><?php endif;?>
</div>
</form>
</div>
</div>
<div class="panel"><div class="panel-head"><div class="panel-title"><i class="fas fa-map-marked-alt"></i> Click Map to Place</div></div><div style="padding:12px;"><div id="map"></div></div></div>
</div>
<div class="col-lg-6">
<div class="panel">
<div class="panel-head"><div class="panel-title"><i class="fas fa-list-ol"></i> Day Itinerary (<?=count($controls)?>)</div><?php if($eventId):?><a href="tc_checkin.php?event_id=<?=$eventId?>" class="btn-add"><i class="fas fa-clock"></i> Open Check-in</a><?php endif;?></div>
<div style="padding:16px;">
<?php if(empty($controls)):?><div class="empty"><i class="fas fa-route"></i><p>No checkpoints yet. Add your first TC on the left.</p></div><?php else:?>
<div class="tc-sequence">
<?php foreach($controls as $tc):$color=$typeColors[$tc['tc_type']]??'#6B7280';?>
<div class="tc-row">
<div class="tc-dot" style="background:<?=$color?>"><?=$tc['order_number']?></div>
<div class="tc-card">
<div class="tc-info">
<div class="d-flex align-items-center flex-wrap" style="gap:8px;"><span class="tc-code"><?=htmlspecialchars($tc['tc_code'])?></span><span class="type-badge" style="background:<?=$color?>;"><?=$typeLabels[$tc['tc_type']]??$tc['tc_type']?></span></div>
<div class="tc-name"><?=htmlspecialchars($tc['tc_name']??'')?></div>
<?php if($tc['allocated_minutes']):?><div class="tc-alloc"><i class="fas fa-clock" style="font-size:0.65rem;"></i> <?=$tc['allocated_minutes']?> min road · <?=$tc['late_penalty_per_min']?>s/min penalty</div><?php endif;?>
<?php if($tc['opens_at']):?><div style="font-size:0.72rem;color:var(--mist);">Opens <?=$tc['opens_at']?><?=$tc['closes_at']?' · Closes '.$tc['closes_at']:''?></div><?php endif;?>
<?php if($tc['latitude']):?><div style="font-family:JetBrains Mono,monospace;font-size:0.68rem;color:var(--mist);"><?=number_format($tc['latitude'],5)?>, <?=number_format($tc['longitude'],5)?></div><?php endif;?>
</div>
<div class="tc-actions">
<a href="time_controls.php?edit=<?=$tc['id']?>&event_id=<?=$eventId?>" class="tc-btn tc-edit"><i class="fas fa-edit"></i></a>
<a href="time_controls.php?delete=<?=$tc['id']?>&event_id=<?=$eventId?>" class="tc-btn tc-del" onclick="return confirm('Delete <?=htmlspecialchars(addslashes($tc['tc_code']))?>?')"><i class="fas fa-trash"></i></a>
</div>
</div>
</div>
<?php endforeach;?>
</div>
<?php endif;?>
</div>
</div>
</div>
</div>
</div>
<script>
let map,marker=null;
const existingLat=<?=$editing['latitude']??'null'?>;
const existingLng=<?=$editing['longitude']??'null'?>;
const allTCs=<?=json_encode(array_map(fn($t)=>['lat'=>floatval($t['latitude']),'lng'=>floatval($t['longitude']),'code'=>$t['tc_code'],'color'=>$typeColors[$t['tc_type']]??'#888'],array_filter($controls,fn($t)=>$t['latitude'])))?>;
const typeColors=<?=json_encode($typeColors)?>;
function initMap(){
map=new google.maps.Map(document.getElementById('map'),{center:{lat:0.3479,lng:32.6488},zoom:10,gestureHandling:'greedy',streetViewControl:false});
allTCs.forEach(tc=>{new google.maps.Marker({position:{lat:tc.lat,lng:tc.lng},map,icon:{path:google.maps.SymbolPath.CIRCLE,scale:10,fillColor:tc.color,fillOpacity:1,strokeColor:'#fff',strokeWeight:2},title:tc.code});});
if(existingLat&&existingLng){placeMarker({lat:existingLat,lng:existingLng});map.setCenter({lat:existingLat,lng:existingLng});map.setZoom(14);}
else if(allTCs.length){map.setCenter({lat:allTCs[allTCs.length-1].lat,lng:allTCs[allTCs.length-1].lng});map.setZoom(12);}
map.addListener('click',e=>placeMarker(e.latLng));
}
function placeMarker(latlng){
if(marker)marker.setMap(null);
const color=typeColors[document.getElementById('tcType').value]||'#D9831E';
marker=new google.maps.Marker({position:latlng,map,icon:{path:google.maps.SymbolPath.CIRCLE,scale:12,fillColor:color,fillOpacity:1,strokeColor:'#fff',strokeWeight:3},draggable:true});
marker.addListener('dragend',e=>updateCoords(e.latLng));
updateCoords(latlng);
}
function updateCoords(latlng){
const lat=typeof latlng.lat==='function'?latlng.lat():latlng.lat;
const lng=typeof latlng.lng==='function'?latlng.lng():latlng.lng;
document.getElementById('fLat').value=lat;document.getElementById('fLng').value=lng;
document.getElementById('coordDisplay').textContent=lat.toFixed(6)+', '+lng.toFixed(6);
}
document.getElementById('tcType').addEventListener('change',()=>{if(marker){const color=typeColors[document.getElementById('tcType').value]||'#D9831E';marker.setIcon({path:google.maps.SymbolPath.CIRCLE,scale:12,fillColor:color,fillOpacity:1,strokeColor:'#fff',strokeWeight:3});}});
window.initMap=initMap;
</script>
<script src="https://maps.googleapis.com/maps/api/js?key=<?=$googleKey?>&callback=initMap&loading=async" async defer></script>
</body>
</html>