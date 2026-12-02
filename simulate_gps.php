<?php
require_once __DIR__ . '/rh_guard.php'; rh_cli_only();   // tracker daemon / debug tool: never served on the web
require_once __DIR__ . '/config/database.php';
$deviceId = 6;
$lat = 0.3166742;
$lng = 32.6127941;
echo "Simulating GPS for device $deviceId...\n";
while(true) {
    $lat += (rand(-10,10) * 0.00001);
    $lng += (rand(-10,10) * 0.00001);
    $speed = rand(40,120);
    $pdo->prepare("INSERT INTO gps_data (device_id,latitude,longitude,speed,angle,satellites,created_at) VALUES (?,?,?,?,?,?,NOW())")->execute([$deviceId,$lat,$lng,$speed,rand(0,360),12]);
    $pdo->prepare("REPLACE INTO latest_gps (device_id,latitude,longitude,speed,angle,satellites,updated_at) VALUES (?,?,?,?,?,?,NOW())")->execute([$deviceId,$lat,$lng,$speed,rand(0,360),12]);
    echo "Saved: $lat, $lng @ {$speed}km/h\n";
    sleep(1);
}
