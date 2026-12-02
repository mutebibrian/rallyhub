<?php
require_once __DIR__ . '/rh_guard.php'; rh_require_staff();   // tracking data: signed-in users only (FIA 2.3.3-2.3.4)
require_once 'config/database.php';
header('Content-Type: application/json');

$eventId  = isset($_GET['event_id'])  ? intval($_GET['event_id'])  : 0;
$stageId  = isset($_GET['stage_id'])  ? intval($_GET['stage_id'])  : 0;
$current  = isset($_GET['current'])   && $_GET['current'] === '1';

try {
    $stageName = null;
    $stagesList = [];

    if ($eventId > 0) {
        $sl = $pdo->prepare("SELECT id, section_name FROM rally_sections WHERE event_id = ? ORDER BY id ASC");
        $sl->execute([$eventId]);
        $stagesList = $sl->fetchAll(PDO::FETCH_ASSOC);
    }

    // If no event given, find the active event
    if ($current && $eventId === 0) {
        $ae = $pdo->query("SELECT id FROM rally_events WHERE status='active' ORDER BY event_date DESC LIMIT 1")->fetch();
        if ($ae) $eventId = $ae['id'];
    }

    if ($stageId > 0) {
        $sn = $pdo->prepare("SELECT section_name FROM rally_sections WHERE id = ?");
        $sn->execute([$stageId]);
        $stageName = $sn->fetchColumn() ?: 'Stage';
    } elseif ($current && $eventId > 0) {
        $row = $pdo->prepare("SELECT s.id, s.section_name FROM rally_sections s JOIN section_times st ON st.section_id = s.id WHERE s.event_id = ? ORDER BY st.created_at DESC LIMIT 1");
        $row->execute([$eventId]);
        $r = $row->fetch(PDO::FETCH_ASSOC);
        if ($r) { $stageId = $r['id']; $stageName = $r['section_name']; }
    }

    if ($stageId > 0) {
        $stmt = $pdo->prepare("SELECT st.id, st.total_seconds, st.avg_speed, st.status, st.created_at, COALESCE(d.driver_name,'Unknown') AS driver_name, COALESCE(d.vehicle_name,'Unknown') AS vehicle_name, COALESCE(s.section_name,'Unknown') AS section_name FROM section_times st LEFT JOIN devices d ON st.device_id=d.id LEFT JOIN rally_sections s ON st.section_id=s.id WHERE st.section_id=? ORDER BY CASE WHEN st.status='completed' AND st.total_seconds IS NOT NULL THEN 0 ELSE 1 END, st.total_seconds ASC LIMIT 100");
        $stmt->execute([$stageId]);
    } elseif ($eventId > 0) {
        $stmt = $pdo->prepare("SELECT st.id, st.total_seconds, st.avg_speed, st.status, st.created_at, COALESCE(d.driver_name,'Unknown') AS driver_name, COALESCE(d.vehicle_name,'Unknown') AS vehicle_name, COALESCE(s.section_name,'Unknown') AS section_name FROM section_times st LEFT JOIN devices d ON st.device_id=d.id LEFT JOIN rally_sections s ON st.section_id=s.id WHERE s.event_id=? ORDER BY st.created_at DESC LIMIT 50");
        $stmt->execute([$eventId]);
    } elseif (!$current) {
        $stmt = $pdo->query("SELECT st.id, st.total_seconds, st.avg_speed, st.status, st.created_at, COALESCE(d.driver_name,'Unknown') AS driver_name, COALESCE(d.vehicle_name,'Unknown') AS vehicle_name, COALESCE(s.section_name,'Unknown') AS section_name FROM section_times st LEFT JOIN devices d ON st.device_id=d.id LEFT JOIN rally_sections s ON st.section_id=s.id ORDER BY st.created_at DESC LIMIT 50");
    }

    $times = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($times as &$t) {
        $t['total_seconds'] = $t['total_seconds'] !== null ? floatval($t['total_seconds']) : null;
        $t['avg_speed']     = $t['avg_speed']     !== null ? floatval($t['avg_speed'])     : null;
    }

    echo json_encode(['success'=>true,'times'=>$times,'stage_name'=>$stageName,'current_stage_id'=>$stageId?:null,'stages'=>$stagesList]);
} catch (Exception $e) {
    echo json_encode(['success'=>false,'times'=>[],'error'=>$e->getMessage()]);
}
?>