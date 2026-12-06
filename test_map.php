<?php
require_once __DIR__ . '/rh_guard.php'; rh_require_staff(['admin','coc'], false);
require_once 'config/database.php';
$stmt = $pdo->query("
    SELECT d.driver_name, g.latitude, g.longitude, g.speed, 
           TIMESTAMPDIFF(MINUTE, g.created_at, NOW()) as minutes_ago
    FROM devices d
    LEFT JOIN gps_data g ON g.id = (SELECT id FROM gps_data WHERE device_id = d.id ORDER BY created_at DESC LIMIT 1)
    WHERE d.id = 2
");
$data = $stmt->fetch();
?>
<!DOCTYPE html>
<html>
<head>
    <title>Test Map</title><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
    <meta charset="UTF-8">
    <style>
        #map { height: 500px; width: 100%; }
    </style>
</head>
<body>
    <h1>Test Map - Car Should Be Visible</h1>
    <div id="map"></div>
    <div id="info">
        Driver: <?= $data['driver_name'] ?><br>
        Location: <?= $data['latitude'] ?>, <?= $data['longitude'] ?><br>
        Speed: <?= $data['speed'] ?> km/h<br>
        Minutes ago: <?= $data['minutes_ago'] ?><br>
        Status: <?= ($data['minutes_ago'] <= 5) ? '🟢 ONLINE' : '🔴 OFFLINE' ?>
    </div>
    <script src="https://maps.googleapis.com/maps/api/js?key=AIzaSyDM4WIGpXLJc-hCul4tXMkn1-ZhX5bIcVA"></script>
    <script>
        function initMap() {
            const position = { lat: <?= $data['latitude'] ?>, lng: <?= $data['longitude'] ?> };
            const map = new google.maps.Map(document.getElementById("map"), {
                zoom: 15,
                center: position,
            });
            const marker = new google.maps.Marker({
                position: position,
                map: map,
                title: "<?= $data['driver_name'] ?>",
                icon: {
                    url: "/icon.png",
                    scaledSize: new google.maps.Size(50, 50),
                    anchor: new google.maps.Point(25, 25)
                }
            });
            document.getElementById("info").innerHTML += "<br>✅ Map loaded - Car should be visible!";
        }
    </script>
    <script src="https://maps.googleapis.com/maps/api/js?key=AIzaSyDM4WIGpXLJc-hCul4tXMkn1-ZhX5bIcVA&callback=initMap"></script>
</body>
</html>
