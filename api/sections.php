<?php
header("Content-Type: application/json");
header("Access-Control-Allow-Origin: *");
require_once __DIR__ . '/../rh_guard.php';
if (!rh_app_token_ok() && !hash_equals((string)rh_secret('marshal_token'), (string)($_SERVER['HTTP_X_MARSHAL_TOKEN'] ?? ''))) rh_require_app();
require_once __DIR__ . '/../rh_db.php';
$pdo=rh_new_pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$eid=intval($_GET['event_id']??13);
$rows=$pdo->query("SELECT id,section_code,section_name,distance_km FROM rally_sections WHERE event_id=$eid AND status IN('active','completed') ORDER BY section_code")->fetchAll(PDO::FETCH_ASSOC);
echo json_encode(array_map(fn($r)=>['id'=>(int)$r['id'],'code'=>$r['section_code'],'name'=>$r['section_name'],'distance_km'=>(float)$r['distance_km']],$rows));
