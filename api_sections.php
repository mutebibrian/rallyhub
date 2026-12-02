<?php
require_once __DIR__ . '/rh_guard.php'; rh_require_staff();   // tracking data: signed-in users only (FIA 2.3.3-2.3.4)
require_once 'config/database.php';
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
$eid=intval($_GET['event_id']??0);
try { $s=$pdo->prepare("SELECT id,section_name,section_code,distance_km,start_lat,start_lng,end_lat,end_lng,event_id FROM rally_sections WHERE event_id=? ORDER BY section_name"); $s->execute([$eid]); echo json_encode($s->fetchAll(PDO::FETCH_ASSOC)); } catch(PDOException $e){ echo json_encode([]); }
