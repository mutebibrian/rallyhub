<?php
require_once __DIR__ . '/rh_guard.php'; rh_cli_only();   // tracker daemon / debug tool: never served on the web
require_once 'config/database.php';

$server = stream_socket_server("tcp://0.0.0.0:5000", $errno, $errstr);
if (!$server) die("Error: $errstr\n");

echo "GPS Server running on port 5000\n";

while ($client = stream_socket_accept($server)) {
    $data = fread($client, 1024);
    if ($data) {
        $imeiLen = unpack('n', substr($data, 0, 2))[1];
        $imei = substr($data, 2, $imeiLen);
        $imei = preg_replace('/[^0-9]/', '', $imei);
        
        $stmt = $pdo->prepare("SELECT id FROM devices WHERE imei = ?");
        $stmt->execute([$imei]);
        $device = $stmt->fetch();
        
        if ($device) {
            $deviceId = $device['id'];
        } else {
            $stmt = $pdo->prepare("INSERT INTO devices (imei, driver_name, status) VALUES (?, 'Walter Kibande', 'active')");
            $stmt->execute([$imei]);
            $deviceId = $pdo->lastInsertId();
        }
        
        fwrite($client, "\x01");
        
        $header = fread($client, 8);
        if (strlen($header) == 8) {
            $dataLen = unpack('N', substr($header, 4, 4))[1];
            $avlData = fread($client, $dataLen + 4);
            
            if (strlen($avlData) > 20) {
                $offset = 1;
                $numRecords = ord($avlData[$offset]);
                $offset++;
                
                for ($i = 0; $i < $numRecords; $i++) {
                    $offset += 8;
                    $offset++;
                    
                    $rawLng = unpack('N', substr($avlData, $offset, 4))[1];
                    if ($rawLng >= 0x80000000) $rawLng -= 0x100000000;
                    $offset += 4;
                    
                    $rawLat = unpack('N', substr($avlData, $offset, 4))[1];
                    if ($rawLat >= 0x80000000) $rawLat -= 0x100000000;
                    $offset += 4;
                    
                    $offset += 2;
                    $offset += 2;
                    $offset++;
                    
                    $speed = unpack('n', substr($avlData, $offset, 2))[1];
                    $offset += 2;
                    
                    $lat = $rawLat / 10000000.0;
                    $lng = $rawLng / 10000000.0;
                    
                    $stmt = $pdo->prepare("INSERT INTO gps_data (device_id, latitude, longitude, speed, created_at) VALUES (?, ?, ?, ?, NOW())");
                    $stmt->execute([$deviceId, $lat, $lng, $speed]);
                    echo "GPS: $lat, $lng, {$speed}km/h\n";
                }
            }
        }
        fwrite($client, pack('N', 1));
        fclose($client);
    }
}
