<?php
require_once __DIR__ . '/rh_guard.php'; rh_cli_or_local();   // cron / maintenance only
require_once '/var/www/html/config/database.php';

$threshold = 60;
$alertEmail = 'wangibrian256@gmail.com';

$stmt = $pdo->query("
    SELECT d.id, d.driver_name, d.car_number,
           MAX(g.created_at) AS last_seen,
           TIMESTAMPDIFF(SECOND, MAX(g.created_at), NOW()) AS seconds_ago
    FROM devices d
    LEFT JOIN gps_data g ON g.device_id = d.id
    WHERE d.status = 'active' AND d.imei NOT LIKE 'NOTRACKER-%'   -- crews without a tracker (timing only)
    GROUP BY d.id
");

$offline = [];
foreach ($stmt->fetchAll() as $row) {
    if ($row['seconds_ago'] === null || $row['seconds_ago'] > $threshold) {
        $offline[] = "Car #{$row['car_number']} {$row['driver_name']} - last seen " . ($row['last_seen'] ?? 'never');
    }
}

if ($offline) {
    $flag = '/tmp/tracker_alert_sent.flag';
    if (!file_exists($flag) || (time() - filemtime($flag)) > 300) {
        $msg = "TRACKER ALERT\n\nOffline trackers:\n" . implode("\n", $offline) . "\n\nCheck: tracking.waltsrally.team";
        mail($alertEmail, 'Rally Tracker Offline', $msg);
        touch($flag);
    }
} else {
    @unlink('/tmp/tracker_alert_sent.flag');
}
