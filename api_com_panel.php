<?php
/**
 * COMBOX / com panel buttons (SOS, Danger, Overtake, OK).
 *   send   (default) — from the iOS / Android app (app token, X-App-Token header) or a signed-in driver / staff
 *   alerts, drivers, read — the dashboard (signed-in staff only)
 * App call: POST api_com_panel.php  (JSON or form)  {alert_type, car_number | device_id, driver_name?, lat?, lng?}
 */
require_once __DIR__ . '/rh_guard.php';
require_once 'config/database.php';
header('Content-Type: application/json');

$action = $_GET['action'] ?? $_POST['action'] ?? 'send';
if ($action === 'send') rh_require_app();   // the driver apps
else rh_require_staff();                      // tracking data: signed-in users only (FIA 2.3.3-2.3.4)
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS com_panel_alerts (
        id INT AUTO_INCREMENT PRIMARY KEY, driver_name VARCHAR(100) DEFAULT '', car_number VARCHAR(10) DEFAULT '',
        alert_type VARCHAR(30) NOT NULL, alert_label VARCHAR(100) DEFAULT '', latitude DECIMAL(10,7) NULL, longitude DECIMAL(10,7) NULL,
        target_car VARCHAR(10) NULL, is_read TINYINT(1) NOT NULL DEFAULT 0, created_at DATETIME NOT NULL, INDEX idx_read (is_read, created_at))");
} catch (Throwable $e) {}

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
$in = fn(array $keys) => (function () use ($keys, $jsonBody) { foreach ($keys as $k) foreach ([$jsonBody, $_POST, $_GET] as $src) if (isset($src[$k]) && $src[$k] !== '') return $src[$k]; return ''; })();
$alert  = strtolower(trim((string)$in(['alert_type', 'alert', 'button', 'type'])));
$driver = trim((string)$in(['driver_name', 'driver']));
$car    = strtoupper(trim((string)$in(['car_number', 'car'])));
$lat    = floatval($in(['lat', 'latitude']));
$lng    = floatval($in(['lng', 'lon', 'longitude']));
$deviceId = intval($in(['device_id']));
if ($car === '' && !empty($_SESSION['driver_car'])) $car = (string)$_SESSION['driver_car'];   // signed-in driver
if (!$driver && $deviceId) {
    $d = $pdo->prepare('SELECT driver_name, car_number FROM devices WHERE id=?');
    $d->execute([$deviceId]);
    $row = $d->fetch();
    if ($row) { $driver = $row['driver_name']; $car = $row['car_number']; }
}

if ($car !== '' && $driver === '') {
    try { $d = $pdo->prepare("SELECT driver_name FROM cars WHERE car_number = ? AND status = 'active' LIMIT 1"); $d->execute([$car]); $driver = (string)$d->fetchColumn(); } catch (Throwable $e) {}
    if ($driver === '') { $d = $pdo->prepare("SELECT driver_name FROM devices WHERE car_number = ? ORDER BY status = 'active' DESC LIMIT 1"); $d->execute([$car]); $driver = (string)$d->fetchColumn(); }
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

if ($alert === 'quit') $alert = 'ok';
if (!isset($labels[$alert])) { http_response_code(400); echo json_encode(['success'=>false,'message'=>'Unknown button: use sos, danger, overtake or ok']); exit; }
if ($car === '') { http_response_code(400); echo json_encode(['success'=>false,'message'=>'Car number missing']); exit; }
$label = $labels[$alert];

try {
    $pdo->prepare("INSERT INTO com_panel_alerts (driver_name, car_number, alert_type, alert_label, latitude, longitude, created_at) VALUES (?,?,?,?,?,?,NOW())")
        ->execute([$driver, $car, $alert, $label, $lat ?: null, $lng ?: null]);

    $alertId = $pdo->lastInsertId();

    // Mirror to alerts table for dashboard
    try {
        $dev = $pdo->prepare("SELECT id FROM devices WHERE car_number=? ORDER BY status = 'active' DESC, id DESC LIMIT 1");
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
    error_log('com panel alert not saved: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success'=>false,'message'=>'Alert not saved — call Race Control']);
}
