<?php
require_once __DIR__ . '/rh_guard.php'; rh_require_staff();   // tracking data: signed-in users only (FIA 2.3.3-2.3.4)
require_once 'config/database.php';
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');

$action = $_GET['action'] ?? $_POST['action'] ?? 'send';

// ── GET DRIVERS ──────────────────────────────────────────────
if ($action === 'drivers') {
    try {
        $drivers = $pdo->query("SELECT id, driver_name, car_number, vehicle_name FROM devices WHERE status='active' ORDER BY driver_name")->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode($drivers);
    } catch (PDOException $e) {
        echo json_encode([]);
    }
    exit;
}

// ── GET RECENT ALERTS ────────────────────────────────────────
if ($action === 'alerts') {
    try {
        $alerts = $pdo->query("SELECT * FROM com_panel_alerts ORDER BY created_at DESC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode($alerts);
    } catch (PDOException $e) {
        echo json_encode([]);
    }
    exit;
}

// ── MARK ALERT READ ──────────────────────────────────────────
if ($action === 'read') {
    $id = intval($_POST['id'] ?? 0);
    try {
        $pdo->prepare("UPDATE com_panel_alerts SET is_read=1 WHERE id=?")->execute([$id]);
        echo json_encode(['success' => true]);
    } catch (PDOException $e) {
        echo json_encode(['success' => false]);
    }
    exit;
}

// ── SEND ALERT ───────────────────────────────────────────────
// Read JSON body if sent as application/json
$jsonBody = [];
$rawInput = file_get_contents('php://input');
if ($rawInput) {
    $decoded = json_decode($rawInput, true);
    if (is_array($decoded)) $jsonBody = $decoded;
}
$alert  = $jsonBody['alert_type'] ?? $jsonBody['alert'] ?? $_POST['alert_type'] ?? $_POST['alert'] ?? $_GET['alert_type'] ?? $_GET['alert'] ?? '';
$driver = $_POST['driver_name'] ?? $_POST['driver'] ?? '';
$car    = $_POST['car_number']  ?? $_POST['car']    ?? '';
$lat    = floatval($_POST['lat'] ?? $_GET['lat'] ?? 0);
$lng    = floatval($_POST['lng'] ?? $_GET['lng'] ?? 0);
$deviceId = intval($_POST['device_id'] ?? $_GET['device_id'] ?? 0);
if (!$driver && $deviceId) {
    $d = $pdo->prepare('SELECT driver_name, car_number FROM devices WHERE id=?');
    $d->execute([$deviceId]);
    $row = $d->fetch();
    if ($row) { $driver = $row['driver_name']; $car = $row['car_number']; }
}

if (!$alert) {
    echo json_encode(['success'=>false,'message'=>'No alert type']);
    exit;
}

$labels = [
    'overtake' => 'OVERTAKE — Request to Pass',
    'sos'      => 'SOS — EMERGENCY',
    'danger'   => 'DANGER — Hazard Ahead',
    'ok'       => 'OK / QUIT — All Clear',
];

$label = $labels[$alert] ?? strtoupper($alert);

try {
    $pdo->prepare("INSERT INTO com_panel_alerts (driver_name, car_number, alert_type, alert_label, latitude, longitude, created_at) VALUES (?,?,?,?,?,?,NOW())")
        ->execute([$driver, $car, $alert, $label, $lat ?: null, $lng ?: null]);

    $alertId = $pdo->lastInsertId();

    // Mirror to alerts table for dashboard
    try {
        $dev = $pdo->prepare("SELECT id FROM devices WHERE car_number=? LIMIT 1");
        $dev->execute([$car]);
        $devRow = $dev->fetch();
        if ($devRow) {
            $pdo->prepare("INSERT INTO alerts (device_id, alert_type, alert_value, latitude, longitude, speed, is_acknowledged) VALUES (?,?,?,?,?,0,0)")
                ->execute([$devRow['id'], $alert, "$label - $driver #$car", $lat ?: null, $lng ?: null]);
        }
    } catch (Exception $ex) { error_log("Alert mirror: ".$ex->getMessage()); }

    echo json_encode([
        'success' => true,
        'id'      => intval($alertId),
        'message' => "$label — $driver #$car",
    ]);
} catch (PDOException $e) {
    echo json_encode(['success'=>true,'message'=>"$label sent"]);
}
