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
if (!is_array($data)) $data = $_POST;   // form posts too
// Button name: type / alert_type / alert; "quit" is the OK button
$data['type'] = strtolower(trim((string)($data['type'] ?? $data['alert_type'] ?? $data['alert'] ?? '')));
if ($data['type'] === 'quit') $data['type'] = 'ok';
if (!isset($data['lat']) && isset($data['latitude']))  $data['lat'] = $data['latitude'];
if (!isset($data['lng']) && isset($data['longitude'])) $data['lng'] = $data['longitude'];
if (!isset($data['lng']) && isset($data['lon']))       $data['lng'] = $data['lon'];

// Which car: device_id, or the car number (car_number / car), or the signed-in driver's car.
// A device_id of a record that is switched off (e.g. replaced when the entry list was loaded)
// is moved to the car's active record, so an app holding an old id still reaches Race Control.
$carNo = strtoupper(trim((string)($data['car_number'] ?? $data['car'] ?? ($_SESSION['driver_car'] ?? ''))));
$devId = intval($data['device_id'] ?? 0);
try {
    if ($devId) {
        $q = $pdo->prepare("SELECT car_number, status FROM devices WHERE id = ?"); $q->execute([$devId]); $d0 = $q->fetch(PDO::FETCH_ASSOC);
        if (!$d0) $devId = 0;
        elseif ($d0['status'] !== 'active' && $d0['car_number'] !== '') { $carNo = $carNo ?: (string)$d0['car_number']; $devId = 0; }
    }
    if (!$devId && $carNo !== '') {
        $q = $pdo->prepare("SELECT id FROM devices WHERE car_number = ? ORDER BY status = 'active' DESC, imei LIKE 'NOTRACKER-%' ASC, id DESC LIMIT 1");
        $q->execute([$carNo]); $devId = (int)$q->fetchColumn();
        if (!$devId && ctype_digit($carNo)) {   // 3 / 03
            $q = $pdo->prepare("SELECT id FROM devices WHERE car_number REGEXP '^[0-9]+$' AND CAST(car_number AS UNSIGNED) = ? ORDER BY status = 'active' DESC, id DESC LIMIT 1");
            $q->execute([(int)$carNo]); $devId = (int)$q->fetchColumn();
        }
    }
} catch (Throwable $e) {}
$data['device_id'] = $devId;

if (empty($data['type']) || empty($data['device_id'])) {
    error_log('[driver_alert] refused: ' . (empty($data['type']) ? 'no button type' : 'car not found') . ' — ' . substr((string)$raw ?: json_encode($_POST), 0, 300));
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => empty($data['type']) ? 'Missing button type' : 'Car not found — send device_id or car_number']);
    exit;
}

// Only the crew may raise an SOS (FIA 2.1.1): an unknown type is rejected,
// never turned into an SOS.
if (!in_array($data['type'], ['sos','overtake','danger','ok'], true)) {
    error_log('[driver_alert] refused: unknown button ' . substr($data['type'], 0, 40));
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