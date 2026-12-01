<?php
header("Content-Type: application/json");
header("Access-Control-Allow-Origin: *");
$pdo=new PDO("mysql:host=127.0.0.1;dbname=waltvdzj_timing;charset=utf8mb4","walts_user","WaltsRally2026!");
$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$eid=intval($_GET['event_id']??13);
$rows=$pdo->query("SELECT id,section_code,section_name,distance_km FROM rally_sections WHERE event_id=$eid AND status IN('active','completed') ORDER BY section_code")->fetchAll(PDO::FETCH_ASSOC);
echo json_encode(array_map(fn($r)=>['id'=>(int)$r['id'],'code'=>$r['section_code'],'name'=>$r['section_name'],'distance_km'=>(float)$r['distance_km']],$rows));
