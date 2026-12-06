<?php
session_start();
if(empty($_SESSION['logged_in'])||!in_array($_SESSION['role']??'',['admin','organiser','coc'])){header('Location: login.php');exit;}
error_reporting(E_ALL);
ini_set('display_errors', 1);

require_once 'config/database.php';

$success = '';
$error = '';

$editId = isset($_GET['id']) ? intval($_GET['id']) : 0;
$isEdit = $editId > 0;
$section = [];
if ($isEdit) {
    try {
        $s = $pdo->prepare("SELECT * FROM rally_sections WHERE id = ?");
        $s->execute([$editId]);
        $section = $s->fetch();
        if (!$section) { $isEdit = false; $editId = 0; }
    } catch (PDOException $e) { $isEdit = false; $editId = 0; }
}

$events = [];
try {
    $events = $pdo->query("SELECT id, event_name FROM rally_events ORDER BY event_date DESC")->fetchAll();
} catch (PDOException $e) {
    $error = "Could not load events: " . $e->getMessage();
}

$preSelectedEventId = isset($_GET['event_id']) ? intval($_GET['event_id'])
                    : ($isEdit ? intval($section['event_id']) : 0);

function encodePolyline(array $points): string {
    $out=''; $pLat=0; $pLng=0;
    foreach($points as [$lat,$lng]){
        foreach([round($lat*1e5)-$pLat, round($lng*1e5)-$pLng] as $v){
            $v=$v<0?~($v<<1):($v<<1);
            while($v>=0x20){$out.=chr((0x20|($v&0x1f))+63);$v>>=5;}
            $out.=chr($v+63);
        }
        $pLat=round($lat*1e5); $pLng=round($lng*1e5);
    }
    return $out;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postEditId = !empty($_POST['edit_id']) ? intval($_POST['edit_id']) : 0;
    $event_id = !empty($_POST['event_id']) ? intval($_POST['event_id']) : null;
    $section_name = trim($_POST['section_name']);
    $section_code = trim($_POST['section_code']);
    $start_lat = !empty($_POST['start_lat']) ? floatval($_POST['start_lat']) : null;
    $start_lng = !empty($_POST['start_lng']) ? floatval($_POST['start_lng']) : null;
    $end_lat = !empty($_POST['end_lat']) ? floatval($_POST['end_lat']) : null;
    $end_lng = !empty($_POST['end_lng']) ? floatval($_POST['end_lng']) : null;
    $distance_km = floatval($_POST['distance_km']) ?: 0;
    $start_radius = intval($_POST['start_radius']) ?: 30;
    $end_radius = intval($_POST['end_radius']) ?: 30;
    $expected_time_min = !empty($_POST['expected_time_min']) ? floatval($_POST['expected_time_min']) : null;
    $difficulty = $_POST['difficulty'] ?? 'medium';
    $surface = $_POST['surface'] ?? 'tarmac';
    $status = $_POST['status'] ?? 'active';
    $notes = trim($_POST['notes'] ?? '');
    $route_waypoints = $_POST['route_waypoints'] ?? '';

    if (!empty($_FILES['kml_file']['tmp_name'])) {
        $file = $_FILES['kml_file'];
        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        $tmp = $file['tmp_name'];
        if ($ext === 'kmz') {
            $zip = new ZipArchive();
            if ($zip->open($tmp) === true) {
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $entry = $zip->getNameIndex($i);
                    if (strtolower(pathinfo($entry, PATHINFO_EXTENSION)) === 'kml') {
                        $tmp = sys_get_temp_dir() . '/stage_' . uniqid() . '.kml';
                        file_put_contents($tmp, $zip->getFromIndex($i));
                        break;
                    }
                }
                $zip->close();
            }
        }
        $kml = @simplexml_load_file($tmp);
        if ($kml) {
            $kml->registerXPathNamespace('kml', 'http://www.opengis.net/kml/2.2');
            $coords_raw = $kml->xpath('//kml:LineString/kml:coordinates');
            if (empty($coords_raw)) $coords_raw = $kml->xpath('//LineString/coordinates');
            if (!empty($coords_raw)) {
                $pairs = [];
                foreach (preg_split('/\s+/', trim((string)$coords_raw[0])) as $pt) {
                    $pt = trim($pt); if (!$pt) continue;
                    $parts = explode(',', $pt);
                    if (count($parts) >= 2) $pairs[] = [(float)$parts[1], (float)$parts[0]];
                }
                if (!empty($pairs)) $route_waypoints = encodePolyline($pairs);
            }
        }
    }

    $errors = [];
    if (empty($section_name)) $errors[] = "Section name is required";
    if ($start_lat === null || $start_lng === null) $errors[] = "Start zone coordinates are required";
    if ($end_lat === null || $end_lng === null) $errors[] = "Finish zone coordinates are required";
    if ($distance_km <= 0) $errors[] = "Official stage distance is required";

    if (empty($errors)) {
        try {
            $cols = $pdo->query("DESCRIBE rally_sections")->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('route_waypoints', $cols))
                $pdo->exec("ALTER TABLE rally_sections ADD COLUMN route_waypoints TEXT NULL");

            if ($postEditId > 0) {
                $stmt = $pdo->prepare("UPDATE rally_sections SET event_id=?,section_name=?,section_code=?,start_lat=?,start_lng=?,end_lat=?,end_lng=?,start_radius=?,end_radius=?,distance_km=?,expected_time_min=?,difficulty=?,surface=?,status=?,notes=?,route_waypoints=?,updated_at=NOW() WHERE id=?");
                $stmt->execute([$event_id,$section_name,$section_code,$start_lat,$start_lng,$end_lat,$end_lng,$start_radius,$end_radius,$distance_km,$expected_time_min,$difficulty,$surface,$status,$notes,$route_waypoints,$postEditId]);
                $success = "Section updated successfully!";
                echo '<meta http-equiv="refresh" content="2;url=sections.php">';
            } else {
                $stmt = $pdo->prepare("INSERT INTO rally_sections (event_id,section_name,section_code,start_lat,start_lng,end_lat,end_lng,start_radius,end_radius,distance_km,expected_time_min,difficulty,surface,status,notes,route_waypoints,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW(),NOW())");
                $stmt->execute([$event_id,$section_name,$section_code,$start_lat,$start_lng,$end_lat,$end_lng,$start_radius,$end_radius,$distance_km,$expected_time_min,$difficulty,$surface,$status,$notes,$route_waypoints]);
                $success = "Section added! ID: " . $pdo->lastInsertId();
                if (!isset($_POST['add_another']))
                    echo '<meta http-equiv="refresh" content="2;url=sections.php">';
            }
        } catch (PDOException $e) { $error = "Database error: " . $e->getMessage(); }
    } else { $error = implode("<br>", $errors); }
}

$defaultLat = $isEdit && !empty($section['start_lat']) ? floatval($section['start_lat']) : 2.7748;
$defaultLng = $isEdit && !empty($section['start_lng']) ? floatval($section['start_lng']) : 32.2990;
$defaultZoom = $isEdit ? 13 : 10;
function fv($s,$k,$d=''){return htmlspecialchars($s[$k]??$d);}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0,maximum-scale=1.0">
<title><?=$isEdit?'Edit Stage':'Add Rally Stage'?> - Rally Hub</title><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.7.1/dist/leaflet.css"/>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
<style>
*{box-sizing:border-box}
body{background:linear-gradient(135deg,#667eea,#764ba2);min-height:100vh;padding:20px;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif}
.navbar{background:rgba(255,255,255,.95);backdrop-filter:blur(10px);border-radius:15px;margin-bottom:25px;padding:12px 24px;box-shadow:0 4px 15px rgba(0,0,0,.1)}
.navbar-brand{font-weight:800;font-size:1.4rem;color:#ff6b00!important}
.nav-link{font-weight:500;margin:0 5px;border-radius:10px;transition:all .3s}
.nav-link:hover,.nav-link.active{background:linear-gradient(135deg,#ff6b00,#ff8c00);color:white!important}
.card{border:none;border-radius:20px;box-shadow:0 10px 40px rgba(0,0,0,.15);overflow:hidden;background:rgba(255,255,255,.98);margin-bottom:20px}
.card-header{background:linear-gradient(135deg,#ff6b00,#ff8c00);color:white;padding:15px 20px;border:none;font-weight:600}
#map{height:450px;border-radius:15px;margin-bottom:15px;background:#e9ecef}
.zone-card{background:#f8f9fa;border-radius:12px;padding:15px;margin-bottom:15px;border-left:4px solid}
.zone-start{border-left-color:#28a745}.zone-finish{border-left-color:#dc3545}
.radius-slider{width:100%;margin:10px 0}
.radius-value{display:inline-block;background:#ff6b00;color:white;padding:2px 10px;border-radius:20px;font-size:12px}
.coordinate-box{background:#e9ecef;padding:8px 12px;border-radius:8px;font-family:monospace;font-size:12px}
.btn-zone{background:linear-gradient(135deg,#ff6b00,#ff8c00);color:white;border:none;padding:8px 16px;border-radius:10px;margin:5px;transition:all .2s}
.btn-zone-start{background:linear-gradient(135deg,#28a745,#20c997)}
.btn-zone-finish{background:linear-gradient(135deg,#dc3545,#c82333)}
.help-text{font-size:11px;color:#6c757d;margin-top:5px}
.manual-input-group{display:flex;gap:10px;margin-top:8px}
.manual-input-group input{flex:1;padding:8px;border:1px solid #ddd;border-radius:6px;font-family:monospace}
@media(max-width:768px){#map{height:300px}}
.alert-success{background-color:#d4edda;color:#155724;border-radius:10px}
.alert-danger{background-color:#f8d7da;color:#721c24;border-radius:10px}
.kml-upload-box{background:#f0f4ff;border:2px dashed #6c8ebf;border-radius:10px;padding:12px 15px;margin-bottom:15px}
.kml-upload-box label{font-weight:600;color:#3a5a9b;margin-bottom:6px;display:block}
.edit-badge{background:#ff6b00;color:white;padding:2px 10px;border-radius:20px;font-size:12px;margin-left:8px}
</style>
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;700;800;900&family=Barlow:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="assets/rh-light.css">
</head>
<body>
<nav class="navbar navbar-expand-lg">
<div class="container-fluid">
<a class="navbar-brand" href="index.php"><img src="uploads/rallyhublogo.png" alt="Rally Hub" class="rh-logo" style="height:32px;width:auto;vertical-align:middle;background:#fff;border-radius:6px;padding:2px 6px;"></a>
<button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav"><span class="navbar-toggler-icon"></span></button>
<div class="collapse navbar-collapse" id="navbarNav">
<div class="navbar-nav ms-auto">
<a class="nav-link" href="index.php">Dashboard</a>
<a class="nav-link" href="sections.php">Sections</a>
<a class="nav-link" href="devices.php">Devices</a>
<a class="nav-link" href="events.php">Events</a>
<a class="nav-link" href="results.php">Results</a>
<a class="nav-link active" href="#"><?=$isEdit?'✏️ Edit Stage':'+ Add Stage'?></a>
</div></div></div></nav>
<div class="container"><div class="row">
<div class="col-lg-7">
<div class="card">
<div class="card-header"><i class="fas fa-map-marked-alt me-2"></i> Stage Map
<?php if($isEdit):?><span class="edit-badge">EDITING: <?=fv($section,'section_name')?></span><?php endif?>
</div>
<div class="card-body p-3">
<div id="map"></div>
<div class="d-flex justify-content-center gap-2 mt-3 flex-wrap">
<button class="btn-zone btn-zone-start" onclick="setStartMode()"><i class="fas fa-flag"></i> Set START</button>
<button class="btn-zone btn-zone-finish" onclick="setFinishMode()"><i class="fas fa-flag-checkered"></i> Set FINISH</button>
<button class="btn-zone" onclick="clearPoints()"><i class="fas fa-trash"></i> Clear Points</button>
</div>
<div class="help-text text-center mt-2" id="modeHelp">Click "Set START" then click on map to place start point</div>
</div></div></div>
<div class="col-lg-5"><div class="card">
<div class="card-header"><i class="fas fa-chart-line me-2"></i> <?=$isEdit?'Edit Stage':'Stage Configuration'?></div>
<div class="card-body">
<?php if($success):?><div class="alert alert-success alert-dismissible fade show"><i class="fas fa-check-circle me-2"></i><?=$success?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif?>
<?php if($error):?><div class="alert alert-danger"><?=$error?></div><?php endif?>
<form method="POST" id="sectionForm" enctype="multipart/form-data">
<?php if($isEdit):?><input type="hidden" name="edit_id" value="<?=$editId?>"><?php endif?>
<div class="mb-3">
<label class="form-label">Select Rally Event <span class="text-danger">*</span></label>
<select name="event_id" class="form-control">
<option value="">-- Select Event --</option>
<?php foreach($events as $ev):?>
<option value="<?=$ev['id']?>" <?=($preSelectedEventId==$ev['id'])?'selected':''?>><?=htmlspecialchars($ev['event_name'])?></option>
<?php endforeach?>
</select></div>
<div class="row">
<div class="col-md-8 mb-3"><label class="form-label">Stage Name <span class="text-danger">*</span></label>
<input type="text" name="section_name" class="form-control" placeholder="e.g., SS1 - Kachumbala" value="<?=fv($section,'section_name')?>" required></div>
<div class="col-md-4 mb-3"><label class="form-label">Stage Code</label>
<input type="text" name="section_code" class="form-control" placeholder="e.g., SS1" value="<?=fv($section,'section_code')?>"></div>
</div>
<div class="zone-card zone-start">
<h6><i class="fas fa-flag text-success"></i> START ZONE</h6>
<div class="coordinate-box mb-2"><span id="startDisplay"><?=$isEdit&&!empty($section['start_lat'])?floatval($section['start_lat']).', '.floatval($section['start_lng']):'Not set - click map to pin'?></span></div>
<div class="manual-input-group">
<input type="text" id="manual_start_lat" placeholder="Latitude" value="<?=$isEdit?fv($section,'start_lat'):''?>">
<input type="text" id="manual_start_lng" placeholder="Longitude" value="<?=$isEdit?fv($section,'start_lng'):''?>">
<button type="button" class="btn btn-sm btn-secondary" onclick="applyManualStart()">Apply</button>
</div>
<input type="hidden" name="start_lat" id="start_lat" value="<?=fv($section,'start_lat')?>">
<input type="hidden" name="start_lng" id="start_lng" value="<?=fv($section,'start_lng')?>">
<div class="mt-2"><label class="form-label small">Start Zone Radius (meters)</label>
<input type="range" name="start_radius" id="start_radius" class="radius-slider" min="10" max="100" value="<?=$isEdit?intval($section['start_radius']??30):30?>">
<div class="d-flex justify-content-between"><span>10m</span><span class="radius-value" id="start_radius_val"><?=$isEdit?intval($section['start_radius']??30):30?>m</span><span>100m</span></div>
</div></div>
<div class="zone-card zone-finish">
<h6><i class="fas fa-flag-checkered text-danger"></i> FINISH ZONE</h6>
<div class="coordinate-box mb-2"><span id="finishDisplay"><?=$isEdit&&!empty($section['end_lat'])?floatval($section['end_lat']).', '.floatval($section['end_lng']):'Not set - click map to pin'?></span></div>
<div class="manual-input-group">
<input type="text" id="manual_finish_lat" placeholder="Latitude" value="<?=$isEdit?fv($section,'end_lat'):''?>">
<input type="text" id="manual_finish_lng" placeholder="Longitude" value="<?=$isEdit?fv($section,'end_lng'):''?>">
<button type="button" class="btn btn-sm btn-secondary" onclick="applyManualFinish()">Apply</button>
</div>
<input type="hidden" name="end_lat" id="end_lat" value="<?=fv($section,'end_lat')?>">
<input type="hidden" name="end_lng" id="end_lng" value="<?=fv($section,'end_lng')?>">
<div class="mt-2"><label class="form-label small">Finish Zone Radius (meters)</label>
<input type="range" name="end_radius" id="end_radius" class="radius-slider" min="10" max="100" value="<?=$isEdit?intval($section['end_radius']??30):30?>">
<div class="d-flex justify-content-between"><span>10m</span><span class="radius-value" id="end_radius_val"><?=$isEdit?intval($section['end_radius']??30):30?>m</span><span>100m</span></div>
</div></div>
<div class="row">
<div class="col-md-6 mb-3"><label class="form-label">Official Distance (km) <span class="text-danger">*</span></label>
<input type="number" name="distance_km" id="distance_km" class="form-control" step="0.01" placeholder="e.g., 18.5" value="<?=fv($section,'distance_km')?>" required></div>
<div class="col-md-6 mb-3"><label class="form-label">Expected Time (min)</label>
<input type="number" name="expected_time_min" class="form-control" step="0.1" placeholder="e.g., 15.5" value="<?=fv($section,'expected_time_min')?>"></div>
</div>
<div class="row">
<div class="col-md-6 mb-3"><label class="form-label">Difficulty</label>
<select name="difficulty" class="form-control">
<?php foreach(['easy','medium','hard','extreme'] as $d):?>
<option value="<?=$d?>" <?=(($section['difficulty']??'medium')===$d)?'selected':''?>><?=ucfirst($d)?></option>
<?php endforeach?></select></div>
<div class="col-md-6 mb-3"><label class="form-label">Surface</label>
<select name="surface" class="form-control">
<?php foreach(['tarmac','gravel','sand','mixed'] as $sf):?>
<option value="<?=$sf?>" <?=(($section['surface']??'tarmac')===$sf)?'selected':''?>><?=ucfirst($sf)?></option>
<?php endforeach?></select></div>
</div>
<div class="mb-3"><label class="form-label">Status</label>
<select name="status" class="form-control">
<option value="active" <?=(($section['status']??'active')==='active')?'selected':''?>>Active - Available for tracking</option>
<option value="completed" <?=(($section['status']??'')==='completed')?'selected':''?>>Completed</option>
<option value="cancelled" <?=(($section['status']??'')==='cancelled')?'selected':''?>>Cancelled</option>
</select></div>
<div class="mb-3"><label class="form-label">Notes</label>
<textarea name="notes" class="form-control" rows="2" placeholder="Road conditions, hazards, etc."><?=fv($section,'notes')?></textarea></div>
<div class="kml-upload-box">
<label><i class="fas fa-map me-1"></i> Route from KML/KMZ <span style="font-weight:400;color:#666">(optional)</span></label>
<input type="file" class="form-control" name="kml_file" accept=".kml,.kmz">
<div class="help-text mt-1">Upload KML/KMZ to set route polyline automatically. Leave empty to keep existing route.</div>
<?php if($isEdit&&!empty($section['route_waypoints'])):?>
<div class="mt-1" style="font-size:11px;color:#28a745"><i class="fas fa-check-circle"></i> Route polyline already saved</div>
<?php endif?>
</div>
<input type="hidden" name="route_waypoints" id="route_waypoints" value="<?=htmlspecialchars($section['route_waypoints']??'')?>">
<div class="text-center">
<button type="submit" name="submit" class="btn btn-primary px-4"><i class="fas fa-save me-2"></i><?=$isEdit?'Update Stage':'Save Stage'?></button>
<?php if(!$isEdit):?>
<button type="submit" name="add_another" value="1" class="btn btn-outline-primary px-4"><i class="fas fa-plus-circle me-2"></i> Save & Add Another</button>
<?php endif?>
<a href="sections.php" class="btn btn-secondary">Cancel</a>
</div></form></div></div></div></div></div>
<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://unpkg.com/leaflet@1.7.1/dist/leaflet.js"></script>
<script>
let map,startMarker,finishMarker,routeLine=null,currentMode=null;
const startIcon=L.divIcon({html:'<div style="background:#28a745;width:36px;height:36px;border-radius:50%;display:flex;align-items:center;justify-content:center;border:3px solid white;"><i class="fas fa-flag" style="color:white;font-size:16px;"></i></div>',iconSize:[36,36]});
const finishIcon=L.divIcon({html:'<div style="background:#dc3545;width:36px;height:36px;border-radius:50%;display:flex;align-items:center;justify-content:center;border:3px solid white;"><i class="fas fa-flag-checkered" style="color:white;font-size:16px;"></i></div>',iconSize:[36,36]});
function initMap(){
map=L.map('map').setView([<?=$defaultLat?>,<?=$defaultLng?>],<?=$defaultZoom?>);
L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png',{attribution:'© OpenStreetMap'}).addTo(map);
map.on('click',function(e){if(currentMode==='start')setStartPoint(e.latlng);else if(currentMode==='finish')setFinishPoint(e.latlng);});
document.getElementById('start_radius').addEventListener('input',function(){document.getElementById('start_radius_val').innerText=this.value+'m';if(startMarker)updateStartRadius();});
document.getElementById('end_radius').addEventListener('input',function(){document.getElementById('end_radius_val').innerText=this.value+'m';if(finishMarker)updateFinishRadius();});
<?php if($isEdit&&!empty($section['start_lat'])):?>
startMarker=L.marker([<?=floatval($section['start_lat'])?>,<?=floatval($section['start_lng'])?>],{icon:startIcon,draggable:true}).addTo(map);
startMarker.on('dragend',function(e){updateStartPosition(e.target.getLatLng());});updateStartRadius();
<?php endif?>
<?php if($isEdit&&!empty($section['end_lat'])):?>
finishMarker=L.marker([<?=floatval($section['end_lat'])?>,<?=floatval($section['end_lng'])?>],{icon:finishIcon,draggable:true}).addTo(map);
finishMarker.on('dragend',function(e){updateFinishPosition(e.target.getLatLng());});updateFinishRadius();
<?php endif?>
<?php if($isEdit&&!empty($section['start_lat'])&&!empty($section['end_lat'])):?>
drawRouteLine();
map.fitBounds([[<?=floatval($section['start_lat'])?>,<?=floatval($section['start_lng'])?>],[<?=floatval($section['end_lat'])?>,<?=floatval($section['end_lng'])?>]],{padding:[40,40]});
<?php endif?>
}
function setStartMode(){currentMode='start';document.getElementById('modeHelp').innerHTML='Click on map to place START point';}
function setFinishMode(){currentMode='finish';document.getElementById('modeHelp').innerHTML='Click on map to place FINISH point';}
function setStartPoint(latlng){
if(startMarker)map.removeLayer(startMarker);
startMarker=L.marker(latlng,{icon:startIcon,draggable:true}).addTo(map);
document.getElementById('start_lat').value=latlng.lat.toFixed(7);
document.getElementById('start_lng').value=latlng.lng.toFixed(7);
document.getElementById('startDisplay').innerHTML=latlng.lat.toFixed(6)+', '+latlng.lng.toFixed(6);
startMarker.on('dragend',function(e){updateStartPosition(e.target.getLatLng());});
updateStartRadius();drawRouteLine();currentMode=null;
document.getElementById('modeHelp').innerHTML='START set. Click "Set FINISH" to continue.';
}
function setFinishPoint(latlng){
if(finishMarker)map.removeLayer(finishMarker);
finishMarker=L.marker(latlng,{icon:finishIcon,draggable:true}).addTo(map);
document.getElementById('end_lat').value=latlng.lat.toFixed(7);
document.getElementById('end_lng').value=latlng.lng.toFixed(7);
document.getElementById('finishDisplay').innerHTML=latlng.lat.toFixed(6)+', '+latlng.lng.toFixed(6);
finishMarker.on('dragend',function(e){updateFinishPosition(e.target.getLatLng());});
updateFinishRadius();drawRouteLine();currentMode=null;
document.getElementById('modeHelp').innerHTML='FINISH set. Ready to save!';
}
function applyManualStart(){
const lat=parseFloat(document.getElementById('manual_start_lat').value);
const lng=parseFloat(document.getElementById('manual_start_lng').value);
if(isNaN(lat)||isNaN(lng)){alert('Enter valid coordinates');return;}
if(startMarker)map.removeLayer(startMarker);
startMarker=L.marker([lat,lng],{icon:startIcon,draggable:true}).addTo(map);
document.getElementById('start_lat').value=lat;
document.getElementById('start_lng').value=lng;
document.getElementById('startDisplay').innerHTML=lat.toFixed(6)+', '+lng.toFixed(6);
startMarker.on('dragend',function(e){updateStartPosition(e.target.getLatLng());});
updateStartRadius();drawRouteLine();map.setView([lat,lng],13);
}
function applyManualFinish(){
const lat=parseFloat(document.getElementById('manual_finish_lat').value);
const lng=parseFloat(document.getElementById('manual_finish_lng').value);
if(isNaN(lat)||isNaN(lng)){alert('Enter valid coordinates');return;}
if(finishMarker)map.removeLayer(finishMarker);
finishMarker=L.marker([lat,lng],{icon:finishIcon,draggable:true}).addTo(map);
document.getElementById('end_lat').value=lat;
document.getElementById('end_lng').value=lng;
document.getElementById('finishDisplay').innerHTML=lat.toFixed(6)+', '+lng.toFixed(6);
finishMarker.on('dragend',function(e){updateFinishPosition(e.target.getLatLng());});
updateFinishRadius();drawRouteLine();
}
function updateStartPosition(pos){document.getElementById('start_lat').value=pos.lat;document.getElementById('start_lng').value=pos.lng;document.getElementById('startDisplay').innerHTML=pos.lat.toFixed(6)+', '+pos.lng.toFixed(6);updateStartRadius();drawRouteLine();}
function updateFinishPosition(pos){document.getElementById('end_lat').value=pos.lat;document.getElementById('end_lng').value=pos.lng;document.getElementById('finishDisplay').innerHTML=pos.lat.toFixed(6)+', '+pos.lng.toFixed(6);updateFinishRadius();drawRouteLine();}
function drawRouteLine(){if(routeLine)map.removeLayer(routeLine);if(startMarker&&finishMarker){routeLine=L.polyline([startMarker.getLatLng(),finishMarker.getLatLng()],{color:'#ff6b00',weight:4,dashArray:'5,10',opacity:0.8}).addTo(map);}}
function updateStartRadius(){if(window.startCircle)map.removeLayer(window.startCircle);if(startMarker)window.startCircle=L.circle(startMarker.getLatLng(),{color:'#28a745',fillColor:'#28a745',fillOpacity:.15,radius:parseInt(document.getElementById('start_radius').value),weight:2}).addTo(map);}
function updateFinishRadius(){if(window.finishCircle)map.removeLayer(window.finishCircle);if(finishMarker)window.finishCircle=L.circle(finishMarker.getLatLng(),{color:'#dc3545',fillColor:'#dc3545',fillOpacity:.15,radius:parseInt(document.getElementById('end_radius').value),weight:2}).addTo(map);}
function clearPoints(){[startMarker,finishMarker,window.startCircle,window.finishCircle,routeLine].forEach(function(l){if(l)map.removeLayer(l);});startMarker=finishMarker=null;['start_lat','start_lng','end_lat','end_lng','distance_km','manual_start_lat','manual_start_lng','manual_finish_lat','manual_finish_lng'].forEach(function(id){document.getElementById(id).value='';});document.getElementById('startDisplay').innerHTML='Not set';document.getElementById('finishDisplay').innerHTML='Not set';currentMode=null;document.getElementById('modeHelp').innerHTML='Click "Set START" then click on map';}
document.addEventListener('DOMContentLoaded',function(){initMap();});
</script>
</body>
</html>
