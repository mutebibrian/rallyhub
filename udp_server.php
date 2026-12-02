<?php
require_once __DIR__ . '/rh_guard.php'; rh_cli_only();   // tracker daemon / debug tool: never served on the web
/**
 * Teltonika FMB920 UDP Server
 * Handles UDP protocol for FMB920 trackers
 */

set_time_limit(0);
error_reporting(E_ALL);
ini_set('display_errors', 1);

require_once __DIR__ . '/config/database.php';

$port = 5000;

// Create UDP socket
$socket = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
socket_set_option($socket, SOL_SOCKET, SO_REUSEADDR, 1);
socket_bind($socket, '0.0.0.0', $port);

echo "UDP Teltonika Server running on port $port\n";
echo "Waiting for UDP data from tracker...\n";

function logMsg($msg) {
    echo "[" . date('Y-m-d H:i:s') . "] $msg\n";
}

// UDP packet structure for Teltonika:
// First 2 bytes: IMEI length
// Next N bytes: IMEI
// Remaining bytes: AVL data
function parseUDPData($data, $from, $port, $pdo) {
    if (strlen($data) < 4) {
        logMsg("Data too short: " . strlen($data) . " bytes");
        return false;
    }
    
    // Get IMEI length (first 2 bytes)
    $imeiLen = unpack('n', substr($data, 0, 2))[1];
    logMsg("IMEI length: $imeiLen");
    
    if ($imeiLen < 10 || $imeiLen > 20) {
        logMsg("Invalid IMEI length: $imeiLen");
        return false;
    }
    
    // Extract IMEI
    $imei = substr($data, 2, $imeiLen);
    $imei = preg_replace('/[^0-9]/', '', $imei);
    logMsg("IMEI: $imei");
    
    // Get/Set device
    $stmt = $pdo->prepare("SELECT id FROM devices WHERE imei = ?");
    $stmt->execute([$imei]);
    $device = $stmt->fetch();
    
    if ($device) {
        $deviceId = $device['id'];
        $pdo->prepare("UPDATE devices SET last_connection = NOW() WHERE id = ?")->execute([$deviceId]);
        logMsg("Existing device: ID=$deviceId");
    } else {
        $stmt = $pdo->prepare("INSERT INTO devices (imei, driver_name, vehicle_name, status, last_connection) VALUES (?, 'Walter Kibande', 'Rally Car', 'active', NOW())");
        $stmt->execute([$imei]);
        $deviceId = $pdo->lastInsertId();
        logMsg("New device created: ID=$deviceId");
    }
    
    // Extract AVL data (after IMEI)
    $avlData = substr($data, 2 + $imeiLen);
    logMsg("AVL data length: " . strlen($avlData) . " bytes");
    
    // Send acknowledgment back to tracker
    socket_sendto($GLOBALS['socket'], "\x01", 1, 0, $from, $port);
    logMsg("Sent UDP acknowledgment");
    
    // Try to parse GPS data from AVL
    if (strlen($avlData) > 10) {
        // Look for coordinates in the binary data
        // This is a simplified parser - full parser would need proper AVL decoding
        
        // Find latitude/longitude patterns (usually around offset 8-20)
        for ($i = 0; $i < strlen($avlData) - 8; $i++) {
            $possibleLat = unpack('N', substr($avlData, $i, 4))[1];
            if ($possibleLat > 1000000 && $possibleLat < 100000000) {
                $lat = $possibleLat / 10000000;
                $lng = unpack('N', substr($avlData, $i + 4, 4))[1] / 10000000;
                if ($lng > 0 && $lng < 180) {
                    logMsg("Found possible GPS: Lat=$lat, Lng=$lng");
                    
                    // Save to database
                    $stmt = $pdo->prepare("INSERT INTO gps_data (device_id, latitude, longitude, speed, created_at) VALUES (?, ?, ?, 0, NOW())");
                    $stmt->execute([$deviceId, $lat, $lng]);
                    logMsg("✅ GPS saved to database");
                    break;
                }
            }
        }
    }
    
    return true;
}

while (true) {
    $buf = '';
    $from = '';
    $clientPort = 0;
    
    if (socket_recvfrom($socket, $buf, 2048, 0, $from, $clientPort)) {
        logMsg("=== UDP data received from $from:$clientPort ===");
        logMsg("Raw data (" . strlen($buf) . " bytes): " . bin2hex($buf));
        
        try {
            parseUDPData($buf, $from, $clientPort, $pdo);
        } catch (Exception $e) {
            logMsg("Error: " . $e->getMessage());
        }
    }
    
    usleep(10000);
}
?>
