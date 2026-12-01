<?php
session_start();
if(empty($_SESSION['logged_in'])){http_response_code(403);exit;}
require_once 'config/database.php';
header('Content-Type: application/json');
$runs = $pdo->query("SELECT device_id, section_id, start_time FROM active_section_runs WHERE status='in_progress'")->fetchAll(PDO::FETCH_ASSOC);
$out = [];
foreach ($runs as $r) {
    $startTs  = strtotime($r['start_time']);
    $elapsed  = max(0, time() - $startTs);
    $key      = $r['device_id'] . '_' . $r['section_id'];
    $out[$key] = [
        'elapsed'    => $elapsed,
        'start_time' => date('H:i:s', $startTs),
    ];
}
echo json_encode($out);
