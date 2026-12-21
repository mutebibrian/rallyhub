<?php
/**
 * One place that records a crew alert for the Race Control dashboard (alerts table).
 * Used by driver_alert.php (web COM panel, apps) and rally_hub_live.php (iOS/Android
 * RallyHubLive app, which sends its buttons through api=send_comm).
 *
 *   rh_driver_alert($pdo, $deviceId, 'sos'|'danger'|'overtake'|'ok'|'message', $lat, $lng, $text)
 *   → ['success'=>true, 'type'=>..., 'message'=>...]  or  ['success'=>true,'note'=>'Rate limited…']
 *
 *   rh_alert_type_from(...)  reads the button from a type field or from the message text
 *                            ("SOS", "DANGER", "OVERTAKE", "OK"/"QUIT"/"ALL CLEAR").
 */

function rh_alert_type_from(string $type, string $text = ''): ?string {
    $t = strtolower(trim($type));
    if ($t === 'quit') $t = 'ok';
    if (in_array($t, ['sos', 'danger', 'overtake', 'ok'], true)) return $t;
    $m = strtoupper($text);
    if ($m === '') return null;
    if (preg_match('/\bSOS\b|EMERGENCY|🆘/u', $m)) return 'sos';
    if (preg_match('/\bDANGER\b|HAZARD|⚠/u', $m)) return 'danger';
    if (preg_match('/\bOVERTAKE\b|\bPASS(ING)?\b|⏩/u', $m)) return 'overtake';
    if (preg_match('/^\W*(OK|QUIT|ALL CLEAR)\b|✅/u', $m)) return 'ok';
    return null;
}

function rh_driver_alert(PDO $pdo, int $deviceId, string $type, ?float $lat = null, ?float $lng = null, string $text = ''): array {
    if (!in_array($type, ['sos', 'danger', 'overtake', 'ok', 'message'], true)) return ['success' => false, 'error' => 'Unknown alert type'];

    // max 1 of each type per car per 30 s (a double tap is not two emergencies)
    $recent = $pdo->prepare("SELECT id FROM alerts WHERE device_id = ? AND alert_type = ? AND created_at >= (NOW() - INTERVAL 30 SECOND) LIMIT 1");
    $recent->execute([$deviceId, $type]);
    if ($recent->fetch()) return ['success' => true, 'note' => 'Rate limited — already sent recently'];

    try {
        $d = $pdo->prepare("SELECT driver_name, vehicle_name, car_number FROM devices WHERE id = ?");
        $d->execute([$deviceId]);
        $d = $d->fetch(PDO::FETCH_ASSOC) ?: [];
        $who = ($d['driver_name'] ?? '') ?: (($d['vehicle_name'] ?? '') ?: "Device $deviceId");
        $car = !empty($d['car_number']) ? " (Car #" . $d['car_number'] . ")" : '';
    } catch (Throwable $e) { $who = "Device $deviceId"; $car = ''; }

    $text = trim(mb_substr($text, 0, 300));
    $msg = [
        'sos'      => "🆘 SOS from $who$car — driver panel button pressed",
        'danger'   => "⚠️ DANGER reported by $who$car — hazard ahead",
        'ok'       => "✅ OK / ALL CLEAR from $who$car",
        'overtake' => "⏩ OVERTAKE REQUEST — $who$car",
        'message'  => "💬 Message from $who$car: $text",
    ][$type];

    // position: from the phone, else the car's last tracker position
    if ((!$lat || !$lng) && $deviceId) {
        try {
            $p = $pdo->prepare("SELECT latitude, longitude FROM gps_data WHERE device_id = ? ORDER BY id DESC LIMIT 1");
            $p->execute([$deviceId]);
            if ($r = $p->fetch(PDO::FETCH_ASSOC)) { $lat = (float)$r['latitude'] ?: null; $lng = (float)$r['longitude'] ?: null; }
        } catch (Throwable $e) {}
    }

    // the alert_type column may be an ENUM without the newer buttons: add only what is missing
    try {
        $col = $pdo->query("SHOW COLUMNS FROM alerts LIKE 'alert_type'")->fetch(PDO::FETCH_ASSOC);
        if ($col && preg_match('/^enum\((.*)\)$/i', $col['Type'], $m)) {
            $have = array_map(fn($v) => trim($v, "'"), str_getcsv($m[1], ',', "'"));
            $add = array_diff(['overtake', 'danger', 'ok', 'message'], $have);
            if ($add) $pdo->exec("ALTER TABLE alerts MODIFY COLUMN alert_type ENUM(" . $m[1] . ",'" . implode("','", $add) . "') NOT NULL");
        }
    } catch (Throwable $e) {}

    $pdo->prepare("INSERT INTO alerts (device_id, alert_type, alert_value, latitude, longitude, speed, is_acknowledged, created_at) VALUES (?, ?, ?, ?, ?, 0, 0, NOW())")
        ->execute([$deviceId, $type, $msg, $lat, $lng]);
    return ['success' => true, 'type' => $type, 'message' => $msg];
}
