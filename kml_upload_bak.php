<?php
$pdo = new PDO("mysql:host=localhost;dbname=waltvdzj_timing;charset=utf8", 'walts_user', 'WaltsRally2026!');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Sections list for dropdown
if (isset($_GET['sections'])) {
    header('Content-Type: application/json');
    $rows = $pdo->query("SELECT id, section_code, section_name FROM rally_sections ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
    echo json_encode($rows); exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $sectionId = intval($_POST['section_id'] ?? 0);
    if (!$sectionId) { echo json_encode(['error'=>'No section selected']); exit; }
    if (empty($_FILES['kml']['tmp_name'])) { echo json_encode(['error'=>'No KML file uploaded']); exit; }
    $kml = file_get_contents($_FILES['kml']['tmp_name']);
    preg_match_all('/<gx:coord>\s*([-\d.]+)\s+([-\d.]+)\s+([-\d.]+)\s*<\/gx:coord>/', $kml, $m);
    if (empty($m[1])) {
        preg_match_all('/([-\d.]+),([-\d.]+),([-\d.]+)/', $kml, $m);
        if (empty($m[1])) { echo json_encode(['error'=>'No coordinates found in KML']); exit; }
    }
    $lons=$m[1]; $lats=$m[2];
    $startLng = isset($_POST['start_lng']) && $_POST['start_lng']!=='' ? floatval($_POST['start_lng']) : floatval($lons[0]);
    $startLat = isset($_POST['start_lat']) && $_POST['start_lat']!=='' ? floatval($_POST['start_lat']) : floatval($lats[0]);
    $endLng   = isset($_POST['end_lng'])   && $_POST['end_lng']!==''   ? floatval($_POST['end_lng'])   : floatval($lons[count($lons)-1]);
    $endLat   = isset($_POST['end_lat'])   && $_POST['end_lat']!==''   ? floatval($_POST['end_lat'])   : floatval($lats[count($lats)-1]);
    $wp=[];
    for($i=0;$i<count($lons);$i++) $wp[]=['lat'=>floatval($lats[$i]),'lng'=>floatval($lons[$i])];
    function hkm($a,$b,$c,$d){$R=6371;$x=deg2rad($c-$a);$y=deg2rad($d-$b);$z=sin($x/2)*sin($x/2)+cos(deg2rad($a))*cos(deg2rad($c))*sin($y/2)*sin($y/2);return $R*2*atan2(sqrt($z),sqrt(1-$z));}
    $dist=0; for($i=1;$i<count($lats);$i++) $dist+=hkm(floatval($lats[$i-1]),floatval($lons[$i-1]),floatval($lats[$i]),floatval($lons[$i]));
    $set = "start_lat=:sl,start_lng=:sn,end_lat=:el,end_lng=:en,distance_km=:d,route_waypoints=:w";
    $params = ['sl'=>$startLat,'sn'=>$startLng,'el'=>$endLat,'en'=>$endLng,'d'=>round($dist,3),'w'=>json_encode($wp),'id'=>$sectionId];
    $startR=$endR=null;
    if (isset($_POST['start_radius']) && $_POST['start_radius']!=='') { $set.=",start_radius=:sr"; $params['sr']=$startR=intval($_POST['start_radius']); }
    if (isset($_POST['end_radius'])   && $_POST['end_radius']!=='')   { $set.=",end_radius=:er";   $params['er']=$endR=intval($_POST['end_radius']); }
    $pdo->prepare("UPDATE rally_sections SET $set WHERE id=:id")->execute($params);
    $sec=$pdo->query("SELECT section_code,section_name FROM rally_sections WHERE id=$sectionId")->fetch();
    echo json_encode(['success'=>true,'section'=>$sec['section_code'].' — '.$sec['section_name'],'start'=>['lat'=>$startLat,'lng'=>$startLng],'finish'=>['lat'=>$endLat,'lng'=>$endLng],'distance_km'=>round($dist,3),'points'=>count($lons),'start_radius'=>$startR,'end_radius'=>$endR]);
    exit;
}

// Serve the UI
readfile(__DIR__.'/kml_upload_ui.html');
