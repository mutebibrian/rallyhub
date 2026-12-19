<?php
header("Content-Type: application/json");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: X-Marshal-Token, Content-Type");
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { exit; }

require_once __DIR__ . '/../rh_secrets.php';
if (!rh_marshal_token_ok()) { http_response_code(401); echo json_encode(['ok'=>false,'error'=>'Unauthorized']); exit; }

require_once __DIR__ . '/../rh_db.php';
$pdo = rh_new_pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$action = $_GET['action'] ?? 'save_start';
$eventId = rh_active_event_id($pdo, 13);

if ($action === 'cars') {
    $rows = $pdo->query("SELECT id, car_number, driver_name, COALESCE(device_id,0) as device_id FROM cars ORDER BY car_number+0")->fetchAll(PDO::FETCH_ASSOC);
    echo json_encode(['ok'=>true,'cars'=>array_map(fn($r)=>['id'=>(int)$r['id'],'car_number'=>$r['car_number'],'driver_name'=>$r['driver_name'],'device_id'=>(int)$r['device_id']],$rows)]);
    exit;
}

$raw = file_get_contents('php://input');
$body = json_decode($raw, true);
$carId = intval($body['car_id'] ?? 0);
$sId   = intval($body['section_id'] ?? 0);
$ts    = intval($body['ts'] ?? 0);

if (!$carId || !$sId || !$ts) { echo json_encode(['ok'=>false,'error'=>'Missing data']); exit; }

$car = $pdo->query("SELECT id,car_number,device_id FROM cars WHERE id=$carId")->fetch(PDO::FETCH_ASSOC);
// The stage's own event (was fixed to event 13)
$evq = $pdo->prepare("SELECT event_id FROM rally_sections WHERE id = ?"); $evq->execute([$sId]);
$eventId = (int)($evq->fetchColumn() ?: $eventId);
if (!$car) { echo json_encode(['ok'=>false,'error'=>'Car not found']); exit; }

$did = $car['device_id'] ? (int)$car['device_id'] : (10000 + (int)$car['id']);
$dt  = new DateTime('@'.$ts);
$dt->setTimezone(new DateTimeZone('Africa/Kampala'));

$ex = $pdo->prepare("SELECT id FROM section_times WHERE device_id=? AND section_id=? AND event_id=?");
$ex->execute([$did, $sId, $eventId]);
if ($ex->fetch()) {
    $pdo->prepare("UPDATE section_times SET start_time=?,status='started',updated_at=NOW() WHERE device_id=? AND section_id=? AND event_id=?")->execute([$dt->format('Y-m-d H:i:s'),$did,$sId,$eventId]);
} else {
    $pdo->prepare("INSERT INTO section_times(device_id,section_id,event_id,start_time,end_time,total_seconds,penalty_seconds,status,created_at,updated_at)VALUES(?,?,?,?,NULL,0,0,'started',NOW(),NOW())")->execute([$did,$sId,$eventId,$dt->format('Y-m-d H:i:s')]);
}
echo json_encode(['ok'=>true,'car'=>$car['car_number'],'time'=>$dt->format('H:i:s')]);
