<?php
require_once __DIR__ . '/rh_guard.php'; rh_require_staff();   // tracking data: signed-in users only (FIA 2.3.3-2.3.4)
header('Content-Type: application/json');
header('Cache-Control: no-cache');
require_once 'config/database.php';
$rows = $pdo->query("SELECT d.id AS device_id, d.driver_name, d.vehicle_name, d.car_number, l.latitude, l.longitude, l.speed, l.angle, l.satellites, DATE_FORMAT(l.updated_at,'%H:%i:%s') AS last_update, TIMESTAMPDIFF(SECOND,l.updated_at,NOW()) AS seconds_ago FROM devices d INNER JOIN latest_gps l ON l.device_id=d.id WHERE d.status='active' AND l.latitude!=0 AND l.longitude!=0")->fetchAll(PDO::FETCH_ASSOC);
$vehicles=[];$offline=[];
foreach($rows as $r){
    $r['latitude']=floatval($r['latitude']);$r['longitude']=floatval($r['longitude']);$r['speed']=floatval($r['speed']);
    $sec=intval($r['seconds_ago']);
    $r['last_seen_human']=$sec<60?$sec.'s ago':floor($sec/60).'m ago';
    if($sec<=120){$r['status']='online';$vehicles[]=$r;}else{$r['status']='offline';$offline[]=$r;}
}
require_once __DIR__ . '/rh_vehicle_state.php';
$st = rh_vehicle_states($pdo, array_column($vehicles, 'speed', 'device_id'));
foreach ($vehicles as &$v) $v['state'] = $st[$v['device_id']] ?? 'transport_stopped';
unset($v);
echo json_encode(['success'=>true,'vehicles'=>$vehicles,'offline'=>$offline,'alerts'=>[],'sections'=>[],'stats'=>['online_vehicles'=>count($vehicles),'completed_sections'=>0,'fastest_time'=>null]]);
