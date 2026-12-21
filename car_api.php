<?php
/**
 * car_api.php — what a car (driver panel or mobile app) receives from Race Control.
 *
 * Authentication: header  X-App-Token: <app_token from config/secrets.php>
 *                 (or a signed-in session, e.g. the web driver panel).
 * Identify the car with  device_id=<tracker id>  or  car=<car number>.
 *
 *   GET  car_api.php?action=poll&device_id=7
 *        → {"ok":true,"red_flags":[{red_flag_id,stage,stage_name,distance_km,issued_at}],
 *           "messages":[{message_id,message,sent_at}]}
 *        Call every few seconds. Active red flags are returned on EVERY poll until the
 *        crew acknowledges them (FIA 2.4.3: keep sending until delivery is confirmed);
 *        the first poll that returns a flag records it as "received".
 *        Messages are returned until answered (FIA 2.4.5).
 *
 *   POST car_api.php  action=ack_flag  device_id=7  red_flag_id=12
 *        → crew acknowledges the red flag ("acknowledged" on the Race Control panel)
 *
 *   POST car_api.php  action=reply  device_id=7  message_id=5  response=yes|no
 *
 *   Car-to-car (rh_car2car.php): the poll also returns "car_warnings" — a car stopped / SOS /
 *   danger up to 500 m AHEAD on the stage, or a car up to 500 m BEHIND asking to overtake.
 *   Send the phone position with the poll (&lat=..&lng=..) so cars without a tracker count too.
 *   POST car_api.php  action=ack_warning  device_id=7  warning_id=3   → crew saw it
 *        → crew answers a Race Control message
 */
require_once __DIR__ . '/rh_guard.php';
rh_require_app();
require_once __DIR__ . '/rh_db.php';
require_once __DIR__ . '/race_control_schema.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');

$pdo = rh_new_pdo([PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
rc_ensure_red_flags($pdo);

function out(array $d, int $code = 200): void { http_response_code($code); echo json_encode($d); exit; }

// ── Which car ──
$deviceId = (int)($_REQUEST['device_id'] ?? 0);
if (!$deviceId && ($car = trim((string)($_REQUEST['car'] ?? ''))) !== '') {
    $st = $pdo->prepare("SELECT id FROM devices WHERE car_number = ? ORDER BY status = 'active' DESC, id DESC LIMIT 1");
    $st->execute([$car]);
    $deviceId = (int)$st->fetchColumn();
}
if (!$deviceId) out(['ok' => false, 'error' => 'device_id or car required'], 400);
// A signed-in driver may only act for their own car
if (!empty($_SESSION['driver_device']) && (int)$_SESSION['driver_device'] !== $deviceId) out(['ok' => false, 'error' => 'Not your car'], 403);

$action = $_REQUEST['action'] ?? 'poll';

if ($action === 'poll') {
    // Red flags: active and not yet acknowledged by this car (a missing table must not stop the rest)
    $flags = [];
    try {
        // Red flags: active and not yet acknowledged by this car
        $st = $pdo->prepare("
            SELECT rf.id AS red_flag_id, rf.stage_name, s.section_code AS stage, rf.distance_km,
                   COALESCE(rf.issued_at, rf.incident_time) AS issued_at, rfa.received_at
            FROM red_flag_acks rfa
            JOIN red_flags rf ON rf.id = rfa.red_flag_id
            LEFT JOIN rally_sections s ON s.id = rf.section_id
            WHERE rfa.device_id = ? AND rf.status = 'active' AND rfa.acknowledged_at IS NULL
            ORDER BY rf.id");
        $st->execute([$deviceId]);
        $flags = $st->fetchAll();
        $new = array_column(array_filter($flags, fn($f) => empty($f['received_at'])), 'red_flag_id');
        if ($new) {
            $in = implode(',', array_map('intval', $new));
            $pdo->exec("UPDATE red_flag_acks SET received_at = NOW(), ack_type = 'received'
                        WHERE device_id = $deviceId AND red_flag_id IN ($in) AND received_at IS NULL");
        }
        foreach ($flags as &$f) { unset($f['received_at']); $f['distance_km'] = $f['distance_km'] === null ? null : (float)$f['distance_km']; }
        unset($f);
    } catch (PDOException $e) { error_log('car_api red flags: ' . $e->getMessage()); }

    // Messages from Race Control not answered yet (last 2 hours)
    $messages = [];
    try {
        $st = $pdo->prepare("SELECT id AS message_id, message, sent_at, delivered_at FROM fia_messages
                             WHERE device_id = ? AND direction = 'rc_to_car' AND response IS NULL
                               AND sent_at >= NOW() - INTERVAL 2 HOUR ORDER BY id");
        $st->execute([$deviceId]);
        $messages = $st->fetchAll();
        $undelivered = array_column(array_filter($messages, fn($m) => empty($m['delivered_at'])), 'message_id');
        if ($undelivered) $pdo->exec("UPDATE fia_messages SET delivered_at = NOW() WHERE id IN (" . implode(',', array_map('intval', $undelivered)) . ")");
        foreach ($messages as &$m) unset($m['delivered_at']);
        unset($m);
    } catch (PDOException $e) {}

    $warnings = [];
    try {
        require_once __DIR__ . '/rh_car2car.php';
        $la = isset($_GET['lat']) ? (float)$_GET['lat'] : null; $lo = isset($_GET['lng']) ? (float)$_GET['lng'] : null;
        $warnings = c2c_check($pdo, $deviceId, $la, $lo);
    } catch (Throwable $e) { error_log('car2car: ' . $e->getMessage()); }

    out(['ok' => true, 'device_id' => $deviceId, 'red_flags' => $flags, 'messages' => $messages, 'car_warnings' => $warnings, 'server_time' => date('c')]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(['ok' => false, 'error' => 'Use POST'], 405);

if ($action === 'ack_flag') {
    $fid = (int)($_POST['red_flag_id'] ?? 0);
    $st = $pdo->prepare("UPDATE red_flag_acks SET acknowledged_at = COALESCE(acknowledged_at, NOW()),
                                received_at = COALESCE(received_at, NOW()), ack_type = 'confirmed'
                         WHERE red_flag_id = ? AND device_id = ?");
    $st->execute([$fid, $deviceId]);
    out(['ok' => true, 'red_flag_id' => $fid, 'updated' => $st->rowCount()]);
}

if ($action === 'reply') {
    $mid  = (int)($_POST['message_id'] ?? 0);
    $resp = strtolower(trim((string)($_POST['response'] ?? '')));
    if (!in_array($resp, ['yes', 'no'], true)) out(['ok' => false, 'error' => 'response must be yes or no'], 400);
    $st = $pdo->prepare("UPDATE fia_messages SET response = ?, responded_at = NOW(), delivered_at = COALESCE(delivered_at, NOW())
                         WHERE id = ? AND device_id = ? AND response IS NULL");
    $st->execute([$resp, $mid, $deviceId]);
    out(['ok' => true, 'message_id' => $mid, 'response' => $resp]);
}

if ($action === 'ack_warning') {
    require_once __DIR__ . '/rh_car2car.php';
    c2c_ack($pdo, $deviceId, (int)($_POST['warning_id'] ?? 0));
    out(['ok' => true]);
}

out(['ok' => false, 'error' => 'Unknown action'], 400);
