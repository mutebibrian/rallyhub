<?php
require_once __DIR__ . '/rh_guard.php'; rh_cli_or_local();   // cron / maintenance only
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/race_control_schema.php';
// Runs still "in progress" after 3 hours are stale (car never reached the finish
// zone); close them so a parked car is not reported as stopped on stage for ever.
if (($n = rc_close_stale_runs($pdo, 3)) > 0) error_log("[check_stopped] closed $n stale stage run(s)");
$runs = $pdo->query("
    SELECT asr.device_id, asr.section_id, d.driver_name, d.vehicle_name, d.car_number
    FROM active_section_runs asr
    JOIN devices d ON d.id = asr.device_id
    WHERE asr.status = 'in_progress'
")->fetchAll(PDO::FETCH_ASSOC);
foreach ($runs as $run) {
    $dev = intval($run['device_id']);
    $pts = $pdo->prepare("SELECT speed, movement, latitude, longitude, created_at FROM gps_data WHERE device_id = ? ORDER BY created_at DESC LIMIT 3");
    $pts->execute([$dev]);
    $rows = $pts->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows) < 2) continue;
    $latest = $rows[0];
    if (!$latest['latitude'] || !$latest['longitude']) continue;
    if ((time() - strtotime($latest['created_at'])) > 300) continue;
    $allStopped = true;
    foreach ($rows as $r) {
        if (floatval($r['speed']) >= 5.0 || intval($r['movement']) != 0) { $allStopped = false; break; }
    }
    if (!$allStopped) continue;
    $recent = $pdo->prepare("SELECT id FROM alerts WHERE device_id = ? AND alert_type = 'section_stopped' AND created_at >= DATE_SUB(NOW(), INTERVAL 4 MINUTE) LIMIT 1");
    $recent->execute([$dev]);
    if ($recent->fetch()) continue;
    $who = ($run['car_number'] ? '#'.$run['car_number'].' ' : '') . ($run['driver_name'] ?: $run['vehicle_name'] ?: 'Device '.$dev);
    $msg = 'CAR STOPPED ON STAGE — ' . $who;
    $ins = $pdo->prepare("INSERT INTO alerts (device_id, alert_type, alert_value, latitude, longitude, speed, is_acknowledged) VALUES (?, 'section_stopped', ?, ?, ?, ?, 0)");
    $ins->execute([$dev, $msg, $latest['latitude'], $latest['longitude'], $latest['speed']]);
    error_log("[check_stopped] ALERT: $msg at {$latest['latitude']},{$latest['longitude']}");
}
?>