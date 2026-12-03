<?php
/**
 * FIA Safety AJAX Endpoint
 * URL: /fia_ajax.php?action=...
 *
 * Actions (from Race Control):
 *   get_safety_status   — all vehicles current status + inactivity
 *   set_vehicle_status  — POST: device_id, status, event_id
 *   issue_red_flag      — POST: event_id, section_id, distance_km  [COC only]
 *   cancel_red_flag     — POST: red_flag_id                        [COC only]
 *   get_red_flags       — GET: event_id
 *   ack_red_flag        — POST: red_flag_id, device_id, ack_type   (from tracker device)
 *   get_slow_zones      — GET: event_id
 *   save_slow_zone      — POST: event_id, section_id, name, entry_lat/lon, exit_lat/lon, speed_limit_kph
 *   get_infractions     — GET: event_id
 *   report_slow_zone    — POST: from tracker, slow zone data
 *   send_message        — POST: device_id, message, event_id       [admin/COC]
 *   get_messages        — GET: device_id or event_id
 *   respond_message     — POST: message_id, response               (from tracker)
 *   get_stage_routes    — GET: section_id
 *   save_stage_route    — POST: section_id, route_type, waypoints JSON, start/finish coords
 *   get_coverage_report — GET: event_id
 *
 * Actions from tracker hardware (no session required, use device token):
 *   tracker_sos, tracker_ok, tracker_ack_flag, tracker_msg_response
 */

require_once __DIR__ . '/fia_auth.php';
require_once __DIR__ . '/race_control_schema.php';

header('Content-Type: application/json');

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$pdo    = fia_db();
rc_ensure_red_flags($pdo);

function json_ok($data = []) { echo json_encode(['ok' => true] + $data); exit; }
function json_err($msg)       { echo json_encode(['ok' => false, 'error' => $msg]); exit; }
function require_admin()      { if (!fia_is_admin()) json_err('Requires admin or COC role'); }
function require_coc()        { if (!fia_is_coc())   json_err('Requires COC role'); }
function require_session()    { if (!fia_logged_in()) json_err('Not authenticated'); }

// Mobile app / tracker fetches Race Control messages for its car (token, no session)
if ($action === 'get_pending_messages') {
    $device_id = (int)($_GET['device_id'] ?? 0);
    if (!rh_app_token_ok()) json_err('Invalid token');
    $stmt = $pdo->prepare("SELECT id, message FROM fia_messages WHERE device_id=? AND delivered_at IS NULL AND direction='rc_to_car'");
    $stmt->execute([$device_id]);
    $msgs = $stmt->fetchAll(PDO::FETCH_ASSOC);
    // Mark as delivered
    if ($msgs) {
        $ids = implode(',', array_column($msgs, 'id'));
        $pdo->exec("UPDATE fia_messages SET delivered_at=NOW() WHERE id IN ($ids)");
    }
    // Also send pending red flags
    $flags = $pdo->prepare("SELECT rf.id AS red_flag_id, rf.section_id, rf.distance_km
        FROM red_flags rf
        JOIN red_flag_acks rfa ON rfa.red_flag_id = rf.id
        WHERE rfa.device_id=? AND rfa.received_at IS NULL AND rf.status='active'");
    $flags->execute([$device_id]);
    $pendingFlags = $flags->fetchAll(PDO::FETCH_ASSOC);
    if ($pendingFlags) {
        $fids = implode(',', array_column($pendingFlags, 'red_flag_id'));
        $pdo->exec("UPDATE red_flag_acks SET received_at=NOW() WHERE red_flag_id IN ($fids) AND device_id=$device_id");
    }
    json_ok(['messages' => $msgs, 'red_flags' => $pendingFlags]);
}

// ─── Tracker hardware endpoint (token-based, no session) ────────────────────
$tracker_actions = ['tracker_sos','tracker_ok','tracker_ack_flag','tracker_msg_response','tracker_gps'];
require_once __DIR__ . '/rh_guard.php';
$marshal_token   = (string)rh_secret('app_token');   // from config/secrets.php

if (in_array($action, $tracker_actions)) {
    if (!rh_app_token_ok()) json_err('Invalid token');

    if ($action === 'tracker_sos' || $action === 'tracker_ok') {
        $device_id = (int)($_POST['device_id'] ?? 0);
        $sub       = $_POST['sub'] ?? ''; // fire, medical, road_blocked, road_clear
        $lat       = (float)($_POST['lat'] ?? 0);
        $lon       = (float)($_POST['lon'] ?? 0);
        $speed     = (float)($_POST['speed'] ?? 0);
        $gx        = (float)($_POST['gx'] ?? 0);
        $gy        = (float)($_POST['gy'] ?? 0);
        $gz        = (float)($_POST['gz'] ?? 0);
        $impact    = (int)($_POST['impact'] ?? 0);

        if ($action === 'tracker_sos') {
            $status = $sub === 'fire' ? 'sos_fire' : ($sub === 'medical' ? 'sos_medical' : 'sos');
        } else {
            $status = $sub === 'road_blocked' ? 'ok_road_blocked' : ($sub === 'road_clear' ? 'ok_road_clear' : 'ok');
        }

        // Insert safety event
        $stmt = $pdo->prepare("INSERT INTO vehicle_safety_status
            (device_id, status, latitude, longitude, speed_kph, g_force_x, g_force_y, g_force_z, impact_detected)
            VALUES (?,?,?,?,?,?,?,?,?)");
        $stmt->execute([$device_id, $status, $lat, $lon, $speed, $gx, $gy, $gz, $impact]);

        // Update device current status
        $pdo->prepare("UPDATE devices SET safety_status=?, safety_updated_at=NOW() WHERE id=?")
            ->execute([$status, $device_id]);

        json_ok(['status' => $status, 'device_id' => $device_id]);
    }

    if ($action === 'tracker_ack_flag') {
        $red_flag_id = (int)($_POST['red_flag_id'] ?? 0);
        $device_id   = (int)($_POST['device_id'] ?? 0);
        $ack_type    = $_POST['ack_type'] ?? 'received'; // received, showing, confirmed
        $pdo->prepare("UPDATE red_flag_acks SET acknowledged_at=NOW(), ack_type=? WHERE red_flag_id=? AND device_id=?")
            ->execute([$ack_type, $red_flag_id, $device_id]);
        json_ok();
    }

    if ($action === 'tracker_msg_response') {
        $msg_id   = (int)($_POST['message_id'] ?? 0);
        $response = $_POST['response'] ?? '';
        $pdo->prepare("UPDATE fia_messages SET response=?, responded_at=NOW() WHERE id=?")
            ->execute([$response, $msg_id]);
        json_ok();
    }

    json_err('Unknown tracker action');
}

// ─── Race Control actions (require session) ──────────────────────────────────
require_session();

// GET safety status of all devices
if ($action === 'get_safety_status') {
    // Build the query from the columns that actually exist: installs differ
    // (e.g. gps_data has `speed`/`created_at`, not `speed_kph`/`timestamp`).
    $cols = function (string $table) use ($pdo): array {
        $st = $pdo->prepare("SELECT COLUMN_NAME FROM information_schema.COLUMNS
                             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
        $st->execute([$table]);
        return $st->fetchAll(PDO::FETCH_COLUMN);
    };
    $dc = $cols('devices');
    $gc = $cols('gps_data');
    $pick = fn(array $have, array $opts) => current(array_intersect($opts, $have)) ?: null;

    $sel = ['d.id', 'd.car_number'];
    foreach (['driver_name', 'safety_status', 'safety_updated_at', 'vehicle_mode'] as $c) {
        $sel[] = in_array($c, $dc, true) ? "d.`$c`" : "NULL AS `$c`";
    }
    $name = $pick($dc, ['device_name', 'vehicle_name', 'name']);
    $sel[] = $name ? "d.`$name` AS device_name" : "NULL AS device_name";

    $join = '';
    if ($gc) {
        $ts  = $pick($gc, ['timestamp', 'created_at', 'recorded_at']);
        $spd = $pick($gc, ['speed_kph', 'speed']);
        $sel[] = $ts  ? "g.`$ts` AS last_seen" : "NULL AS last_seen";
        $sel[] = "g.latitude AS last_lat";
        $sel[] = "g.longitude AS last_lon";
        $sel[] = $spd ? "g.`$spd` AS last_speed" : "NULL AS last_speed";
        $sel[] = $ts  ? "TIMESTAMPDIFF(SECOND, g.`$ts`, NOW()) AS seconds_silent" : "NULL AS seconds_silent";
        $join = "LEFT JOIN gps_data g ON g.device_id = d.id
                 AND g.id = (SELECT MAX(g2.id) FROM gps_data g2 WHERE g2.device_id = d.id)";
    }
    $sql = "SELECT " . implode(', ', $sel) . " FROM devices d $join
            ORDER BY CAST(d.car_number AS UNSIGNED), d.car_number";
    $vehicles = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    json_ok(['vehicles' => $vehicles]);
}

// Set vehicle status manually from Race Control
if ($action === 'set_vehicle_status') {
    require_admin();
    $device_id = (int)($_POST['device_id'] ?? 0);
    $status    = $_POST['status'] ?? '';
    $allowed   = ['unknown','ok','sos','ok_road_blocked','ok_road_clear','sos_fire','sos_medical'];
    if (!in_array($status, $allowed)) json_err('Invalid status');

    $stmt = $pdo->prepare("INSERT INTO vehicle_safety_status (device_id, status) VALUES (?,?)");
    $stmt->execute([$device_id, $status]);

    $pdo->prepare("UPDATE devices SET safety_status=?, safety_updated_at=NOW() WHERE id=?")
        ->execute([$status, $device_id]);

    // If SOS, acknowledge as operator
    if (str_starts_with($status, 'sos')) {
        // Will be shown as acknowledged by RCS
    }
    json_ok(['device_id' => $device_id, 'status' => $status]);
}

// ─── Red Flags ───────────────────────────────────────────────────────────────
if ($action === 'issue_red_flag') {
    require_coc();
    $event_id    = (int)($_POST['event_id'] ?? 0);
    $section_id  = (int)($_POST['section_id'] ?? 0);
    $distance_km = (float)($_POST['distance_km'] ?? 999);
    $user_id     = fia_user()['id'];

    if (!$event_id || !$section_id) json_err('event_id and section_id required');

    $sec = $pdo->prepare("SELECT section_name FROM rally_sections WHERE id=?");
    $sec->execute([$section_id]);
    $section_name = $sec->fetchColumn();
    if ($section_name === false) json_err('Unknown section');

    // Insert red flag (shared table: also shows on the Red Flags page)
    $stmt = $pdo->prepare("INSERT INTO red_flags
        (car_number, stage_name, incident_time, location, description, severity, status, reported_by,
         event_id, section_id, distance_km, issued_by, issued_at)
        VALUES ('ALL', ?, NOW(), ?, 'Stage red flag issued from Race Control', 'red', 'active', ?,
                ?, ?, ?, ?, NOW())");
    $stmt->execute([$section_name, sprintf('%.1f km', $distance_km), fia_user()['full_name'] ?? 'Race Control',
                    $event_id, $section_id, $distance_km, $user_id]);
    $flag_id = $pdo->lastInsertId();

    // FIA 2.4.3: send only to cars currently on this stage that have travelled
    // LESS than the selected distance - never to cars elsewhere or further on.
    require_once __DIR__ . '/rh_route.php';
    $secRow = $pdo->prepare("SELECT * FROM rally_sections WHERE id = ?");
    $secRow->execute([$section_id]);
    $secRow = $secRow->fetch(PDO::FETCH_ASSOC) ?: [];
    $onStage = [];
    try {
        $q = $pdo->prepare("SELECT DISTINCT device_id FROM active_section_runs WHERE section_id = ? AND status = 'in_progress'");
        $q->execute([$section_id]);
        $onStage = $q->fetchAll(PDO::FETCH_COLUMN);
    } catch (PDOException $e) {}
    $vehicles = []; $skipped = [];
    foreach ($onStage as $vid) {
        $km = rh_travelled_km($pdo, $secRow, (int)$vid);
        // Unknown position: send it (safer to warn a car we can't place than to miss one)
        if ($km === null || $km < $distance_km) $vehicles[] = ['device_id' => (int)$vid, 'km' => $km === null ? null : round($km, 2)];
        else $skipped[] = ['device_id' => (int)$vid, 'km' => round($km, 2)];
    }
    $ins = $pdo->prepare("INSERT IGNORE INTO red_flag_acks (red_flag_id, device_id, sent_at) VALUES (?,?,NOW())");
    foreach ($vehicles as $v) $ins->execute([$flag_id, $v['device_id']]);

    json_ok(['red_flag_id' => $flag_id, 'vehicles_notified' => count($vehicles), 'sent_to' => $vehicles, 'not_sent_beyond_distance' => $skipped]);
}

if ($action === 'cancel_red_flag') {
    require_coc();
    $flag_id = (int)($_POST['red_flag_id'] ?? 0);
    $user_id = fia_user()['id'];
    $pdo->prepare("UPDATE red_flags SET status='cleared', cleared_at=NOW(), deactivated_by=?, deactivated_at=NOW() WHERE id=? AND status='active'")
        ->execute([$user_id, $flag_id]);
    json_ok(['red_flag_id' => $flag_id]);
}

if ($action === 'get_red_flags') {
    $event_id = (int)($_GET['event_id'] ?? 0);
    $stmt = $pdo->prepare("
        SELECT rf.*,
               (rf.status = 'active') AS active,
               COALESCE(rf.issued_at, rf.incident_time) AS issued_at,
               COALESCE(u.full_name, rf.reported_by, '') AS issued_by_name,
               COALESCE(s.section_name,
                        CONCAT('Car #', rf.car_number, ' – ', rf.stage_name)) AS section_name,
               s.section_code
        FROM red_flags rf
        LEFT JOIN fia_users u ON u.id = rf.issued_by
        LEFT JOIN rally_sections s ON s.id = rf.section_id
        WHERE rf.event_id = ?
           OR (rf.event_id IS NULL AND rf.status = 'active')  -- incidents logged on the Red Flags page
        ORDER BY COALESCE(rf.issued_at, rf.incident_time) DESC
    ");
    $stmt->execute([$event_id]);
    $flags = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Get ack status per flag
    foreach ($flags as &$f) {
        $acks = $pdo->prepare("
            SELECT rfa.*, d.car_number, d.driver_name,
                   CASE WHEN rfa.acknowledged_at IS NOT NULL THEN 'acknowledged'
                        WHEN rfa.received_at     IS NOT NULL THEN 'received'
                        ELSE 'sent' END AS delivery
            FROM red_flag_acks rfa
            JOIN devices d ON d.id = rfa.device_id
            WHERE rfa.red_flag_id = ?
        ");
        $acks->execute([$f['id']]);
        $f['acks'] = $acks->fetchAll(PDO::FETCH_ASSOC);
    }
    json_ok(['flags' => $flags]);
}

if ($action === 'ack_red_flag') {
    // From RCS — manually mark a vehicle as having received the flag
    require_admin();
    $flag_id   = (int)($_POST['red_flag_id'] ?? 0);
    $device_id = (int)($_POST['device_id'] ?? 0);
    $ack_type  = $_POST['ack_type'] ?? 'confirmed';
    $pdo->prepare("UPDATE red_flag_acks SET acknowledged_at=NOW(), ack_type=? WHERE red_flag_id=? AND device_id=?")
        ->execute([$ack_type, $flag_id, $device_id]);
    json_ok();
}

// ─── Slow Zones ──────────────────────────────────────────────────────────────
if ($action === 'get_slow_zones') {
    $event_id = (int)($_GET['event_id'] ?? 0);
    $stmt = $pdo->prepare("
        SELECT sz.*, s.section_name FROM slow_zones sz
        JOIN rally_sections s ON s.id = sz.section_id
        WHERE sz.event_id = ? AND sz.active = 1
        ORDER BY s.sort_order, sz.id
    ");
    $stmt->execute([$event_id]);
    json_ok(['zones' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
}

if ($action === 'save_slow_zone') {
    require_admin();
    $fields = ['event_id','section_id','name','entry_lat','entry_lon','exit_lat','exit_lon','speed_limit_kph'];
    $data   = [];
    foreach ($fields as $f) $data[$f] = $_POST[$f] ?? null;
    $stmt = $pdo->prepare("INSERT INTO slow_zones (event_id,section_id,name,entry_lat,entry_lon,exit_lat,exit_lon,speed_limit_kph)
        VALUES (:event_id,:section_id,:name,:entry_lat,:entry_lon,:exit_lat,:exit_lon,:speed_limit_kph)");
    $stmt->execute($data);
    json_ok(['slow_zone_id' => $pdo->lastInsertId()]);
}

if ($action === 'delete_slow_zone') {
    require_admin();
    $id = (int)($_POST['id'] ?? 0);
    $pdo->prepare("UPDATE slow_zones SET active=0 WHERE id=?")->execute([$id]);
    json_ok();
}

if ($action === 'get_infractions') {
    $event_id = (int)($_GET['event_id'] ?? 0);
    $stmt = $pdo->prepare("
        SELECT i.*, d.car_number, d.driver_name, sz.name AS zone_name,
               sz.speed_limit_kph, s.section_name
        FROM slow_zone_infractions i
        JOIN slow_zones sz ON sz.id = i.slow_zone_id
        JOIN rally_sections s ON s.id = sz.section_id
        JOIN devices d ON d.id = i.device_id
        WHERE sz.event_id = ?
        ORDER BY i.entry_time DESC
    ");
    $stmt->execute([$event_id]);
    json_ok(['infractions' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
}

// Tracker reports a slow zone pass
if ($action === 'report_slow_zone') {
    if (!rh_app_token_ok()) json_err('Invalid token');
    $fields = ['slow_zone_id','device_id','entry_time','exit_time','entry_speed_kph','exit_speed_kph',
               'max_speed_kph','min_speed_kph','time_overspeeding_sec','entry_lat','entry_lon',
               'max_speed_lat','max_speed_lon','satellites_min','pdop_max'];
    $data = [];
    foreach ($fields as $f) $data[$f] = $_POST[$f] ?? null;
    $cols = implode(',', array_map(fn($f)=>"`$f`", $fields));
    $phs  = implode(',', array_fill(0, count($fields), '?'));
    $pdo->prepare("INSERT INTO slow_zone_infractions ($cols) VALUES ($phs)")
        ->execute(array_values($data));
    json_ok(['infraction_id' => $pdo->lastInsertId()]);
}

// ─── Bi-directional Messaging ────────────────────────────────────────────────
if ($action === 'send_message') {
    require_admin();
    $device_id = (int)($_POST['device_id'] ?? 0);
    $message   = substr(trim($_POST['message'] ?? ''), 0, 255);
    $event_id  = (int)($_POST['event_id'] ?? 0);
    $user_id   = fia_user()['id'];
    if (!$message) json_err('Message required');
    $stmt = $pdo->prepare("INSERT INTO fia_messages (event_id, sender_user_id, device_id, direction, message) VALUES (?,?,?,'rc_to_car',?)");
    $stmt->execute([$event_id, $user_id, $device_id, $message]);
    json_ok(['message_id' => $pdo->lastInsertId()]);
}

if ($action === 'get_messages') {
    $event_id  = (int)($_GET['event_id'] ?? 0);
    $device_id = (int)($_GET['device_id'] ?? 0);
    $where = $event_id ? "m.event_id = $event_id" : "m.device_id = $device_id";
    $stmt = $pdo->query("
        SELECT m.*, d.car_number, d.driver_name, u.full_name AS sender_name
        FROM fia_messages m
        JOIN devices d ON d.id = m.device_id
        LEFT JOIN fia_users u ON u.id = m.sender_user_id
        WHERE $where
        ORDER BY m.sent_at DESC
        LIMIT 100
    ");
    json_ok(['messages' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
}


// ─── Stage Routes ────────────────────────────────────────────────────────────
if ($action === 'get_stage_routes') {
    $section_id = (int)($_GET['section_id'] ?? 0);
    $stmt = $pdo->prepare("SELECT * FROM stage_routes WHERE section_id=?");
    $stmt->execute([$section_id]);
    json_ok(['routes' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
}

if ($action === 'save_stage_route') {
    require_admin();
    $section_id  = (int)($_POST['section_id'] ?? 0);
    $route_type  = $_POST['route_type'] ?? 'stage';
    $waypoints   = $_POST['waypoints'] ?? '[]';
    $start_lat   = (float)($_POST['start_lat'] ?? 0);
    $start_lon   = (float)($_POST['start_lon'] ?? 0);
    $finish_lat  = (float)($_POST['finish_lat'] ?? 0);
    $finish_lon  = (float)($_POST['finish_lon'] ?? 0);
    $tc_lat      = (float)($_POST['time_control_lat'] ?? 0);
    $tc_lon      = (float)($_POST['time_control_lon'] ?? 0);
    // Validate JSON
    json_decode($waypoints);
    if (json_last_error()) json_err('waypoints must be valid JSON');

    $stmt = $pdo->prepare("INSERT INTO stage_routes
        (section_id, route_type, waypoints, start_lat, start_lon, finish_lat, finish_lon, time_control_lat, time_control_lon)
        VALUES (?,?,?,?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE waypoints=VALUES(waypoints), start_lat=VALUES(start_lat), start_lon=VALUES(start_lon),
        finish_lat=VALUES(finish_lat), finish_lon=VALUES(finish_lon),
        time_control_lat=VALUES(time_control_lat), time_control_lon=VALUES(time_control_lon)");
    $stmt->execute([$section_id, $route_type, $waypoints, $start_lat, $start_lon, $finish_lat, $finish_lon, $tc_lat, $tc_lon]);
    json_ok();
}

json_err("Unknown action: $action");
