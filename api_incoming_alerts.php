<?php
require_once __DIR__ . '/rh_guard.php'; rh_require_app();   // app token or signed in (see config/secrets.example.php)
require_once 'config/database.php';
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
$car = $_GET['car'] ?? '';
if (!$car) { echo json_encode([]); exit; }
try {
    $s = $pdo->prepare("SELECT * FROM com_panel_alerts WHERE target_car=? AND is_read=0 ORDER BY created_at DESC LIMIT 10");
    $s->execute([$car]);
    echo json_encode($s->fetchAll(PDO::FETCH_ASSOC));
} catch(PDOException $e) { echo json_encode([]); }
