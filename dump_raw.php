<?php
require_once __DIR__ . '/rh_guard.php'; rh_cli_only();   // tracker daemon / debug tool: never served on the web
$socket = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
socket_set_option($socket, SOL_SOCKET, SO_REUSEADDR, 1);
socket_bind($socket, '0.0.0.0', 5000);
socket_listen($socket, 1);

echo "Raw data dumper running on port 5000\n";

while (true) {
    $client = socket_accept($socket);
    $data = '';
    while ($chunk = socket_read($client, 1024)) {
        $data .= $chunk;
    }
    
    echo "\n=== Received " . strlen($data) . " bytes ===\n";
    echo "HEX: " . bin2hex($data) . "\n";
    echo "ASCII: " . $data . "\n";
    
    socket_close($client);
}
?>
