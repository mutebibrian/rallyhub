<?php
require_once __DIR__ . '/rh_guard.php'; rh_cli_only();   // tracker daemon / debug tool: never served on the web
require_once __DIR__ . '/config/database.php';

$socket = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
socket_set_option($socket, SOL_SOCKET, SO_REUSEADDR, 1);
socket_bind($socket, '0.0.0.0', 5000);
socket_listen($socket, 5);

echo "GPS Server running on port 5000\n";

while (true) {
    $client = socket_accept($socket);
    socket_getpeername($client, $addr, $port);
    echo "Connection from $addr:$port\n";
    
    // Read IMEI length
    $imeiLenBin = socket_read($client, 2);
    if (strlen($imeiLenBin) != 2) {
        socket_close($client);
        continue;
    }
    
    $imeiLen = unpack('n', $imeiLenBin)[1];
    $imei = socket_read($client, $imeiLen);
    $imei = preg_replace('/[^0-9]/', '', $imei);
    
    echo "IMEI: $imei\n";
    
    // Accept device
    socket_write($client, "\x01");
    
    // Get or create device
    $stmt = $pdo->prepare("SELECT id FROM devices WHERE imei = ?");
    $stmt->execute([$imei]);
    $device = $stmt->fetch();
    
    if (!$device) {
        $stmt = $pdo->prepare("INSERT INTO devices (imei, driver_name, vehicle_name, status) VALUES (?, 'Walter Kibande', 'Rally Car', 'active')");
        $stmt->execute([$imei]);
        $deviceId = $pdo->lastInsertId();
        echo "New device created: ID=$deviceId\n";
    } else {
        $deviceId = $device['id'];
        echo "Existing device: ID=$deviceId\n";
    }
    
    // Read AVL data
    $header = socket_read($client, 8);
    if (strlen($header) != 8) {
        socket_close($client);
        continue;
    }
    
    $dataLen = unpack('N', substr($header, 4, 4))[1];
    $avlData = socket_read($client, $dataLen + 4);
    
    if (strlen($avlData) >= $dataLen) {
        $avlPayload = substr($avlData, 0, $dataLen);
        
        // Quick parse for coordinates
        $offset = 1; // Skip codec ID
        $recordCount = ord($avlPayload[$offset]);
        $offset++;
        
        for ($i = 0; $i < $recordCount; $i++) {
            $offset += 8; // Skip timestamp
            $offset++; // Skip priority
            
            $rawLng = unpack('N', substr($avlPayload, $offset, 4))[1];
            if ($rawLng >= 0x80000000) $rawLng -= 0x100000000;
            $offset += 4;
            
            $rawLat = unpack('N', substr($avlPayload, $offset, 4))[1];
            if ($rawLat >= 0x80000000) $rawLat -= 0x100000000;
            $offset += 4;
            
            $offset += 2; // Altitude
            $offset += 2; // Angle
            $offset++; // Satellites
            
            $speed = unpack('n', substr($avlPayload, $offset, 2))[1];
            $offset += 2;
            
            $lat = $rawLat / 10000000.0;
            $lng = $rawLng / 10000000.0;
            
            echo "GPS: $lat, $lng, {$speed}km/h\n";
            
            // Save to database
            $stmt = $pdo->prepare("INSERT INTO gps_data (device_id, latitude, longitude, speed, created_at) VALUES (?, ?, ?, ?, NOW())");
            $stmt->execute([$deviceId, $lat, $lng, $speed]);
        }
    }
    
    socket_write($client, pack('N', $recordCount));
    socket_close($client);
    echo "Data saved\n";
}
?>