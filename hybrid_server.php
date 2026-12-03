<?php
require_once __DIR__ . '/rh_guard.php'; rh_cli_only();   // tracker daemon / debug tool: never served on the web
/**
 * Hybrid TCP/UDP Teltonika Server
 */

set_time_limit(0);
error_reporting(E_ALL);
ini_set('display_errors', 1);

require_once __DIR__ . '/config/database.php';

$tcpPort = 5000;
$udpPort = 5000;

// TCP Server
$tcpSocket = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
socket_set_option($tcpSocket, SOL_SOCKET, SO_REUSEADDR, 1);
socket_bind($tcpSocket, '0.0.0.0', $tcpPort);
socket_listen($tcpSocket, 10);

// UDP Server
$udpSocket = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
socket_bind($udpSocket, '0.0.0.0', $udpPort);
socket_set_nonblock($udpSocket);

echo "Hybrid Server running on TCP/UDP port 5000\n";

function logMsg($msg) {
    echo "[" . date('Y-m-d H:i:s') . "] $msg\n";
}

function parseAndSaveGPS($data, $addr, $pdo) {
    // Try to find IMEI in the data
    // Teltonika UDP packets: first 2 bytes are IMEI length, then IMEI
    
    if (strlen($data) < 2) return;
    
    $imeiLen = unpack('n', substr($data, 0, 2))[1];
    if ($imeiLen > 0 && $imeiLen < 20 && strlen($data) >= 2 + $imeiLen) {
        $imei = substr($data, 2, $imeiLen);
        $imei = preg_replace('/[^0-9]/', '', $imei);
        
        logMsg("Found IMEI: $imei from $addr");
        
        // Get or create device
        $stmt = $pdo->prepare("SELECT id FROM devices WHERE imei = ?");
        $stmt->execute([$imei]);
        $device = $stmt->fetch();
        
        if ($device) {
            $deviceId = $device['id'];
        } else {
            $stmt = $pdo->prepare("INSERT INTO devices (imei, driver_name, vehicle_name, status) VALUES (?, 'Walter Kibande', 'Rally Car', 'active')");
            $stmt->execute([$imei]);
            $deviceId = $pdo->lastInsertId();
            logMsg("New device created: ID=$deviceId");
        }
        
        // Look for GPS data in the remainder
        $gpsData = substr($data, 2 + $imeiLen);
        if (strlen($gpsData) > 0) {
            // Try to parse coordinates
            if (preg_match('/([0-9]{8,10})/', $gpsData, $matches)) {
                // This is simplified - full parsing would be more complex
                logMsg("Received GPS data (" . strlen($gpsData) . " bytes)");
            }
        }
    } else {
        // Maybe it's raw AVL data without IMEI header
        logMsg("Received " . strlen($data) . " bytes of raw data");
    }
}

// Main loop
while (true) {
    // Check TCP
    $tcpClient = @socket_accept($tcpSocket);
    if ($tcpClient) {
        $data = @socket_read($tcpClient, 1024);
        if ($data) {
            socket_getpeername($tcpClient, $ip, $port);
            logMsg("TCP Data from $ip:$port: " . bin2hex($data));
            parseAndSaveGPS($data, "$ip:$port", $pdo);
            @socket_write($tcpClient, "\x01");
        }
        @socket_close($tcpClient);
    }
    
    // Check UDP
    $buf = '';
    $from = '';
    $udpPort = 0;
    if (@socket_recvfrom($udpSocket, $buf, 2048, 0, $from, $udpPort)) {
        logMsg("UDP Data from $from:$udpPort: " . bin2hex($buf));
        parseAndSaveGPS($buf, "$from:$udpPort", $pdo);
        
        // Send UDP response
        @socket_sendto($udpSocket, "\x01", 1, 0, $from, $udpPort);
    }
    
    usleep(10000);
}
?>
