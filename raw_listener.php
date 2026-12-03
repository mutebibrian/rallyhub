<?php
require_once __DIR__ . '/rh_guard.php'; rh_cli_only();   // tracker daemon / debug tool: never served on the web
$socket = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
socket_set_option($socket, SOL_SOCKET, SO_REUSEADDR, 1);
socket_bind($socket, '0.0.0.0', 5000);
socket_listen($socket, 5);

echo "Raw listener on port 5000\n";

while (true) {
    $client = socket_accept($socket);
    socket_getpeername($client, $addr, $port);
    echo "\n=== Connection from $addr:$port ===\n";
    
    $data = '';
    while ($chunk = socket_read($client, 1024)) {
        $data .= $chunk;
    }
    
    echo "Received " . strlen($data) . " bytes\n";
    echo "HEX: " . bin2hex($data) . "\n";
    
    if (strlen($data) >= 2) {
        $imeiLen = unpack('n', substr($data, 0, 2))[1];
        echo "IMEI length: $imeiLen\n";
        
        if ($imeiLen > 0 && $imeiLen < 50) {
            $imei = substr($data, 2, $imeiLen);
            echo "IMEI: $imei\n";
            socket_write($client, "\x01");
            echo "Sent acceptance\n";
        }
    }
    
    socket_close($client);
}
?>