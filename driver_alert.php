<?php
require_once __DIR__ . '/rh_guard.php'; rh_require_app();   // app token or signed in (see config/secrets.example.php)
/**
 * driver_alert.php — Rally Hub
 * Receives alert POSTs from driver_panel.php and writes them to the alerts table.
 * Called by the driver's phone browser, not by the GPS tracker.
 */
require_once 'config/database.php';
header('Content-Type: application/json');

// -- Last known tracker position ---------------------------------------------
if (isset($_GET['action']) && $_GET['action'] === 'lastpos' && isset($_GET['device_id'])) {
    $deviceId = intval($_GET['device_id']);
    try {
        $stmt = $pdo->prepare("
            SELECT latitude, longitude, speed, created_at,
                   TIMESTAMPDIFF(MINUTE, created_at, NOW()) AS mins_old
            FROM gps_data WHERE device_id = ? ORDER BY created_at DESC LIMIT 1
        ");
        $stmt->execute([$deviceId]);
        $pos = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($pos && $pos['latitude'] && $pos['longitude']) {
            echo json_encode(['success'=>true,'lat'=>floatval($pos['latitude']),'lng'=>floatval($pos['longitude']),'speed'=>floatval($pos['speed']),'mins_old'=>intval($pos['mins_old']),'source'=>'tracker']);
        } else {
            echo json_encode(['success'=>false,'error'=>'No GPS data']);
        }
    } catch (Throwable $e) { echo json_encode(['success'=>false,'error'=>$e->getMessage()]); }
    exit;
}

$raw  = file_get_contents('php://input');
$data = json_decode($raw, true);

if (!$data || empty($data['type']) || empty($data['device_id'])) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Missing type or device_id']);
    exit;
}

// Only the crew may raise an SOS (FIA 2.1.1): an unknown type is rejected,
// never turned into an SOS.
if (!in_array($data['type'], ['sos','overtake','danger','ok'], true)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Unknown alert type']);
    exit;
}
$type     = $data['type'];
$deviceId = intval($data['device_id']);
$lat      = isset($data['lat'])  ? floatval($data['lat'])  : null;
$lng      = isset($data['lng'])  ? floatval($data['lng'])  : null;

// Rate-limit: max 1 of each type per device per 30 seconds
$recent = $pdo->prepare("
    SELECT id FROM alerts
    WHERE device_id = ? AND alert_type = ?
      AND created_at >= (NOW() - INTERVAL 30 SECOND)
    LIMIT 1
");
$recent->execute([$deviceId, $type]);
if ($recent->fetch()) {
    echo json_encode(['success' => true, 'note' => 'Rate limited — already sent recently']);
    exit;
}

// Fetch driver name for the alert message
try {
    $dev = $pdo->prepare("SELECT driver_name, vehicle_name, car_number FROM devices WHERE id=?");
    $dev->execute([$deviceId]);
    $dev = $dev->fetch(PDO::FETCH_ASSOC);
    $who = $dev['driver_name'] ?: ($dev['vehicle_name'] ?: "Device $deviceId");
    $car = $dev['car_number'] ? " (Car #".$dev['car_number'].")" : '';
} catch (Throwable $e) {
    $who = "Device $deviceId"; $car = '';
}

if ($type === 'sos') {
    $msg = "🆘 SOS from $who$car — driver panel button pressed";
} elseif ($type === 'danger') {
    $msg = "⚠️ DANGER reported by $who$car — hazard ahead";
} elseif ($type === 'ok') {
    $msg = "✅ OK / ALL CLEAR from $who$car";
} else {
    $msg = "⏩ OVERTAKE REQUEST — $who$car";
}

// Ensure 'overtake' is in the enum (self-healing, same pattern as SOS)
try {
    $col = $pdo->query("SHOW COLUMNS FROM alerts LIKE 'alert_type'")->fetch(PDO::FETCH_ASSOC);
    if ($col && (stripos($col['Type'], 'overtake') === false || stripos($col['Type'], 'danger') === false)) {
        if (preg_match('/^enum\((.*)\)$/i', $col['Type'], $m)) {
            $pdo->exec("ALTER TABLE alerts MODIFY COLUMN alert_type ENUM({$m[1]},'overtake','danger','ok') NOT NULL");
        }
    }
} catch (Throwable $e) { /* continue anyway */ }

try {
    $pdo->prepare("
        INSERT INTO alerts (device_id, alert_type, alert_value, latitude, longitude, speed, is_acknowledged, created_at)
        VALUES (?, ?, ?, ?, ?, 0, 0, NOW())
    ")->execute([$deviceId, $type, $msg, $lat, $lng]);

    echo json_encode(['success' => true, 'type' => $type, 'message' => $msg]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}