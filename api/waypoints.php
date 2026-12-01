<?php
header("Content-Type: application/json");
header("Access-Control-Allow-Origin: *");
$pdo = new PDO("mysql:host=127.0.0.1;dbname=waltvdzj_timing;charset=utf8mb4","walts_user","WaltsRally2026!");
$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$section_id = intval($_GET["section_id"] ?? 0);
if (!$section_id) { echo json_encode([]); exit; }
$rows = $pdo->query("SELECT lat,lng FROM section_waypoints WHERE section_id=$section_id ORDER BY point_order")->fetchAll(PDO::FETCH_ASSOC);
$pts = array_map(fn($r) => ["lat"=>(float)$r["lat"],"lng"=>(float)$r["lng"]], $rows);
echo json_encode($pts);
