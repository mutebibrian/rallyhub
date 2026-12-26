<?php
require_once __DIR__ . '/fia_auth.php';
$_fia_is_ajax = isset($_GET['ajax']) || isset($_GET['event_id']) || isset($_GET['action']);
if (!fia_logged_in()) {
    // Data requests (live positions, SOS alerts, acknowledging alerts, saving
    // routes) need a signed-in user too — FIA 2.3.3/2.3.4. Pages go to the login.
    if ($_fia_is_ajax) {
        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => 'Not signed in']);
        exit;
    }
    // One sign-in page for the whole system (admin, organiser, marshal and Race Control/COC accounts)
    header('Location: login.php?redirect=index.php');
    exit;
}

// index.php - Rally Hub
if(session_status()===PHP_SESSION_NONE) session_start();
// index.php — Rally Hub
require_once 'config/database.php';
require_once 'ff_toast_handler.php'; // FF toast notifications

// session already started on line 3

// ============================================================
//  AJAX MODE — called with ?ajax=1, returns JSON map data
// ============================================================
if (isset($_GET['ajax']) && $_GET['ajax'] === '1') {
    header('Content-Type: application/json');
    header('Cache-Control: no-cache, must-revalidate');
    
    try {
        $eventId = isset($_GET['event_id']) ? intval($_GET['event_id']) : 0;
        if ($eventId === 0) {
            $activeRow = $pdo->query("SELECT id FROM rally_events WHERE status='active' ORDER BY event_date DESC LIMIT 1")->fetch();
            if ($activeRow) $eventId = intval($activeRow['id']);
        }
        if ($eventId === 0) {
            $activeRow = $pdo->query("SELECT id FROM rally_events WHERE status='active' ORDER BY event_date DESC LIMIT 1")->fetch();
            if ($activeRow) $eventId = intval($activeRow['id']);
        }
        
        // Get all active devices with their latest GPS data
        $stmt = $pdo->prepare("
            SELECT 
                d.id,
                d.driver_name,
                d.vehicle_name,
                d.car_number,
                g.latitude,
                g.longitude,
                g.speed,
                g.angle,
                g.satellites,
                DATE_FORMAT(g.created_at, '%H:%i:%s') AS last_update,
                TIMESTAMPDIFF(MINUTE, g.created_at, NOW()) AS minutes_ago
            FROM devices d
            LEFT JOIN gps_data g ON g.id = (
                SELECT id FROM gps_data
                WHERE device_id = d.id
                ORDER BY `timestamp` DESC, created_at DESC LIMIT 1
            )
            ORDER BY d.driver_name
        ");
        $stmt->execute();
        $devices = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        $vehicles = [];
        $offline = [];
        
        foreach ($devices as $device) {
            $device['speed'] = $device['speed'] !== null ? floatval($device['speed']) : 0;
            $device['latitude'] = $device['latitude'] !== null ? floatval($device['latitude']) : null;
            $device['longitude'] = $device['longitude'] !== null ? floatval($device['longitude']) : null;
            
            if ($device['latitude'] && $device['longitude'] && $device['minutes_ago'] !== null && $device["minutes_ago"] <= 60) {
                $device['status'] = 'online';
                $vehicles[] = $device;
            } else {
                $device['status'] = 'offline';
                $device['last_seen_human'] = $device['minutes_ago'] !== null ? $device['minutes_ago'] . ' min ago' : 'Never';
                $offline[] = $device;
            }
        }
        
        // Get stats filtered by event
        if ($eventId > 0) {
            $statsStmt = $pdo->prepare("
                SELECT
                    COUNT(CASE WHEN st.status = 'completed' THEN 1 END) AS completed_sections,
                    ROUND(COALESCE(AVG(CASE WHEN st.status = 'completed' THEN st.avg_speed END), 0), 1) AS avg_speed,
                    MIN(CASE WHEN st.status = 'completed' THEN st.total_seconds END) AS fastest_time
                FROM section_times st
                JOIN rally_sections s ON st.section_id = s.id
                WHERE s.event_id = ?
            ");
            $statsStmt->execute([$eventId]);
        } else {
            $statsStmt = $pdo->query("
                SELECT
                    COUNT(CASE WHEN status = 'completed' THEN 1 END) AS completed_sections,
                    ROUND(COALESCE(AVG(CASE WHEN status = 'completed' THEN avg_speed END), 0), 1) AS avg_speed,
                    MIN(CASE WHEN status = 'completed' THEN total_seconds END) AS fastest_time
                FROM section_times
            ");
        }
        $stats = $statsStmt->fetch(PDO::FETCH_ASSOC);
        
        $stats['completed_sections'] = $stats['completed_sections'] ?? 0;
        $stats['avg_speed'] = $stats['avg_speed'] ?? 0;
        $stats['fastest_time'] = $stats['fastest_time'] ?? null;
        $stats['total_vehicles'] = count($devices);
        $stats['online_vehicles'] = count($vehicles);
        $stats['offline_vehicles'] = count($offline);
        
        // Get sections filtered by event
        if ($eventId > 0) {
            $sectionsStmt = $pdo->prepare("
                SELECT 
                    s.id,
                    s.section_name,
                    s.section_code,
                    s.start_lat,
                    s.start_lng,
                    s.end_lat,
                    s.end_lng,
                    s.start_radius,
                    s.end_radius,
                    s.distance_km,
                    s.difficulty,
                    s.surface,
                    s.status,
                    s.route_waypoints,
                    MIN(st.total_seconds) as fastest_time,
                    (SELECT driver_name FROM devices d WHERE d.id = (
                        SELECT device_id FROM section_times st2 
                        WHERE st2.section_id = s.id AND st2.status = 'completed'
                        ORDER BY st2.total_seconds ASC LIMIT 1
                    )) as fastest_driver
                FROM rally_sections s
                LEFT JOIN section_times st ON s.id = st.section_id AND st.status = 'completed'
                WHERE s.status = 'active'
                AND s.event_id = ?
                GROUP BY s.id
                ORDER BY s.section_name
            ");
            $sectionsStmt->execute([$eventId]);
        } else {
            $sectionsStmt = $pdo->query("
                SELECT 
                    s.id,
                    s.section_name,
                    s.section_code,
                    s.start_lat,
                    s.start_lng,
                    s.end_lat,
                    s.end_lng,
                    s.start_radius,
                    s.end_radius,
                    s.distance_km,
                    s.difficulty,
                    s.surface,
                    s.status,
                    s.route_waypoints,
                    MIN(st.total_seconds) as fastest_time,
                    (SELECT driver_name FROM devices d WHERE d.id = (
                        SELECT device_id FROM section_times st2 
                        WHERE st2.section_id = s.id AND st2.status = 'completed'
                        ORDER BY st2.total_seconds ASC LIMIT 1
                    )) as fastest_driver
                FROM rally_sections s
                LEFT JOIN section_times st ON s.id = st.section_id AND st.status = 'completed'
                WHERE s.status = 'active'
                GROUP BY s.id
                ORDER BY s.section_name
            ");
        }
        $sections = $sectionsStmt->fetchAll(PDO::FETCH_ASSOC);
        
        // Convert section values to proper types
        foreach ($sections as &$section) {
            $section['start_lat'] = $section['start_lat'] !== null ? floatval($section['start_lat']) : null;
            $section['start_lng'] = $section['start_lng'] !== null ? floatval($section['start_lng']) : null;
            $section['end_lat'] = $section['end_lat'] !== null ? floatval($section['end_lat']) : null;
            $section['end_lng'] = $section['end_lng'] !== null ? floatval($section['end_lng']) : null;
            $section['distance_km'] = $section['distance_km'] !== null ? floatval($section['distance_km']) : 0;
            $section['fastest_time'] = $section['fastest_time'] !== null ? floatval($section['fastest_time']) : null;
            $section['start_radius'] = $section['start_radius'] !== null ? intval($section['start_radius']) : 30;
            $section['end_radius'] = $section['end_radius'] !== null ? intval($section['end_radius']) : 30;
        }

        // Unacknowledged alerts (stage start/finish, mid-section stop, etc.)
        // riding along on the existing 5s poll rather than a separate one.
        $alertsStmt = $pdo->query("
            SELECT a.id, a.device_id, a.alert_type, a.alert_value, a.latitude, a.longitude,
                   a.speed, a.created_at, d.driver_name, d.vehicle_name
            FROM alerts a
            LEFT JOIN devices d ON d.id = a.device_id
            WHERE a.is_acknowledged = 0
            ORDER BY a.created_at DESC
            LIMIT 15
        ");
        $alerts = $alertsStmt->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode([
            'success' => true,
            'vehicles' => $vehicles,
            'offline' => $offline,
            'sections' => $sections,
            'stats' => $stats,
            'alerts' => $alerts,
            'current_event_id' => $eventId,
            'server_time' => date('Y-m-d H:i:s')
        ]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// ============================================================
//  AJAX MODE — called with ?ajax=ack&id=N, marks one alert acknowledged
// ============================================================
if (isset($_GET['ajax']) && $_GET['ajax'] === 'ack') {
    header('Content-Type: application/json');
    try {
        $id = isset($_GET['id']) ? intval($_GET['id']) : 0;
        $pdo->prepare("
            UPDATE alerts SET is_acknowledged = 1, acknowledged_at = NOW(), acknowledged_by = 'dashboard'
            WHERE id = :id
        ")->execute(['id' => $id]);
        echo json_encode(['success' => true]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// ============================================================
//  AJAX — Crew communications log (COM box buttons, app messages,
//  car-to-car warnings, Race Control messages and answers)
//    GET  ?ajax=comlog[&hours=12]
//    POST ?ajax=comlog_ack    id=<alert id>            → marked handled by this user
//    POST ?ajax=comlog_reply  device_id=  message=     → message to the car (YES/NO answer)
// ============================================================
if (isset($_GET['ajax']) && in_array($_GET['ajax'], ['comlog', 'comlog_ack', 'comlog_reply'], true)) {
    header('Content-Type: application/json'); header('Cache-Control: no-store');
    $who = (string)(($_SESSION['fia_user']['full_name'] ?? '') ?: ($_SESSION['fia_user']['username'] ?? ($_SESSION['name'] ?? 'dashboard')));
    try {
        if ($_GET['ajax'] === 'comlog_ack') {
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['success' => false]); exit; }
            $pdo->prepare("UPDATE alerts SET is_acknowledged = 1, acknowledged_at = COALESCE(acknowledged_at, NOW()), acknowledged_by = ? WHERE id = ?")
                ->execute([mb_substr($who, 0, 60), (int)($_POST['id'] ?? 0)]);
            echo json_encode(['success' => true]); exit;
        }
        if ($_GET['ajax'] === 'comlog_reply') {
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['success' => false]); exit; }
            if (($_SESSION['fia_user']['role'] ?? '') === 'viewer') { http_response_code(403); echo json_encode(['success' => false, 'error' => 'View-only account']); exit; }
            $dev = (int)($_POST['device_id'] ?? 0); $msg = mb_substr(trim((string)($_POST['message'] ?? '')), 0, 255);
            if (!$dev || $msg === '') { echo json_encode(['success' => false, 'error' => 'Car and message needed']); exit; }
            $ev = (int)($pdo->query("SELECT event_id FROM rally_sections rs JOIN active_section_runs a ON a.section_id = rs.id WHERE a.device_id = $dev ORDER BY a.id DESC LIMIT 1")->fetchColumn() ?: 0);
            $pdo->prepare("INSERT INTO fia_messages (event_id, sender_user_id, device_id, direction, message) VALUES (?,?,?,'rc_to_car',?)")
                ->execute([$ev, (int)($_SESSION['fia_user']['id'] ?? 0), $dev, $msg]);
            echo json_encode(['success' => true]); exit;
        }
        $hours = max(1, min(72, (int)($_GET['hours'] ?? 12)));
        $rows = $pdo->query("
            SELECT a.id, a.device_id, a.alert_type AS type, a.alert_value AS text, a.latitude AS lat, a.longitude AS lng,
                   a.created_at AS t, a.is_acknowledged AS handled, a.acknowledged_at AS handled_at, a.acknowledged_by AS handled_by,
                   d.car_number AS car, d.driver_name AS driver, 'car' AS dir
            FROM alerts a LEFT JOIN devices d ON d.id = a.device_id
            WHERE a.alert_type IN ('sos','danger','overtake','ok','message','impact','section_stopped')
              AND a.created_at >= NOW() - INTERVAL $hours HOUR
            ORDER BY a.id DESC LIMIT 150")->fetchAll(PDO::FETCH_ASSOC);
        try {
            $rc = $pdo->query("
                SELECT m.id, m.device_id, 'rc' AS type, m.message AS text, NULL AS lat, NULL AS lng, m.sent_at AS t,
                       (m.response IS NOT NULL) AS handled, m.responded_at AS handled_at, m.response AS handled_by,
                       d.car_number AS car, d.driver_name AS driver, 'rc' AS dir, m.delivered_at
                FROM fia_messages m LEFT JOIN devices d ON d.id = m.device_id
                WHERE m.direction = 'rc_to_car' AND m.sent_at >= NOW() - INTERVAL $hours HOUR
                ORDER BY m.id DESC LIMIT 80")->fetchAll(PDO::FETCH_ASSOC);
            $rows = array_merge($rows, $rc);
        } catch (Throwable $e) {}
        usort($rows, fn($a, $b) => strcmp((string)$b['t'], (string)$a['t']));
        $open = count(array_filter($rows, fn($r) => $r['dir'] === 'car' && !$r['handled'] && in_array($r['type'], ['sos','impact','danger','section_stopped','message'], true)));
        echo json_encode(['success' => true, 'items' => array_slice($rows, 0, 200), 'open' => $open, 'server_time' => date('Y-m-d H:i:s')]);
    } catch (Throwable $e) { echo json_encode(['success' => false, 'error' => $e->getMessage()]); }
    exit;
}

// ============================================================
//  AJAX MODE — POST ?ajax=saveroute  saves a computed encoded
//  polyline back to rally_sections.route_waypoints so the Directions
//  API only gets called once per section ever.
// ============================================================
if (isset($_GET['ajax']) && $_GET['ajax'] === 'saveroute') {
    header('Content-Type: application/json');
    try {
        $sectionId = isset($_POST['section_id']) ? intval($_POST['section_id']) : 0;
        $encoded   = $_POST['encoded'] ?? '';
        if ($sectionId && $encoded) {
            $pdo->prepare("UPDATE rally_sections SET route_waypoints = ? WHERE id = ?")
                ->execute([$encoded, $sectionId]);
        }
        echo json_encode(['success' => true]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}



// ============================================================
//  AJAX – ?ajax=finish_alert&since=UNIX_TIMESTAMP
//  Returns section_times rows completed/dnf/penalty since ts.
//  Called every 5 s by the dashboard; since=0 → last 60 s only.
// ============================================================
if (isset($_GET['ajax']) && $_GET['ajax'] === 'finish_alert') {
    header('Content-Type: application/json');
    header('Cache-Control: no-cache, must-revalidate');
    try {
        $since = isset($_GET['since']) ? intval($_GET['since']) : 0;
        // floor to 60-second window on first load to avoid huge history
        $sinceTs = $since > 0 ? date('Y-m-d H:i:s', $since) : date('Y-m-d H:i:s', time() - 60);

        $stmt = $pdo->prepare("
            SELECT
                st.id,
                st.total_seconds,
                st.penalty_seconds,
                st.penalty_reason,
                st.avg_speed,
                st.max_speed,
                st.status,
                st.end_time,
                st.notes,
                st.updated_at,
                UNIX_TIMESTAMP(st.updated_at) AS updated_unix,
                d.driver_name,
                d.co_driver,
                d.car_number,
                d.vehicle_name,
                d.nationality,
                d.class AS car_class,
                d.team_name,
                s.section_name,
                s.section_code,
                s.distance_km,
                s.event_id,
                /* position among completed times for this section */
                (SELECT COUNT(*) + 1
                 FROM section_times st2
                 WHERE st2.section_id = st.section_id
                   AND st2.status = 'completed'
                   AND st2.total_seconds > 0
                   AND st2.total_seconds < st.total_seconds) AS stage_position,
                /* leader's net time (total + penalty) */
                (SELECT MIN(st3.total_seconds + COALESCE(st3.penalty_seconds,0))
                 FROM section_times st3
                 WHERE st3.section_id = st.section_id
                   AND st3.status = 'completed'
                   AND st3.total_seconds > 0) AS leader_seconds,
                /* how many have finished so far */
                (SELECT COUNT(*)
                 FROM section_times st4
                 WHERE st4.section_id = st.section_id
                   AND st4.status IN ('completed','dnf','penalty','notional')) AS finishers_count
            FROM section_times st
            JOIN devices d ON d.id = st.device_id
            JOIN rally_sections s ON s.id = st.section_id
            WHERE st.updated_at > ?
              AND st.status IN ('completed','dnf','penalty','notional')
            ORDER BY st.updated_at ASC
            LIMIT 20
        ");
        $stmt->execute([$sinceTs]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // cast numeric fields
        foreach ($rows as &$r) {
            $r['total_seconds']   = $r['total_seconds']   !== null ? floatval($r['total_seconds'])   : null;
            $r['penalty_seconds'] = $r['penalty_seconds'] !== null ? intval($r['penalty_seconds'])   : 0;
            $r['avg_speed']       = $r['avg_speed']       !== null ? floatval($r['avg_speed'])       : null;
            $r['max_speed']       = $r['max_speed']       !== null ? floatval($r['max_speed'])       : null;
            $r['stage_position']  = intval($r['stage_position'] ?? 0); // 1-based if completed
            $r['leader_seconds']  = $r['leader_seconds']  !== null ? floatval($r['leader_seconds'])  : null;
            $r['distance_km']     = $r['distance_km']     !== null ? floatval($r['distance_km'])     : 0;
            $r['finishers_count'] = intval($r['finishers_count'] ?? 0);
            if ($r['status'] !== 'completed') $r['stage_position'] = null;
        }

        echo json_encode(['success' => true, 'finishes' => $rows, 'server_time' => time()]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}


// ── ?ajax=overall&event_id=X  — Overall classification ──────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'overall') {
    header('Content-Type: application/json');
    header('Cache-Control: no-cache');
    try {
        $eventId = isset($_GET['event_id']) ? intval($_GET['event_id']) : 0;
        // auto-detect current event if not supplied
        if (!$eventId) {
            // auto-detect from most recent completed stage
            $er = $pdo->query("SELECT event_id FROM section_times WHERE status IN ('completed','penalty','notional') AND event_id IS NOT NULL ORDER BY updated_at DESC LIMIT 1");
            $ev = $er->fetch(PDO::FETCH_ASSOC);
            $eventId = $ev ? intval($ev['event_id']) : 0;
        }
        $stmt = $pdo->prepare("
            SELECT
                d.id AS device_id,
                d.driver_name,
                d.co_driver,
                d.car_number,
                d.vehicle_name,
                d.car_model,
                d.team_name,
                d.nationality,
                d.class AS car_class,
                COUNT(st.id) AS stages_completed,
                SUM(st.total_seconds + COALESCE(st.penalty_seconds, 0)) AS total_time,
                SUM(COALESCE(st.penalty_seconds, 0)) AS total_penalty,
                MAX(CASE WHEN st.status = 'dnf' THEN 1 ELSE 0 END) AS has_dnf
            FROM devices d
            LEFT JOIN section_times st ON st.device_id = d.id
                AND st.event_id = ?
                AND st.status IN ('completed', 'penalty', 'notional')
                AND st.total_seconds > 0
            WHERE d.status = 'active'
            GROUP BY d.id, d.driver_name, d.co_driver, d.car_number,
                     d.vehicle_name, d.car_model, d.team_name, d.nationality, d.class
            ORDER BY has_dnf ASC, ISNULL(total_time) ASC, total_time ASC
        ");
        $stmt->execute([$eventId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // add position + gap
        $leaderTime = null;
        foreach ($rows as $i => &$r) {
            $r['total_time']    = $r['total_time']    !== null ? floatval($r['total_time'])    : null;
            $r['total_penalty'] = $r['total_penalty'] !== null ? intval($r['total_penalty'])   : 0;
            $r['stages_completed'] = intval($r['stages_completed']);
            $r['has_dnf'] = (bool)$r['has_dnf'];
            $r['position'] = $i + 1;
            if ($i === 0 && !$r['has_dnf']) $leaderTime = $r['total_time'];
            $r['gap'] = ($leaderTime && $r['total_time'] && $i > 0 && !$r['has_dnf'])
                ? round($r['total_time'] - $leaderTime, 1)
                : null;
        }
        echo json_encode(['success' => true, 'classification' => $rows, 'event_id' => $eventId]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}


// ── ?ajax=start_order  ── who has started / is on stage ─────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'start_order') {
    header('Content-Type: application/json');
    header('Cache-Control: no-cache');
    try {
        // auto-detect event
        $er  = $pdo->query("SELECT event_id FROM section_times WHERE event_id IS NOT NULL ORDER BY id DESC LIMIT 1");
        $evRow = $er->fetch(PDO::FETCH_ASSOC);
        $eventId = $evRow ? intval($evRow['event_id']) : 0;

        // cars currently in_progress on this event
        $in_progress = $pdo->prepare("
            SELECT st.id, st.device_id, st.section_id, st.start_time, st.event_id,
                   d.car_number, d.driver_name, d.nationality, d.class AS car_class,
                   s.section_name, s.section_code, s.distance_km
            FROM section_times st
            JOIN devices d ON d.id = st.device_id
            JOIN rally_sections s ON s.id = st.section_id
            WHERE st.event_id = ? AND st.status = 'in_progress'
            ORDER BY st.start_time ASC
        ");
        $in_progress->execute([$eventId]);
        $running = $in_progress->fetchAll(PDO::FETCH_ASSOC);

        // next expected starters: get the last completed section for each car
        // and the sections not yet started
        $order_stmt = $pdo->prepare("
            SELECT c.car_number, c.driver_name, c.nationality, c.class_category AS car_class,
                   MAX(st.end_time) AS last_finish,
                   COUNT(st.id) AS stages_done
            FROM cars c
            LEFT JOIN devices d ON d.id = c.device_id
            LEFT JOIN section_times st ON st.device_id = d.id
                AND st.event_id = ? AND st.status IN ('completed','penalty','notional') AND st.total_seconds > 0
            WHERE c.status = 'active'
            GROUP BY c.id, c.car_number, c.driver_name, c.nationality, c.class_category, c.seeding_number
            ORDER BY
                CASE WHEN MAX(st.end_time) IS NOT NULL THEN 0 ELSE 1 END ASC,
                MAX(st.end_time) ASC,
                c.seeding_number ASC
        ");
        $order_stmt->execute([$eventId]);
        $order = $order_stmt->fetchAll(PDO::FETCH_ASSOC);

        // get split positions for in_progress cars
        $splits = [];
        if ($running) {
            $ids = implode(',', array_column($running, 'id'));
            $sp = $pdo->query("
                SELECT sp.section_time_id, sp.tc_code, sp.split_seconds, sp.recorded_at
                FROM split_times sp
                WHERE sp.section_time_id IN ($ids)
                ORDER BY sp.split_seconds ASC
            ");
            foreach ($sp->fetchAll(PDO::FETCH_ASSOC) as $s) {
                $splits[$s['section_time_id']][] = $s;
            }
        }

        foreach ($running as &$r) {
            $r['splits'] = $splits[$r['id']] ?? [];
            $r['elapsed'] = $r['start_time'] ? round((time() - strtotime($r['start_time']))) : null;
        }

        echo json_encode([
            'success'     => true,
            'event_id'    => $eventId,
            'in_progress' => $running,
            'start_order' => $order,
            'server_time' => time()
        ]);
    } catch (Exception $e) {
        echo json_encode(['success'=>false,'error'=>$e->getMessage()]);
    }
    exit;
}


// ── ?ajax=leader  ── permanent lower-third data ─────────────
// Stage cards of the control-room view: each stage's leg, first-car time and how many cars
// have started, are on the stage and have finished.
if (isset($_GET['ajax']) && $_GET['ajax'] === 'ops_stages') {
    header('Content-Type: application/json');
    header('Cache-Control: no-cache');
    $eid = intval($_GET['event_id'] ?? 0);
    $tz  = new DateTimeZone('Africa/Kampala');
    $out = ['success' => true, 'server' => time(), 'event' => null, 'stages' => []];
    try {
        $e = $pdo->prepare("SELECT id, event_name, event_date FROM rally_events WHERE id = ?"); $e->execute([$eid]);
        $out['event'] = $e->fetch(PDO::FETCH_ASSOC) ?: null;
        $q = $pdo->prepare("SELECT * FROM rally_sections WHERE event_id = ? AND COALESCE(status,'') <> 'cancelled' ORDER BY day_number, sort_order, CAST(SUBSTRING(section_code,3) AS UNSIGNED), section_code");
        $q->execute([$eid]);
        $secs = $q->fetchAll(PDO::FETCH_ASSOC);
        $cnt = function (string $sql, array $args) use ($pdo): array {   // section_id => [car, ...]
            $r = [];
            try { $s = $pdo->prepare($sql); $s->execute($args); foreach ($s->fetchAll(PDO::FETCH_NUM) as [$sid, $car]) $r[(int)$sid][(string)$car] = 1; } catch (Throwable $e) {}
            return $r;
        };
        $started  = $cnt("SELECT rhs.rally_section_id, st.car_number FROM rhl_start_times st JOIN rhl_sections rhs ON rhs.id = st.section_id JOIN rally_sections rs ON rs.id = rhs.rally_section_id WHERE rs.event_id = ?", [$eid]);
        $finished = $cnt("SELECT rhs.rally_section_id, f.car_number FROM rhl_ff_times f JOIN rhl_sections rhs ON rhs.id = f.section_id JOIN rally_sections rs ON rs.id = rhs.rally_section_id WHERE rs.event_id = ? AND f.status <> 'cancelled'", [$eid]);
        foreach ($cnt("SELECT st.section_id, d.car_number FROM section_times st JOIN devices d ON d.id = st.device_id WHERE st.event_id = ?", [$eid]) as $sid => $cars)
            foreach ($cars as $c => $_) { $finished[$sid][$c] = 1; $started[$sid][$c] = 1; }
        $running = $cnt("SELECT r.section_id, d.car_number FROM active_section_runs r JOIN devices d ON d.id = r.device_id JOIN rally_sections rs ON rs.id = r.section_id WHERE rs.event_id = ? AND r.status = 'in_progress'", [$eid]);
        foreach ($running as $sid => $cars) foreach ($cars as $c => $_) $started[$sid][$c] = 1;
        $due = [];
        try {
            $t = $pdo->prepare("SELECT section_id, leg, leg_date, plan_due FROM rally_time_controls WHERE event_id = ? AND tc_type = 'sc' AND section_id IS NOT NULL");
            $t->execute([$eid]);
            foreach ($t->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $ts = null;
                if (!empty($r['plan_due'])) {
                    $d = $r['leg_date'] ?: ($out['event']['event_date'] ?? date('Y-m-d'));
                    try { $ts = (new DateTime(substr($d, 0, 10) . ' ' . $r['plan_due'], $tz))->getTimestamp(); } catch (Throwable $e) {}
                }
                $due[(int)$r['section_id']] = ['leg' => (int)$r['leg'], 'due' => $ts];
            }
        } catch (Throwable $e) {}
        foreach ($secs as $s) {
            $sid = (int)$s['id'];
            $st = count($started[$sid] ?? []); $fi = count($finished[$sid] ?? []);
            $on = count($running[$sid] ?? []);
            foreach ($started[$sid] ?? [] as $c => $_) if (!isset($finished[$sid][$c]) && !isset($running[$sid][$c])) $on++;
            $out['stages'][] = [
                'id' => $sid, 'code' => $s['section_code'], 'name' => $s['section_name'], 'km' => $s['distance_km'] !== null ? (float)$s['distance_km'] : null,
                'leg' => $due[$sid]['leg'] ?? (int)($s['day_number'] ?? 1), 'due' => $due[$sid]['due'] ?? null,
                'started' => $st, 'on_stage' => $on, 'finished' => $fi,
                'start' => !empty($s['start_lat']) ? ['lat' => (float)$s['start_lat'], 'lng' => (float)$s['start_lng']] : null,
                'end'   => !empty($s['end_lat'])   ? ['lat' => (float)$s['end_lat'],   'lng' => (float)$s['end_lng']]   : null,
            ];
        }
    } catch (Throwable $e) { $out = ['success' => false, 'error' => 'Could not load stages']; }
    echo json_encode($out);
    exit;
}

// Cars the marshals have started on a stage, and finished cars until the next car is started on that stage, for the moving cars on the map
if (isset($_GET['ajax']) && $_GET['ajax'] === 'stage_cars') {
    header('Content-Type: application/json');
    header('Cache-Control: no-cache');
    $eid = intval($_GET['event_id'] ?? 0);
    $tz  = new DateTimeZone('Africa/Kampala');
    $ms  = function ($dt) use ($tz) { if (!$dt) return null; try { return (int)round((float)(new DateTime((string)$dt, $tz))->format('U.u') * 1000); } catch (Throwable $e) { return null; } };
    $out = ['success' => true, 'server_ms' => (int)round(microtime(true) * 1000), 'cars' => []];
    try {
        $q = $pdo->prepare("SELECT st.car_number, st.start_time, rhs.section_code, rhs.section_name, rhs.distance_km,
                   rs.start_lat, rs.start_lng, f.ff_time, f.elapsed_seconds, f.is_dnf,
                   (SELECT c.driver_name FROM cars c WHERE c.car_number = st.car_number ORDER BY (c.status = 'active') DESC LIMIT 1) AS driver
            FROM rhl_start_times st
            JOIN rhl_sections rhs ON rhs.id = st.section_id
            JOIN rally_sections rs ON rs.id = rhs.rally_section_id
            LEFT JOIN rhl_ff_times f ON f.section_id = st.section_id AND f.car_number = st.car_number
            WHERE rs.event_id = ? AND st.start_time > ?
              AND (f.id IS NULL OR NOT EXISTS (       -- a finished car stays at the finish with its time until the next car is started on that stage
                    SELECT 1 FROM rhl_start_times nx WHERE nx.section_id = st.section_id AND nx.start_time > COALESCE(f.ff_time, f.created_at)))
            ORDER BY st.start_time");
        $now = new DateTime('now', $tz);   // start/finish times are stored in Kampala time
        $q->execute([$eid, (clone $now)->modify('-2 hours')->format('Y-m-d H:i:s')]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $fin = $r['ff_time'] !== null || $r['is_dnf'] !== null;
            $out['cars'][] = [
                'car' => (string)$r['car_number'], 'driver' => (string)($r['driver'] ?? ''),
                'code' => (string)$r['section_code'], 'name' => (string)$r['section_name'],
                'km' => $r['distance_km'] !== null ? (float)$r['distance_km'] : null,
                'start_pt' => $r['start_lat'] ? ['lat' => (float)$r['start_lat'], 'lng' => (float)$r['start_lng']] : null,
                'start_ms' => $ms($r['start_time']),
                'finished' => $fin, 'dnf' => !empty($r['is_dnf']),
                'elapsed' => $r['elapsed_seconds'] !== null ? (float)$r['elapsed_seconds'] : null,
            ];
        }
    } catch (Throwable $e) { $out = ['success' => false, 'error' => 'Could not load stage cars']; }
    echo json_encode($out);
    exit;
}

if (isset($_GET['ajax']) && $_GET['ajax'] === 'leader') {
    header('Content-Type: application/json');
    header('Cache-Control: no-cache');
    try {
        // Event chosen in the dashboard's event selector; otherwise the latest event with times.
        $eid = intval($_GET['event_id'] ?? 0);
        if (!$eid) {
            $er  = $pdo->query("SELECT event_id FROM section_times WHERE event_id IS NOT NULL ORDER BY id DESC LIMIT 1");
            $ev  = $er->fetch(PDO::FETCH_ASSOC);
            $eid = $ev ? intval($ev['event_id']) : 0;
        }

        // overall leader
        $stmt = $pdo->prepare("
            SELECT d.car_number, d.driver_name, d.nationality, d.class AS car_class,
                   SUM(st.total_seconds + COALESCE(st.penalty_seconds,0)) AS total_time,
                   COUNT(st.id) AS stages_completed
            FROM devices d JOIN section_times st ON st.device_id=d.id
            WHERE st.event_id=? AND st.status IN ('completed','penalty','notional') AND st.total_seconds>0
            GROUP BY d.id ORDER BY total_time ASC LIMIT 30
        ");
        $stmt->execute([$eid]);
        $leaders = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($leaders as &$l) $l['total_time'] = floatval($l['total_time']);

        // current stage (most recent in_progress)
        $cur = $pdo->prepare("
            SELECT d.car_number, d.driver_name, d.nationality, st.start_time,
                   s.section_code, s.section_name, s.distance_km
            FROM section_times st
            JOIN devices d ON d.id=st.device_id
            JOIN rally_sections s ON s.id=st.section_id
            WHERE st.event_id=? AND st.status='in_progress'
            ORDER BY st.start_time DESC LIMIT 5
        ");
        $cur->execute([$eid]);
        $in_progress = $cur->fetchAll(PDO::FETCH_ASSOC);

        // ── Results captured by the marshal app (rhl_ff_times) ──
        // Last stage with marshal finish times, its stage result, and the
        // overall classification across that event's stages up to it.
        $last_stage = null; $stage_results = []; $overall = [];
        try {
            // marshal-app stages that belong to this event (linked stage, or same event name)
            $inEvent = "(s.rally_section_id IN (SELECT id FROM rally_sections WHERE event_id = :e1)
                         OR s.event_name = (SELECT event_name FROM rally_events WHERE id = :e2))";
            $lsq = $pdo->prepare("
                SELECT s.id, s.section_code, s.section_name, s.event_name, MAX(f.ff_time) AS last_ff
                FROM rhl_ff_times f JOIN rhl_sections s ON s.id = f.section_id
                WHERE f.status <> 'cancelled' AND $inEvent
                GROUP BY s.id ORDER BY last_ff DESC LIMIT 1
            ");
            $lsq->execute(['e1' => $eid, 'e2' => $eid]);
            $ls = $lsq->fetch(PDO::FETCH_ASSOC);
            if ($ls) {
                $last_stage = ['code' => $ls['section_code'], 'name' => $ls['section_name'], 'event' => $ls['event_name']];
                // name / nationality per car number (cars table first, then the tracker device)
                $who = function ($col) {
                    return "COALESCE("
                         . "(SELECT c.driver_name FROM cars c WHERE c.car_number = $col AND c.driver_name <> '' LIMIT 1),"
                         . "(SELECT d.driver_name FROM devices d WHERE d.car_number = $col AND d.driver_name <> '' LIMIT 1),"
                         . "CONCAT('Car #', $col)) AS driver_name, "
                         . "COALESCE((SELECT d.nationality FROM devices d WHERE d.car_number = $col AND d.nationality <> '' LIMIT 1), 'UG') AS nationality";
                };
                $sr = $pdo->prepare("
                    SELECT f.car_number, {$who('f.car_number')}, f.elapsed_seconds, f.is_dnf
                    FROM rhl_ff_times f
                    WHERE f.section_id = ? AND f.status <> 'cancelled'
                    ORDER BY f.is_dnf ASC, f.elapsed_seconds ASC
                ");
                $sr->execute([$ls['id']]);
                $stage_results = $sr->fetchAll(PDO::FETCH_ASSOC);

                // overall: every stage of the same event, finished (not DNF) times summed;
                // cars with more stages completed rank ahead.
                $ov = $pdo->prepare("
                    SELECT g.car_number, {$who('g.car_number')}, g.total_time, g.stages
                    FROM (
                        SELECT f.car_number, SUM(f.elapsed_seconds) AS total_time, COUNT(*) AS stages
                        FROM rhl_ff_times f JOIN rhl_sections s ON s.id = f.section_id
                        WHERE f.status <> 'cancelled' AND f.is_dnf = 0 AND f.elapsed_seconds > 0
                          AND $inEvent
                        GROUP BY f.car_number
                    ) g
                    ORDER BY g.stages DESC, g.total_time ASC
                ");
                $ov->execute(['e1' => $eid, 'e2' => $eid]);
                $overall = $ov->fetchAll(PDO::FETCH_ASSOC);
                foreach ($stage_results as &$r) { $r['elapsed_seconds'] = (float)$r['elapsed_seconds']; $r['is_dnf'] = (int)$r['is_dnf']; } unset($r);
                foreach ($overall as &$r) { $r['total_time'] = (float)$r['total_time']; $r['stages'] = (int)$r['stages']; } unset($r);
            }
        } catch (Exception $e) { /* marshal tables not present yet: fall back to timing system */ }

        echo json_encode([
            'success'       => true,
            'leaders'       => $leaders,
            'in_progress'   => $in_progress,
            'event_id'      => $eid,
            'last_stage'    => $last_stage,
            'stage_results' => $stage_results,
            'overall'       => $overall,
            'server_time'   => time()
        ]);
    } catch (Exception $e) {
        echo json_encode(['success'=>false,'error'=>$e->getMessage()]);
    }
    exit;
}

// Get events for dropdown
$events = [];
$currentEventId = null;
try {
    $stmt = $pdo->query("SELECT id, event_name, event_date, status FROM rally_events ORDER BY event_date DESC");
    $events = $stmt->fetchAll(PDO::FETCH_ASSOC);
    // Which event opens first: ?event=ID in the link, else the event running now
    // (status active / live / running / ongoing), else the next rally by date
    // (from 2 days ago, so it stays selected while it runs), else the newest.
    $want = isset($_GET['event']) ? (int)$_GET['event'] : 0;
    foreach ($events as $event) if ((int)$event['id'] === $want) { $currentEventId = $event['id']; break; }
    if (!$currentEventId) foreach ($events as $event) {
        if (in_array(strtolower((string)$event['status']), ['active', 'live', 'running', 'ongoing', 'in_progress'], true)) { $currentEventId = $event['id']; break; }
    }
    if (!$currentEventId) {
        $from = date('Y-m-d', strtotime('-2 days')); $best = null;
        foreach ($events as $event) {
            $st = strtolower((string)$event['status']);
            if (in_array($st, ['done', 'completed', 'finished', 'cancelled', 'canceled', 'archived'], true)) continue;
            if ((string)$event['event_date'] >= $from && ($best === null || (string)$event['event_date'] < (string)$best['event_date'])) $best = $event;
        }
        if ($best) $currentEventId = $best['id'];
    }
    if (!$currentEventId && count($events) > 0) {
        $currentEventId = $events[0]['id'];
    }
} catch (Exception $e) {}

// Get default map center from latest GPS
$defaultLat = 0.3479;
$defaultLng = 32.6488;
try {
    $latest = $pdo->query("SELECT latitude, longitude FROM gps_data ORDER BY created_at DESC LIMIT 1")->fetch();
    if ($latest && $latest['latitude'] && $latest['longitude']) {
        $defaultLat = floatval($latest['latitude']);
        $defaultLng = floatval($latest['longitude']);
    }
} catch (Exception $e) {}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=yes">
    <title>Rally Hub — Live Tracking</title><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.datatables.net/1.11.5/css/dataTables.bootstrap5.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@500;600;700;800&family=Barlow:wght@400;500;600&family=JetBrains+Mono:wght@500;600;700&display=swap" rel="stylesheet">
    <style>
        :root {
            --bg:       #F0EDE6;
            --surface:  #FFFFFF;
            --surface2: #F7F4EF;
            --border:   rgba(0,0,0,0.08);
            --amber:    #D9831E;
            --amber-lt: #FEF3E2;
            --green:    #1E9E5A;
            --green-lt: #E8F5EE;
            --red:      #D7263D;
            --red-lt:   #FDECEA;
            --mist:     #6B7280;
            --text:     #1A1D23;
            --heading:  #111318;
        }
        *, *::before, *::after { box-sizing: border-box; }

        body {
            background: var(--bg);
            color: var(--text);
            font-family: 'Barlow', -apple-system, sans-serif;
            font-size: 14px;
            min-height: 100vh;
            margin: 0; padding: 0;
        }

        /* -- NAV -------------------------------------------- */
        .topbar {
            background: var(--surface);
            border-bottom: 1px solid var(--border);
            box-shadow: 0 1px 8px rgba(0,0,0,0.05);
            display: flex; align-items: center;
            padding: 0 24px;
            height: 56px;
            gap: 32px;
            position: sticky; top: 0; z-index: 100;
        }
        .topbar-brand {
            font-family: 'Barlow Condensed', sans-serif;
            font-size: 1.2rem; font-weight: 800;
            text-transform: uppercase; letter-spacing: 0.05em;
            color: var(--heading); white-space: nowrap;
            display: flex; align-items: center; gap: 8px;
            text-decoration: none;
        }
        .topbar-brand i { color: var(--amber); }
        .live-dot {
            width: 8px; height: 8px; border-radius: 50%;
            background: var(--green);
            box-shadow: 0 0 0 2px var(--green-lt);
            animation: pulse 2s infinite;
        }
        .topbar-nav {
            display: flex; align-items: center; gap: 2px;
            flex: 1; overflow-x: auto;
        }
        .topbar-nav a {
            color: var(--mist); text-decoration: none;
            padding: 0 14px; height: 56px;
            display: flex; align-items: center;
            font-family: 'Barlow Condensed', sans-serif;
            font-weight: 600; font-size: 0.8rem;
            text-transform: uppercase; letter-spacing: 0.06em;
            border-bottom: 3px solid transparent;
            transition: all 0.18s; white-space: nowrap;
        }
        .topbar-nav a:hover { color: var(--amber); background: var(--amber-lt); }
        .topbar-nav a.active { color: var(--amber); border-bottom-color: var(--amber); }
        .topbar-nav a.nav-cta {
            background: var(--amber); color: #fff;
            border-radius: 6px; margin-left: 6px;
            height: 34px; border-bottom: none; padding: 0 16px;
        }
        .topbar-nav a.nav-cta:hover { background: #b8691a; }

        /* -- PAGE LAYOUT ------------------------------------ */
        .page-wrap { padding: 20px 20px 80px; max-width: 1600px; margin: 0 auto; }

        /* -- EVENT SELECTOR BAR ----------------------------- */
        .event-bar {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 10px;
            padding: 10px 16px;
            display: flex; align-items: center; gap: 12px;
            margin-bottom: 18px;
            flex-wrap: wrap;
        }
        .event-bar label {
            font-family: 'Barlow Condensed', sans-serif;
            font-weight: 700; text-transform: uppercase;
            letter-spacing: 0.05em; font-size: 0.75rem;
            color: var(--mist); white-space: nowrap;
        }
        .event-bar i { color: var(--amber); }
        .event-bar select {
            flex: 1; min-width: 220px;
            border: 1px solid var(--border); border-radius: 6px;
            padding: 8px 12px;
            background: var(--surface2); color: var(--text);
            font-family: 'Barlow', sans-serif; font-size: 0.9rem;
        }
        .event-bar select:focus { outline: none; border-color: var(--amber); }

        /* -- STAT TILES ------------------------------------- */
        .stats-row { display: grid; grid-template-columns: repeat(4, 1fr); gap: 14px; margin-bottom: 18px; }
        @media (max-width: 900px)  { .stats-row { grid-template-columns: repeat(2, 1fr); } }
        @media (max-width: 480px)  { .stats-row { grid-template-columns: repeat(2, 1fr); gap: 10px; } }

        .stat-tile {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 10px;
            padding: 16px 18px 14px;
            position: relative; overflow: hidden;
        }
        .stat-tile::after {
            content: ''; position: absolute; bottom: 0; left: 0; right: 0;
            height: 3px; background: var(--amber);
        }
        .stat-tile.is-green::after { background: var(--green); }
        .stat-tile .tile-icon {
            font-size: 1.1rem; color: var(--mist); margin-bottom: 6px;
        }
        .stat-tile .tile-value {
            font-family: 'JetBrains Mono', monospace;
            font-size: 2rem; font-weight: 700; line-height: 1;
            color: var(--amber); margin-bottom: 4px;
        }
        .stat-tile.is-green .tile-value { color: var(--green); }
        .stat-tile .tile-label {
            font-family: 'Barlow Condensed', sans-serif;
            text-transform: uppercase; letter-spacing: 0.07em;
            font-size: 0.68rem; color: var(--mist); font-weight: 600;
        }

        /* -- MAIN GRID -------------------------------------- */
        .main-grid {
            display: grid;
            grid-template-columns: 1fr 340px;
            grid-template-rows: auto auto;
            gap: 14px;
            align-items: start;
        }
        @media (max-width: 1100px) { .main-grid { grid-template-columns: 1fr; } }

        /* -- PANELS / CARDS --------------------------------- */
        .panel {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 10px;
            overflow: hidden;
        }
        .panel-head {
            display: flex; align-items: center; justify-content: space-between;
            padding: 12px 16px;
            border-bottom: 1px solid var(--border);
            background: var(--surface2);
        }
        .panel-title {
            font-family: 'Barlow Condensed', sans-serif;
            font-weight: 700; text-transform: uppercase;
            letter-spacing: 0.05em; font-size: 0.85rem;
            color: var(--heading); display: flex; align-items: center; gap: 8px;
        }
        .panel-title i { color: var(--amber); }
        .panel-body { padding: 14px; }
        .panel-body.p0 { padding: 0; }

        /* -- MAP -------------------------------------------- */
        .map-wrap {
            position: relative;
            grid-row: span 1;
        }
        #map {
            width: 100%; height: 62vh; min-height: 420px;
            background: var(--bg);
            display: block;
        }
        @media (max-width: 768px) { #map { height: 48vh; min-height: 320px; } }

        .map-badge {
            display: inline-flex; align-items: center; gap: 6px;
            background: var(--surface); border: 1px solid var(--border);
            border-radius: 20px; padding: 4px 12px;
            font-size: 0.75rem; color: var(--mist);
        }
        .map-controls {
            position: absolute; bottom: 14px; right: 14px;
            background: rgba(255,255,255,0.95);
            border: 1px solid var(--border);
            border-radius: 8px;
            box-shadow: 0 2px 12px rgba(0,0,0,0.1);
            display: flex; flex-direction: column; gap: 0;
            z-index: 10; overflow: hidden;
        }
        .map-controls button {
            background: transparent; border: none;
            color: var(--mist); width: 36px; height: 36px;
            display: flex; align-items: center; justify-content: center;
            cursor: pointer; transition: all 0.15s; font-size: 0.8rem;
            border-bottom: 1px solid var(--border);
        }
        .map-controls button:last-child { border-bottom: none; }
        .map-controls button:hover { background: var(--amber-lt); color: var(--amber); }

        .speed-badge {
            position: absolute; bottom: 14px; left: 14px;
            background: rgba(255,255,255,0.95);
            border: 1px solid var(--border);
            border-radius: 8px;
            padding: 8px 14px;
            font-family: 'JetBrains Mono', monospace;
            font-size: 1rem; font-weight: 700;
            color: var(--amber);
            box-shadow: 0 2px 12px rgba(0,0,0,0.1);
            z-index: 10; display: flex; align-items: center; gap: 6px;
        }
        .speed-badge i { color: var(--mist); font-size: 0.75rem; }

        .map-legend {
            position: absolute; bottom: 14px; left: 50%; transform: translateX(-50%);
            background: rgba(255,255,255,0.95);
            border: 1px solid var(--border); border-radius: 8px;
            padding: 6px 12px; display: flex; gap: 14px;
            font-size: 0.68rem; color: var(--mist); z-index: 10;
            box-shadow: 0 2px 12px rgba(0,0,0,0.08);
            white-space: nowrap;
        }
        .leg-dot {
            width: 10px; height: 10px; border-radius: 50%;
            display: inline-block; margin-right: 4px; vertical-align: middle;
        }

        /* -- SIDEBAR PANELS --------------------------------- */
        .sidebar { display: flex; flex-direction: column; gap: 14px; }

        /* Vehicle status */
        .vehicle-row {
            display: flex; align-items: center; gap: 10px;
            padding: 10px 0;
            border-bottom: 1px solid var(--border);
        }
        .vehicle-row:last-child { border-bottom: none; }
        .v-icon {
            width: 36px; height: 36px; border-radius: 8px;
            background: var(--green-lt);
            display: flex; align-items: center; justify-content: center;
            color: var(--green); font-size: 1rem; flex-shrink: 0;
        }
        .v-icon.offline { background: var(--surface2); color: var(--mist); }
        .v-name { font-weight: 600; font-size: 0.88rem; }
        .v-meta { font-size: 0.72rem; color: var(--mist); font-family: 'JetBrains Mono', monospace; margin-top: 1px; }
        .v-badge {
            margin-left: auto; flex-shrink: 0;
            font-family: 'Barlow Condensed', sans-serif;
            font-size: 0.7rem; font-weight: 700; text-transform: uppercase;
            padding: 2px 8px; border-radius: 12px;
        }
        .v-badge.online  { background: var(--green-lt); color: var(--green); }
        .v-badge.offline { background: var(--surface2);  color: var(--mist); }

        /* Leaderboard */
        .lb-row {
            display: flex; align-items: center; gap: 10px;
            padding: 9px 0; border-bottom: 1px solid var(--border);
        }
        .lb-row:last-child { border-bottom: none; }
        .lb-pos {
            width: 26px; height: 26px; border-radius: 6px;
            background: var(--amber); color: #fff;
            font-family: 'JetBrains Mono', monospace; font-weight: 700; font-size: 0.8rem;
            display: flex; align-items: center; justify-content: center; flex-shrink: 0;
        }
        .lb-pos.p1 { background: #C9A227; }
        .lb-pos.p2 { background: #8C9BA0; }
        .lb-pos.p3 { background: #A0633A; }
        .lb-name { font-weight: 600; font-size: 0.85rem; flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .lb-sub  { font-size: 0.7rem; color: var(--mist); margin-top: 1px; }
        .lb-content { flex:1; overflow:hidden; position:relative; display:flex; align-items:center; height:100%; }
        /* Results ticker bar (last stage result / overall / on stage) */
        .leader-bar { display:flex; align-items:center; height:44px; background:#fff; border-bottom:1px solid var(--border); box-shadow:0 1px 6px rgba(0,0,0,.05); overflow:hidden; position:relative; z-index:90; }
        .leader-bar .lb-label { flex-shrink:0; height:100%; display:flex; align-items:center; padding:0 16px; font-family:'Barlow Condensed',sans-serif; font-weight:800; font-size:.85rem; letter-spacing:.08em; text-transform:uppercase; color:#fff; background:#C9A227; white-space:nowrap; }
        .leader-bar .lb-label-stage { background:var(--amber); }
        .leader-bar .lb-label-overall { background:#111318; }
        .leader-bar .lb-label-live { background:#D7263D; }
        .leader-bar .lb-content { padding-left:14px; }
        .leader-bar .lb-clock { flex-shrink:0; height:100%; display:flex; align-items:center; padding:0 16px; font-family:'JetBrains Mono',monospace; font-weight:700; font-size:.9rem; color:var(--heading); background:var(--surface2); border-left:1px solid var(--border); }
        .leader-bar .lb-loading { color:var(--mist); font-size:.85rem; }
        .leader-bar .lb-item { display:inline-flex; align-items:center; gap:8px; }
        .leader-bar .lb-pos { width:auto; min-width:30px; height:24px; padding:0 6px; border-radius:5px; font-size:.72rem; }
        .leader-bar .lb-pos.live { background:#D7263D; }
        .leader-bar .lb-pos.dnf { background:#6B7280; }
        .leader-bar .lb-flag { font-size:1rem; line-height:1; }
        .leader-bar .lb-car { font-family:'Barlow Condensed',sans-serif; font-weight:800; font-size:.95rem; color:var(--heading); }
        .leader-bar .lb-name { flex:none; font-weight:600; font-size:.9rem; color:var(--text); }
        .leader-bar .lb-time { font-size:.92rem; color:var(--green); }
        .leader-bar .lb-time.dnf { color:var(--mist); }
        .leader-bar .lb-gap { font-family:'JetBrains Mono',monospace; font-size:.78rem; color:var(--mist); }
        .leader-bar .lb-meta { font-size:.78rem; color:var(--mist); }
        .leader-bar .lb-sep { display:inline-block; width:1px; height:18px; background:var(--border); margin:0 4px; }
        .lb-scroll-inner { display:inline-flex; align-items:center; gap:22px; white-space:nowrap; will-change:transform; }
        .lb-scroll-inner.lb-run { animation:lbTicker 40s linear infinite; }
        .lb-scroll-inner:hover { animation-play-state:paused; }
        @keyframes lbTicker { 0%{transform:translateX(0)} 100%{transform:translateX(-50%)} }
        .lb-time {
            font-family: 'JetBrains Mono', monospace; font-weight: 700;
            font-size: 0.9rem; color: var(--green); flex-shrink: 0;
        }

        /* -- TIMES TABLE ------------------------------------ */
        .times-panel { margin-top: 14px; }
        .com-panel .panel-head { flex-wrap: wrap; gap: 8px; }
        .com-open { background: var(--red); color: #fff; border-radius: 999px; padding: 1px 9px; font-size: .72rem; letter-spacing: .02em; }
        .com-tools { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }
        .com-filters { display: flex; gap: 4px; flex-wrap: wrap; }
        .com-filters button { border: 1px solid var(--border); background: var(--surface); color: var(--text); border-radius: 999px; padding: 4px 10px; font: 600 .74rem 'Barlow', sans-serif; cursor: pointer; }
        .com-filters button.on { background: var(--heading); color: var(--surface); border-color: var(--heading); }
        #comSearch { border: 1px solid var(--border); border-radius: 6px; padding: 5px 8px; font: .8rem 'Barlow', sans-serif; width: 140px; background: var(--surface); color: var(--text); }
        .com-list { max-height: 420px; overflow-y: auto; }
        .com-row { display: grid; grid-template-columns: 34px 62px 1fr auto; gap: 10px; align-items: start; padding: 10px 14px; border-bottom: 1px solid var(--border); border-left: 4px solid transparent; }
        .com-row.open { background: #FFF6F5; }
        .com-row .ci { font-size: 1.1rem; text-align: center; padding-top: 2px; }
        .com-row .ct { font: .72rem 'JetBrains Mono', monospace; color: var(--mist); padding-top: 3px; }
        .com-row .cm { font-size: .84rem; line-height: 1.35; min-width: 0; overflow-wrap: anywhere; }
        .com-row .cm b { font-family: 'Barlow Condensed', sans-serif; font-size: .95rem; letter-spacing: .02em; }
        .com-row .cs { font-size: .72rem; color: var(--mist); margin-top: 3px; }
        .com-row .cs .done { color: var(--green); font-weight: 600; }
        .com-row .cs .wait { color: var(--red); font-weight: 700; }
        .com-row .ca { display: flex; gap: 4px; flex-wrap: wrap; justify-content: flex-end; }
        .com-row .ca button { border: 1px solid var(--border); background: var(--surface); color: var(--text); border-radius: 6px; padding: 4px 8px; font: 600 .72rem 'Barlow', sans-serif; cursor: pointer; white-space: nowrap; }
        .com-row .ca button.go { background: var(--green); color: #fff; border-color: var(--green); }
        .com-row.t-sos, .com-row.t-impact { border-left-color: var(--red); }
        .com-row.t-danger, .com-row.t-section_stopped { border-left-color: #F57F17; }
        .com-row.t-overtake { border-left-color: #1565C0; }
        .com-row.t-ok { border-left-color: var(--green); }
        .com-row.t-message { border-left-color: #6D28D9; }
        .com-row.t-rc { border-left-color: var(--mist); background: var(--surface2); }
        .com-empty { padding: 22px; text-align: center; color: var(--mist); font-size: .85rem; }
        @media (max-width: 640px) { .com-row { grid-template-columns: 28px 1fr; } .com-row .ct { grid-column: 2; order: -1; } .com-row .ca { grid-column: 1 / -1; justify-content: flex-start; } #comSearch { width: 100%; } }
        .times-table { width: 100%; border-collapse: collapse; }
        .times-table thead th {
            background: var(--surface2);
            font-family: 'Barlow Condensed', sans-serif;
            text-transform: uppercase; letter-spacing: 0.06em;
            font-size: 0.72rem; color: var(--mist); font-weight: 700;
            padding: 10px 14px; text-align: left;
            border-bottom: 2px solid var(--amber);
        }
        .times-table tbody td { padding: 10px 14px; border-bottom: 1px solid var(--border); }
        .times-table tbody tr:hover td { background: var(--amber-lt); }
        .mono { font-family: 'JetBrains Mono', monospace; }
        .badge-done { background: var(--green-lt); color: var(--green); padding: 2px 8px; border-radius: 10px; font-size: 0.72rem; font-weight: 700; font-family: 'Barlow Condensed', sans-serif; text-transform: uppercase; }
        .badge-pend { background: var(--surface2); color: var(--mist); padding: 2px 8px; border-radius: 10px; font-size: 0.72rem; font-weight: 700; font-family: 'Barlow Condensed', sans-serif; text-transform: uppercase; }

        /* -- ALERTS ----------------------------------------- */
        .alert-stack {
            position: fixed; top: 14px; right: 14px;
            z-index: 2000; display: flex; flex-direction: column; gap: 8px;
            max-width: 380px; width: calc(100% - 28px);
        }
        .alert-banner {
            background: var(--surface); border: 1px solid var(--border);
            border-left: 4px solid var(--green);
            border-radius: 10px; padding: 12px 14px;
            box-shadow: 0 4px 20px rgba(0,0,0,0.12);
            display: flex; gap: 10px; align-items: flex-start;
            animation: slideIn 0.2s ease-out;
        }
        .alert-banner.type-section_stopped,
        .alert-banner.type-sos { border-left-color: var(--red); }
        .alert-banner.type-overtake { border-left-color: var(--amber); }
        .alert-banner.type-danger   { border-left-color: #F57F17; }
        .alert-banner.type-ok       { border-left-color: var(--green); }
        .alert-banner.type-impact   { border-left-color: #6D28D9; background: #F5F3FF; }
        .alert-banner .alert-icon { font-size: 1.1rem; margin-top: 1px; color: var(--green); flex-shrink: 0; }
        .alert-banner.type-section_stopped .alert-icon,
        .alert-banner.type-sos .alert-icon { color: var(--red); }
        .alert-banner.type-overtake .alert-icon { color: var(--amber); }
        .alert-banner.type-danger .alert-icon   { color: #F57F17; }
        .alert-banner.type-ok .alert-icon       { color: var(--green); }
        .alert-banner.type-impact .alert-icon   { color: #6D28D9; }
        .alert-banner .alert-text { flex: 1; font-size: 0.82rem; line-height: 1.35; }
        .alert-banner .alert-time { font-family: 'JetBrains Mono', monospace; font-size: 0.68rem; color: var(--mist); margin-top: 3px; }
        .alert-banner .alert-dismiss { background: none; border: none; color: var(--mist); cursor: pointer; padding: 0 2px; font-size: 0.9rem; }
        .alert-banner .alert-dismiss:hover { color: var(--text); }
        @keyframes slideIn { from { opacity:0; transform:translateY(-8px); } to { opacity:1; transform:translateY(0); } }
        /* "Vibration" for SOS, impact and car stopped on stage: the card shakes until acknowledged */
        @keyframes rhShake { 0%,100%{transform:translateX(0)} 15%{transform:translateX(-7px)} 30%{transform:translateX(6px)} 45%{transform:translateX(-5px)} 60%{transform:translateX(4px)} 75%{transform:translateX(-2px)} }
        .alert-banner.rh-vibrate { animation: rhShake .55s ease-in-out infinite; }
        .alert-banner.rh-vibrate.type-section_stopped { border-left-color: #F2C200; background: #FFFBEA; }
        .alert-banner.rh-vibrate.type-section_stopped .alert-icon { color: #B58F00; }
        body.rh-screen-shake { animation: rhShake .45s ease-in-out 2; }

        /* -- MISC ------------------------------------------- */
        @keyframes pulse {
            0%,100% { opacity:1; transform:scale(1); }
            50% { opacity:0.5; transform:scale(1.3); }
        }
        .live-indicator {
            display: inline-block; width: 8px; height: 8px;
            background: var(--green); border-radius: 50%;
            animation: pulse 2s infinite; margin-right: 4px;
        }
        .live-indicator.red { background: var(--red); }

        /* DataTables overrides */
        #sectionTimesTable { color: var(--text); }
        .dataTables_wrapper .dataTables_filter input,
        .dataTables_wrapper .dataTables_length select {
            background: var(--surface2); color: var(--text);
            border: 1px solid var(--border); border-radius: 5px; padding: 4px 8px;
        }
        .dataTables_wrapper .dataTables_info,
        .dataTables_wrapper .dataTables_length,
        .dataTables_wrapper .dataTables_filter { color: var(--mist); font-size: 0.8rem; }
        .dataTables_wrapper .page-link { background: var(--surface); border-color: var(--border); color: var(--mist); }
        .dataTables_wrapper .page-item.active .page-link { background: var(--amber); border-color: var(--amber); color: #fff; }
        .dataTables_wrapper .page-item.disabled .page-link { background: var(--surface); color: var(--mist); }

        /* Mobile bottom nav */
        .bottom-nav {
            position: fixed; bottom: 0; left: 0; right: 0;
            background: var(--surface); border-top: 1px solid var(--border);
            display: none; justify-content: space-around;
            padding: 8px 4px; z-index: 200;
            box-shadow: 0 -2px 12px rgba(0,0,0,0.07);
        }
        .bottom-nav a {
            display: flex; flex-direction: column; align-items: center; gap: 3px;
            color: var(--mist); text-decoration: none;
            font-size: 9px; font-family: 'Barlow Condensed', sans-serif;
            font-weight: 600; text-transform: uppercase; letter-spacing: 0.04em;
            flex: 1; padding: 4px 0;
        }
        .bottom-nav a i { font-size: 18px; }
        .bottom-nav a.active { color: var(--amber); }

        @media (max-width: 768px) {
            .topbar-nav { display: none; }
            .bottom-nav { display: flex; }
            .stat-tile .tile-value { font-size: 1.5rem; }
            .page-wrap { padding: 12px 12px 80px; }
        }

        /* Refresh FAB */
        .fab {
            position: fixed; bottom: 72px; right: 16px;
            width: 46px; height: 46px; border-radius: 50%;
            background: var(--amber); color: #fff; border: none;
            box-shadow: 0 4px 16px rgba(217,131,30,0.4);
            display: flex; align-items: center; justify-content: center;
            font-size: 1rem; cursor: pointer; z-index: 150;
            transition: all 0.2s;
        }
        .fab:hover { transform: scale(1.08); }
        @media (min-width: 769px) { .fab { bottom: 20px; } }
    .alert-coords {
    font-size: 0.75rem;
    color: rgba(255,255,255,0.85);
    margin-top: 3px;
}
.alert-coords i { margin-right: 3px; }
.car-number-label {
    background: #111318;
    color: #fff !important;
    padding: 2px 6px;
    border-radius: 4px;
    border: 2px solid #D9831E;
    font-weight: bold !important;
    white-space: nowrap;
}
.car-number-label {
    background: #111318;
    color: #fff !important;
    padding: 2px 6px;
    border-radius: 4px;
    border: 2px solid #D9831E;
    font-weight: bold !important;
    white-space: nowrap;
}

        .finish-stack{position:fixed;bottom:80px;right:16px;z-index:1900;display:flex;flex-direction:column-reverse;gap:10px;max-width:380px;width:calc(100vw - 32px);pointer-events:none;}
        .finish-card{background:#111318;border:1px solid rgba(255,255,255,.12);border-radius:12px;overflow:hidden;box-shadow:0 8px 32px rgba(0,0,0,.45);animation:fcIn .35s cubic-bezier(.34,1.56,.64,1) both;pointer-events:auto;position:relative;}
        .finish-card.is-dnf{border-color:rgba(215,38,61,.5);}.finish-card.is-pen{border-color:rgba(245,127,23,.5);}
        @keyframes fcIn{from{opacity:0;transform:translateX(40px) scale(.95)}to{opacity:1;transform:none}}
        @keyframes fcOut{to{opacity:0;transform:translateX(40px) scale(.95);max-height:0;margin:0;padding:0}}
        .finish-card.removing{animation:fcOut .3s ease-in forwards;}
        .fc-band{padding:7px 14px 6px;display:flex;align-items:center;gap:8px;font-family:"Barlow Condensed",sans-serif;font-size:.75rem;font-weight:800;text-transform:uppercase;letter-spacing:.08em;}
        .fc-band.done{background:#D9831E;color:#fff;}.fc-band.dnf{background:#D7263D;color:#fff;}.fc-band.pen{background:#F57F17;color:#fff;}.fc-band.notio{background:#6B7280;color:#fff;}
        .fc-body{display:grid;grid-template-columns:60px 1fr;padding:12px 14px 10px;}
        .fc-pos{display:flex;flex-direction:column;align-items:center;justify-content:center;gap:4px;padding-right:12px;border-right:1px solid rgba(255,255,255,.1);}
        .fc-pos-num{font-family:"Barlow Condensed",sans-serif;font-size:1.9rem;font-weight:900;line-height:1;color:#D9831E;}
        .fc-pos-num.p1{color:#C9A227;}.fc-pos-num.p2{color:#8C9BA0;}.fc-pos-num.p3{color:#A0633A;}
        .fc-pos-label{font-family:"Barlow Condensed",sans-serif;font-size:.6rem;font-weight:700;text-transform:uppercase;letter-spacing:.1em;color:rgba(255,255,255,.45);}
        .fc-car{font-family:"JetBrains Mono",monospace;font-size:.72rem;font-weight:700;color:rgba(255,255,255,.55);margin-top:4px;}
        .fc-info{padding-left:12px;}
        .fc-driver{font-family:"Barlow Condensed",sans-serif;font-size:1.05rem;font-weight:800;color:#fff;text-transform:uppercase;letter-spacing:.03em;line-height:1.15;}
        .fc-codriver{font-size:.72rem;color:rgba(255,255,255,.55);margin-top:1px;}
        .fc-vehicle{font-family:"Barlow Condensed",sans-serif;font-size:.7rem;font-weight:600;color:rgba(255,255,255,.4);text-transform:uppercase;letter-spacing:.05em;margin-top:3px;}
        .fc-time-row{display:flex;align-items:baseline;justify-content:space-between;padding:8px 14px 6px;background:rgba(255,255,255,.04);border-top:1px solid rgba(255,255,255,.08);}
        .fc-stage-time{font-family:"JetBrains Mono",monospace;font-size:1.6rem;font-weight:700;color:#D9831E;line-height:1;}
        .fc-stage-time.is-leader{color:#C9A227;}
        .fc-gap{font-family:"JetBrains Mono",monospace;font-size:.8rem;font-weight:600;color:#D7263D;text-align:right;}
        .fc-gap.is-leader{color:#1E9E5A;}
        .fc-speed-row{display:flex;gap:14px;padding:5px 14px 8px;background:rgba(255,255,255,.04);}
        .fc-speed-item{font-family:"JetBrains Mono",monospace;font-size:.68rem;color:rgba(255,255,255,.5);}
        .fc-speed-item strong{color:rgba(255,255,255,.8);font-size:.75rem;}
        .fc-progress{height:3px;background:rgba(255,255,255,.08);}
        .fc-progress-bar{height:3px;background:#D9831E;transition:width linear;}
        .finish-card.is-dnf .fc-progress-bar{background:#D7263D;}.finish-card.is-pen .fc-progress-bar{background:#F57F17;}
        .fc-dismiss{position:absolute;top:6px;right:8px;background:none;border:none;color:rgba(255,255,255,.35);cursor:pointer;font-size:.85rem;padding:2px 4px;transition:color .15s;}
        .fc-dismiss:hover{color:#fff;}
        /* ticker styles defined below in TV BROADCAST TICKER block */

        /* ══ PROFESSIONAL RALLY TIMING — complete styles ══════════════ */

        /* flag + class badge */
        .drv-flag { font-size: 1rem; line-height: 1; }
        .class-badge {
            display: inline-block;
            padding: 1px 6px; border-radius: 4px;
            font-family: 'Barlow Condensed', sans-serif;
            font-size: 0.62rem; font-weight: 800;
            text-transform: uppercase; letter-spacing: 0.08em;
            background: rgba(217,131,30,0.2); color: #D9831E;
            border: 1px solid rgba(217,131,30,0.4);
            vertical-align: middle; margin-left: 4px;
        }
        .class-badge.nrc  { background:rgba(30,158,90,0.2); color:#1E9E5A; border-color:rgba(30,158,90,0.4); }
        .class-badge.nrc2 { background:rgba(59,130,246,0.2); color:#60a5fa; border-color:rgba(59,130,246,0.4); }
        .class-badge.nrc3 { background:rgba(168,85,247,0.2); color:#c084fc; border-color:rgba(168,85,247,0.4); }
        .class-badge.wrc  { background:rgba(217,131,30,0.2); color:#D9831E; border-color:rgba(217,131,30,0.4); }
        .class-badge.src  { background:rgba(215,38,61,0.2);  color:#D7263D; border-color:rgba(215,38,61,0.4); }

        /* position-change arrow */
        .pos-arrow { font-size: 0.65rem; font-weight: 700; margin-left: 3px; }
        .pos-arrow.up   { color: #1E9E5A; }
        .pos-arrow.down { color: #D7263D; }

        /* ── finish-stack (notification cards) ─────────────────────── */
        .finish-stack {
            position: fixed !important;
            bottom: 50px !important;
            right: 16px !important;
            z-index: 1900 !important;
            display: flex !important;
            flex-direction: column-reverse;
            gap: 10px;
            max-width: 360px;
            width: calc(100vw - 32px);
            pointer-events: none;
        }
        @media (max-width: 768px) {
            .finish-stack { bottom: 100px !important; max-width: calc(100vw - 32px); }
        }

        .finish-card {
            background: #0f1114;
            border: 1px solid rgba(255,255,255,0.1);
            border-radius: 10px;
            overflow: hidden;
            box-shadow: 0 12px 40px rgba(0,0,0,0.6);
            animation: fcIn 0.4s cubic-bezier(0.34,1.56,0.64,1) both;
            pointer-events: auto;
            position: relative;
        }
        .finish-card.is-dnf { border-color: rgba(215,38,61,0.45); }
        .finish-card.is-pen { border-color: rgba(245,127,23,0.45); }
        @keyframes fcIn  { from { opacity:0; transform:translateX(50px) scale(0.94); } to { opacity:1; transform:none; } }
        @keyframes fcOut { to   { opacity:0; transform:translateX(50px) scale(0.94); max-height:0; margin:0; } }
        .finish-card.removing { animation: fcOut 0.3s ease-in forwards; }

        /* colour band */
        .fc-band {
            padding: 6px 12px;
            display: flex; align-items: center; gap: 8px;
            font-family: 'Barlow Condensed', sans-serif;
            font-size: 0.72rem; font-weight: 800;
            text-transform: uppercase; letter-spacing: 0.08em;
        }
        .fc-band.done  { background: #C97A1A; color: #fff; }
        .fc-band.dnf   { background: #B91C1C; color: #fff; }
        .fc-band.pen   { background: #d97706; color: #fff; }
        .fc-band.notio { background: #4B5563; color: #fff; }

        /* body grid */
        .fc-body {
            display: grid;
            grid-template-columns: 56px 1fr;
            padding: 10px 12px 8px;
        }
        .fc-pos {
            display: flex; flex-direction: column;
            align-items: center; justify-content: center; gap: 3px;
            padding-right: 10px;
            border-right: 1px solid rgba(255,255,255,0.08);
        }
        .fc-pos-num {
            font-family: 'Barlow Condensed', sans-serif;
            font-size: 1.8rem; font-weight: 900; line-height: 1;
            color: #D9831E;
        }
        .fc-pos-num.p1 { color: #C9A227; }
        .fc-pos-num.p2 { color: #94A3B8; }
        .fc-pos-num.p3 { color: #a16207; }
        .fc-pos-label {
            font-size: 0.55rem; font-weight: 700;
            text-transform: uppercase; letter-spacing: 0.1em;
            color: rgba(255,255,255,0.35);
        }
        .fc-car-num {
            font-family: 'JetBrains Mono', monospace;
            font-size: 0.68rem; color: rgba(255,255,255,0.45);
            margin-top: 2px;
        }

        /* driver info */
        .fc-info { padding-left: 10px; }
        .fc-driver-row {
            display: flex; align-items: center; gap: 6px; flex-wrap: wrap;
        }
        .fc-driver {
            font-family: 'Barlow Condensed', sans-serif;
            font-size: 1rem; font-weight: 800;
            color: #fff; text-transform: uppercase; letter-spacing: 0.03em;
        }
        .fc-codriver {
            font-size: 0.7rem; color: rgba(255,255,255,0.5);
            margin-top: 2px; font-style: italic;
        }
        .fc-team {
            font-family: 'Barlow Condensed', sans-serif;
            font-size: 0.65rem; font-weight: 600;
            color: rgba(255,255,255,0.35); text-transform: uppercase;
            margin-top: 2px; letter-spacing: 0.04em;
        }

        /* time row */
        .fc-time-row {
            display: flex; align-items: baseline;
            justify-content: space-between;
            padding: 7px 12px 5px;
            background: rgba(255,255,255,0.03);
            border-top: 1px solid rgba(255,255,255,0.07);
        }
        .fc-stage-time {
            font-family: 'JetBrains Mono', monospace;
            font-size: 1.5rem; font-weight: 700;
            color: #D9831E; line-height: 1;
        }
        .fc-stage-time.is-leader { color: #C9A227; }
        .fc-gap-col { text-align: right; }
        .fc-gap {
            font-family: 'JetBrains Mono', monospace;
            font-size: 0.75rem; font-weight: 600; color: #ef4444;
        }
        .fc-gap.is-leader { color: #22c55e; font-size: 0.8rem; }
        .fc-finishers {
            font-size: 0.6rem; color: rgba(255,255,255,0.3);
            margin-top: 2px;
        }
        .fc-speed-row {
            display: flex; gap: 12px;
            padding: 4px 12px 7px;
            background: rgba(255,255,255,0.03);
        }
        .fc-speed-item {
            font-family: 'JetBrains Mono', monospace;
            font-size: 0.65rem; color: rgba(255,255,255,0.4);
        }
        .fc-speed-item strong { color: rgba(255,255,255,0.75); font-size: 0.72rem; }

        /* countdown bar */
        .fc-progress { height: 2px; background: rgba(255,255,255,0.07); }
        .fc-progress-bar { height: 2px; background: #C97A1A; transition: width linear; }
        .finish-card.is-dnf .fc-progress-bar { background: #B91C1C; }
        .finish-card.is-pen .fc-progress-bar { background: #d97706; }

        /* dismiss */
        .fc-dismiss {
            position: absolute; top: 5px; right: 7px;
            background: none; border: none;
            color: rgba(255,255,255,0.25); cursor: pointer;
            font-size: 0.8rem; padding: 2px 4px; transition: color 0.15s;
        }
        .fc-dismiss:hover { color: #fff; }

        /* ── STAGE TICKER (bottom) ──────────────────────────────── */
        /* ══ TV BROADCAST TICKER ══════════════════════════════════════ */
        .stage-ticker {
            position: fixed !important;
            bottom: 0 !important; left: 0 !important; right: 0 !important;
            background: #0a0c0f;
            border-top: 3px solid #C9A227;
            z-index: 9998 !important;
            display: none;
            align-items: stretch;
            height: 42px;
            overflow: hidden;
        }
        .stage-ticker.visible { display: flex !important; }

        /* LEFT: sport brand block */
        .ticker-brand {
            display: flex; align-items: center; gap: 0;
            flex-shrink: 0; height: 100%;
        }
        .ticker-sport {
            background: #C9A227;
            color: #0a0c0f;
            font-family: 'Barlow Condensed', sans-serif;
            font-size: 0.72rem; font-weight: 900;
            text-transform: uppercase; letter-spacing: 0.14em;
            padding: 0 14px; height: 100%;
            display: flex; align-items: center; gap: 7px;
            white-space: nowrap;
        }
        .ticker-sport i { font-size: 0.85rem; }
        .ticker-label {
            background: #1a1d24;
            color: #C9A227;
            font-family: 'Barlow Condensed', sans-serif;
            font-size: 0.65rem; font-weight: 800;
            text-transform: uppercase; letter-spacing: 0.14em;
            padding: 0 14px; height: 100%;
            display: flex; align-items: center;
            border-right: 1px solid rgba(201,162,39,0.3);
            white-space: nowrap; flex-shrink: 0;
        }

        /* LIVE CLOCK */
        .ticker-clock {
            background: #0a0c0f;
            border-right: 1px solid rgba(255,255,255,0.08);
            color: rgba(255,255,255,0.5);
            font-family: 'JetBrains Mono', monospace;
            font-size: 0.68rem; font-weight: 600;
            padding: 0 12px; height: 100%;
            display: flex; align-items: center;
            white-space: nowrap; flex-shrink: 0;
            letter-spacing: 0.05em;
        }

        /* SCROLL TRACK */
        .ticker-scroll { flex: 1; overflow: hidden; position: relative; height: 100%; }
        .ticker-inner {
            display: inline-flex; align-items: center; gap: 0;
            height: 100%;
            white-space: nowrap;
            will-change: transform;
        }

        /* ITEMS */
        .ticker-item {
            display: inline-flex; align-items: center; gap: 0;
            font-family: 'JetBrains Mono', monospace;
            font-size: 0.72rem; color: rgba(255,255,255,0.85);
            flex-shrink: 0; height: 100%;
        }
        .ticker-item .ti-pos {
            display: inline-flex; align-items: center; justify-content: center;
            width: 32px; height: 100%;
            font-family: 'Barlow Condensed', sans-serif;
            font-size: 0.85rem; font-weight: 900;
            color: rgba(255,255,255,0.4);
        }
        .ticker-item .ti-pos.p1 { color: #C9A227; background: rgba(201,162,39,0.12); }
        .ticker-item .ti-pos.p2 { color: #94A3B8; }
        .ticker-item .ti-pos.p3 { color: #cd7f32; }
        .ticker-item .ti-flag { font-size: 1rem; margin: 0 4px; line-height:1; }
        .ticker-item .ti-car {
            color: rgba(255,255,255,0.35);
            font-size: 0.62rem; margin-right: 5px;
        }
        .ticker-item .ti-name {
            color: #fff; font-weight: 700;
            font-family: 'Barlow Condensed', sans-serif;
            font-size: 0.85rem; text-transform: uppercase;
            letter-spacing: 0.03em; margin-right: 8px;
        }
        .ticker-item .ti-time {
            color: #C9A227; font-weight: 700; font-size: 0.78rem;
        }
        .ticker-item .ti-gap {
            color: #ef4444; font-size: 0.65rem;
            margin-left: 4px;
        }
        .ticker-item .ti-gap.lead { color: #22c55e; }
        .ticker-item .ti-dnf { color: #ef4444; font-weight: 700; }

        /* separator diamond */
        .ticker-sep {
            display: inline-flex; align-items: center;
            padding: 0 16px; color: rgba(255,255,255,0.12);
            font-size: 0.6rem; flex-shrink: 0;
        }

        /* ── STANDINGS PANEL ─────────────────────────────────────── */
        .standings-overlay {
            position: fixed; inset: 0; z-index: 2500;
            background: rgba(0,0,0,0.7);
            display: none; align-items: flex-start; justify-content: flex-end;
        }
        .standings-overlay.open { display: flex; }
        .standings-panel {
            background: #0f1114; width: 420px; max-width: 100vw;
            height: 100vh; overflow-y: auto;
            border-left: 1px solid rgba(255,255,255,0.1);
            display: flex; flex-direction: column;
            animation: panelIn 0.3s cubic-bezier(0.34,1.20,0.64,1) both;
        }
        @keyframes panelIn { from { transform: translateX(100%); } to { transform: none; } }
        .sp-header {
            padding: 16px 20px 12px;
            background: #C97A1A;
            display: flex; align-items: center; justify-content: space-between;
            flex-shrink: 0;
        }
        .sp-title {
            font-family: 'Barlow Condensed', sans-serif;
            font-size: 1rem; font-weight: 900;
            text-transform: uppercase; letter-spacing: 0.1em; color: #fff;
        }
        .sp-close {
            background: none; border: none; color: rgba(255,255,255,0.7);
            cursor: pointer; font-size: 1.1rem; padding: 4px 6px;
            transition: color 0.15s;
        }
        .sp-close:hover { color: #fff; }
        .sp-body { padding: 12px 16px; flex: 1; }
        .sp-row {
            display: grid;
            grid-template-columns: 36px 32px 1fr auto;
            align-items: center; gap: 8px;
            padding: 8px 10px;
            border-radius: 8px;
            margin-bottom: 4px;
            background: rgba(255,255,255,0.03);
            border: 1px solid rgba(255,255,255,0.06);
            transition: background 0.15s;
        }
        .sp-row:hover { background: rgba(255,255,255,0.07); }
        .sp-row.sp-p1 { background: rgba(201,162,39,0.1); border-color: rgba(201,162,39,0.3); }
        .sp-row.sp-dnf { opacity: 0.55; }
        .sp-pos {
            font-family: 'Barlow Condensed', sans-serif;
            font-size: 1.2rem; font-weight: 900; color: #D9831E;
            text-align: center;
        }
        .sp-pos.p1 { color: #C9A227; }
        .sp-pos.p2 { color: #94A3B8; }
        .sp-pos.p3 { color: #a16207; }
        .sp-car {
            font-family: 'JetBrains Mono', monospace;
            font-size: 0.75rem; color: rgba(255,255,255,0.4);
            text-align: center;
        }
        .sp-driver { min-width: 0; }
        .sp-dname {
            font-family: 'Barlow Condensed', sans-serif;
            font-size: 0.9rem; font-weight: 800;
            color: #fff; text-transform: uppercase;
            white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
        }
        .sp-dmeta {
            font-size: 0.62rem; color: rgba(255,255,255,0.4);
            margin-top: 1px;
        }
        .sp-time { text-align: right; }
        .sp-total {
            font-family: 'JetBrains Mono', monospace;
            font-size: 0.82rem; font-weight: 700; color: #D9831E;
        }
        .sp-total.leader { color: #C9A227; }
        .sp-gap {
            font-family: 'JetBrains Mono', monospace;
            font-size: 0.65rem; color: rgba(255,255,255,0.4);
            margin-top: 2px; text-align: right;
        }
        .sp-stages {
            font-size: 0.6rem; color: rgba(255,255,255,0.3);
            text-align: right; margin-top: 1px;
        }
        .sp-loading {
            text-align: center; color: rgba(255,255,255,0.35);
            padding: 40px; font-family: 'Barlow Condensed', sans-serif;
            font-size: 0.85rem;
        }

        /* standings nav button */
        .standings-btn {
            display: inline-flex; align-items: center; gap: 5px;
            background: rgba(201,162,39,0.15);
            border: 1px solid rgba(201,162,39,0.35);
            border-radius: 6px;
            color: #C9A227;
            padding: 5px 12px;
            font-family: 'Barlow Condensed', sans-serif;
            font-size: 0.78rem; font-weight: 700;
            text-transform: uppercase; letter-spacing: 0.06em;
            cursor: pointer; transition: background 0.15s;
            text-decoration: none;
        }
        .standings-btn:hover { background: rgba(201,162,39,0.25); }

        [hidden]{display:none!important}</style>

<script src="assets/rally-car-icon.js"></script>
<style>
/* ── Control-room layout: dark bars, full-screen satellite map, floating panels ── */
:root{--ops-bg:#0b1220;--ops-panel:rgba(16,22,34,.88);--ops-panel2:#151d2c;--ops-line:rgba(120,160,220,.22);--ops-text:#e6ebf2;--ops-mut:#8b97a8;--ops-blue:#2f7de1;--ops-green:#22c55e;--ops-red:#e11d2e;--ops-yellow:#facc15}
body{background:var(--ops-bg);color:var(--ops-text)}
.ops-top{position:sticky;top:0;z-index:1100;display:flex;align-items:center;gap:10px;height:52px;padding:0 12px;background:#070c16;border-bottom:1px solid var(--ops-line);font-family:'Barlow Condensed',sans-serif}
.ops-brand img{height:30px;width:auto;display:block;filter:brightness(1.05)}
.ops-btn{display:inline-flex;align-items:center;gap:6px;height:32px;padding:0 12px;border-radius:6px;border:1px solid var(--ops-line);background:#111a2a;color:var(--ops-text);font:700 .82rem 'Barlow Condensed',sans-serif;letter-spacing:.06em;text-transform:uppercase;text-decoration:none;cursor:pointer;white-space:nowrap}
.ops-btn:hover{background:#1a263b;color:#fff}
.ops-red{background:var(--ops-red);border-color:#ff4d5e;color:#fff}.ops-red:hover{background:#c40f1f}
.ops-out{background:#3b0d12;border-color:#7a1f28;color:#ffb3ba}
.ops-menu{position:relative}
.ops-menu-pop{display:none;position:absolute;top:40px;left:0;width:270px;max-height:calc(100vh - 70px);overflow:auto;background:#0f1726;border:1px solid var(--ops-line);border-radius:10px;padding:6px;box-shadow:0 14px 40px rgba(0,0,0,.55);z-index:1200}
.ops-menu-pop.open{display:block}
.ops-menu-pop a{display:flex;align-items:center;gap:10px;padding:8px 10px;border-radius:6px;color:#cdd6e3;text-decoration:none;font:600 .92rem 'Barlow',sans-serif}
.ops-menu-pop a i{width:16px;text-align:center;color:#6fa8ff}
.ops-menu-pop a:hover,.ops-menu-pop a.active{background:#1a263b;color:#fff}
.ops-event{height:32px;max-width:230px;padding:0 8px;border-radius:6px;border:1px solid var(--ops-line);background:#111a2a;color:var(--ops-text);font:600 .85rem 'Barlow',sans-serif}
.ops-tabs{display:flex;gap:4px;flex:1;min-width:0;overflow-x:auto;scrollbar-width:none}
.ops-tabs::-webkit-scrollbar{display:none}
.ops-tab{flex:none;height:28px;padding:0 11px;border-radius:5px;border:1px solid var(--ops-line);background:#101828;color:#aab6c6;font:700 .78rem 'Barlow Condensed',sans-serif;letter-spacing:.05em;text-transform:uppercase;cursor:pointer;white-space:nowrap}
.ops-tab:hover{color:#fff;border-color:#4b82d0}
.ops-tab.on{background:var(--ops-blue);border-color:#5b9cf0;color:#fff}
.ops-tab .dot{display:inline-block;width:7px;height:7px;border-radius:50%;background:var(--ops-green);margin-right:5px;vertical-align:1px;animation:pulse 1.6s infinite}
.ops-right{display:flex;align-items:center;gap:8px;flex:none}
.ops-clock{display:grid;grid-template-columns:auto auto;column-gap:6px;font-size:.66rem;line-height:1.15;color:var(--ops-mut);text-transform:uppercase;letter-spacing:.05em}
.ops-clock b{font:700 .8rem 'JetBrains Mono',monospace;color:#9ee6b0;letter-spacing:0}
.ops-status{font:600 .74rem 'Barlow',sans-serif;color:var(--ops-mut);white-space:nowrap}
/* LIVE ticker */
.leader-bar{height:34px;background:#0d1422;border-bottom:1px solid var(--ops-line);box-shadow:none;z-index:1000;position:sticky;top:52px}
.ops-live{flex:none;height:100%;display:flex;align-items:center;gap:6px;padding:0 12px;background:var(--ops-red);color:#fff;font:800 .85rem 'Barlow Condensed',sans-serif;letter-spacing:.1em}
.leader-bar .lb-label{background:#1b2537 !important;color:#cfe0ff;font-size:.76rem;padding:0 10px}
.leader-bar .lb-label-live{background:#5a0f17 !important;color:#ffd0d5}
.leader-bar .lb-car,.leader-bar .lb-name{color:#f1f5fb}
.leader-bar .lb-time{color:#7ee2a0}.leader-bar .lb-gap,.leader-bar .lb-meta,.leader-bar .lb-loading{color:var(--ops-mut)}
.leader-bar .lb-sep{background:var(--ops-line)}
.leader-bar .lb-clock{background:#0a101b;color:#e6ebf2;border-left:1px solid var(--ops-line);font-size:.82rem}
/* Map stage */
.ops-stage{position:relative;height:calc(100vh - 86px);min-height:520px;background:#000}
.ops-stage #map{position:absolute;inset:0;height:100% !important;min-height:0 !important;border-radius:0}
#kml-legend,#kml-stage-legend{display:none !important}
.ops-cards{position:absolute;left:12px;top:12px;z-index:6;width:340px;max-height:calc(100% - 70px);overflow:auto;display:flex;flex-direction:column;gap:10px;scrollbar-width:thin}
.ops-card{background:var(--ops-panel);backdrop-filter:blur(6px);border:1px solid var(--ops-line);border-radius:8px;padding:10px 12px;color:var(--ops-text);font-family:'Barlow',sans-serif;box-shadow:0 8px 24px rgba(0,0,0,.4);cursor:pointer;position:relative}
.ops-card:hover{border-color:#4b82d0}
.ops-card.sel{border-color:var(--ops-blue);box-shadow:0 0 0 1px var(--ops-blue),0 8px 24px rgba(0,0,0,.4)}
.ops-card .c-x{position:absolute;right:6px;top:4px;background:none;border:0;color:var(--ops-mut);font-size:1rem;cursor:pointer;padding:2px 6px}
.ops-card .c-ev{font-size:.62rem;text-transform:uppercase;letter-spacing:.06em;color:var(--ops-mut);padding-right:20px}
.ops-card .c-ss{font:800 1rem 'Barlow Condensed',sans-serif;letter-spacing:.03em;margin-top:1px}
.ops-card .c-ss small{font:600 .72rem 'Barlow',sans-serif;color:var(--ops-mut);margin-left:6px}
.ops-card .c-leg{font-size:.66rem;text-transform:uppercase;letter-spacing:.06em;color:#9fb0c6;margin-top:2px}
.ops-card .c-row{display:flex;justify-content:space-between;align-items:flex-end;margin-top:8px;gap:8px}
.ops-card .c-lbl{font-size:.6rem;text-transform:uppercase;letter-spacing:.06em;color:var(--ops-mut)}
.ops-card .c-st{font:800 .95rem 'Barlow Condensed',sans-serif;letter-spacing:.05em;text-transform:uppercase}
.ops-card .st-run{color:var(--ops-green)}.ops-card .st-up{color:var(--ops-yellow)}.ops-card .st-due{color:#fb923c}.ops-card .st-done{color:#93c5fd}
.ops-card .c-clk{font:700 1.25rem 'JetBrains Mono',monospace;text-align:right;color:#fff}
.ops-card .c-cnt{display:flex;gap:10px;margin-top:6px;font-size:.72rem;color:#b9c4d3}
.ops-card .c-cnt b{color:#fff;font-family:'JetBrains Mono',monospace}
.ops-card .c-bar{height:3px;background:#24314a;border-radius:2px;margin-top:7px;overflow:hidden}.ops-card .c-bar i{display:block;height:100%;background:var(--ops-green)}
.ops-side{position:absolute;right:12px;top:12px;z-index:6;width:300px;max-height:calc(100% - 70px);display:flex;flex-direction:column;background:var(--ops-panel);backdrop-filter:blur(6px);border:1px solid var(--ops-line);border-radius:8px;overflow:hidden;box-shadow:0 8px 24px rgba(0,0,0,.45)}
.ops-side-head{position:relative;background:linear-gradient(180deg,#b3121f,#7d0c16);padding:10px 34px 9px 12px;text-align:center}
.ops-side-ev{font:800 .95rem 'Barlow Condensed',sans-serif;text-transform:uppercase;letter-spacing:.04em;color:#fff;line-height:1.15}
.ops-side-date{font-size:.68rem;color:#ffd6da;margin-top:2px;text-transform:uppercase;letter-spacing:.06em}
.ops-x{position:absolute;right:6px;top:8px;background:none;border:0;color:#ffd6da;cursor:pointer}
.ops-side.min .ops-side-body,.ops-side.min .ops-side-tabs{display:none}.ops-side.min .ops-x i{transform:rotate(180deg)}
.ops-side-tabs{display:flex;border-bottom:1px solid var(--ops-line)}
.ops-side-tabs button{flex:1;background:#0f1726;border:0;color:var(--ops-mut);padding:7px 0;font:700 .76rem 'Barlow Condensed',sans-serif;letter-spacing:.06em;text-transform:uppercase;cursor:pointer}
.ops-side-tabs button.on{color:#fff;background:#18233a;box-shadow:inset 0 -2px 0 var(--ops-blue)}
.ops-side-body{overflow:auto;flex:1;min-height:0}
.ops-empty{color:var(--ops-mut);text-align:center;padding:18px 0;font-size:.85rem}
.ops-side .vehicle-row{display:flex;align-items:center;gap:8px;padding:6px 10px;border-bottom:1px solid rgba(255,255,255,.06);cursor:pointer}
.ops-side .vehicle-row:hover{background:rgba(47,125,225,.14)}
.ops-side .v-sq{flex:none;width:16px;height:16px;border-radius:3px;background:#4b5563;box-shadow:inset 0 0 0 1px rgba(0,0,0,.35)}
.ops-side .v-num{flex:none;min-width:30px;text-align:center;font:800 .8rem 'JetBrains Mono',monospace;color:#0b1220;background:#e6ebf2;border-radius:3px;padding:1px 3px}
.ops-side .vehicle-row.off .v-num{background:#3a4456;color:#c9d1dc}
.ops-side .v-main{flex:1;min-width:0}
.ops-side .v-name{font:700 .8rem 'Barlow',sans-serif;color:#f1f5fb;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.ops-side .v-meta{font:500 .62rem 'JetBrains Mono',monospace;color:var(--ops-mut);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.ops-side .v-spd{flex:none;font:700 .82rem 'JetBrains Mono',monospace;color:#9ee6b0;text-align:right}
.ops-side .v-spd small{display:block;font-size:.55rem;color:var(--ops-mut);font-family:'Barlow',sans-serif}
.ops-side .v-spd.off{color:var(--ops-mut);font-size:.66rem}
.ops-side #leaderboard{padding:8px;color:var(--ops-text)}
.ops-side #leaderboard table{color:var(--ops-text)}
.ops-side #leaderboard thead tr{background:#18233a !important}
.ops-side #leaderboard tr{border-bottom-color:rgba(255,255,255,.07) !important}
.ops-side #leaderboard select,.ops-side #leaderboard [data-lbmode]{background:#111a2a !important;color:#e6ebf2 !important;border-color:var(--ops-line) !important}
.ops-side #leaderboard [data-lbmode][style*="rally-orange"]{background:var(--ops-blue) !important}
.ops-stage .map-controls{position:absolute;right:322px;top:12px;bottom:auto;height:auto;box-shadow:0 8px 24px rgba(0,0,0,.4);z-index:6;background:var(--ops-panel);border:1px solid var(--ops-line);border-radius:8px;overflow:hidden;display:flex;flex-direction:column}
.ops-stage .map-controls button{background:transparent;color:#cdd6e3;border:0;border-bottom:1px solid var(--ops-line);width:36px;height:34px;cursor:pointer}
.ops-stage .map-controls button:hover{background:#1a263b;color:#fff}
.ops-legend{position:absolute;left:12px;bottom:40px;z-index:5;display:flex;flex-wrap:wrap;gap:4px 12px;max-width:calc(100% - 380px);background:var(--ops-panel);border:1px solid var(--ops-line);border-radius:6px;padding:5px 9px;font:600 10.5px Barlow,system-ui,sans-serif;color:#cdd6e3}
.ops-strip{position:absolute;left:50%;bottom:8px;transform:translateX(-50%);z-index:6;display:flex;gap:14px;align-items:center;white-space:nowrap;background:rgba(7,12,22,.9);border:1px solid var(--ops-line);border-radius:6px;padding:4px 12px;font:600 .7rem 'JetBrains Mono',monospace;color:var(--ops-mut)}
.ops-strip b{color:#e6ebf2}
/* times table below the map, dark */
.page-wrap{max-width:none;padding:14px 12px 90px}
.page-wrap .panel{background:#0f1726;border:1px solid var(--ops-line);color:var(--ops-text)}
.page-wrap .panel-head{border-bottom:1px solid var(--ops-line);background:#111a2a}
.page-wrap .panel-title{color:#e6ebf2}.page-wrap .panel-title i{color:#6fa8ff}
.times-table thead th{background:#111a2a;color:var(--ops-mut);border-bottom-color:var(--ops-blue)}
.times-table tbody td{border-bottom-color:rgba(255,255,255,.06);color:#dbe3ee}
.times-table tbody tr:hover td{background:#16223a}
.page-wrap .dataTables_wrapper,.page-wrap .dataTables_wrapper label,.page-wrap .dataTables_info,.page-wrap .dataTables_paginate a{color:var(--ops-mut) !important}
.page-wrap .dataTables_wrapper input,.page-wrap .dataTables_wrapper select{background:#111a2a;color:#e6ebf2;border:1px solid var(--ops-line)}
.page-wrap .page-link{background:#111a2a;border-color:var(--ops-line);color:#cdd6e3}
.page-wrap .page-item.active .page-link{background:var(--ops-blue);border-color:var(--ops-blue)}
.fab{display:none}
@media (max-width: 1000px){
  .ops-top{height:auto;flex-wrap:wrap;padding:6px 8px;row-gap:6px}
  .ops-tabs{order:5;flex-basis:100%}
  .ops-right{margin-left:auto}.ops-clock,.ops-status,.hide-sm{display:none}
  .ops-event{max-width:44vw}
  .leader-bar{top:0;position:relative}
  .ops-stage{height:auto;min-height:0;background:var(--ops-bg)}
  .ops-stage #map{position:relative;inset:auto;height:62vh !important;min-height:380px !important}
  .ops-cards{left:8px;right:8px;top:8px;width:auto;flex-direction:row;overflow-x:auto;max-height:none}
  .ops-card{flex:0 0 250px;padding:8px 10px}
  .ops-card .c-clk{font-size:1rem}
  .ops-side{position:relative;right:auto;top:auto;width:auto;max-height:none;margin:10px 12px 0;border-radius:8px}
  .ops-side-body{max-height:340px}
  .ops-stage .map-controls{right:8px;top:calc(max(62vh,380px) - 214px);bottom:auto}
  .ops-legend{display:none}
  .ops-strip{left:8px;right:8px;top:calc(max(62vh,380px) - 36px);bottom:auto;transform:none;overflow-x:auto;gap:10px}
  .ops-strip .ops-coord{display:none}
}

/* ── Light theme (default) ── */
body.ops-light{--ops-bg:#eef1f5;--ops-panel:rgba(255,255,255,.95);--ops-line:rgba(30,50,80,.16);--ops-text:#1a1d23;--ops-mut:#5b6676}
body.ops-light .ops-top{background:#fff;box-shadow:0 1px 8px rgba(0,0,0,.06)}
body.ops-light .ops-btn{background:#fff;color:#1f2937}
body.ops-light .ops-btn:hover{background:#eef3fb;color:#111}
body.ops-light .ops-red{background:var(--ops-red);color:#fff;border-color:#c40f1f}body.ops-light .ops-red:hover{background:#c40f1f;color:#fff}
body.ops-light .ops-out{background:#fdecea;border-color:#f1b7bd;color:#b4232f}
body.ops-light .ops-menu-pop{background:#fff;box-shadow:0 14px 40px rgba(0,0,0,.18)}
body.ops-light .ops-menu-pop a{color:#1f2937}body.ops-light .ops-menu-pop a i{color:var(--ops-blue)}
body.ops-light .ops-menu-pop a:hover,body.ops-light .ops-menu-pop a.active{background:#eef3fb;color:#111}
body.ops-light .ops-event{background:#fff;color:#1a1d23}
body.ops-light .ops-tab{background:#f3f5f8;color:#4b5563}
body.ops-light .ops-tab:hover{color:#111}
body.ops-light .ops-tab.on{background:var(--ops-blue);color:#fff}
body.ops-light .ops-clock b{color:#15803d}
body.ops-light .leader-bar{background:#fff}
body.ops-light .leader-bar .lb-label{background:#e8eef8 !important;color:#1f3b66}
body.ops-light .leader-bar .lb-label-live{background:#fdecea !important;color:#b4232f}
body.ops-light .leader-bar .lb-car,body.ops-light .leader-bar .lb-name{color:#111318}
body.ops-light .leader-bar .lb-time{color:#15803d}
body.ops-light .leader-bar .lb-clock{background:#f5f7fa;color:#111318}
body.ops-light .ops-card{box-shadow:0 6px 20px rgba(0,0,0,.14)}
body.ops-light .ops-card .c-leg{color:#5b6676}
body.ops-light .ops-card .c-clk,body.ops-light .ops-card .c-cnt b{color:#111318}
body.ops-light .ops-card .c-cnt{color:#4b5563}
body.ops-light .ops-card .c-bar{background:#e5e9f0}
body.ops-light .ops-card .st-run{color:#15803d}body.ops-light .ops-card .st-up{color:#b45309}body.ops-light .ops-card .st-due{color:#c2410c}body.ops-light .ops-card .st-done{color:#1d4ed8}
body.ops-light .ops-side{box-shadow:0 6px 20px rgba(0,0,0,.14)}
body.ops-light .ops-side-tabs button{background:#f3f5f8}
body.ops-light .ops-side-tabs button.on{background:#fff;color:#111}
body.ops-light .ops-side .vehicle-row{border-bottom-color:rgba(0,0,0,.06)}
body.ops-light .ops-side .vehicle-row:hover{background:rgba(47,125,225,.08)}
body.ops-light .ops-side .v-name{color:#111318}
body.ops-light .ops-side .v-num{background:#1f2329;color:#fff}
body.ops-light .ops-side .vehicle-row.off .v-num{background:#d1d5db;color:#374151}
body.ops-light .ops-side .v-spd{color:#15803d}body.ops-light .ops-side .v-spd.off{color:var(--ops-mut)}
body.ops-light .ops-side #leaderboard thead tr{background:#f3f5f8 !important}
body.ops-light .ops-side #leaderboard tr{border-bottom-color:rgba(0,0,0,.07) !important}
body.ops-light .ops-side #leaderboard select,body.ops-light .ops-side #leaderboard [data-lbmode]{background:#fff !important;color:#1a1d23 !important}
body.ops-light .ops-side #leaderboard [data-lbmode][style*="rally-orange"]{background:var(--ops-blue) !important;color:#fff !important}
body.ops-light .ops-stage{background:#e5e3df}
body.ops-light .ops-stage .map-controls button{color:#374151}
body.ops-light .ops-stage .map-controls button:hover{background:#eef3fb;color:#111}
body.ops-light .ops-legend{color:#374151}
body.ops-light .ops-strip{background:rgba(255,255,255,.95)}
body.ops-light .ops-strip b{color:#111318}
body.ops-light .page-wrap .panel{background:#fff}
body.ops-light .page-wrap .panel-head{background:#f7f9fb}
body.ops-light .page-wrap .panel-title{color:#111318}
body.ops-light .times-table thead th{background:#f3f5f8}
body.ops-light .times-table tbody td{color:#1f2937;border-bottom-color:rgba(0,0,0,.06)}
body.ops-light .times-table tbody tr:hover td{background:#eef3fb}
body.ops-light .page-wrap .dataTables_wrapper input,body.ops-light .page-wrap .dataTables_wrapper select,body.ops-light .page-wrap .page-link{background:#fff;color:#1a1d23}
@media (max-width: 1000px){body.ops-light .ops-stage{background:var(--ops-bg)}}
</style>
</head>
<body class="ops-light">
<script>try{if(localStorage.getItem('rh_dash_theme')==='dark')document.body.classList.remove('ops-light');}catch(e){}</script>

<?php if (isset($_GET['error']) && $_GET['error'] === 'access_denied'): ?>
<div style="position:fixed;top:64px;right:16px;z-index:2000;background:#fff;border:1px solid rgba(0,0,0,0.08);border-left:4px solid #D7263D;border-radius:10px;padding:12px 18px;box-shadow:0 4px 20px rgba(0,0,0,0.12);font-size:0.85rem;max-width:320px;">
    <strong style="color:#D7263D;"><i class="fas fa-lock" style="margin-right:6px;"></i>Access Denied</strong><br>
    <span style="color:#6B7280;">You don't have permission to view that page.</span>
    <button onclick="this.parentNode.remove()" style="float:right;background:none;border:none;cursor:pointer;color:#6B7280;font-size:1rem;margin-top:-2px;">×</button>
</div>
<?php endif; ?>

<div class="alert-stack" id="alertStack"></div>
<!-- Standings panel -->
<div class="standings-overlay" id="standingsOverlay" onclick="if(event.target===this)closeStandings()">
    <div class="standings-panel">
        <div class="sp-header">
            <div>
                <div class="sp-title"><i class="fas fa-trophy" style="margin-right:8px;"></i>Overall Classification</div>
                <div style="display:flex;gap:4px;margin-top:6px;">
                    <button class="sp-tab active" id="tabOverall" onclick="switchSpTab('overall')">Overall</button>
                    <button class="sp-tab" id="tabStarts" onclick="switchSpTab('starts')">Start Order</button>
                </div>
            </div>
            <button class="sp-close" onclick="closeStandings()"><i class="fas fa-xmark"></i></button>
        </div>
        <div class="sp-body" id="standingsBody">
        <div id="spOverall"></div>
        <div id="spStarts" hidden></div>
            
        </div>
    </div>
</div>

<div class="finish-stack" id="finishStack"></div>
<?php $_role = $_SESSION['role'] ?? ''; $_staff = in_array($_role, ['admin','organiser','coc'], true); ?>

<!-- TOP BAR (control-room layout) -->
<nav class="ops-top">
    <a class="ops-brand" href="index.php"><img src="uploads/rallyhublogo.png" alt="Rally Hub"></a>
    <div class="ops-menu">
        <button type="button" class="ops-btn" id="opsMenuBtn" aria-expanded="false" onclick="toggleOpsMenu(event)"><i class="fas fa-bars"></i> Menu</button>
        <div class="ops-menu-pop" id="opsMenu">
            <a href="index.php" class="active"><i class="fas fa-gauge-high"></i>Dashboard</a>
            <?php if(in_array($_role,['admin','coc'])): ?><a href="control_centre.php"><i class="fas fa-table-cells-large"></i>All Pages</a><?php endif; ?>
            <?php if($_staff): ?>
            <a href="cars.php"><i class="fas fa-car-side"></i>Cars / Crews</a>
            <a href="sections.php"><i class="fas fa-route"></i>Stages</a>
            <a href="events.php"><i class="fas fa-calendar"></i>Events</a>
            <a href="results_entry.php"><i class="fas fa-pen-to-square"></i>Results Entry</a>
            <a href="time_entry.php"><i class="fas fa-clock"></i>Stage Times</a>
            <a href="results.php"><i class="fas fa-chart-line"></i>Results</a>
            <a href="time_controls.php"><i class="fas fa-clock"></i>Time Controls</a>
            <a href="compensation.php"><i class="fas fa-clock-rotate-left"></i>Compensation</a>
            <a href="driver_report.php"><i class="fas fa-file-pdf"></i>Driver Tracking Report</a>
            <a href="roadbook_builder.php"><i class="fas fa-book-open"></i>Roadbook Builder</a>
            <a href="roadbook_recorder.php"><i class="fas fa-circle-dot"></i>Record Route</a>
            <a href="kml_upload.php"><i class="fas fa-upload"></i>KML Upload</a>
            <a href="driver_panel.php"><i class="fas fa-id-card"></i>Driver Panel</a>
            <a href="blocked_stage.php"><i class="fas fa-ban"></i>Blocked Stage</a>
            <a href="api_com_panel.php"><i class="fas fa-tower-broadcast"></i>Comms Panel</a>
            <a href="add_section.php"><i class="fas fa-plus"></i>Add Stage</a>
            <?php endif; ?>
            <?php if(in_array($_role,['admin','coc'])): ?><a href="devices.php"><i class="fas fa-microchip"></i>Devices</a><?php endif; ?>
            <?php if(in_array($_role,['admin','organiser','marshal','coc'])): ?>
            <a href="map.php"><i class="fas fa-map-marked-alt"></i>Live Map</a>
            <a href="marshal_finish.php"><i class="fas fa-flag-checkered"></i>Finish Line</a>
            <?php endif; ?>
            <a href="tc_checkin.php"><i class="fas fa-stamp"></i>TC Check-in</a>
            <a href="timing_board.php"><i class="fas fa-table-list"></i>Timing Board</a>
            <a href="results_public.php"><i class="fas fa-list-ol"></i>Public Results</a>
            <a href="fan_results.php"><i class="fas fa-users"></i>Fan View</a>
            <a href="track.php" target="_blank"><i class="fas fa-share-nodes"></i>Fan Tracking (public)</a>
            <a href="spectators.php" target="_blank"><i class="fas fa-binoculars"></i>Spectator Guide (public)</a>
        </div>
    </div>
    <select id="eventSelector" class="ops-event" onchange="changeEvent()" title="Rally event">
        <option value="0">All Events</option>
        <?php foreach ($events as $event): ?>
            <option value="<?php echo $event['id']; ?>" <?php echo ($event['id'] == $currentEventId) ? 'selected' : ''; ?>><?php echo htmlspecialchars($event['event_name']); ?></option>
        <?php endforeach; ?>
    </select>
    <div class="ops-tabs" id="opsTabs"><button type="button" class="ops-tab on" data-sid="0" onclick="opsFocus(0)">General View</button></div>
    <div class="ops-right">
        <div class="ops-clock"><span>Server</span><b id="opsServer">--:--:--</b><span>Local</span><b id="opsLocal">--:--:--</b></div>
        <span id="mapStatus" class="ops-status"><span class="live-indicator"></span> Loading…</span>
        <button type="button" class="ops-btn" id="opsTheme" onclick="opsToggleTheme()" title="Switch dark / light theme"><i class="fas fa-moon"></i></button>
        <button type="button" class="ops-btn" onclick="openStandings()"><i class="fas fa-trophy"></i><span class="hide-sm"> Standings</span></button>
        <?php if($_staff): ?><a class="ops-btn ops-red" href="red_flag.php"><i class="fas fa-flag"></i> Red Flag</a><?php endif; ?>
        <a class="ops-btn ops-out" href="login.php?logout=1"><i class="fas fa-right-from-bracket"></i><span class="hide-sm"> Log Off</span></a>
    </div>
</nav>

<!-- LIVE ticker (results / on-stage / finishes) -->
<div class="leader-bar" id="leaderBar">
    <div class="ops-live"><i class="fas fa-triangle-exclamation"></i> LIVE</div>
    <div class="lb-label" id="lbLabel">OVERALL</div>
    <div class="lb-content" id="lbContent">
        <span class="lb-loading">Connecting to timing system…</span>
    </div>
    <div class="lb-clock" id="lbClock"></div>
</div>

<div class="ops-stage">
    <div id="map"></div>

    <!-- Stage cards -->
    <div class="ops-cards" id="opsCards"></div>

    <!-- Crew panel -->
    <aside class="ops-side" id="opsSide">
        <div class="ops-side-head">
            <div class="ops-side-ev" id="opsEvName">—</div>
            <div class="ops-side-date" id="opsEvDate"></div>
            <button type="button" class="ops-x" onclick="document.getElementById('opsSide').classList.toggle('min')" title="Show / hide"><i class="fas fa-chevron-up"></i></button>
        </div>
        <div class="ops-side-tabs">
            <button type="button" class="on" data-pane="crews" onclick="opsPane('crews')">Crews</button>
            <button type="button" data-pane="lb" onclick="opsPane('lb')">Leaderboard</button>
        </div>
        <div class="ops-side-body">
            <div class="ops-pane" id="paneCrews"><div id="vehicleStatus"><div class="ops-empty">Loading…</div></div></div>
            <div class="ops-pane" id="paneLb" hidden><div id="leaderboard"><div class="ops-empty">Select an event</div></div></div>
        </div>
    </aside>

    <div class="map-controls">
        <button onclick="centerOnCar()" title="Centre on car"><i class="fas fa-location-crosshairs"></i></button>
        <button onclick="zoomIn()" title="Zoom in"><i class="fas fa-plus"></i></button>
        <button onclick="zoomOut()" title="Zoom out"><i class="fas fa-minus"></i></button>
        <button onclick="toggleSatellite()" title="Satellite / map"><i class="fas fa-satellite"></i></button>
        <button onclick="opsFocus(0)" title="Show all stages"><i class="fas fa-route"></i></button>
    </div>

    <div id="vehicleLegend" class="ops-legend" title="Vehicle icon colours (FIA table 2-6)"></div>

    <!-- Bottom status strip -->
    <div class="ops-strip">
        <span><b id="activeCars">0</b> online</span>
        <span><b id="completedSections">0</b> stages done</span>
        <span>Fastest <b id="fastestTime">—</b></span>
        <span>Speed <b id="liveSpeed">0</b> km/h</span><span hidden id="currentSpeed">0</span>
        <span class="ops-coord">Lat <b id="opsLat">—</b> Lon <b id="opsLng">—</b> · Z <b id="opsZoom">—</b></span>
    </div>
</div>

<div class="page-wrap">
    <!-- Crew communications: COM box buttons, app messages, car-to-car warnings, Race Control messages -->
    <div class="panel com-panel" id="comPanel">
        <div class="panel-head">
            <div class="panel-title"><i class="fas fa-tower-broadcast"></i> Crew Communications <span class="com-open" id="comOpen" hidden></span></div>
            <div class="com-tools">
                <div class="com-filters" id="comFilters">
                    <button type="button" class="on" data-f="all">All</button>
                    <button type="button" data-f="open">Needs follow-up</button>
                    <button type="button" data-f="sos">SOS / crash</button>
                    <button type="button" data-f="danger">Danger / stopped</button>
                    <button type="button" data-f="overtake">Overtake</button>
                    <button type="button" data-f="msg">Messages</button>
                </div>
                <input type="search" id="comSearch" placeholder="Car # or name" aria-label="Filter by car">
            </div>
        </div>
        <div class="panel-body p0"><div class="com-list" id="comList"><div class="com-empty">Loading…</div></div></div>
    </div>
    <!-- Section times table -->
    <div class="panel times-panel">
        <div class="panel-head">
            <div class="panel-title"><i class="fas fa-stopwatch"></i> Section Times</div>
        </div>
        <div class="panel-body p0">
            <div style="overflow-x:auto;">
                <table id="sectionTimesTable" class="times-table">
                    <thead>
                        <tr>
                            <th>Driver</th>
                            <th>Stage</th>
                            <th>Time</th>
                            <th>Avg Speed</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr><td colspan="5" style="text-align:center;color:var(--mist);padding:20px;">Select an event to view times…</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
<!-- Mobile bottom nav -->
<nav class="bottom-nav">
    <a href="index.php" class="active"><i class="fas fa-gauge-high"></i>Home</a>
    <a href="cars.php"><i class="fas fa-car-side"></i>Cars</a>
    <a href="sections.php"><i class="fas fa-route"></i>Stages</a>
    <a href="roadbook.php"><i class="fas fa-book-open"></i>Roadbook</a>
    <a href="add_section.php"><i class="fas fa-circle-plus"></i>Add</a>
    <a href="results.php"><i class="fas fa-chart-line"></i>Results</a>
    <a href="compensation.php"><i class="fas fa-clock-rotate-left"></i>Comp</a>
</nav>

<button class="fab" onclick="fetchAndUpdate()" title="Refresh"><i class="fas fa-rotate"></i></button>


<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.datatables.net/1.11.5/js/jquery.dataTables.min.js"></script>

<script>
// ============================================================
// RALLY TRACKING SYSTEM - USING CUSTOM CAR ICON
// ============================================================

const POLL_INTERVAL = 1000;
let map;
let carMarker = null;
let currentCarPosition = null;
let firstLoad = true;
let currentEventId = null;
let dataTable = null;
let sectionLayers = [];
const shownAlertIds = new Set();
let notifPermission = 'default';

function requestNotifPermission() {
    if ('Notification' in window && Notification.permission === 'default') {
        Notification.requestPermission().then(p => { notifPermission = p; });
    } else if ('Notification' in window) {
        notifPermission = Notification.permission;
    }
}
document.addEventListener('click', requestNotifPermission, { once: true });
document.addEventListener('touchstart', requestNotifPermission, { once: true });

function playAlertTone(type) {
    try {
        const ctx = new (window.AudioContext || window.webkitAudioContext)();
        function beep(freq, startTime, duration, vol) {
            const osc = ctx.createOscillator(), gain = ctx.createGain();
            osc.connect(gain); gain.connect(ctx.destination);
            osc.type = 'sine'; osc.frequency.setValueAtTime(freq, startTime);
            gain.gain.setValueAtTime(0, startTime);
            gain.gain.linearRampToValueAtTime(vol, startTime + 0.01);
            gain.gain.exponentialRampToValueAtTime(0.001, startTime + duration);
            osc.start(startTime); osc.stop(startTime + duration);
        }
        const t = ctx.currentTime;
        if (type === 'sos') {
            beep(1200, t, 0.18, 0.5); beep(1200, t+0.22, 0.18, 0.5); beep(1200, t+0.44, 0.28, 0.6);
        } else if (type === 'impact') {
            beep(500, t, 0.3, 0.6); beep(1400, t+0.32, 0.3, 0.6); beep(500, t+0.64, 0.3, 0.6); beep(1400, t+0.96, 0.3, 0.6);
        } else if (type === 'danger') {
            beep(900, t, 0.22, 0.4); beep(900, t+0.28, 0.22, 0.4);
        } else if (type === 'overtake') {
            const osc = ctx.createOscillator(), gain = ctx.createGain();
            osc.connect(gain); gain.connect(ctx.destination); osc.type = 'sine';
            osc.frequency.setValueAtTime(600, t); osc.frequency.linearRampToValueAtTime(1000, t+0.2);
            gain.gain.setValueAtTime(0.3, t); gain.gain.exponentialRampToValueAtTime(0.001, t+0.25);
            osc.start(t); osc.stop(t+0.25);
        } else if (type === 'section_stopped') {
            beep(1000, t,      0.22, 0.6);
            beep(1000, t+0.28, 0.22, 0.6);
            beep(700,  t+0.56, 0.35, 0.7);
            setTimeout(() => playAlertTone('_stopped2'), 1400);
        } else if (type === '_stopped2') {
            beep(1000, t, 0.22, 0.6); beep(700, t+0.28, 0.35, 0.7);
        } else {
            beep(800, t, 0.15, 0.2); beep(600, t+0.18, 0.2, 0.15);
        }
    } catch(e) {}
}

function sendBrowserNotif(type, who, message) {
    if (!('Notification' in window) || Notification.permission !== 'granted') return;
    const cfg = {
        sos:      { title: '🆘 SOS ALERT',        tag: 'sos'      },
        danger:   { title: '⚠️ DANGER reported',   tag: 'danger'   },
        overtake: { title: '⏩ Overtake request',   tag: 'overtake' },
        ok:       { title: '✅ All clear — OK',     tag: 'ok'       },
        impact:   { title: '💥 IMPACT DETECTED',   tag: 'impact'   },
    };
    const c = cfg[type] || { title: 'Rally Hub Alert', tag: 'alert' };
    try {
        const n = new Notification(c.title, {
            body: who + '\n' + message, tag: c.tag,
            requireInteraction: (type === 'sos' || type === 'danger' || type === 'impact'),
        });
        n.onclick = () => { window.focus(); n.close(); };
    } catch(e) {}
}

function flashScreen(type) {
    if (window.RH_COM_ALARM) return;   // the Crew Communications alarm (full screen until handled) shows these
    const colors = { sos:'rgba(198,40,40,0.88)', danger:'rgba(245,127,23,0.82)', impact:'rgba(109,40,217,0.88)', section_stopped:'rgba(242,194,0,0.90)' };
    const textCol = type === 'section_stopped' ? '#111318' : '#fff';
    if (!colors[type]) return;
    const el = document.createElement('div');
    el.style.cssText = `position:fixed;inset:0;background:${colors[type]};z-index:9999;display:flex;align-items:center;justify-content:center;flex-direction:column;gap:16px;animation:flashFade 2.5s forwards;pointer-events:none;`;
    const flashTxt = { sos: ['🆘', 'SOS ALERT'], danger: ['⚠️', 'DANGER'], impact: ['💥', 'IMPACT DETECTED'], section_stopped: ['⚠️', 'CAR STOPPED ON STAGE'] }[type] || ['⚠️', 'ALERT'];
    el.innerHTML = '<div style="font-size:5rem;">' + flashTxt[0] + '</div><div style="font-family:Barlow Condensed,sans-serif;font-size:2.5rem;font-weight:900;color:' + textCol + ';text-transform:uppercase;letter-spacing:0.1em;">' + flashTxt[1] + '</div>';
    if (!document.getElementById('flashKF')) {
        const s = document.createElement('style'); s.id = 'flashKF';
        s.textContent = '@keyframes flashFade{0%{opacity:1}70%{opacity:1}100%{opacity:0}}';
        document.head.appendChild(s);
    }
    document.body.appendChild(el);
    setTimeout(() => el.remove(), 2600);
}

function dismissAlert(id) {
    $(`#alert-${id}`).remove();
    stopAlertPulse(id);
    $.get('index.php?ajax=ack&id=' + id);
}

function renderNewAlerts(alerts) {
    if (!alerts || !alerts.length) return;
    alerts.slice().reverse().forEach(a => {
        if (shownAlertIds.has(a.id)) return;
        shownAlertIds.add(a.id);
        const iconMap = { sos:'fa-circle-exclamation', danger:'fa-triangle-exclamation', overtake:'fa-forward', ok:'fa-circle-check', impact:'fa-car-burst', section_stopped:'fa-triangle-exclamation' };
        const icon = iconMap[a.alert_type] || 'fa-flag-checkered';
        const who  = a.driver_name || a.vehicle_name || ('Device ' + a.device_id);
        const el = $(`
            <div class="alert-banner type-${a.alert_type}" id="alert-${a.id}">
                <i class="fas ${icon} alert-icon"></i>
                <div class="alert-text">
                    <strong>${escapeHtml(who)}</strong><br>${escapeHtml(a.alert_value)}
                    ${a.latitude && a.longitude ? '<div class="alert-coords"><i class="fas fa-location-dot"></i> ' + parseFloat(a.latitude).toFixed(5) + ', ' + parseFloat(a.longitude).toFixed(5) + ' &nbsp;<a href="https://www.google.com/maps?q=' + a.latitude + ',' + a.longitude + '" target="_blank" style="color:#fff;text-decoration:underline;font-size:0.75rem">&#x1F4CD; Open Map</a></div>' : ''}
                    <div class="alert-time">${a.created_at}</div>
                </div>
                <button class="alert-dismiss" onclick="dismissAlert(${a.id})"><i class="fas fa-xmark"></i></button>
            </div>
        `);
        $('#alertStack').prepend(el);
        playAlertTone(a.alert_type);
        sendBrowserNotif(a.alert_type, who, a.alert_value);
        if (a.alert_type === 'sos' || a.alert_type === 'danger' || a.alert_type === 'impact' || a.alert_type === 'section_stopped') flashScreen(a.alert_type);
        if (VIBRATE_TYPES[a.alert_type]) vibrateAlert(a, el);
    });
}

// ── Vibration: SOS, impact and car stopped on stage ──────────────────────
// The alert card shakes until acknowledged, the screen shakes, phones/tablets
// vibrate (Android; iPhones/iPads don't allow it) and a pulsing ring marks the
// car on the map until the alert is acknowledged.
const VIBRATE_TYPES = {
    sos:             { colour: '#D7263D', pattern: [500, 150, 500, 150, 900] },
    impact:          { colour: '#6D28D9', pattern: [700, 200, 700] },
    section_stopped: { colour: '#F2C200', pattern: [300, 150, 300, 150, 300] },
};
const alertPulses = {};

function vibrateAlert(a, el) {
    const v = VIBRATE_TYPES[a.alert_type];
    if (el && el.addClass) el.addClass('rh-vibrate');
    document.body.classList.remove('rh-screen-shake');
    void document.body.offsetWidth;                 // restart the animation
    document.body.classList.add('rh-screen-shake');
    setTimeout(() => document.body.classList.remove('rh-screen-shake'), 1000);
    try { if (navigator.vibrate) navigator.vibrate(v.pattern); } catch (e) {}
    startAlertPulse(a.id, parseFloat(a.latitude), parseFloat(a.longitude), v.colour);
}

function startAlertPulse(id, lat, lng, colour) {
    if (!map || isNaN(lat) || isNaN(lng) || alertPulses[id]) return;
    const svg = "<svg xmlns='http://www.w3.org/2000/svg' width='120' height='120' viewBox='0 0 120 120'>" +
        "<circle cx='60' cy='60' r='14' fill='" + colour + "' fill-opacity='0.35' stroke='" + colour + "' stroke-width='3'>" +
        "<animate attributeName='r' values='14;56' dur='1.2s' repeatCount='indefinite'/>" +
        "<animate attributeName='opacity' values='1;0' dur='1.2s' repeatCount='indefinite'/></circle>" +
        "<circle cx='60' cy='60' r='14' fill='none' stroke='" + colour + "' stroke-width='3'>" +
        "<animate attributeName='r' values='14;56' dur='1.2s' begin='0.6s' repeatCount='indefinite'/>" +
        "<animate attributeName='opacity' values='1;0' dur='1.2s' begin='0.6s' repeatCount='indefinite'/></circle></svg>";
    alertPulses[id] = new google.maps.Marker({
        position: { lat: lat, lng: lng }, map: map, clickable: false, optimized: false, zIndex: 50,
        icon: { url: 'data:image/svg+xml;charset=UTF-8,' + encodeURIComponent(svg),
                scaledSize: new google.maps.Size(120, 120), anchor: new google.maps.Point(60, 60) }
    });
}

function stopAlertPulse(id) {
    if (alertPulses[id]) { alertPulses[id].setMap(null); delete alertPulses[id]; }
}

function formatTime(seconds) {
    if (!seconds || seconds === 0) return '--:--';
    const mins = Math.floor(seconds / 60);
    const secs = Math.floor(seconds % 60);
    return `${mins}:${secs.toString().padStart(2, '0')}`;
}

// ============================================================
// CAR ICON — top-down rally car (assets/rally-car-icon.js), turns with the heading
// ============================================================
// Colour = vehicle state per FIA table 2-6 (white/grey transport, black/yellow stage, green OK, red SOS)
function createCarIcon(carNumber, driverName, angle, state) {
    return rallyCarMapIcon(carNumber, angle || 0, rallyCarStateColour(state));
}

function getCarLabel(carNumber) {
    return {
        text: '#' + (carNumber || '?'),
        color: '#ffffff',
        fontFamily: 'Arial',
        fontWeight: 'bold',
        fontSize: '12px',
        className: 'car-number-label'
    };
}

// No Google Directions API needed — OSRM is free, needs no key,
// and is the same routing engine already used in add_section.php.
// Encodes the resulting coordinate array as a Google Maps encoded
// polyline so it's compatible with geometry.encoding.decodePath.
function encodePolyline(coords) {
    let out = '', lat = 0, lng = 0;
    for (const [lo, la] of coords) {
        let dLat = Math.round((la - lat) * 1e5);
        let dLng = Math.round((lo - lng) * 1e5);
        lat = la; lng = lo;
        for (let v of [dLat, dLng]) {
            v = v < 0 ? ~(v << 1) : v << 1;
            while (v >= 0x20) { out += String.fromCharCode((0x20 | (v & 0x1f)) + 63); v >>= 5; }
            out += String.fromCharCode(v + 63);
        }
    }
    return out;
}

const stageBounds = {};

function saveRouteWaypoints(sectionId, encoded) {
    fetch('index.php?ajax=saveroute', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: `section_id=${encodeURIComponent(sectionId)}&encoded=${encodeURIComponent(encoded)}`
    }).catch(() => {});
}

function drawRouteOnMap(latlngPath, sectionId) {
    // white border behind the route for legibility on the paper map
    new google.maps.Polyline({
        path: latlngPath, geodesic: true,
        strokeColor: '#ffffff', strokeOpacity: 0.45, strokeWeight: 10, map
    });
    // amber route line with direction arrows
    new google.maps.Polyline({
        path: latlngPath, geodesic: true,
        strokeColor: '#D9831E', strokeOpacity: 0.95, strokeWeight: 5, map,
        icons: [{
            icon: { path: google.maps.SymbolPath.FORWARD_CLOSED_ARROW, scale: 3.5, strokeColor: '#D9831E', fillColor: '#fff', fillOpacity: 1 },
            offset: '50%', repeat: '15%'
        }]
    });
    const b = new google.maps.LatLngBounds();
    latlngPath.forEach(pt => b.extend(pt));
    stageBounds[sectionId] = b;
}

function fetchOSRMRoute(section, startPoint, endPoint) {
    const url = `https://router.project-osrm.org/route/v1/driving/${startPoint.lng},${startPoint.lat};${endPoint.lng},${endPoint.lat}?overview=full&geometries=geojson`;
    fetch(url)
        .then(r => r.json())
        .then(data => {
            if (data.code !== 'Ok' || !data.routes || !data.routes.length) {
                console.warn('OSRM failed for', section.section_name, data.code);
                return;
            }
            const coords = data.routes[0].geometry.coordinates; // [lng, lat]
            const latlngs = coords.map(([lo, la]) => ({ lat: la, lng: lo }));
            drawRouteOnMap(latlngs, section.id);
            // Save encoded polyline so future loads skip the OSRM call entirely
            saveRouteWaypoints(section.id, encodePolyline(coords));
        })
        .catch(err => console.warn('OSRM fetch error for', section.section_name, err));
}

function drawStage(section) {
    const layers = [];
    const startLat = parseFloat(section.start_lat);
    const startLng = parseFloat(section.start_lng);
    const endLat   = parseFloat(section.end_lat);
    const endLng   = parseFloat(section.end_lng);

    if (isNaN(startLat) || isNaN(startLng) || isNaN(endLat) || isNaN(endLng)) return [];

    const startPoint = { lat: startLat, lng: startLng };
    const endPoint   = { lat: endLat,   lng: endLng   };

    // -- Route -------------------------------------------------------------
    if (section.route_waypoints && section.route_waypoints.length > 0) {
        try {
            let path;
            if (section.route_waypoints[0] === '[') {
                // JSON array stored by KML uploader: [{lat,lng},...]
                const coords = JSON.parse(section.route_waypoints);
                path = coords.map(c => ({ lat: parseFloat(c.lat), lng: parseFloat(c.lng) }));
            } else {
                // Google encoded polyline (legacy / OSRM-saved routes)
                path = google.maps.geometry.encoding.decodePath(section.route_waypoints);
            }
            drawRouteOnMap(path.reverse(), section.id);
        } catch(e) {
            console.warn('Bad stored route for', section.section_name, '- refetching');
            fetchOSRMRoute(section, startPoint, endPoint);
        }
    } else {
        // No stored route yet — fetch from OSRM (free, no key needed)
        fetchOSRMRoute(section, startPoint, endPoint);
    }

    // -- Start zone ---------------------------------------------------------
    const startRadius = section.start_radius || 30;
    layers.push(new google.maps.Circle({
        center: startPoint, radius: startRadius,
        fillColor: '#1E9E5A', fillOpacity: 0.2,
        strokeColor: '#1E9E5A', strokeOpacity: 0.85, strokeWeight: 2, map
    }));

    // -- Finish zone --------------------------------------------------------
    const endRadius = section.end_radius || 30;
    layers.push(new google.maps.Circle({
        center: endPoint, radius: endRadius,
        fillColor: '#D7263D', fillOpacity: 0.2,
        strokeColor: '#D7263D', strokeOpacity: 0.85, strokeWeight: 2, map
    }));

    // -- Start marker -------------------------------------------------------
    layers.push(new google.maps.Marker({ position: startPoint, map, icon: { url: 'data:image/svg+xml,%3Csvg%20xmlns%3D%22http%3A//www.w3.org/2000/svg%22%20width%3D%2244%22%20height%3D%2244%22%20viewBox%3D%220%200%2044%2044%22%3E%3Ccircle%20cx%3D%2222%22%20cy%3D%2222%22%20r%3D%2220%22%20fill%3D%22%23CC0000%22%20stroke%3D%22%23111%22%20stroke-width%3D%223%22/%3E%3Crect%20x%3D%2212%22%20y%3D%227%22%20width%3D%223%22%20height%3D%2228%22%20fill%3D%22%23111%22/%3E%3Crect%20x%3D%2215%22%20y%3D%227%22%20width%3D%2218%22%20height%3D%2214%22%20fill%3D%22white%22/%3E%3Crect%20x%3D%2215%22%20y%3D%227%22%20width%3D%224.5%22%20height%3D%224.67%22%20fill%3D%22%23111%22/%3E%3Crect%20x%3D%2224%22%20y%3D%227%22%20width%3D%224.5%22%20height%3D%224.67%22%20fill%3D%22%23111%22/%3E%3Crect%20x%3D%2219.5%22%20y%3D%2211.67%22%20width%3D%224.5%22%20height%3D%224.67%22%20fill%3D%22%23111%22/%3E%3Crect%20x%3D%2228.5%22%20y%3D%2211.67%22%20width%3D%224.5%22%20height%3D%224.67%22%20fill%3D%22%23111%22/%3E%3Crect%20x%3D%2215%22%20y%3D%2216.33%22%20width%3D%224.5%22%20height%3D%224.67%22%20fill%3D%22%23111%22/%3E%3Crect%20x%3D%2224%22%20y%3D%2216.33%22%20width%3D%224.5%22%20height%3D%224.67%22%20fill%3D%22%23111%22/%3E%3C/svg%3E', scaledSize: new google.maps.Size(44,44), anchor: new google.maps.Point(22,44) }, title: section.section_name + ' - FINISH', zIndex: 200 }));
    layers.push(new google.maps.Marker({ position: endPoint, map, icon: { url: 'data:image/svg+xml,%3Csvg%20xmlns%3D%22http%3A//www.w3.org/2000/svg%22%20width%3D%2244%22%20height%3D%2244%22%20viewBox%3D%220%200%2044%2044%22%3E%3Ccircle%20cx%3D%2222%22%20cy%3D%2222%22%20r%3D%2220%22%20fill%3D%22%23CC0000%22%20stroke%3D%22%23111%22%20stroke-width%3D%223%22/%3E%3Crect%20x%3D%2212%22%20y%3D%227%22%20width%3D%223%22%20height%3D%2228%22%20fill%3D%22%23111%22/%3E%3Cpath%20d%3D%22M15%2C7%20L33%2C13%20L29%2C22%20L15%2C16%20Z%22%20fill%3D%22%23111%22/%3E%3C/svg%3E', scaledSize: new google.maps.Size(44,44), anchor: new google.maps.Point(22,44) }, title: section.section_name + ' - START', zIndex: 200 }));
    // -- Finish marker ------------------------------------------------------
    return layers;
}
function clearSections() {
    sectionLayers.forEach(layer => { if (layer && layer.setMap) layer.setMap(null); });
    sectionLayers = [];
    // Also clear any accumulated route bounds from the previous set of sections.
    Object.keys(stageBounds).forEach(k => delete stageBounds[k]);
}

function displaySections(sections) {
    clearSections();
    sections.forEach(section => {
        const layers = drawStage(section);
        sectionLayers.push(...layers);
    });
}


// Multi-vehicle markers with smooth animation
const carMarkers = {};
const carMarkerPositions = {};

function animateMarker(marker, fromPos, toPos, duration) {
    const start = performance.now();
    function step(now) {
        const t = Math.min((now - start) / duration, 1);
        const ease = t < 0.5 ? 2*t*t : -1+(4-2*t)*t;
        marker.setPosition({ lat: fromPos.lat + (toPos.lat - fromPos.lat) * ease,
                             lng: fromPos.lng + (toPos.lng - fromPos.lng) * ease });
        if (t < 1) requestAnimationFrame(step);
    }
    requestAnimationFrame(step);
}

function updateCarMarker(devId, lat, lng, speed, carNum, driverNm, angle, state) {
    if (!map) return;
    const newPos = { lat: parseFloat(lat), lng: parseFloat(lng) };
    carNum = carNum || '44';
    driverNm = driverNm || 'Driver';
    const icon = createCarIcon(carNum, driverNm, angle || 0, state);

    if (carMarkers[devId]) {
        const fromPos = carMarkerPositions[devId] || newPos;
        animateMarker(carMarkers[devId], fromPos, newPos, POLL_INTERVAL); carMarkerPositions[devId] = newPos;
        carMarkers[devId].setIcon(icon);
    } else {
        carMarkers[devId] = new google.maps.Marker({
            position: newPos, map: map, icon: icon,
            title: driverNm + ' - Car #' + carNum, zIndex: 100,
            animation: google.maps.Animation.DROP
        });
        (function(d, c, n) {
            carMarkers[d].addListener('click', function() {
                const p = carMarkerPositions[d] || newPos;
                const content = '<div style="padding:12px;"><h5 style="color:#1a1a1a;border-bottom:2px solid #D9831E;padding-bottom:4px;display:inline-block;">' + n + '</h5><p class="mono" style="font-size:0.85rem;color:#333;"><strong>Speed:</strong> ' + Math.round(speed) + ' km/h<br><strong>Car:</strong> #' + c + '<br><strong>Position:</strong> ' + p.lat.toFixed(6) + ', ' + p.lng.toFixed(6) + '</p></div>';
                new google.maps.InfoWindow({ content: content }).open(map, carMarkers[d]);
            });
        })(devId, carNum, driverNm);
    }
    carMarkerPositions[devId] = newPos;
    currentCarPosition = newPos;
    $('#liveSpeed').text(Math.round(speed));
    $('#currentSpeed').text(Math.round(speed));
}

function updateLeaderboard(sections) {
    // The Stage Leaderboard panel is filled by the overall leaderboard below
    // (loadMarshalLeaderboard); just refresh it with the live data cycle.
    if (window.refreshOverallLeaderboard) window.refreshOverallLeaderboard();
}

function escapeHtml(text) { if (!text) return ''; return $('<div>').text(text).html(); }

function changeEvent() {
    currentEventId = $('#eventSelector').val();
    try { const u = new URL(location.href); if (currentEventId && currentEventId !== '0') u.searchParams.set('event', currentEventId); else u.searchParams.delete('event'); history.replaceState(null, '', u); } catch (e) {}
    fetchAndUpdate();
    if (window._reloadSectionTimes) { window._reloadSectionTimes(); } else if (dataTable) dataTable.ajax.url('get_section_times.php?current=1&event_id=' + currentEventId).load();
}

function fetchAndUpdate() {
    let url = 'gps_live.php';
    if (currentEventId && parseInt(currentEventId) !== 0) url += '?event_id=' + currentEventId;
    
    $.ajax({
        url: url, method: 'GET', dataType: 'json', timeout: 15000,
        success: function(response) {
            if (!response.success) { 
                $('#mapStatus').html('<span class="live-indicator red"></span> Error');
                return; 
            }
            
            window._onlineVehicleCount = response.stats.online_vehicles || 0; $('#activeCars').text(window._onlineVehicleCount);
            $('#completedSections').text(response.stats.completed_sections || 0);
            if (response.stats.fastest_time) $('#fastestTime').text(formatTime(response.stats.fastest_time));

            renderNewAlerts(response.alerts);
            
            if (response.sections && response.sections.length > 0) {
                displaySections(response.sections);
                updateLeaderboard(response.sections);
            } else {
                clearSections();
            }
            
            const vehicles = response.vehicles || [];
            const offlineVehicles = response.offline || [];
            if (vehicles.length > 0 || offlineVehicles.length > 0) {
                let vehicleHtml = '';
                const byNum = (a, b) => (parseInt(a.car_number) || 999) - (parseInt(b.car_number) || 999);
                vehicles.sort(byNum); offlineVehicles.sort(byNum);
                vehicles.forEach(v => {
                    const col = window.rallyCarStateColour ? rallyCarStateColour(v.state) : '#2e7d32';
                    vehicleHtml += `<div class="vehicle-row" data-dev="${escapeHtml(String(v.device_id))}" onclick="opsFocusCar('${escapeHtml(String(v.device_id))}')" title="${escapeHtml(String(v.state || '').replace('_', ' '))}">
                        <span class="v-sq" style="background:${col}"></span>
                        <span class="v-num">${escapeHtml(v.car_number || '')}</span>
                        <div class="v-main">
                            <div class="v-name">${escapeHtml(v.driver_name || 'Unknown')}</div>
                            <div class="v-meta">${parseFloat(v.latitude).toFixed(5)}, ${parseFloat(v.longitude).toFixed(5)} · ${v.last_update||'—'}</div>
                        </div>
                        <span class="v-spd">${Math.round(v.speed||0)}<small>km/h</small></span>
                    </div>`;
                });
                offlineVehicles.forEach(v => {
                        vehicleHtml += `<div class="vehicle-row off">
                            <span class="v-sq"></span>
                            <span class="v-num">${escapeHtml(v.car_number || '')}</span>
                            <div class="v-main">
                                <div class="v-name">${escapeHtml(v.driver_name || 'Unknown')}</div>
                                <div class="v-meta">Offline · last seen ${v.last_seen_human||'never'}</div>
                            </div>
                            <span class="v-spd off">OFF</span>
                        </div>`;
                });
                if (!vehicleHtml) vehicleHtml = '<div style="color:var(--mist);text-align:center;padding:20px 0;">No vehicles found</div>';
                $('#vehicleStatus').html(vehicleHtml);
                
                vehicles.forEach(function(v, idx) {
                    let lat = parseFloat(v.latitude), lng = parseFloat(v.longitude), speed = parseFloat(v.speed) || 0;
                    let devId = v.device_id || v.id || ('v'+idx);
                    let carNum = v.car_number || (idx === 0 ? '44' : String(45+idx));
                    let driverNm = v.driver_name || 'Driver';
                    if (!isNaN(lat) && !isNaN(lng) && lat !== 0 && lng !== 0) {
                        updateCarMarker(devId, lat, lng, speed, carNum, driverNm, parseFloat(v.angle)||0, v.state);
                        if (firstLoad && idx === 0 && map) { map.setCenter({ lat: lat, lng: lng }); map.setZoom(14); firstLoad = false; }
                    }
                });
            } else {
                $('#vehicleStatus').html('<div class="text-muted text-center">No active vehicles. Check GPS tracker connection.</div>');
            }
            $('#mapStatus').html(`<span class="live-indicator"></span> ${vehicles.length} online · ${response.sections?.length || 0} stages`);
        },
        error: function() {
            $('#mapStatus').html('<span class="live-indicator red"></span> Connection lost');
        }
    });
}

function centerOnCar() { if (currentCarPosition && map) { map.setCenter(currentCarPosition); map.setZoom(16); } }
function fitAllSections() {
    if (!map) return;
    const combined = new google.maps.LatLngBounds();
    let hasAny = false;
    Object.values(stageBounds).forEach(b => { combined.union(b); hasAny = true; });
    // Also include the start/finish points from layers that are Circles or Markers
    // in case the async direction responses haven't come back yet.
    sectionLayers.forEach(layer => {
        if (layer instanceof google.maps.Circle && layer.getCenter) {
            combined.extend(layer.getCenter()); hasAny = true;
        }
        if (layer instanceof google.maps.Marker && layer.getPosition) {
            combined.extend(layer.getPosition()); hasAny = true;
        }
    });
    if (hasAny) map.fitBounds(combined);
}
function zoomIn() { if (map) map.setZoom(map.getZoom() + 1); }
function zoomOut() { if (map) map.setZoom(map.getZoom() - 1); }
function toggleSatellite() { if (map) map.setMapTypeId(map.getMapTypeId() === 'roadmap' ? 'hybrid' : 'roadmap'); }

const lightMapStyle = [
    { elementType: 'geometry', stylers: [{ color: '#F4F1EA' }] },
    { elementType: 'labels.text.stroke', stylers: [{ color: '#F4F1EA' }] },
    { elementType: 'labels.text.fill', stylers: [{ color: '#8A93A1' }] },
    { featureType: 'administrative', elementType: 'geometry', stylers: [{ color: '#E3DFD3' }] },
    { featureType: 'administrative.country', elementType: 'labels.text.fill', stylers: [{ color: '#6b7280' }] },
    { featureType: 'administrative.locality', elementType: 'labels.text.fill', stylers: [{ color: '#3f4650' }] },
    { featureType: 'poi', elementType: 'geometry', stylers: [{ color: '#ECE7DA' }] },
    { featureType: 'poi', elementType: 'labels.text.fill', stylers: [{ color: '#6b7280' }] },
    { featureType: 'poi.park', elementType: 'geometry', stylers: [{ color: '#DEE9D8' }] },
    { featureType: 'poi.park', elementType: 'labels.text.fill', stylers: [{ color: '#5c7a5c' }] },
    { featureType: 'road', elementType: 'geometry', stylers: [{ color: '#FFFFFF' }] },
    { featureType: 'road', elementType: 'geometry.stroke', stylers: [{ color: '#E3DFD3' }] },
    { featureType: 'road', elementType: 'labels.text.fill', stylers: [{ color: '#8A93A1' }] },
    { featureType: 'road.highway', elementType: 'geometry', stylers: [{ color: '#FBE3BE' }] },
    { featureType: 'road.highway', elementType: 'geometry.stroke', stylers: [{ color: '#E3C290' }] },
    { featureType: 'road.highway', elementType: 'labels.text.fill', stylers: [{ color: '#A8650E' }] },
    { featureType: 'transit', elementType: 'geometry', stylers: [{ color: '#E3DFD3' }] },
    { featureType: 'water', elementType: 'geometry', stylers: [{ color: '#CFE3EA' }] },
    { featureType: 'water', elementType: 'labels.text.fill', stylers: [{ color: '#6f8c9c' }] }
];

function initMap() {
    map = new google.maps.Map(document.getElementById('map'), {
        center: { lat: <?php echo $defaultLat; ?>, lng: <?php echo $defaultLng; ?> },
        zoom: 13, mapTypeId: document.body.classList.contains('ops-light') ? 'roadmap' : 'hybrid', zoomControl: false, fullscreenControl: true, fullscreenControlOptions: { position: google.maps.ControlPosition.RIGHT_BOTTOM }, streetViewControl: false, mapTypeControl: false, gestureHandling: 'greedy',
        styles: lightMapStyle
    });
    currentEventId = $('#eventSelector').val();
    fetchAndUpdate();
    setInterval(fetchAndUpdate, POLL_INTERVAL);
}

$(document).ready(function() {
    if (window.rallyCarLegend) rallyCarLegend(document.getElementById('vehicleLegend'));
    let _currentStageId = null;
    // Seed with the PHP-rendered event id so first load is correct
    if (!currentEventId) currentEventId = $('#eventSelector').val() || '';
    function buildStageUrl() {
        if (!currentEventId) currentEventId = $('#eventSelector').val() || '';
        let url = 'get_section_times.php?current=1';
        if (currentEventId) url += '&event_id=' + currentEventId;
        if (_currentStageId) url += '&stage_id=' + _currentStageId;
        return url;
    }
    dataTable = $('#sectionTimesTable').DataTable({
        pageLength: 10, responsive: true, ordering: true, order: [[0,'asc']],
        ajax: {
            url: buildStageUrl(),
            dataSrc: function(json) {
                const name = json.stage_name || null;
                if (name) {
                    $('#stageLeaderboardTitle').html('<i class="fas fa-flag-checkered me-2" style="color:var(--rally-orange)"></i>CURRENT STAGE: <span style="color:var(--rally-orange)">' + name + '</span>');
                } else {
                    $('#stageLeaderboardTitle').html('<span id="stageLeaderboardTitle"><i class="fas fa-stopwatch me-2" style="color:var(--rally-orange)"></i>SECTION TIMES</span>');
                }
                const sel = $('#stageFilterSelect');
                sel.find('option:not(:first)').remove();
                if (json.stages && json.stages.length) {
                    json.stages.forEach(s => {
                        const opt = $('<option>').val(s.id).text(s.section_name);
                        if (s.id == json.current_stage_id) opt.attr('selected', true);
                        sel.append(opt);
                    });
                    sel.closest('.stage-filter-row').show();
                } else {
                    sel.closest('.stage-filter-row').hide();
                }
                let pos = 1;
                (json.times || []).forEach(t => { t._pos = (t.status==='completed' && t.total_seconds) ? pos++ : '-'; });
                return json.times || [];
            }
        },
        columns: [
            { data: '_pos', title: '#', width: '36px', orderable: false,
              render: v => `<span style="font-weight:700;color:var(--rally-orange)">${v}</span>` },
            { data: 'driver_name', title: 'DRIVER', defaultContent: 'Unknown' },
            { data: 'total_seconds', title: 'TIME',
              render: v => `<span class="mono" style="font-weight:600">${formatTime(v)}</span>` },
            { data: 'avg_speed', title: 'AVG SPEED',
              render: v => `<span class="mono">${v ? parseFloat(v).toFixed(1) : '0'}</span>` },
            { data: 'status', title: 'STATUS',
              render: v => v==='completed' ? '<span class="badge bg-success">Completed</span>' : '<span class="badge bg-warning text-dark">Pending</span>' }
        ],
        language: { emptyTable: 'No times for this stage yet.' }
    });
    $(document).on('change','#stageFilterSelect',function() {
        _currentStageId = $(this).val() || null;
        dataTable.ajax.url(buildStageUrl()).load();
    });
    window._reloadSectionTimes = function() {
        _currentStageId = null;
        dataTable.ajax.url(buildStageUrl()).load();
    };
});





// ══════════════════════════════════════════════════════════════
//  PROFESSIONAL RALLY TIMING ENGINE
// ══════════════════════════════════════════════════════════════
(function(){

// ── utilities ─────────────────────────────────────────────────
function fmtTime(s) {
    if (!s || s <= 0) return '--:--.-';
    const t = Math.round(s * 10) / 10;
    const m = Math.floor(t / 60);
    const sec = t % 60;
    return m + ':' + (sec < 10 ? '0' : '') + sec.toFixed(1);
}

function fmtOverall(s) {
    if (!s || s <= 0) return '--:--:--';
    const t = Math.round(s);
    const h = Math.floor(t / 3600);
    const m = Math.floor((t % 3600) / 60);
    const sec = t % 60;
    return h > 0
        ? h + ':' + String(m).padStart(2,'0') + ':' + String(sec).padStart(2,'0')
        : m + ':' + String(sec).padStart(2,'0') + '.0';
}

function countryFlag(code) {
    if (!code || code.length < 2) return '';
    try {
        const cc = code.toUpperCase().slice(0, 2);
        return String.fromCodePoint(...[...cc].map(c => c.charCodeAt(0) + 127397));
    } catch(e) { return ''; }
}

function classBadge(c) {
    if (!c) return '';
    const cl = c.toLowerCase().replace(/[^a-z0-9]/g,'');
    return `<span class="class-badge ${cl}">${escapeHtml(c)}</span>`;
}

function posClass(p) { return p===1?'p1':p===2?'p2':p===3?'p3':''; }

function escHtml(s) {
    if (!s) return '';
    return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}

function playSound(type) {
    try {
        const ctx = new (window.AudioContext||window.webkitAudioContext)();
        const t = ctx.currentTime;
        if (type === 'dnf') {
            [[500,0],[400,0.2],[300,0.4]].forEach(([f,d]) => {
                const o=ctx.createOscillator(),g=ctx.createGain();
                o.connect(g);g.connect(ctx.destination);o.type='sine';
                o.frequency.setValueAtTime(f,t+d);
                g.gain.setValueAtTime(0.2,t+d);g.gain.exponentialRampToValueAtTime(0.001,t+d+0.18);
                o.start(t+d);o.stop(t+d+0.2);
            });
        } else if (type === 'p1') {
            [[523,0],[659,0.1],[784,0.22],[1047,0.35],[784,0.5],[1047,0.62]].forEach(([f,d]) => {
                const o=ctx.createOscillator(),g=ctx.createGain();
                o.connect(g);g.connect(ctx.destination);o.type='triangle';
                o.frequency.setValueAtTime(f,t+d);
                g.gain.setValueAtTime(0,t+d);g.gain.linearRampToValueAtTime(0.28,t+d+0.02);
                g.gain.exponentialRampToValueAtTime(0.001,t+d+0.15);
                o.start(t+d);o.stop(t+d+0.17);
            });
        } else {
            [[880,0],[1047,0.12],[1319,0.25]].forEach(([f,d]) => {
                const o=ctx.createOscillator(),g=ctx.createGain();
                o.connect(g);g.connect(ctx.destination);o.type='sine';
                o.frequency.setValueAtTime(f,t+d);
                g.gain.setValueAtTime(0.18,t+d);g.gain.exponentialRampToValueAtTime(0.001,t+d+0.22);
                o.start(t+d);o.stop(t+d+0.25);
            });
        }
    } catch(e){}
}

// ── state ─────────────────────────────────────────────────────
let lastFinishPoll = Math.floor(Date.now()/1000) - 10;
const shownIds      = new Set();
const tickerData    = [];
const prevPositions = {};
const DISMISS_MS    = 28000;

// ── dismiss ───────────────────────────────────────────────────
function dismissCard(id) {
    const el = document.getElementById('fc-'+id);
    if (!el) return;
    el.classList.add('removing');
    setTimeout(() => el && el.remove(), 320);
}
window.dismissFinishCard = dismissCard;

// ── show finish card ──────────────────────────────────────────
function showFinishCard(f) {
    if (shownIds.has(f.id)) return;
    shownIds.add(f.id);

    const isDnf = f.status === 'dnf';
    const isPen = f.status === 'penalty' || f.status === 'notional';
    const isDone = f.status === 'completed';
    const pos    = isDone ? parseInt(f.stage_position) : null;
    const isLead = pos === 1;

    const netTime = f.total_seconds ? (parseFloat(f.total_seconds) + (f.penalty_seconds||0)) : null;
    const gap = (netTime && f.leader_seconds && netTime > parseFloat(f.leader_seconds))
        ? '+' + fmtTime(netTime - parseFloat(f.leader_seconds)) : null;

    // position-change arrow
    const devId = f.device_id || f.id;
    const prevPos = prevPositions[devId];
    prevPositions[devId] = pos;
    let arrowHtml = '';
    if (isDone && pos && prevPos && prevPos !== pos) {
        const dir = prevPos > pos ? 'up' : 'down';
        const amt = Math.abs(prevPos - pos);
        const sym = dir==='up' ? '▲' : '▼';
        arrowHtml = `<span class="pos-arrow ${dir}">${sym}${amt}</span>`;
    }

    // band
    let bandCls='done', bandIco='fa-flag-checkered', bandLbl='Stage Complete';
    if (isDnf) { bandCls='dnf'; bandIco='fa-triangle-exclamation'; bandLbl='Retirement'; }
    if (isPen) { bandCls='pen'; bandIco='fa-clock-rotate-left';    bandLbl='Penalty'; }

    const stageLabel = (f.section_code||'') + (f.section_name ? ' · '+f.section_name : '');
    const dist = f.distance_km > 0 ? ` · ${parseFloat(f.distance_km).toFixed(1)} km` : '';

    const flag = countryFlag(f.nationality||'UG');
    const badge = classBadge(f.car_class);

    const posHtml = isDone
        ? `<div class="fc-pos">
            <div class="fc-pos-num ${posClass(pos)}">${pos}${arrowHtml}</div>
            <div class="fc-pos-label">POS</div>
            <div class="fc-car-num">#${escHtml(f.car_number||'?')}</div>
           </div>`
        : `<div class="fc-pos" style="justify-content:center;font-size:1.6rem;">${isDnf?'🔴':'⚠️'}
            <div class="fc-car-num" style="margin-top:6px;">#${escHtml(f.car_number||'?')}</div>
           </div>`;

    const timeHtml = isDone && netTime
        ? `<div class="fc-time-row">
            <div class="fc-stage-time ${isLead?'is-leader':''}">${fmtTime(netTime)}</div>
            <div class="fc-gap-col">
                <div class="fc-gap ${isLead?'is-leader':''}">${isLead?'◆ LEADER':(gap||'—')}</div>
                <div class="fc-finishers">${f.finishers_count} finished</div>
            </div>
           </div>
           <div class="fc-speed-row">
            ${f.avg_speed?`<div class="fc-speed-item">AVG <strong>${parseFloat(f.avg_speed).toFixed(1)} km/h</strong></div>`:''}
            ${f.max_speed?`<div class="fc-speed-item">MAX <strong>${parseFloat(f.max_speed).toFixed(1)} km/h</strong></div>`:''}
            ${f.penalty_seconds>0?`<div class="fc-speed-item" style="color:#d97706;">PEN <strong>+${f.penalty_seconds}s</strong></div>`:''}
           </div>`
        : `<div class="fc-time-row">
            <div style="font-family:'Barlow Condensed',sans-serif;font-weight:800;color:${isDnf?'#ef4444':'#d97706'};font-size:0.95rem;">
                ${isDnf?'DID NOT FINISH':'PENALTY APPLIED'}
                ${f.notes?` — ${escHtml(f.notes)}`:''}
            </div>
           </div>`;

    const card = document.createElement('div');
    card.className = 'finish-card' + (isDnf?' is-dnf':isPen?' is-pen':'');
    card.id = 'fc-'+f.id;
    card.innerHTML = `
        <div class="fc-band ${bandCls}">
            <i class="fas ${bandIco}"></i>${bandLbl}
            <span style="margin-left:auto;font-size:0.62rem;opacity:0.85;font-weight:600;">${escHtml(stageLabel)}${dist}</span>
        </div>
        <div class="fc-body">
            ${posHtml}
            <div class="fc-info">
                <div class="fc-driver-row">
                    <span class="drv-flag">${flag}</span>
                    <span class="fc-driver">${escHtml(f.driver_name||'Unknown')}</span>
                    ${badge}
                </div>
                ${f.co_driver?`<div class="fc-codriver">${escHtml(f.co_driver)}</div>`:''}
                ${f.team_name?`<div class="fc-team">${escHtml(f.team_name)}</div>`:''}
            </div>
        </div>
        ${timeHtml}
        <div class="fc-progress"><div class="fc-progress-bar" id="fcpb-${f.id}" style="width:100%;"></div></div>
        <button class="fc-dismiss" onclick="dismissFinishCard(${f.id})"><i class="fas fa-xmark"></i></button>
    `;

    document.getElementById('finishStack').appendChild(card);

    // countdown bar
    const pb = document.getElementById('fcpb-'+f.id);
    if (pb) {
        const start = performance.now();
        (function shrink(now) {
            const pct = Math.max(0, 100-((now-start)/DISMISS_MS)*100);
            if (pb) pb.style.width = pct+'%';
            if (pct > 0) requestAnimationFrame(shrink);
        })(performance.now());
    }

    setTimeout(() => dismissCard(f.id), DISMISS_MS);
    playSound(isDnf?'dnf':isLead?'p1':'finish');
    addToTicker(f, pos, netTime, gap, isLead);
}

// ── ticker ────────────────────────────────────────────────────
function addToTicker(f, pos, netTime, gap, isLead) {
    tickerData.unshift({f, pos, netTime, gap, isLead});
    if (tickerData.length > 30) tickerData.pop();
    rebuildTicker();
}

// ── Load overall results into ticker on startup ─────────────
function loadOverallIntoTicker() {
    const evSel = document.getElementById('eventSelector');
    const evId = evSel ? evSel.value : '';
    let url = 'index.php?ajax=overall';
    if (evId && parseInt(evId) !== 0) url += '&event_id=' + evId;
    fetch(url, {cache:'no-store'})
        .then(r => r.json())
        .then(d => {
            if (!d.success || !d.classification || !d.classification.length) return;
            tickerData = [];
            d.classification.forEach((r, i) => {
                tickerData.push({
                    f: {
                        driver_name: r.driver_name || r.vehicle_name || 'Car ' + r.car_number,
                        car_number: r.car_number || '',
                        nationality: r.nationality || 'UG',
                        car_class: r.car_class || '',
                        status: r.has_dnf ? 'dnf' : 'completed',
                        section_name: 'Overall'
                    },
                    pos: r.position,
                    netTime: r.total_time,
                    gap: r.gap,
                    isLead: r.position === 1
                });
            });
            if (tickerData.length) rebuildTicker();
        })
        .catch(() => {});
}

// ── TV Ticker — pixel-scroll engine ─────────────────────────
let tickerRAF = null, tickerPos = 0, tickerSpeed = 60; // px/s

function tickerBuildHTML() {
    return tickerData.map(({f,pos,netTime,gap,isLead}) => {
        const isDnf = f.status==='dnf';
        const pLabel = isDnf?'DNF':(pos?'P'+pos:'—');
        const pCls   = !isDnf&&pos?posClass(pos):'';
        const flag   = countryFlag(f.nationality||'UG');
        const gapHtml = isDnf ? '' : isLead
            ? `<span class="ti-gap lead">LEAD</span>`
            : (gap ? `<span class="ti-gap">+${gap}</span>` : '');
        return `<span class="ticker-item">` +
            `<span class="ti-pos ${pCls}">${pLabel}</span>` +
            `<span class="ti-flag">${flag}</span>` +
            `<span class="ti-car">#${escHtml(f.car_number||'?')}</span>` +
            `<span class="ti-name">${escHtml(f.driver_name||'?')}</span>` +
            `<span class="ti-time">${isDnf?'<span class="ti-dnf">DNF</span>':(netTime?fmtTime(netTime):'—')}</span>` +
            gapHtml +
            `</span><span class="ticker-sep">◆</span>`;
    }).join('');
}

function rebuildTicker() {
    if (!tickerData.length) return;
    document.getElementById('stageTicker').classList.add('visible');

    const inner = document.getElementById('tickerInner');
    const html  = tickerBuildHTML();
    inner.innerHTML = html + html; // duplicate for seamless loop
    tickerPos = 0;
    tickerSpeed = Math.max(55, Math.min(110, tickerData.length * 8));

    if (tickerRAF) cancelAnimationFrame(tickerRAF);
    let last = null;
    function step(ts) {
        if (!last) last = ts;
        const dt = (ts - last) / 1000;
        last = ts;
        tickerPos += tickerSpeed * dt;
        // reset at halfway (the duplicate copy) for seamless loop
        const half = inner.scrollWidth / 2;
        if (tickerPos >= half) tickerPos -= half;
        inner.style.transform = `translateX(${-tickerPos}px)`;
        tickerRAF = requestAnimationFrame(step);
    }
    tickerRAF = requestAnimationFrame(step);
}

// ── Live clock in ticker ─────────────────────────────────────
(function tickClock(){
    const el = document.getElementById('tickerClock');
    if (!el) return;
    function update(){
        const n = new Date();
        el.textContent = n.toLocaleTimeString('en-GB');
    }
    update();
    setInterval(update, 1000);
})();

// ── poll for finish alerts ────────────────────────────────────
function pollFinishAlerts() {
    fetch('index.php?ajax=finish_alert&since='+lastFinishPoll, {cache:'no-store'})
        .then(r=>r.json())
        .then(data => {
            if (!data.success || !data.finishes) return;
            lastFinishPoll = data.server_time || Math.floor(Date.now()/1000);
            data.finishes.forEach(f => showFinishCard(f));
        })
        .catch(()=>{});
}

// ── STANDINGS PANEL ───────────────────────────────────────────
function openStandings() {
    document.getElementById('standingsOverlay').classList.add('open');
    loadStandings();
}
function closeStandings() {
    document.getElementById('standingsOverlay').classList.remove('open');
}
window.openStandings  = openStandings;
window.closeStandings = closeStandings;

function loadStandings() {
    const body = document.getElementById('spOverall');
    body.innerHTML = '<div class="sp-loading"><i class="fas fa-circle-notch fa-spin" style="margin-right:8px;"></i>Loading…</div>';
    const evSel = document.getElementById('eventSelect');
    const evId  = evSel ? evSel.value : '';
    fetch('index.php?ajax=overall'+(evId?'&event_id='+evId:''), {cache:'no-store'})
        .then(r=>r.json())
        .then(d => {
            if (!d.success) { body.innerHTML='<div class="sp-loading">No data available</div>'; return; }
            if (!d.classification.length) { body.innerHTML='<div class="sp-loading">No results yet</div>'; return; }
            body.innerHTML = d.classification.map(r => {
                const flag  = countryFlag(r.nationality||'UG');
                const badge = classBadge(r.car_class);
                const pCls  = posClass(r.position);
                const isDnf = r.has_dnf;
                return `<div class="sp-row ${r.position===1?'sp-p1':''} ${isDnf?'sp-dnf':''}">
                    <div class="sp-pos ${pCls}">${isDnf?'DNF':r.position}</div>
                    <div class="sp-car">#${escHtml(r.car_number||'?')}</div>
                    <div class="sp-driver">
                        <div class="sp-dname">${flag} ${escHtml(r.driver_name||'?')}</div>
                        <div class="sp-dmeta">${escHtml(r.team_name||'')} ${badge}</div>
                    </div>
                    <div class="sp-time">
                        <div class="sp-total ${r.position===1?'leader':''}">${isDnf?'DNF':fmtOverall(r.total_time)}</div>
                        ${r.gap?`<div class="sp-gap">+${fmtOverall(r.gap)}</div>`:''}
                        <div class="sp-stages">${r.stages_completed} SS</div>
                    </div>
                </div>`;
            }).join('');
        })
        .catch(()=>{ body.innerHTML='<div class="sp-loading">Error loading data</div>'; });
}

// ── start polling ─────────────────────────────────────────────
document.addEventListener('DOMContentLoaded', () => {
    setTimeout(loadOverallIntoTicker, 1000);
    setTimeout(() => {
        pollFinishAlerts();
        setInterval(pollFinishAlerts, 5000);
    }, 3000);
});

})(); // end IIFE



// ── LEADER BAR + START ORDER (added by deploy_full_pro.php) ──
(function(){

function fmtElapsed(s) {
    if (!s) return '';
    const m = Math.floor(s/60), sec = s%60;
    return m+'\''+String(sec).padStart(2,'0')+'"';
}
function fmtOverallLB(s) {
    if (!s) return '--';
    const t = Math.round(s);
    const h = Math.floor(t/3600), m = Math.floor((t%3600)/60), sec = t%60;
    return h > 0
        ? h+':'+String(m).padStart(2,'0')+':'+String(sec).padStart(2,'0')
        : m+':'+String(sec).padStart(2,'0')+'.0';
}
function countryFlagLB(code) {
    if (!code||code.length<2) return '';
    try { return String.fromCodePoint(...[...code.toUpperCase().slice(0,2)].map(c=>c.charCodeAt(0)+127397)); } catch(e){return '';}
}
function escH(s){if(!s)return '';return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}

// clock
function updateClock() {
    const el = document.getElementById('lbClock');
    if (!el) return;
    const now = new Date();
    el.textContent = now.toLocaleTimeString('en-GB',{hour:'2-digit',minute:'2-digit',second:'2-digit'});
}
setInterval(updateClock, 1000);
updateClock();

// leader bar polling
let lbData = null;

function refreshLeaderBar() {
    const sel = document.getElementById('eventSelector');
    const eid = sel && sel.value ? sel.value : '';
    fetch('index.php?ajax=leader' + (eid ? '&event_id=' + encodeURIComponent(eid) : ''), {cache:'no-store'})
        .then(r=>r.json())
        .then(d=>{
            if (!d.success) return;
            lbData = d;
            renderLeaderBar();
        }).catch(()=>{});
}

function renderLeaderBar() {
    if (!lbData) return;
    const label   = document.getElementById('lbLabel');
    const content = document.getElementById('lbContent');
    const modes   = lbModes();
    if (!modes.length) { label.textContent = 'RESULTS'; label.className = 'lb-label'; content.innerHTML = '<span class="lb-loading">No results captured yet</span>'; return; }
    if (lbModeIdx >= modes.length) lbModeIdx = 0;
    const mode = modes[lbModeIdx];
    const st   = lbData.last_stage;
    let items = [];

    if (mode === 'stage') {
        label.className = 'lb-label lb-label-stage';
        label.textContent = (st.code || 'STAGE') + ' · RESULT';
        let lead = null, pos = 0;
        items = lbData.stage_results.map(r => {
            if (r.is_dnf) return lbItem('DNF', 'dnf', r, '<span class="lb-time dnf">DNF</span>');
            pos++; if (lead === null) lead = r.elapsed_seconds;
            const gap = pos > 1 ? `<span class="lb-gap">+${fmtGapLB(r.elapsed_seconds - lead)}</span>` : '';
            return lbItem('P' + pos, posClass(pos), r, `<span class="lb-time">${fmtStageLB(r.elapsed_seconds)}</span>${gap}`);
        });
    } else if (mode === 'overall') {
        label.className = 'lb-label lb-label-overall';
        const useMarshal = lbData.overall && lbData.overall.length;
        label.textContent = useMarshal && st ? 'OVERALL · AFTER ' + (st.code || 'LAST STAGE') : 'OVERALL';
        const rows = useMarshal ? lbData.overall : lbData.leaders;
        const lead = rows.length ? rows[0].total_time : 0;
        items = rows.map((r, i) => {
            const gap = i > 0 ? `<span class="lb-gap">+${fmtGapLB(r.total_time - lead)}</span>` : '';
            return lbItem('P' + (i + 1), posClass(i + 1), r, `<span class="lb-time">${fmtOverallLB(r.total_time)}</span>${gap}`);
        });
    } else {
        label.className = 'lb-label lb-label-live';
        label.textContent = 'ON STAGE';
        items = lbData.in_progress.map(car => {
            const elapsed = car.start_time ? Math.max(0, Math.round(Date.now() / 1000 - new Date(car.start_time.replace(' ', 'T')).getTime() / 1000)) : 0;
            return lbItem('LIVE', 'live', car, `<span class="lb-meta">${escH(car.section_code || '')} · ${fmtElapsed(elapsed)}</span>`);
        });
    }
    lbTicker(content, items.join('<span class="lb-sep"></span>'));
}

// which views have data right now: last stage result, overall, cars on stage
function lbModes() {
    const m = [];
    if ((lbData.overall && lbData.overall.length) || (lbData.leaders && lbData.leaders.length)) m.push('overall');
    if (lbData.last_stage && lbData.stage_results && lbData.stage_results.length) m.push('stage');
    if (lbData.in_progress && lbData.in_progress.length) m.push('live');
    return m;
}
function posClass(p) { return p === 1 ? 'p1' : p === 2 ? 'p2' : p === 3 ? 'p3' : ''; }
function lbItem(tag, cls, r, tail) {
    return `<span class="lb-item"><span class="lb-pos ${cls}">${tag}</span>` +
           `<span class="lb-flag">${countryFlagLB(r.nationality || 'UG')}</span>` +
           `<span class="lb-car">#${escH(r.car_number || '?')}</span>` +
           `<span class="lb-name">${escH(r.driver_name || '?')}</span>${tail}</span>`;
}
function fmtStageLB(s) {
    if (!s) return '--';
    const m = Math.floor(s / 60), sec = s - m * 60;
    return m + ':' + sec.toFixed(1).padStart(4, '0');
}
function fmtGapLB(g) {
    if (!(g > 0)) return '0.0';
    return g < 60 ? g.toFixed(1) : Math.floor(g / 60) + ':' + (g % 60).toFixed(1).padStart(4, '0');
}
// scroll only when the list is wider than the bar (no duplicated "P1" on short lists)
function lbTicker(content, html) {
    content.innerHTML = '<div class="lb-scroll-inner">' + html + '</div>';
    const inner = content.firstChild;
    if (inner.scrollWidth > content.clientWidth) {
        inner.innerHTML = html + '<span class="lb-sep"></span>' + html + '<span class="lb-sep"></span>';
        const pxPerSec = 70;
        inner.style.animationDuration = Math.max(15, (inner.scrollWidth / 2) / pxPerSec) + 's';
        inner.classList.add('lb-run');
    }
}

// refresh data every 15s; switch view (overall → last stage result → on stage) every 20s
let lbModeIdx = 0;
setInterval(refreshLeaderBar, 15000);
// switching event in the dashboard selector reloads the bar for that event (overall first)
document.addEventListener('change', e => { if (e.target && e.target.id === 'eventSelector') { lbModeIdx = 0; lbData = null; document.getElementById('lbContent').innerHTML = '<span class="lb-loading">Loading results…</span>'; refreshLeaderBar(); } });
setInterval(() => { if (lbData) { lbModeIdx++; renderLeaderBar(); } }, 20000);
setTimeout(refreshLeaderBar, 1500);

// ── standings tab switching ───────────────────────────────────
window.switchSpTab = function(tab) {
    document.getElementById('spOverall').hidden = tab !== 'overall';
    document.getElementById('spStarts').hidden  = tab !== 'starts';
    document.querySelectorAll('.sp-tab').forEach(b=>b.classList.remove('active'));
    document.getElementById(tab==='overall'?'tabOverall':'tabStarts').classList.add('active');
    if (tab === 'starts') loadStartOrder();
};

function loadStartOrder() {
    const el = document.getElementById('spStarts');
    if (!el) return;
    el.innerHTML = '<div style="padding:20px;text-align:center;color:rgba(255,255,255,0.4);font-size:0.8rem;">Loading start order…</div>';
    fetch('index.php?ajax=start_order', {cache:'no-store', credentials:'same-origin'})
        .then(r => {
            if (!r.ok) throw new Error('HTTP '+r.status);
            return r.json();
        })
        .then(d => {
            if (!d.success) { el.innerHTML='<div style="padding:20px;text-align:center;color:#ef4444;">Error: '+(d.error||'no data')+'</div>'; return; }
            let html = '';
            function flag(code){ if(!code||code.length<2)return''; try{return String.fromCodePoint(...[...code.toUpperCase().slice(0,2)].map(c=>c.charCodeAt(0)+127397));}catch(e){return'';} }
            function esc(s){return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;');}

            if (d.in_progress && d.in_progress.length) {
                html += '<div class="sp-section-hdr" style="padding:8px 12px;color:rgba(255,255,255,0.35);font-size:0.7rem;font-weight:800;text-transform:uppercase;letter-spacing:0.1em;border-bottom:1px solid rgba(255,255,255,0.07);margin-bottom:6px;">🔴 On Stage Now</div>';
                d.in_progress.forEach(car => {
                    const elapsed = car.elapsed ? Math.floor(car.elapsed/60)+"'"+String(car.elapsed%60).padStart(2,'0')+'"' : '--';
                    html += `<div class="so-row running" style="display:flex;align-items:center;gap:10px;padding:8px 12px;background:rgba(215,38,61,0.08);border:1px solid rgba(215,38,61,0.25);border-radius:8px;margin:4px 8px;">
                        <div style="font-size:1.1rem;">🔴</div>
                        <div style="flex:1;">
                            <div style="font-family:'Barlow Condensed',sans-serif;font-size:0.9rem;font-weight:800;color:#fff;text-transform:uppercase;">${flag(car.nationality)} #${esc(car.car_number)} ${esc(car.driver_name)}</div>
                            <div style="font-size:0.62rem;color:rgba(255,255,255,0.4);">${esc(car.section_code)} ${esc(car.section_name)}</div>
                        </div>
                        <div style="font-family:'JetBrains Mono',monospace;font-size:0.72rem;color:#ef4444;font-weight:700;">${elapsed}</div>
                    </div>`;
                });
            }

            if (d.start_order && d.start_order.length) {
                html += '<div class="sp-section-hdr" style="padding:8px 12px;color:rgba(255,255,255,0.35);font-size:0.7rem;font-weight:800;text-transform:uppercase;letter-spacing:0.1em;border-bottom:1px solid rgba(255,255,255,0.07);margin:12px 0 6px;">Stage Start Order</div>';
                d.start_order.forEach((car, i) => {
                    html += `<div style="display:flex;align-items:center;gap:10px;padding:8px 12px;border-bottom:1px solid rgba(255,255,255,0.05);">
                        <div style="font-family:'JetBrains Mono',monospace;font-size:0.7rem;color:rgba(255,255,255,0.3);width:20px;text-align:right;">${i+1}</div>
                        <div style="flex:1;">
                            <div style="font-family:'Barlow Condensed',sans-serif;font-size:0.9rem;font-weight:800;color:#fff;text-transform:uppercase;">${flag(car.nationality)} #${esc(car.car_number)} ${esc(car.driver_name)}</div>
                            <div style="font-size:0.62rem;color:rgba(255,255,255,0.4);">${esc(car.stages_done)} stages · last finish: ${car.last_finish ? car.last_finish.substring(11,16) : '--'}</div>
                        </div>
                    </div>`;
                });
            }

            el.innerHTML = html || '<div style="padding:20px;text-align:center;color:rgba(255,255,255,0.3);font-size:0.8rem;">No start order data yet</div>';
        })
        .catch(err => {
            el.innerHTML = '<div style="padding:20px;text-align:center;color:#ef4444;font-size:0.8rem;">Failed: '+err.message+'</div>';
        });
}

// ── patch loadStandings to write into #spOverall, not #standingsBody ─
const _origOpen = window.openStandings;
window.openStandings = function() {
    // clear any ghost text from old loadStandings
    document.getElementById('standingsOverlay').classList.add('open');
    // ensure tab divs exist inside standingsBody (re-inject if wiped)
    var _sb = document.getElementById('spOverall');
    if (_sb && !document.getElementById('spOverall')) {
        _sb.innerHTML = '<div id="spOverall"></div><div id="spStarts" hidden></div>';
    }
    // reset to Overall tab
    var _so = document.getElementById('spOverall'); if (_so) { _so.hidden = false; _so.innerHTML = ''; }
    var _ss = document.getElementById('spStarts');  if (_ss) _ss.hidden = true;
    var _tO = document.getElementById('tabOverall'); if (_tO) _tO.classList.add('active');
    var _tS = document.getElementById('tabStarts');  if (_tS) _tS.classList.remove('active');
    loadStandingsIntoTab();
};

function loadStandingsIntoTab() {
    const body = document.getElementById('spOverall');
    if (!body) return;
    if (!body) return;
    body.innerHTML = '<div class="sp-loading"><i class="fas fa-circle-notch fa-spin" style="margin-right:8px;"></i>Loading…</div>';
    fetch('index.php?ajax=overall', {cache:'no-store'})
        .then(r=>r.json())
        .then(d => {
            if (!d.success||!d.classification||!d.classification.length) {
                body.innerHTML='<div class="sp-loading">No classification data yet</div>'; return;
            }
            function fmtOv(s){
                if(!s)return'--';const t=Math.round(s);
                const h=Math.floor(t/3600),m=Math.floor((t%3600)/60),sec=t%60;
                return h>0?h+':'+String(m).padStart(2,'0')+':'+String(sec).padStart(2,'0'):m+':'+String(sec).padStart(2,'0')+'.0';
            }
            function cFlag(code){
                if(!code||code.length<2)return'';
                try{return String.fromCodePoint(...[...code.toUpperCase().slice(0,2)].map(c=>c.charCodeAt(0)+127397));}catch(e){return'';}
            }
            function cBadge(c){
                if(!c)return'';
                const cl=c.toLowerCase().replace(/[^a-z0-9]/g,'');
                return `<span class="class-badge ${cl}">${escH(c)}</span>`;
            }
            function posC(p){return p===1?'p1':p===2?'p2':p===3?'p3':'';}
            body.innerHTML = d.classification.map(r => {
                const flag  = cFlag(r.nationality||'UG');
                const badge = cBadge(r.car_class);
                const pCls  = posC(r.position);
                const isDnf = r.has_dnf;
                const penBadge = r.total_penalty > 0
                    ? `<span class="pen-badge">+${r.total_penalty}s PEN</span>` : '';
                return `<div class="sp-row ${r.position===1?'sp-p1':''} ${isDnf?'sp-dnf':''}">
                    <div class="sp-pos ${pCls}">${isDnf?'DNF':r.position}</div>
                    <div class="sp-car">#${escH(r.car_number||'?')}</div>
                    <div class="sp-driver">
                        <div class="sp-dname">${flag} ${escH(r.driver_name||'?')}</div>
                        <div class="sp-dmeta">${escH(r.team_name||'')} ${badge}${penBadge}</div>
                    </div>
                    <div class="sp-time">
                        <div class="sp-total ${r.position===1?'leader':''}">${isDnf?'DNF':fmtOv(r.total_time)}</div>
                        ${r.gap?`<div class="sp-gap">+${fmtOv(r.gap)}</div>`:''}
                        <div class="sp-stages">${r.stages_completed} SS</div>
                    </div>
                </div>`;
            }).join('');
        })
        .catch(()=>{ body.innerHTML='<div class="sp-loading">Error loading</div>'; });
}
window.loadStandings = loadStandingsIntoTab;

})();


window.initMap = initMap;
window.changeEvent = changeEvent;
window.centerOnCar = centerOnCar;
window.fitAllSections = fitAllSections;
window.zoomIn = zoomIn;
window.zoomOut = zoomOut;
window.toggleSatellite = toggleSatellite;
window.fetchAndUpdate = fetchAndUpdate;
window.dismissAlert = dismissAlert;
</script>

<script src="https://maps.googleapis.com/maps/api/js?key=AIzaSyDM4WIGpXLJc-hCul4tXMkn1-ZhX5bIcVA&libraries=geometry&callback=initMap&loading=async" async defer></script>
<script>
// Tab switching — inline so it always runs
function switchSpTab(tab) {
    var over  = document.getElementById('spOverall');
    var start = document.getElementById('spStarts');
    var tOver = document.getElementById('tabOverall');
    var tStar = document.getElementById('tabStarts');
    if (!over || !start) return;
    over.hidden  = (tab !== 'overall');
    start.hidden = (tab !== 'starts');
    if (tOver) tOver.classList.toggle('active', tab === 'overall');
    if (tStar) tStar.classList.toggle('active', tab === 'starts');
    if (tab === 'starts') {
        start.innerHTML = '<div style="padding:20px;text-align:center;color:rgba(255,255,255,0.4);font-size:0.8rem;">Loading…</div>';
        fetch('index.php?ajax=start_order', {cache:'no-store', credentials:'same-origin'})
            .then(function(r){ return r.json(); })
            .then(function(d){
                if (!d.success) { start.innerHTML = '<div style="padding:20px;color:#ef4444;">'+( d.error||'No data')+'</div>'; return; }
                var html = '';
                function flag(code){ if(!code||code.length<2)return''; try{return String.fromCodePoint.apply(null,[...code.toUpperCase().slice(0,2)].map(function(c){return c.charCodeAt(0)+127397}));}catch(e){return'';} }
                function esc(s){return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;');}
                if (d.in_progress && d.in_progress.length) {
                    html += '<div style="padding:6px 12px 4px;color:rgba(255,255,255,0.35);font-size:0.68rem;font-weight:800;text-transform:uppercase;letter-spacing:0.1em;border-bottom:1px solid rgba(255,255,255,0.07);">🔴 On Stage Now</div>';
                    d.in_progress.forEach(function(car){
                        var el = car.elapsed ? Math.floor(car.elapsed/60)+"'"+String(car.elapsed%60).padStart(2,'0')+'"' : '--';
                        html += '<div style="display:flex;align-items:center;gap:10px;padding:10px 12px;background:rgba(215,38,61,0.08);border-bottom:1px solid rgba(255,255,255,0.05);">'
                            + '<div style="font-size:1rem;">🔴</div>'
                            + '<div style="flex:1;">'
                            + '<div style="font-family:\'Barlow Condensed\',sans-serif;font-size:0.95rem;font-weight:800;color:#fff;text-transform:uppercase;">'+flag(car.nationality)+' #'+esc(car.car_number)+' '+esc(car.driver_name)+'</div>'
                            + '<div style="font-size:0.62rem;color:rgba(255,255,255,0.4);">'+esc(car.section_code)+' '+esc(car.section_name)+'</div>'
                            + '</div>'
                            + '<div style="font-family:\'JetBrains Mono\',monospace;font-size:0.72rem;color:#ef4444;font-weight:700;">'+el+'</div>'
                            + '</div>';
                    });
                }
                if (d.start_order && d.start_order.length) {
                    html += '<div style="padding:10px 12px 4px;color:rgba(255,255,255,0.35);font-size:0.68rem;font-weight:800;text-transform:uppercase;letter-spacing:0.1em;border-bottom:1px solid rgba(255,255,255,0.07);">Stage Start Order (road order)</div>';
                    d.start_order.forEach(function(car, i){
                        html += '<div style="display:flex;align-items:center;gap:10px;padding:10px 12px;border-bottom:1px solid rgba(255,255,255,0.05);">'
                            + '<div style="font-family:\'JetBrains Mono\',monospace;font-size:0.7rem;color:rgba(255,255,255,0.3);width:20px;text-align:right;">'+(i+1)+'</div>'
                            + '<div style="flex:1;">'
                            + '<div style="font-family:\'Barlow Condensed\',sans-serif;font-size:0.95rem;font-weight:800;color:#fff;text-transform:uppercase;">'+flag(car.nationality)+' #'+esc(car.car_number)+' '+esc(car.driver_name)+'</div>'
                            + '<div style="font-size:0.62rem;color:rgba(255,255,255,0.4);">'+esc(car.stages_done)+' stages · last: '+(car.last_finish ? car.last_finish.substring(11,16) : '--')+'</div>'
                            + '</div>'
                            + '</div>';
                    });
                }
                start.innerHTML = html || '<div style="padding:20px;text-align:center;color:rgba(255,255,255,0.3);">No start order data yet</div>';
            })
            .catch(function(err){ start.innerHTML='<div style="padding:20px;color:#ef4444;">Error: '+err.message+'</div>'; });
    }
}
</script>
<?php include __DIR__.'/ff_toast_ui.php'; ?>

<script>

// ── KML Stage Route Overlays ─────────────────────────────────────────────────
(function() {
  var stageRoutes = [
    {label:"SS1 / SS2 / SS9 Hon Jonard Asiimwe",color:"#1976D2",path:[{lat:1.33030581,lng:31.31812705},{lat:1.33023283,lng:31.31840209},{lat:1.33012198,lng:31.31958426},{lat:1.33007944,lng:31.32017749},{lat:1.33004302,lng:31.32050485},{lat:1.33005123,lng:31.32158128},{lat:1.33004815,lng:31.32213080},{lat:1.33003518,lng:31.32272018},{lat:1.32997384,lng:31.32307535},{lat:1.32989805,lng:31.32347526},{lat:1.32975471,lng:31.32391466},{lat:1.32951050,lng:31.32452639},{lat:1.32937614,lng:31.32477753},{lat:1.32906813,lng:31.32519075},{lat:1.32874858,lng:31.32549659},{lat:1.32802720,lng:31.32606052},{lat:1.32756251,lng:31.32635071},{lat:1.32727985,lng:31.32648774},{lat:1.32687311,lng:31.32664218},{lat:1.32651749,lng:31.32683031},{lat:1.32618234,lng:31.32708630},{lat:1.32572868,lng:31.32747196},{lat:1.32535186,lng:31.32768744},{lat:1.32448858,lng:31.32809754},{lat:1.32408433,lng:31.32829860},{lat:1.32371835,lng:31.32838009},{lat:1.32315449,lng:31.32849151},{lat:1.32180810,lng:31.32912627},{lat:1.32126100,lng:31.32957152},{lat:1.31987944,lng:31.33089012},{lat:1.31935317,lng:31.33150523},{lat:1.31885458,lng:31.33195355},{lat:1.31829721,lng:31.33219410},{lat:1.31765245,lng:31.33237485},{lat:1.31724945,lng:31.33262876},{lat:1.31675098,lng:31.33302933},{lat:1.31581979,lng:31.33362809},{lat:1.31551045,lng:31.33395080},{lat:1.31526254,lng:31.33432879},{lat:1.31506934,lng:31.33477889},{lat:1.31481948,lng:31.33570082},{lat:1.31468786,lng:31.33689841},{lat:1.31460817,lng:31.33810954},{lat:1.31471807,lng:31.33885690},{lat:1.31469452,lng:31.34017517},{lat:1.31475224,lng:31.34153536},{lat:1.31461309,lng:31.34271137},{lat:1.31463063,lng:31.34304877},{lat:1.31496881,lng:31.34407561},{lat:1.31507595,lng:31.34475602},{lat:1.31511980,lng:31.34551296},{lat:1.31512194,lng:31.34595458},{lat:1.31496852,lng:31.34625860},{lat:1.31462095,lng:31.34669578},{lat:1.31416736,lng:31.34721216},{lat:1.31374644,lng:31.34758765},{lat:1.31322501,lng:31.34807323},{lat:1.31297348,lng:31.34847472},{lat:1.31272513,lng:31.34903864},{lat:1.31263120,lng:31.34948828},{lat:1.31260580,lng:31.35011705},{lat:1.31268417,lng:31.35050930},{lat:1.31322052,lng:31.35162704},{lat:1.31370550,lng:31.35268186},{lat:1.31404518,lng:31.35333607},{lat:1.31433198,lng:31.35373546},{lat:1.31445256,lng:31.35421568},{lat:1.31447854,lng:31.35483764},{lat:1.31447611,lng:31.35531124},{lat:1.31436544,lng:31.35579904},{lat:1.31417505,lng:31.35617990},{lat:1.31399316,lng:31.35662747},{lat:1.31388799,lng:31.35686148},{lat:1.31383380,lng:31.35804549},{lat:1.31381375,lng:31.35896521},{lat:1.31385013,lng:31.35918212},{lat:1.31454597,lng:31.36062003},{lat:1.31470269,lng:31.36079290},{lat:1.31491129,lng:31.36092576},{lat:1.31584926,lng:31.36146680},{lat:1.31664974,lng:31.36195857},{lat:1.31693545,lng:31.36212635},{lat:1.31732187,lng:31.36223000},{lat:1.31761673,lng:31.36232109},{lat:1.31784882,lng:31.36236468},{lat:1.31850524,lng:31.36234887},{lat:1.31886937,lng:31.36237461},{lat:1.31918608,lng:31.36244396},{lat:1.31949209,lng:31.36257465},{lat:1.32016833,lng:31.36297650},{lat:1.32095287,lng:31.36336006},{lat:1.32109193,lng:31.36340907},{lat:1.32129039,lng:31.36342484},{lat:1.32224126,lng:31.36328090},{lat:1.32292711,lng:31.36320007},{lat:1.32340923,lng:31.36315959},{lat:1.32376758,lng:31.36316549},{lat:1.32406692,lng:31.36318512},{lat:1.32424355,lng:31.36321254},{lat:1.32478970,lng:31.36334802},{lat:1.32538359,lng:31.36353524},{lat:1.32563764,lng:31.36364558},{lat:1.32577405,lng:31.36362648},{lat:1.32598182,lng:31.36370540},{lat:1.32617997,lng:31.36379598},{lat:1.32649304,lng:31.36392126},{lat:1.32685918,lng:31.36406494},{lat:1.32729100,lng:31.36422340},{lat:1.32749256,lng:31.36427209},{lat:1.32776602,lng:31.36429588},{lat:1.32804586,lng:31.36429478},{lat:1.32820474,lng:31.36430205},{lat:1.32849282,lng:31.36437398},{lat:1.32877789,lng:31.36448051},{lat:1.32907194,lng:31.36456926},{lat:1.32944294,lng:31.36462046},{lat:1.32985823,lng:31.36463464},{lat:1.33009624,lng:31.36462341},{lat:1.33025785,lng:31.36462470},{lat:1.33062830,lng:31.36465336},{lat:1.33102522,lng:31.36468425},{lat:1.33123698,lng:31.36469928},{lat:1.33151982,lng:31.36467881},{lat:1.33177625,lng:31.36462079},{lat:1.33206107,lng:31.36456212},{lat:1.33233918,lng:31.36450613},{lat:1.33251883,lng:31.36448635},{lat:1.33301299,lng:31.36454733},{lat:1.33327267,lng:31.36451846},{lat:1.33362185,lng:31.36444624},{lat:1.33402169,lng:31.36434320},{lat:1.33447810,lng:31.36419428},{lat:1.33509433,lng:31.36397635},{lat:1.33538939,lng:31.36394120},{lat:1.33555473,lng:31.36392632},{lat:1.33590696,lng:31.36392810},{lat:1.33632131,lng:31.36396699},{lat:1.33684617,lng:31.36399919},{lat:1.33779179,lng:31.36402002},{lat:1.33877993,lng:31.36388236},{lat:1.33936283,lng:31.36376502},{lat:1.33973026,lng:31.36368578},{lat:1.34013665,lng:31.36362322},{lat:1.34067313,lng:31.36355065},{lat:1.34122616,lng:31.36349799},{lat:1.34203678,lng:31.36346000},{lat:1.34260027,lng:31.36349618},{lat:1.34281054,lng:31.36353856},{lat:1.34316248,lng:31.36369648},{lat:1.34343184,lng:31.36377395},{lat:1.34365987,lng:31.36378684},{lat:1.34393351,lng:31.36377947},{lat:1.34410423,lng:31.36376352},{lat:1.34459699,lng:31.36360287},{lat:1.34478179,lng:31.36355519},{lat:1.34501413,lng:31.36351162},{lat:1.34538523,lng:31.36346476},{lat:1.34613450,lng:31.36328421},{lat:1.34684259,lng:31.36311392},{lat:1.34712000,lng:31.36304579},{lat:1.34737722,lng:31.36302366},{lat:1.34768914,lng:31.36303911},{lat:1.34825820,lng:31.36307813},{lat:1.34849064,lng:31.36311861},{lat:1.34860639,lng:31.36317851},{lat:1.34875177,lng:31.36330866},{lat:1.34912642,lng:31.36392035},{lat:1.34945538,lng:31.36441732},{lat:1.34968502,lng:31.36472569},{lat:1.34991473,lng:31.36507731},{lat:1.35022181,lng:31.36548463},{lat:1.35039886,lng:31.36575062},{lat:1.35059266,lng:31.36607881},{lat:1.35074927,lng:31.36631961},{lat:1.35095062,lng:31.36659391},{lat:1.35124292,lng:31.36685538},{lat:1.35154016,lng:31.36707486},{lat:1.35207727,lng:31.36741575},{lat:1.35230465,lng:31.36758674},{lat:1.35243773,lng:31.36774114},{lat:1.35256395,lng:31.36797911},{lat:1.35291070,lng:31.36868993},{lat:1.35322990,lng:31.36935244},{lat:1.35358431,lng:31.37005891},{lat:1.35380648,lng:31.37056328},{lat:1.35408518,lng:31.37105195},{lat:1.35449128,lng:31.37166620},{lat:1.35468738,lng:31.37205504},{lat:1.35494455,lng:31.37252265},{lat:1.35516883,lng:31.37291805},{lat:1.35538257,lng:31.37319690},{lat:1.35564147,lng:31.37343418},{lat:1.35595610,lng:31.37372760},{lat:1.35634465,lng:31.37415162},{lat:1.35681486,lng:31.37461226},{lat:1.35709325,lng:31.37485625},{lat:1.35731011,lng:31.37500109},{lat:1.35779697,lng:31.37525293},{lat:1.35881619,lng:31.37575605},{lat:1.35918168,lng:31.37595839},{lat:1.35966967,lng:31.37627228},{lat:1.36007434,lng:31.37648448},{lat:1.36050554,lng:31.37665760},{lat:1.36077942,lng:31.37673577},{lat:1.36102127,lng:31.37679650},{lat:1.36140667,lng:31.37693927},{lat:1.36174634,lng:31.37706451},{lat:1.36197301,lng:31.37716204},{lat:1.36206201,lng:31.37724223},{lat:1.36227158,lng:31.37730954},{lat:1.36252052,lng:31.37741286},{lat:1.36277388,lng:31.37758276},{lat:1.36297815,lng:31.37776912},{lat:1.36312236,lng:31.37795002},{lat:1.36322278,lng:31.37816660},{lat:1.36330171,lng:31.37854826},{lat:1.36349232,lng:31.37916476},{lat:1.36377688,lng:31.37968098},{lat:1.36414441,lng:31.38021781},{lat:1.36454440,lng:31.38066915},{lat:1.36482291,lng:31.38102672},{lat:1.36512165,lng:31.38130580},{lat:1.36546970,lng:31.38162096},{lat:1.36577717,lng:31.38196542},{lat:1.36600567,lng:31.38230162},{lat:1.36622441,lng:31.38261618},{lat:1.36641453,lng:31.38303773},{lat:1.36587167,lng:31.38459815},{lat:1.36521658,lng:31.38620094},{lat:1.36475384,lng:31.38677270},{lat:1.36394344,lng:31.38760939},{lat:1.36224723,lng:31.38947759},{lat:1.36192132,lng:31.38981601},{lat:1.36165018,lng:31.39013634},{lat:1.36114379,lng:31.39060620},{lat:1.36248158,lng:31.39046102},{lat:1.36311153,lng:31.39031620},{lat:1.36342868,lng:31.39031113},{lat:1.36418962,lng:31.39040702},{lat:1.36457354,lng:31.39037592},{lat:1.36534446,lng:31.39010726},{lat:1.36575981,lng:31.38985566},{lat:1.36630297,lng:31.38947981},{lat:1.36694345,lng:31.38900675},{lat:1.36738399,lng:31.38863037},{lat:1.36772371,lng:31.38832270},{lat:1.36803185,lng:31.38796879},{lat:1.36822411,lng:31.38775101},{lat:1.36862882,lng:31.38733475},{lat:1.36888496,lng:31.38706191},{lat:1.36905287,lng:31.38691718},{lat:1.36920450,lng:31.38679357},{lat:1.36939257,lng:31.38666600},{lat:1.36958975,lng:31.38657430},{lat:1.36980030,lng:31.38641403},{lat:1.36999681,lng:31.38624673},{lat:1.37007859,lng:31.38606268},{lat:1.37021526,lng:31.38546864},{lat:1.37034581,lng:31.38486345},{lat:1.37042616,lng:31.38456627},{lat:1.37056012,lng:31.38418187},{lat:1.37092993,lng:31.38313456},{lat:1.37186085,lng:31.38332918},{lat:1.37247549,lng:31.38351015},{lat:1.37286101,lng:31.38362253},{lat:1.37329011,lng:31.38375734},{lat:1.37383723,lng:31.38393074},{lat:1.37453680,lng:31.38413882},{lat:1.37481228,lng:31.38425775},{lat:1.37496404,lng:31.38432647},{lat:1.37507234,lng:31.38433599},{lat:1.37518798,lng:31.38432521},{lat:1.37571354,lng:31.38418479},{lat:1.37595329,lng:31.38415790},{lat:1.37637313,lng:31.38412038},{lat:1.37689127,lng:31.38409384},{lat:1.37721547,lng:31.38410481},{lat:1.37758853,lng:31.38410630},{lat:1.37828360,lng:31.38412597},{lat:1.37901331,lng:31.38412651},{lat:1.37944040,lng:31.38410696},{lat:1.37975493,lng:31.38408970},{lat:1.38027429,lng:31.38404673},{lat:1.38049131,lng:31.38399951},{lat:1.38072781,lng:31.38392154},{lat:1.38109972,lng:31.38375866},{lat:1.38139160,lng:31.38363334},{lat:1.38166847,lng:31.38350825},{lat:1.38191236,lng:31.38344401},{lat:1.38218650,lng:31.38339728},{lat:1.38251907,lng:31.38336922},{lat:1.38274000,lng:31.38334061},{lat:1.38298860,lng:31.38326359},{lat:1.38303108,lng:31.38324117},{lat:1.38300444,lng:31.38269496},{lat:1.38299058,lng:31.38240399},{lat:1.38303619,lng:31.38207058},{lat:1.38304788,lng:31.38181336},{lat:1.38306608,lng:31.38153875},{lat:1.38306996,lng:31.38119916},{lat:1.38306969,lng:31.38090627},{lat:1.38304809,lng:31.38078324},{lat:1.38290826,lng:31.38060303},{lat:1.38260151,lng:31.38037449},{lat:1.38210082,lng:31.38004280},{lat:1.38178023,lng:31.37977891},{lat:1.38144490,lng:31.37941055},{lat:1.38116842,lng:31.37901268},{lat:1.38085631,lng:31.37857637},{lat:1.38054413,lng:31.37809164},{lat:1.38030847,lng:31.37773692},{lat:1.38018418,lng:31.37750926},{lat:1.38006118,lng:31.37733882},{lat:1.37987140,lng:31.37700145},{lat:1.37972401,lng:31.37678607},{lat:1.37964815,lng:31.37667648},{lat:1.37953858,lng:31.37638862},{lat:1.37952650,lng:31.37620990},{lat:1.37954338,lng:31.37599232},{lat:1.37948578,lng:31.37574055},{lat:1.37950952,lng:31.37561276},{lat:1.37960122,lng:31.37543974},{lat:1.37984722,lng:31.37498664},{lat:1.37998336,lng:31.37476179},{lat:1.38007160,lng:31.37463166},{lat:1.38021332,lng:31.37434521},{lat:1.38028744,lng:31.37419815},{lat:1.38034721,lng:31.37398981},{lat:1.38038694,lng:31.37390882},{lat:1.38049143,lng:31.37387791},{lat:1.38066300,lng:31.37381853},{lat:1.38093277,lng:31.37379560},{lat:1.38107478,lng:31.37377195},{lat:1.38115427,lng:31.37373492},{lat:1.38122010,lng:31.37368242},{lat:1.38137781,lng:31.37346923},{lat:1.38156021,lng:31.37323560},{lat:1.38169423,lng:31.37305006},{lat:1.38191898,lng:31.37276202},{lat:1.38204073,lng:31.37261374},{lat:1.38211755,lng:31.37252339},{lat:1.38222218,lng:31.37242138},{lat:1.38229445,lng:31.37233048},{lat:1.38234295,lng:31.37226661},{lat:1.38240519,lng:31.37215101},{lat:1.38250737,lng:31.37192528},{lat:1.38256656,lng:31.37169135},{lat:1.38260128,lng:31.37138829},{lat:1.38263543,lng:31.37118471},{lat:1.38270601,lng:31.37101900},{lat:1.38281752,lng:31.37075037},{lat:1.38289572,lng:31.37057041},{lat:1.38292658,lng:31.37040338},{lat:1.38294682,lng:31.37023607},{lat:1.38302980,lng:31.36998853},{lat:1.38309833,lng:31.36986683},{lat:1.38312795,lng:31.36982481},{lat:1.38316700,lng:31.36979768},{lat:1.38324961,lng:31.36972660},{lat:1.38340153,lng:31.36964547},{lat:1.38355997,lng:31.36957407},{lat:1.38380868,lng:31.36944787},{lat:1.38414289,lng:31.36928093},{lat:1.38426839,lng:31.36917575},{lat:1.38443813,lng:31.36903927},{lat:1.38452529,lng:31.36898835},{lat:1.38460144,lng:31.36894725},{lat:1.38478862,lng:31.36889148},{lat:1.38500344,lng:31.36884451},{lat:1.38532379,lng:31.36878470},{lat:1.38592525,lng:31.36870579},{lat:1.38637149,lng:31.36866420},{lat:1.38650625,lng:31.36867402},{lat:1.38666046,lng:31.36874058},{lat:1.38701237,lng:31.36902659},{lat:1.38752096,lng:31.36940705},{lat:1.38800345,lng:31.36981552},{lat:1.38820518,lng:31.37001262},{lat:1.38834640,lng:31.37013265},{lat:1.38840618,lng:31.37031141},{lat:1.38846565,lng:31.37052675},{lat:1.38854471,lng:31.37067534},{lat:1.38871786,lng:31.37094018},{lat:1.38879378,lng:31.37104665},{lat:1.38890327,lng:31.37112881},{lat:1.38899566,lng:31.37116181},{lat:1.38935266,lng:31.37120785},{lat:1.38954029,lng:31.37125197},{lat:1.38971457,lng:31.37130142},{lat:1.39024225,lng:31.37141668},{lat:1.39038903,lng:31.37143382},{lat:1.39056080,lng:31.37139014},{lat:1.39067314,lng:31.37132293},{lat:1.39080640,lng:31.37124228},{lat:1.39092015,lng:31.37120686},{lat:1.39100171,lng:31.37119847},{lat:1.39128199,lng:31.37122624},{lat:1.39139835,lng:31.37122733},{lat:1.39147796,lng:31.37125608},{lat:1.39159721,lng:31.37132387},{lat:1.39167823,lng:31.37136498},{lat:1.39189255,lng:31.37151681},{lat:1.39206701,lng:31.37164476},{lat:1.39226201,lng:31.37172613},{lat:1.39239930,lng:31.37174418},{lat:1.39256746,lng:31.37170854},{lat:1.39265054,lng:31.37170202},{lat:1.39273763,lng:31.37172916},{lat:1.39281485,lng:31.37178127},{lat:1.39288758,lng:31.37191406},{lat:1.39294357,lng:31.37196727},{lat:1.39300106,lng:31.37212617},{lat:1.39308010,lng:31.37229554},{lat:1.39314162,lng:31.37249168},{lat:1.39319139,lng:31.37257857},{lat:1.39334888,lng:31.37256962},{lat:1.39355914,lng:31.37256049},{lat:1.39374558,lng:31.37254767},{lat:1.39424848,lng:31.37255394},{lat:1.39467188,lng:31.37252934},{lat:1.39486706,lng:31.37252615},{lat:1.39502105,lng:31.37252410},{lat:1.39516632,lng:31.37253187},{lat:1.39545809,lng:31.37258897},{lat:1.39560290,lng:31.37260999},{lat:1.39570052,lng:31.37263879},{lat:1.39577520,lng:31.37265677},{lat:1.39599670,lng:31.37274141},{lat:1.39610799,lng:31.37277867},{lat:1.39651416,lng:31.37286282},{lat:1.39668388,lng:31.37289470},{lat:1.39692267,lng:31.37290477},{lat:1.39724629,lng:31.37287666},{lat:1.39738244,lng:31.37288671},{lat:1.39752834,lng:31.37293396},{lat:1.39767276,lng:31.37298556},{lat:1.39780247,lng:31.37299945},{lat:1.39791524,lng:31.37300610},{lat:1.39804141,lng:31.37300300},{lat:1.39825899,lng:31.37297711},{lat:1.39840489,lng:31.37296120},{lat:1.39862556,lng:31.37295204},{lat:1.39883708,lng:31.37315719},{lat:1.39899164,lng:31.37336120},{lat:1.39916254,lng:31.37362732},{lat:1.39928786,lng:31.37386570},{lat:1.39943416,lng:31.37410080}]},
    {label:"SS3 / SS8 Essy Kavuma",color:"#E65100",path:[{lat:1.51532818,lng:31.35347019},{lat:1.51561658,lng:31.35392749},{lat:1.51600204,lng:31.35462547},{lat:1.51607513,lng:31.35483120},{lat:1.51613010,lng:31.35509164},{lat:1.51636961,lng:31.35624897},{lat:1.51665301,lng:31.35766165},{lat:1.51694194,lng:31.35903234},{lat:1.51705783,lng:31.35933246},{lat:1.51761298,lng:31.36053631},{lat:1.51832062,lng:31.36151984},{lat:1.51909170,lng:31.36258754},{lat:1.51954827,lng:31.36318680},{lat:1.52035225,lng:31.36428595},{lat:1.52090004,lng:31.36500805},{lat:1.52110195,lng:31.36526951},{lat:1.52140777,lng:31.36570755},{lat:1.52182991,lng:31.36631041},{lat:1.52252048,lng:31.36727975},{lat:1.52326303,lng:31.36828311},{lat:1.52385937,lng:31.36914104},{lat:1.52412152,lng:31.36950792},{lat:1.52489520,lng:31.37053213},{lat:1.52528373,lng:31.37105917},{lat:1.52559656,lng:31.37146786},{lat:1.52573548,lng:31.37163776},{lat:1.52586167,lng:31.37176133},{lat:1.52602667,lng:31.37187835},{lat:1.52657890,lng:31.37218553},{lat:1.52691973,lng:31.37229547},{lat:1.52718087,lng:31.37232356},{lat:1.52745424,lng:31.37231230},{lat:1.52773247,lng:31.37231657},{lat:1.52790629,lng:31.37235400},{lat:1.52800282,lng:31.37243536},{lat:1.52802577,lng:31.37254793},{lat:1.52800566,lng:31.37267404},{lat:1.52795178,lng:31.37278370},{lat:1.52781027,lng:31.37287897},{lat:1.52768041,lng:31.37295319},{lat:1.52735458,lng:31.37298577},{lat:1.52694925,lng:31.37307737},{lat:1.52677540,lng:31.37316712},{lat:1.52632496,lng:31.37348851},{lat:1.52607883,lng:31.37365102},{lat:1.52584913,lng:31.37376920},{lat:1.52545647,lng:31.37392961},{lat:1.52498635,lng:31.37408282},{lat:1.52511056,lng:31.37413865},{lat:1.52549260,lng:31.37414911},{lat:1.52570203,lng:31.37421533},{lat:1.52605371,lng:31.37438370},{lat:1.52615643,lng:31.37438192},{lat:1.52643830,lng:31.37430866},{lat:1.52658230,lng:31.37421791},{lat:1.52692125,lng:31.37399287},{lat:1.52701677,lng:31.37393514},{lat:1.52717197,lng:31.37392264},{lat:1.52777541,lng:31.37398150},{lat:1.52808785,lng:31.37406024},{lat:1.52852555,lng:31.37438566},{lat:1.52898436,lng:31.37471363},{lat:1.52921711,lng:31.37503986},{lat:1.52929033,lng:31.37520287},{lat:1.52929308,lng:31.37540675},{lat:1.52928048,lng:31.37562361},{lat:1.52924913,lng:31.37592159},{lat:1.52921565,lng:31.37611575},{lat:1.52925019,lng:31.37650756},{lat:1.52934555,lng:31.37699135},{lat:1.52935276,lng:31.37709334},{lat:1.52924002,lng:31.37736250},{lat:1.52902895,lng:31.37790604},{lat:1.52898666,lng:31.37820942},{lat:1.52893584,lng:31.37848666},{lat:1.52890269,lng:31.37861588},{lat:1.52882801,lng:31.37867157},{lat:1.52860550,lng:31.37869512},{lat:1.52795833,lng:31.37880348},{lat:1.52722688,lng:31.37894511},{lat:1.52688892,lng:31.37909762},{lat:1.52650366,lng:31.37935630},{lat:1.52615204,lng:31.37965216},{lat:1.52574344,lng:31.38010656},{lat:1.52563909,lng:31.38035657},{lat:1.52525214,lng:31.38109325},{lat:1.52487472,lng:31.38199663},{lat:1.52469790,lng:31.38246931},{lat:1.52465753,lng:31.38264997},{lat:1.52470902,lng:31.38286587},{lat:1.52475386,lng:31.38301777},{lat:1.52473459,lng:31.38313082},{lat:1.52462504,lng:31.38323637},{lat:1.52447583,lng:31.38331115},{lat:1.52404096,lng:31.38352905},{lat:1.52386737,lng:31.38369142},{lat:1.52367825,lng:31.38394875},{lat:1.52350210,lng:31.38429661},{lat:1.52344521,lng:31.38443836},{lat:1.52335943,lng:31.38451903},{lat:1.52328412,lng:31.38454250},{lat:1.52302634,lng:31.38451633},{lat:1.52280636,lng:31.38455723},{lat:1.52242214,lng:31.38474124},{lat:1.52186855,lng:31.38510431},{lat:1.52160579,lng:31.38536522},{lat:1.52130077,lng:31.38582446},{lat:1.52109215,lng:31.38629181},{lat:1.52101069,lng:31.38673477},{lat:1.52099601,lng:31.38704177},{lat:1.52107414,lng:31.38750813},{lat:1.52127433,lng:31.38837887},{lat:1.52138946,lng:31.38896623},{lat:1.52141274,lng:31.38927752},{lat:1.52157264,lng:31.39001485},{lat:1.52176833,lng:31.39087422},{lat:1.52192391,lng:31.39164512},{lat:1.52210811,lng:31.39232971},{lat:1.52223158,lng:31.39280771},{lat:1.52225249,lng:31.39310549},{lat:1.52215770,lng:31.39381567},{lat:1.52211905,lng:31.39404981},{lat:1.52202480,lng:31.39427073},{lat:1.52188465,lng:31.39444002},{lat:1.52163781,lng:31.39464198},{lat:1.52107526,lng:31.39500211},{lat:1.51951599,lng:31.39589463},{lat:1.51791698,lng:31.39680014},{lat:1.51642734,lng:31.39762040},{lat:1.51595099,lng:31.39789593},{lat:1.51519703,lng:31.39843918},{lat:1.51468991,lng:31.39882434},{lat:1.51423218,lng:31.39924772},{lat:1.51375153,lng:31.39975420},{lat:1.51346629,lng:31.40011975},{lat:1.51289876,lng:31.40091020},{lat:1.51195475,lng:31.40233859},{lat:1.51054268,lng:31.40152050},{lat:1.51008795,lng:31.40126100},{lat:1.50982071,lng:31.40110626},{lat:1.50939991,lng:31.40092325},{lat:1.50919949,lng:31.40084306},{lat:1.50844075,lng:31.40057875},{lat:1.50760945,lng:31.40031846},{lat:1.50666017,lng:31.40003554},{lat:1.50611108,lng:31.39986806},{lat:1.50556827,lng:31.39969072},{lat:1.50499748,lng:31.39945100},{lat:1.50472850,lng:31.39921625},{lat:1.50436854,lng:31.39886591},{lat:1.50395874,lng:31.39841873},{lat:1.50380253,lng:31.39815105},{lat:1.50363088,lng:31.39794592},{lat:1.50332118,lng:31.39732863},{lat:1.50288002,lng:31.39653656},{lat:1.50267883,lng:31.39622003},{lat:1.50234144,lng:31.39574286},{lat:1.50215516,lng:31.39554967},{lat:1.50179252,lng:31.39522591},{lat:1.50120985,lng:31.39469763},{lat:1.50094216,lng:31.39443631},{lat:1.50071176,lng:31.39421044},{lat:1.50052396,lng:31.39397790},{lat:1.50016131,lng:31.39342919},{lat:1.49979153,lng:31.39281302},{lat:1.49953063,lng:31.39234634},{lat:1.49925877,lng:31.39193925},{lat:1.49879386,lng:31.39130201},{lat:1.49833246,lng:31.39068421},{lat:1.49777269,lng:31.38990336},{lat:1.49751537,lng:31.38953833},{lat:1.49725880,lng:31.38921701},{lat:1.49684853,lng:31.38866664},{lat:1.49622452,lng:31.38777245},{lat:1.49595392,lng:31.38737280},{lat:1.49572215,lng:31.38699941},{lat:1.49553910,lng:31.38665656},{lat:1.49546242,lng:31.38648385},{lat:1.49539103,lng:31.38636124},{lat:1.49526730,lng:31.38605408},{lat:1.49515443,lng:31.38574869},{lat:1.49505510,lng:31.38549407},{lat:1.49483312,lng:31.38506579},{lat:1.49469981,lng:31.38484067},{lat:1.49450197,lng:31.38455529},{lat:1.49425350,lng:31.38426125},{lat:1.49392140,lng:31.38382687},{lat:1.49389899,lng:31.38374582},{lat:1.49208960,lng:31.38277765},{lat:1.49103066,lng:31.38220701},{lat:1.49064744,lng:31.38203919},{lat:1.49032595,lng:31.38191921},{lat:1.48992681,lng:31.38181603},{lat:1.48919588,lng:31.38172207},{lat:1.48851484,lng:31.38167562},{lat:1.48737676,lng:31.38153313},{lat:1.48691010,lng:31.38145996},{lat:1.48621101,lng:31.38128322},{lat:1.48617134,lng:31.38136730},{lat:1.48623663,lng:31.38191999},{lat:1.48639817,lng:31.38323328},{lat:1.48658535,lng:31.38453632},{lat:1.48676970,lng:31.38581795},{lat:1.48677509,lng:31.38599553},{lat:1.48676025,lng:31.38617486},{lat:1.48635760,lng:31.38673099},{lat:1.48610431,lng:31.38710967},{lat:1.48579552,lng:31.38766655},{lat:1.48550604,lng:31.38821393},{lat:1.48522390,lng:31.38887688},{lat:1.48494736,lng:31.38928318},{lat:1.48476951,lng:31.38960738},{lat:1.48459922,lng:31.38985805},{lat:1.48420033,lng:31.39022828},{lat:1.48373059,lng:31.39056079},{lat:1.48336983,lng:31.39077436},{lat:1.48320279,lng:31.39079409},{lat:1.48292135,lng:31.39073687},{lat:1.48259946,lng:31.39053525},{lat:1.48219712,lng:31.39030938},{lat:1.48164022,lng:31.39004032},{lat:1.48142679,lng:31.38994586},{lat:1.48067072,lng:31.38980150},{lat:1.47975942,lng:31.38962280},{lat:1.47933357,lng:31.38954919},{lat:1.47911628,lng:31.38954922},{lat:1.47898243,lng:31.38959230},{lat:1.47885330,lng:31.38969752},{lat:1.47874379,lng:31.39016984},{lat:1.47873359,lng:31.39061207},{lat:1.47872681,lng:31.39113939},{lat:1.47867711,lng:31.39143830},{lat:1.47854912,lng:31.39190789},{lat:1.47840655,lng:31.39242554},{lat:1.47823083,lng:31.39290526},{lat:1.47817999,lng:31.39319362},{lat:1.47826727,lng:31.39363251},{lat:1.47854781,lng:31.39406005},{lat:1.47885781,lng:31.39462833},{lat:1.47896421,lng:31.39501806},{lat:1.47904627,lng:31.39574134},{lat:1.47916321,lng:31.39665261},{lat:1.47923850,lng:31.39722822},{lat:1.47926647,lng:31.39745760},{lat:1.47922284,lng:31.39762655},{lat:1.47913298,lng:31.39768866},{lat:1.47891185,lng:31.39772757},{lat:1.47821343,lng:31.39779833},{lat:1.47736308,lng:31.39784769},{lat:1.47690170,lng:31.39790097},{lat:1.47665456,lng:31.39799600},{lat:1.47579255,lng:31.39854545},{lat:1.47507171,lng:31.39903855},{lat:1.47472743,lng:31.39927275},{lat:1.47436492,lng:31.39948048},{lat:1.47405004,lng:31.39969337},{lat:1.47372865,lng:31.39987438},{lat:1.47358233,lng:31.39992957},{lat:1.47312675,lng:31.40007986},{lat:1.47269982,lng:31.40018756},{lat:1.47211106,lng:31.40026190},{lat:1.47156061,lng:31.40032245},{lat:1.47116397,lng:31.40041970},{lat:1.47048673,lng:31.40059859},{lat:1.47007873,lng:31.40070654},{lat:1.46972421,lng:31.40083933},{lat:1.46927961,lng:31.40109038},{lat:1.46861401,lng:31.40148837},{lat:1.46817084,lng:31.40181272},{lat:1.46775598,lng:31.40219963},{lat:1.46732705,lng:31.40261392},{lat:1.46699372,lng:31.40293462},{lat:1.46642386,lng:31.40336964},{lat:1.46612780,lng:31.40367391},{lat:1.46488137,lng:31.40462902},{lat:1.46476720,lng:31.40476325},{lat:1.46448299,lng:31.40533640},{lat:1.46438202,lng:31.40552903},{lat:1.46430772,lng:31.40594715},{lat:1.46437646,lng:31.40607113},{lat:1.46451459,lng:31.40617456},{lat:1.46466240,lng:31.40633727},{lat:1.46496474,lng:31.40685324},{lat:1.46554738,lng:31.40785647},{lat:1.46568374,lng:31.40808463},{lat:1.46603192,lng:31.40847070},{lat:1.46672015,lng:31.40910910},{lat:1.46708458,lng:31.40941082},{lat:1.46800078,lng:31.41023817},{lat:1.46838224,lng:31.41061721},{lat:1.46878321,lng:31.41092751},{lat:1.46921875,lng:31.41130820},{lat:1.46975117,lng:31.41175948},{lat:1.47043326,lng:31.41238049},{lat:1.47095717,lng:31.41284305},{lat:1.47141234,lng:31.41331222},{lat:1.47171054,lng:31.41358700},{lat:1.47212629,lng:31.41390009},{lat:1.47370325,lng:31.41486425},{lat:1.47463558,lng:31.41536354},{lat:1.47538389,lng:31.41587083},{lat:1.47573401,lng:31.41608336},{lat:1.47609273,lng:31.41627929},{lat:1.47670110,lng:31.41663011},{lat:1.47730194,lng:31.41697609},{lat:1.47827695,lng:31.41754466},{lat:1.47884557,lng:31.41784926},{lat:1.47912616,lng:31.41804535},{lat:1.47938480,lng:31.41821666},{lat:1.47976156,lng:31.41838341},{lat:1.48033141,lng:31.41859423},{lat:1.48124457,lng:31.41887043},{lat:1.48179067,lng:31.41906551},{lat:1.48224621,lng:31.41921519},{lat:1.48256552,lng:31.41934459},{lat:1.48311680,lng:31.41950450},{lat:1.48332087,lng:31.41959898},{lat:1.48349748,lng:31.41971095},{lat:1.48370200,lng:31.41998142},{lat:1.48430567,lng:31.42094250},{lat:1.48519076,lng:31.42224911},{lat:1.48390398,lng:31.42239091},{lat:1.48336821,lng:31.42248510},{lat:1.48227099,lng:31.42274080},{lat:1.48176236,lng:31.42285143},{lat:1.48146479,lng:31.42287511},{lat:1.48128280,lng:31.42291755},{lat:1.48080125,lng:31.42312091},{lat:1.48046721,lng:31.42334925},{lat:1.47995935,lng:31.42368310},{lat:1.47976494,lng:31.42385121},{lat:1.47949153,lng:31.42410910},{lat:1.47914102,lng:31.42436163},{lat:1.47879106,lng:31.42452717},{lat:1.47857916,lng:31.42459068},{lat:1.47799903,lng:31.42471930},{lat:1.47736084,lng:31.42480127},{lat:1.47620357,lng:31.42487124},{lat:1.47534226,lng:31.42493244},{lat:1.47504747,lng:31.42498129},{lat:1.47383813,lng:31.42528972},{lat:1.47329250,lng:31.42550430},{lat:1.47268927,lng:31.42577285},{lat:1.47215241,lng:31.42607455},{lat:1.47182338,lng:31.42634307},{lat:1.47150795,lng:31.42660626},{lat:1.47118834,lng:31.42694266},{lat:1.47081049,lng:31.42723303},{lat:1.47017883,lng:31.42762597},{lat:1.46983989,lng:31.42782731},{lat:1.46939534,lng:31.42801381},{lat:1.46883105,lng:31.42819330},{lat:1.46828278,lng:31.42846020},{lat:1.46797537,lng:31.42870248},{lat:1.46765141,lng:31.42902155},{lat:1.46713448,lng:31.42971254}]},
    {label:"SS4 / SS6 / Powerstage",color:"#2E7D32",path:[{lat:1.56552457,lng:31.31387474},{lat:1.56575351,lng:31.31344001},{lat:1.56590643,lng:31.31311056},{lat:1.56591232,lng:31.31278706},{lat:1.56591822,lng:31.31240496},{lat:1.56587699,lng:31.31202786},{lat:1.56570124,lng:31.31165279},{lat:1.56553637,lng:31.31122896},{lat:1.56533032,lng:31.31091647},{lat:1.56500608,lng:31.31043249},{lat:1.56478454,lng:31.31016481},{lat:1.56446185,lng:31.30970931},{lat:1.56421091,lng:31.30941685},{lat:1.56380632,lng:31.30896832},{lat:1.56362639,lng:31.30876600},{lat:1.56329876,lng:31.30832678},{lat:1.56289192,lng:31.30772358},{lat:1.56257394,lng:31.30726947},{lat:1.56235570,lng:31.30702469},{lat:1.56217297,lng:31.30683508},{lat:1.56189522,lng:31.30663080},{lat:1.56159920,lng:31.30647755},{lat:1.56119583,lng:31.30626781},{lat:1.56084552,lng:31.30609259},{lat:1.56054154,lng:31.30590518},{lat:1.56006957,lng:31.30562585},{lat:1.55957213,lng:31.30530963},{lat:1.55907659,lng:31.30498290},{lat:1.55857610,lng:31.30467630},{lat:1.55831455,lng:31.30451997},{lat:1.55817104,lng:31.30440981},{lat:1.55801723,lng:31.30423452},{lat:1.55786860,lng:31.30402158},{lat:1.55773787,lng:31.30376922},{lat:1.55754246,lng:31.30323365},{lat:1.55735511,lng:31.30231499},{lat:1.55728925,lng:31.30196803},{lat:1.55718162,lng:31.30152497},{lat:1.55705421,lng:31.30108482},{lat:1.55689593,lng:31.30057308},{lat:1.55678643,lng:31.30030359},{lat:1.55664662,lng:31.30006069},{lat:1.55630956,lng:31.29952608},{lat:1.55615680,lng:31.29928279},{lat:1.55589195,lng:31.29879494},{lat:1.55580549,lng:31.29862649},{lat:1.55568317,lng:31.29832534},{lat:1.55558593,lng:31.29798429},{lat:1.55547126,lng:31.29753031},{lat:1.55530141,lng:31.29677034},{lat:1.55508560,lng:31.29573310},{lat:1.55492624,lng:31.29492998},{lat:1.55478795,lng:31.29430475},{lat:1.55463141,lng:31.29353619},{lat:1.55454774,lng:31.29318756},{lat:1.55436320,lng:31.29252159},{lat:1.55426541,lng:31.29218594},{lat:1.55409022,lng:31.29151533},{lat:1.55400418,lng:31.29125354},{lat:1.55376939,lng:31.29071637},{lat:1.55358889,lng:31.29033819},{lat:1.55349880,lng:31.29018806},{lat:1.55336774,lng:31.29007364},{lat:1.55322906,lng:31.28999253},{lat:1.55305879,lng:31.28992143},{lat:1.55212895,lng:31.28956225},{lat:1.55180857,lng:31.28943125},{lat:1.55104870,lng:31.28910953},{lat:1.55077652,lng:31.28894473},{lat:1.55057839,lng:31.28876937},{lat:1.55020490,lng:31.28833122},{lat:1.54979621,lng:31.28776313},{lat:1.54945026,lng:31.28725305},{lat:1.54931801,lng:31.28706724},{lat:1.54922251,lng:31.28693072},{lat:1.54874092,lng:31.28643186},{lat:1.54830708,lng:31.28597622},{lat:1.54817059,lng:31.28585739},{lat:1.54807218,lng:31.28578894},{lat:1.54794263,lng:31.28569328},{lat:1.54774463,lng:31.28557962},{lat:1.54744569,lng:31.28544098},{lat:1.54720103,lng:31.28534916},{lat:1.54685886,lng:31.28526793},{lat:1.54652909,lng:31.28518701},{lat:1.54639298,lng:31.28513351},{lat:1.54626315,lng:31.28505423},{lat:1.54613925,lng:31.28492734},{lat:1.54602209,lng:31.28475174},{lat:1.54587594,lng:31.28442048},{lat:1.54568719,lng:31.28392160},{lat:1.54551192,lng:31.28344897},{lat:1.54537281,lng:31.28292409},{lat:1.54530452,lng:31.28264192},{lat:1.54526384,lng:31.28226091},{lat:1.54523868,lng:31.28194298},{lat:1.54521971,lng:31.28142535},{lat:1.54520106,lng:31.28093879},{lat:1.54518221,lng:31.28067967},{lat:1.54516745,lng:31.28047597},{lat:1.54498147,lng:31.28063657},{lat:1.54465673,lng:31.28100581},{lat:1.54423215,lng:31.28150143},{lat:1.54379202,lng:31.28203596},{lat:1.54361281,lng:31.28225557},{lat:1.54334917,lng:31.28253810},{lat:1.54312510,lng:31.28278282},{lat:1.54297298,lng:31.28295857},{lat:1.54287360,lng:31.28310383},{lat:1.54267340,lng:31.28340266},{lat:1.54243880,lng:31.28381344},{lat:1.54227930,lng:31.28411770},{lat:1.54220460,lng:31.28428291},{lat:1.54216823,lng:31.28439140},{lat:1.54212272,lng:31.28451721},{lat:1.54208892,lng:31.28470318},{lat:1.54204072,lng:31.28498097},{lat:1.54197776,lng:31.28521019},{lat:1.54187508,lng:31.28547154},{lat:1.54182994,lng:31.28561167},{lat:1.54180080,lng:31.28582512},{lat:1.54176895,lng:31.28616933},{lat:1.54174895,lng:31.28632411},{lat:1.54167523,lng:31.28663857},{lat:1.54158118,lng:31.28689117},{lat:1.54143436,lng:31.28718356},{lat:1.54135342,lng:31.28739083},{lat:1.54129110,lng:31.28759892},{lat:1.54124897,lng:31.28786825},{lat:1.54122210,lng:31.28828933},{lat:1.54119945,lng:31.28878958},{lat:1.54113124,lng:31.28910437},{lat:1.54108688,lng:31.28940533},{lat:1.54103837,lng:31.28987324},{lat:1.54096274,lng:31.29011231},{lat:1.54085422,lng:31.29040697},{lat:1.54072865,lng:31.29068234},{lat:1.54062103,lng:31.29111340},{lat:1.54054552,lng:31.29145942},{lat:1.54044987,lng:31.29201468},{lat:1.54038224,lng:31.29232182},{lat:1.54030380,lng:31.29259243},{lat:1.54021536,lng:31.29298223},{lat:1.54013620,lng:31.29335198},{lat:1.54010002,lng:31.29349046},{lat:1.54001138,lng:31.29366913},{lat:1.53984105,lng:31.29398787},{lat:1.53972826,lng:31.29420004},{lat:1.53967637,lng:31.29435266},{lat:1.53963714,lng:31.29444511},{lat:1.53946727,lng:31.29468177},{lat:1.53935968,lng:31.29488347},{lat:1.53929552,lng:31.29505393},{lat:1.53921085,lng:31.29537767},{lat:1.53909737,lng:31.29579072},{lat:1.53901174,lng:31.29597572},{lat:1.53888242,lng:31.29621264},{lat:1.53878330,lng:31.29634265},{lat:1.53858185,lng:31.29657036},{lat:1.53832326,lng:31.29686917},{lat:1.53793847,lng:31.29718020},{lat:1.53760814,lng:31.29749657},{lat:1.53744855,lng:31.29764961},{lat:1.53736506,lng:31.29775596},{lat:1.53727490,lng:31.29791591},{lat:1.53717076,lng:31.29814704},{lat:1.53697040,lng:31.29865263},{lat:1.53683576,lng:31.29892243},{lat:1.53672387,lng:31.29913495},{lat:1.53667912,lng:31.29925906},{lat:1.53666133,lng:31.29941434},{lat:1.53661336,lng:31.29984881},{lat:1.53659637,lng:31.30001221},{lat:1.53654750,lng:31.30026750},{lat:1.53653408,lng:31.30049036},{lat:1.53652973,lng:31.30075124},{lat:1.53655591,lng:31.30133737},{lat:1.53655451,lng:31.30167038},{lat:1.53652909,lng:31.30197736},{lat:1.53645693,lng:31.30244024},{lat:1.53642609,lng:31.30265726},{lat:1.53634690,lng:31.30294036},{lat:1.53623480,lng:31.30324118},{lat:1.53616821,lng:31.30341161},{lat:1.53595929,lng:31.30358776},{lat:1.53571690,lng:31.30372980},{lat:1.53561652,lng:31.30378666},{lat:1.53549302,lng:31.30388806},{lat:1.53497415,lng:31.30433593},{lat:1.53467728,lng:31.30460029},{lat:1.53442064,lng:31.30479231},{lat:1.53428914,lng:31.30490040},{lat:1.53385994,lng:31.30520996},{lat:1.53338620,lng:31.30555791},{lat:1.53308111,lng:31.30577905},{lat:1.53282194,lng:31.30597631},{lat:1.53255991,lng:31.30619996},{lat:1.53238855,lng:31.30636484},{lat:1.53236222,lng:31.30643564},{lat:1.53232250,lng:31.30654221},{lat:1.53228887,lng:31.30668038},{lat:1.53216963,lng:31.30752041},{lat:1.53211969,lng:31.30772784},{lat:1.53198644,lng:31.30810918},{lat:1.53185567,lng:31.30833569},{lat:1.53171741,lng:31.30853606},{lat:1.53162253,lng:31.30874133},{lat:1.53154667,lng:31.30891356},{lat:1.53138418,lng:31.30943918},{lat:1.53127378,lng:31.30986164},{lat:1.53122820,lng:31.31015953},{lat:1.53121577,lng:31.31057103},{lat:1.53121406,lng:31.31115035},{lat:1.53126034,lng:31.31162994},{lat:1.53132889,lng:31.31200957},{lat:1.53137313,lng:31.31231918},{lat:1.53148838,lng:31.31283907},{lat:1.53155128,lng:31.31318516},{lat:1.53160563,lng:31.31342517},{lat:1.53168956,lng:31.31364130},{lat:1.53184666,lng:31.31412665},{lat:1.53195368,lng:31.31450752},{lat:1.53205561,lng:31.31496658},{lat:1.53209671,lng:31.31522665},{lat:1.53213093,lng:31.31545840},{lat:1.53214330,lng:31.31566485},{lat:1.53218522,lng:31.31694468},{lat:1.53220320,lng:31.31766148},{lat:1.53218505,lng:31.31791924},{lat:1.53217139,lng:31.31823633},{lat:1.53215084,lng:31.31860616},{lat:1.53209756,lng:31.31896535},{lat:1.53205234,lng:31.31936303},{lat:1.53201724,lng:31.31963378},{lat:1.53194767,lng:31.31995215},{lat:1.53179442,lng:31.32045063},{lat:1.53153263,lng:31.32111770},{lat:1.53117812,lng:31.32183106},{lat:1.53094821,lng:31.32227810},{lat:1.53069894,lng:31.32280131},{lat:1.53038411,lng:31.32338914},{lat:1.52982256,lng:31.32431141},{lat:1.52949762,lng:31.32489678},{lat:1.52917347,lng:31.32553580},{lat:1.52877481,lng:31.32631796},{lat:1.52853298,lng:31.32674443},{lat:1.52838060,lng:31.32702215},{lat:1.52824036,lng:31.32732360},{lat:1.52792373,lng:31.32800767},{lat:1.52771433,lng:31.32847832},{lat:1.52764428,lng:31.32870386},{lat:1.52760489,lng:31.32887580},{lat:1.52756796,lng:31.32902093},{lat:1.52754868,lng:31.32918595},{lat:1.52756548,lng:31.32930672},{lat:1.52764647,lng:31.32948998},{lat:1.52783249,lng:31.32977697},{lat:1.52805356,lng:31.33015084},{lat:1.52829137,lng:31.33061287},{lat:1.52850460,lng:31.33094195},{lat:1.52871571,lng:31.33130796},{lat:1.52899769,lng:31.33178014},{lat:1.52941203,lng:31.33235894},{lat:1.52952777,lng:31.33254456},{lat:1.52963197,lng:31.33275107},{lat:1.52990591,lng:31.33328860},{lat:1.53026055,lng:31.33395658},{lat:1.53060782,lng:31.33464524},{lat:1.53078194,lng:31.33497646},{lat:1.53089727,lng:31.33519926},{lat:1.53101184,lng:31.33540192},{lat:1.53109308,lng:31.33560163},{lat:1.53113214,lng:31.33578794},{lat:1.53120055,lng:31.33603994},{lat:1.53133811,lng:31.33645439}]},
    {label:"SS5 / SS7",color:"#C62828",path:[{lat:1.53347808,lng:31.35345824},{lat:1.53429127,lng:31.35334361},{lat:1.53546341,lng:31.35314273},{lat:1.53663224,lng:31.35294240},{lat:1.53753615,lng:31.35280014},{lat:1.53837248,lng:31.35266203},{lat:1.53978026,lng:31.35243194},{lat:1.54060588,lng:31.35227258},{lat:1.54113059,lng:31.35213674},{lat:1.54149559,lng:31.35206928},{lat:1.54227007,lng:31.35197885},{lat:1.54251141,lng:31.35193189},{lat:1.54291435,lng:31.35185034},{lat:1.54360190,lng:31.35170695},{lat:1.54425030,lng:31.35161617},{lat:1.54474390,lng:31.35156356},{lat:1.54540742,lng:31.35148090},{lat:1.54623834,lng:31.35134169},{lat:1.54698577,lng:31.35125329},{lat:1.54746384,lng:31.35119428},{lat:1.54817238,lng:31.35110526},{lat:1.54917762,lng:31.35095794},{lat:1.55016153,lng:31.35083077},{lat:1.55099445,lng:31.35070636},{lat:1.55147836,lng:31.35060508},{lat:1.55193168,lng:31.35051273},{lat:1.55227590,lng:31.35041134},{lat:1.55257135,lng:31.35038676},{lat:1.55290875,lng:31.35037726},{lat:1.55320443,lng:31.35036965},{lat:1.55414538,lng:31.35025665},{lat:1.55483110,lng:31.35015981},{lat:1.55556121,lng:31.35003739},{lat:1.55631347,lng:31.34990553},{lat:1.55683399,lng:31.34981181},{lat:1.55724015,lng:31.34973227},{lat:1.55791215,lng:31.34962551},{lat:1.55846498,lng:31.34955733},{lat:1.55944321,lng:31.34942407},{lat:1.55961628,lng:31.34933636},{lat:1.55998067,lng:31.34908767},{lat:1.56017965,lng:31.34895298},{lat:1.56048396,lng:31.34879178},{lat:1.56071727,lng:31.34870796},{lat:1.56104539,lng:31.34865398},{lat:1.56134081,lng:31.34865742},{lat:1.56206606,lng:31.34872013},{lat:1.56273021,lng:31.34879612},{lat:1.56295294,lng:31.34878936},{lat:1.56332591,lng:31.34875111},{lat:1.56375168,lng:31.34866685},{lat:1.56469764,lng:31.34848989},{lat:1.56569046,lng:31.34829566},{lat:1.56630397,lng:31.34818300},{lat:1.56719843,lng:31.34800894},{lat:1.56754316,lng:31.34793236},{lat:1.56777448,lng:31.34790215},{lat:1.56811127,lng:31.34786368},{lat:1.56884028,lng:31.34781360},{lat:1.56946849,lng:31.34774510},{lat:1.57023980,lng:31.34765986},{lat:1.57114663,lng:31.34755127},{lat:1.57195766,lng:31.34748126},{lat:1.57265408,lng:31.34738615},{lat:1.57284611,lng:31.34735740},{lat:1.57324581,lng:31.34727249},{lat:1.57339277,lng:31.34724981},{lat:1.57424533,lng:31.34727145},{lat:1.57435102,lng:31.34724212},{lat:1.57505203,lng:31.34698230},{lat:1.57558686,lng:31.34677748},{lat:1.57591221,lng:31.34661159},{lat:1.57650139,lng:31.34621778},{lat:1.57706561,lng:31.34581019},{lat:1.57747274,lng:31.34555354},{lat:1.57803975,lng:31.34523750},{lat:1.57845828,lng:31.34508070},{lat:1.57882180,lng:31.34496987},{lat:1.57923546,lng:31.34484276},{lat:1.57946612,lng:31.34475579},{lat:1.57995914,lng:31.34454487},{lat:1.58113847,lng:31.34393279},{lat:1.58196679,lng:31.34360033},{lat:1.58228558,lng:31.34339287},{lat:1.58274354,lng:31.34310101},{lat:1.58326783,lng:31.34272410},{lat:1.58367529,lng:31.34245549},{lat:1.58411708,lng:31.34218718},{lat:1.58444478,lng:31.34194048},{lat:1.58465729,lng:31.34171119},{lat:1.58516910,lng:31.34104254},{lat:1.58558795,lng:31.34054152},{lat:1.58584001,lng:31.34027267},{lat:1.58617892,lng:31.33990053},{lat:1.58648672,lng:31.33955154},{lat:1.58666535,lng:31.33938006},{lat:1.58694957,lng:31.33917229},{lat:1.58718973,lng:31.33900914},{lat:1.58761017,lng:31.33875803},{lat:1.58814870,lng:31.33854054},{lat:1.58856625,lng:31.33835952},{lat:1.58908571,lng:31.33810775},{lat:1.58943012,lng:31.33788918},{lat:1.58971811,lng:31.33772752},{lat:1.59008491,lng:31.33756601},{lat:1.59050417,lng:31.33744001},{lat:1.59091072,lng:31.33731895},{lat:1.59141806,lng:31.33720357},{lat:1.59183500,lng:31.33710076},{lat:1.59222376,lng:31.33699441},{lat:1.59277259,lng:31.33673348},{lat:1.59354514,lng:31.33637376},{lat:1.59414339,lng:31.33606822},{lat:1.59467773,lng:31.33576017},{lat:1.59535162,lng:31.33538443},{lat:1.59603153,lng:31.33499520},{lat:1.59660998,lng:31.33465860},{lat:1.59690799,lng:31.33448055},{lat:1.59702088,lng:31.33441510},{lat:1.59721545,lng:31.33427047},{lat:1.59737860,lng:31.33416537},{lat:1.59758872,lng:31.33407127},{lat:1.59794340,lng:31.33402471},{lat:1.59840678,lng:31.33398638},{lat:1.59875263,lng:31.33392876},{lat:1.59915176,lng:31.33383415},{lat:1.59941532,lng:31.33377129},{lat:1.59983462,lng:31.33360614},{lat:1.60037155,lng:31.33336750},{lat:1.60074705,lng:31.33324255},{lat:1.60124235,lng:31.33313667},{lat:1.60172408,lng:31.33303665},{lat:1.60209913,lng:31.33295949},{lat:1.60231466,lng:31.33288426},{lat:1.60257720,lng:31.33275387},{lat:1.60276385,lng:31.33260709},{lat:1.60346966,lng:31.33199778},{lat:1.60393642,lng:31.33167980},{lat:1.60424449,lng:31.33147384},{lat:1.60466957,lng:31.33114246},{lat:1.60508087,lng:31.33083164},{lat:1.60590752,lng:31.33025840},{lat:1.60620499,lng:31.33006454},{lat:1.60662948,lng:31.32979914},{lat:1.60686618,lng:31.32965434},{lat:1.60704206,lng:31.32950241},{lat:1.60733234,lng:31.32921872},{lat:1.60789132,lng:31.32869403},{lat:1.60839072,lng:31.32828632},{lat:1.60867806,lng:31.32809437},{lat:1.60905014,lng:31.32777125},{lat:1.60947076,lng:31.32736521},{lat:1.60991220,lng:31.32691893},{lat:1.61004363,lng:31.32673476},{lat:1.61028328,lng:31.32630655},{lat:1.61062106,lng:31.32597485},{lat:1.61087469,lng:31.32568433},{lat:1.61101981,lng:31.32547264},{lat:1.61144500,lng:31.32481596},{lat:1.61171156,lng:31.32437053},{lat:1.61186654,lng:31.32407024},{lat:1.61250421,lng:31.32313721},{lat:1.61291834,lng:31.32243743},{lat:1.61299759,lng:31.32227250},{lat:1.61308789,lng:31.32199511},{lat:1.61339954,lng:31.32132349},{lat:1.61384537,lng:31.32053660},{lat:1.61399890,lng:31.32102090},{lat:1.61427671,lng:31.32204149},{lat:1.61439790,lng:31.32252056},{lat:1.61432922,lng:31.32377890},{lat:1.61432002,lng:31.32451741},{lat:1.61433495,lng:31.32471877},{lat:1.61453703,lng:31.32555084},{lat:1.61492679,lng:31.32664326},{lat:1.61532529,lng:31.32769704},{lat:1.61563556,lng:31.32864204},{lat:1.61577225,lng:31.32914740},{lat:1.61581470,lng:31.32944834},{lat:1.61577802,lng:31.32971633},{lat:1.61564349,lng:31.33021813},{lat:1.61557623,lng:31.33046830},{lat:1.61553955,lng:31.33080744},{lat:1.61547690,lng:31.33135045},{lat:1.61539199,lng:31.33183125},{lat:1.61536108,lng:31.33204155},{lat:1.61541689,lng:31.33260664},{lat:1.61549121,lng:31.33304685},{lat:1.61558884,lng:31.33337610},{lat:1.61565761,lng:31.33372696},{lat:1.61566931,lng:31.33405501},{lat:1.61563032,lng:31.33442171},{lat:1.61557049,lng:31.33495790},{lat:1.61550331,lng:31.33550923},{lat:1.61561093,lng:31.33621371},{lat:1.61570093,lng:31.33671914},{lat:1.61571549,lng:31.33711117},{lat:1.61580983,lng:31.33754385},{lat:1.61591168,lng:31.33770243},{lat:1.61642578,lng:31.33828170},{lat:1.61688992,lng:31.33883825},{lat:1.61755134,lng:31.33962534},{lat:1.61766446,lng:31.33977934},{lat:1.61782933,lng:31.34007036},{lat:1.61800085,lng:31.34047710},{lat:1.61812517,lng:31.34087460},{lat:1.61826122,lng:31.34125613},{lat:1.61841419,lng:31.34165883},{lat:1.61874595,lng:31.34229913},{lat:1.61909421,lng:31.34285568},{lat:1.61943422,lng:31.34343088},{lat:1.61962637,lng:31.34369549},{lat:1.61992376,lng:31.34396873},{lat:1.62029713,lng:31.34416500},{lat:1.62072194,lng:31.34426380},{lat:1.62149733,lng:31.34452060},{lat:1.62235781,lng:31.34480627},{lat:1.62299353,lng:31.34497125},{lat:1.62373337,lng:31.34511883},{lat:1.62447929,lng:31.34536709},{lat:1.62522079,lng:31.34558881},{lat:1.62551357,lng:31.34571455},{lat:1.62588178,lng:31.34593539},{lat:1.62635051,lng:31.34625535},{lat:1.62695247,lng:31.34671257},{lat:1.62744512,lng:31.34706398},{lat:1.62779681,lng:31.34739388},{lat:1.62801715,lng:31.34766000},{lat:1.62820754,lng:31.34796517},{lat:1.62857598,lng:31.34868590},{lat:1.62901625,lng:31.34938682},{lat:1.62921529,lng:31.34975607},{lat:1.62943060,lng:31.35030975},{lat:1.62956364,lng:31.35070372},{lat:1.62961771,lng:31.35106069},{lat:1.62977488,lng:31.35181798},{lat:1.62987023,lng:31.35217817},{lat:1.63009787,lng:31.35277457},{lat:1.63030295,lng:31.35332571},{lat:1.63045101,lng:31.35373423},{lat:1.63066175,lng:31.35419645},{lat:1.63181104,lng:31.35389912},{lat:1.63219618,lng:31.35386749},{lat:1.63259294,lng:31.35388863},{lat:1.63293663,lng:31.35391250},{lat:1.63330821,lng:31.35384547},{lat:1.63362219,lng:31.35375688},{lat:1.63408384,lng:31.35358602},{lat:1.63428377,lng:31.35346413},{lat:1.63449542,lng:31.35327260},{lat:1.63471197,lng:31.35305507},{lat:1.63491657,lng:31.35289468},{lat:1.63521573,lng:31.35274765},{lat:1.63545073,lng:31.35266825},{lat:1.63568171,lng:31.35263533},{lat:1.63600499,lng:31.35261071},{lat:1.63636351,lng:31.35257257},{lat:1.63693733,lng:31.35247599},{lat:1.63716435,lng:31.35191361},{lat:1.63724848,lng:31.35141686},{lat:1.63732786,lng:31.35097939},{lat:1.63737388,lng:31.35080700},{lat:1.63756545,lng:31.35038862},{lat:1.63760196,lng:31.35027447},{lat:1.63762444,lng:31.34896999},{lat:1.63762697,lng:31.34880896},{lat:1.63786261,lng:31.34802134},{lat:1.63786547,lng:31.34790921},{lat:1.63778414,lng:31.34771245},{lat:1.63739747,lng:31.34719666},{lat:1.63729444,lng:31.34703935},{lat:1.63715352,lng:31.34663808},{lat:1.63696467,lng:31.34598937},{lat:1.63687448,lng:31.34562889},{lat:1.63669210,lng:31.34504871},{lat:1.63663858,lng:31.34484132},{lat:1.63669947,lng:31.34430099},{lat:1.63671464,lng:31.34411568},{lat:1.63666970,lng:31.34399357},{lat:1.63638967,lng:31.34356421},{lat:1.63623873,lng:31.34343895},{lat:1.63584701,lng:31.34317957},{lat:1.63558334,lng:31.34291709},{lat:1.63544608,lng:31.34258424},{lat:1.63548187,lng:31.34223461},{lat:1.63559886,lng:31.34140184},{lat:1.63560486,lng:31.34108827},{lat:1.63553618,lng:31.34053541},{lat:1.63544606,lng:31.34027699},{lat:1.63532738,lng:31.34001841},{lat:1.63509302,lng:31.33971748},{lat:1.63484419,lng:31.33943631},{lat:1.63459909,lng:31.33918585},{lat:1.63408458,lng:31.33851361},{lat:1.63374411,lng:31.33810184},{lat:1.63370413,lng:31.33793473},{lat:1.63374827,lng:31.33750026},{lat:1.63384383,lng:31.33704281},{lat:1.63386857,lng:31.33692510},{lat:1.63383609,lng:31.33652273},{lat:1.63377630,lng:31.33620342},{lat:1.63377534,lng:31.33601190},{lat:1.63385525,lng:31.33583967},{lat:1.63414529,lng:31.33557316},{lat:1.63434526,lng:31.33540662},{lat:1.63447635,lng:31.33528036},{lat:1.63462142,lng:31.33508262},{lat:1.63468438,lng:31.33493460},{lat:1.63471097,lng:31.33480188},{lat:1.63450261,lng:31.33463451},{lat:1.63422533,lng:31.33450916},{lat:1.63411018,lng:31.33444185},{lat:1.63394296,lng:31.33441081},{lat:1.63365099,lng:31.33438718},{lat:1.63343610,lng:31.33437661},{lat:1.63302964,lng:31.33433165},{lat:1.63269363,lng:31.33428180},{lat:1.63243094,lng:31.33421717},{lat:1.63176910,lng:31.33409126},{lat:1.63162372,lng:31.33405247},{lat:1.63140396,lng:31.33395611},{lat:1.63038296,lng:31.33368651},{lat:1.63040550,lng:31.33328035},{lat:1.63032664,lng:31.33288977},{lat:1.63028602,lng:31.33259739},{lat:1.63028598,lng:31.33221448},{lat:1.63026544,lng:31.33188839},{lat:1.63015166,lng:31.33139502},{lat:1.63008419,lng:31.33101137},{lat:1.63004276,lng:31.33057857},{lat:1.62999743,lng:31.33012693},{lat:1.62997867,lng:31.32979696},{lat:1.62998295,lng:31.32961145},{lat:1.63001107,lng:31.32926937},{lat:1.63008239,lng:31.32888065},{lat:1.63008924,lng:31.32863669},{lat:1.63004952,lng:31.32822770},{lat:1.62974666,lng:31.32675954},{lat:1.62963035,lng:31.32616610},{lat:1.62953593,lng:31.32558991},{lat:1.62950648,lng:31.32517531},{lat:1.62948692,lng:31.32474199},{lat:1.62953883,lng:31.32444298},{lat:1.62966477,lng:31.32405607},{lat:1.62970361,lng:31.32380306},{lat:1.62968170,lng:31.32358442},{lat:1.62953294,lng:31.32314000},{lat:1.62929126,lng:31.32259888},{lat:1.62884982,lng:31.32171394},{lat:1.62857067,lng:31.32118770},{lat:1.62844403,lng:31.32088027},{lat:1.62843685,lng:31.32068956},{lat:1.62851457,lng:31.32033392},{lat:1.62859379,lng:31.32005068},{lat:1.62865323,lng:31.31966431},{lat:1.62875268,lng:31.31896454}]},
  ];

  window.addKMLStageOverlays = function(gmap) {
    // Start & FF markers
    var stageMarkers = [
      {label:'S',title:'SS1/SS2/SS9 START',pos:{lat:1.33031,lng:31.31812},bg:'#1976D2'},
      {label:'FF',title:'SS1/SS2/SS9 FINISH',pos:{lat:1.39943,lng:31.37410},bg:'#1976D2'},
      {label:'S',title:'SS3/SS8 START',pos:{lat:1.51534,lng:31.35347},bg:'#E65100'},
      {label:'FF',title:'SS3/SS8 FINISH',pos:{lat:1.46714,lng:31.42971},bg:'#E65100'},
      {label:'S',title:'SS4/SS6/PS START',pos:{lat:1.56552,lng:31.31387},bg:'#2E7D32'},
      {label:'FF',title:'SS4/SS6/PS FINISH',pos:{lat:1.53134,lng:31.33645},bg:'#2E7D32'},
      {label:'S',title:'SS5/SS7 START',pos:{lat:1.53349,lng:31.35345},bg:'#C62828'},
      {label:'FF',title:'SS5/SS7 FINISH',pos:{lat:1.62875,lng:31.31896},bg:'#C62828'},
      {label:'SP',title:'Service Park - Dwoli',pos:{lat:1.50714,lng:31.35010},bg:'#555555'},
      {label:'SP',title:'Service Park - Kontik',pos:{lat:1.40997,lng:31.37220},bg:'#555555'}
    ];
    stageMarkers.forEach(function(m){
      var sz=m.label.length>1?10:14;
      var r=m.label==='SP'?15:18;
      var svg='<svg xmlns="http://www.w3.org/2000/svg" width="'+(r*2)+'" height="'+(r*2)+'" viewBox="0 0 '+(r*2)+' '+(r*2)+'">'
        +'<circle cx="'+r+'" cy="'+r+'" r="'+(r-1)+'" fill="'+m.bg+'" stroke="#fff" stroke-width="2"/>'
        +'<text x="'+r+'" y="'+(r+4)+'" font-family="Arial" font-weight="bold" font-size="'+sz+'" fill="#fff" text-anchor="middle">'+m.label+'</text>'
        +'</svg>';
      new google.maps.Marker({
        position:m.pos,map:gmap,title:m.title,zIndex:10,
        icon:{url:'data:image/svg+xml;charset=UTF-8,'+encodeURIComponent(svg),
          scaledSize:new google.maps.Size(r*2,r*2),
          anchor:new google.maps.Point(r,r)}
      });
    });

    var legend = document.createElement('div');
    legend.id = 'kml-stage-legend';
    legend.style.cssText = 'background:rgba(255,255,255,0.93);padding:8px 12px;border-radius:8px;font-size:12px;font-family:Arial,sans-serif;line-height:1.6;box-shadow:0 2px 8px rgba(0,0,0,0.3);max-width:200px;';
    legend.innerHTML = '<b style="font-size:13px">Stage Routes</b><br>';

    stageRoutes.forEach(function(stage) {
      var poly = new google.maps.Polyline({
        path: stage.path,
        geodesic: true,
        strokeColor: stage.color,
        strokeOpacity: 0.85,
        strokeWeight: 4,
        map: gmap,
        zIndex: 5
      });

      // Label marker at midpoint
      var midIdx = Math.floor(stage.path.length / 2);
      var midPt = stage.path[midIdx];
      var marker = new google.maps.Marker({
        position: midPt,
        map: gmap,
        label: { text: stage.label.split('/')[0].trim(), color: '#fff', fontWeight: 'bold', fontSize: '11px' },
        icon: { path: google.maps.SymbolPath.CIRCLE, scale: 0, fillOpacity: 0 },
        title: stage.label,
        zIndex: 6
      });

      var rowColor = stage.color;
      legend.innerHTML += '<span style="display:inline-block;width:20px;height:4px;background:' + rowColor + ';vertical-align:middle;margin-right:5px;border-radius:2px"></span>' + stage.label.replace('\n', '<br>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;') + '<br>';
    });

    // Position legend
    gmap.controls[google.maps.ControlPosition.RIGHT_TOP].push(legend);

    // Auto-fit map to show all stage routes (Hoima rally area)
    var bounds = new google.maps.LatLngBounds();
    stageRoutes.forEach(function(stage) {
      stage.path.forEach(function(pt) { bounds.extend(pt); });
    });
    gmap.fitBounds(bounds);
  };

  // (hook removed - called directly from initMap)
  var _origInit = window.initMap;
  if (typeof _origInit === 'function') {
    window.initMap = function() {
      _origInit.apply(this, arguments);
      // Try to get the map instance
      setTimeout(function() {
        // Look for the map in known variable
        if (typeof map !== 'undefined' && map && typeof addStageOverlays === 'function') { addStageOverlays(map); }
      }, 500);
    };
  } else {
    // initMap not defined yet — hook after Google Maps loads
    var _origCb = window.___gmaps_stage_cb;
    window.___gmaps_stage_cb = function(gmap) { addStageOverlays(gmap); };
  }
})();
// ── End KML Stage Route Overlays ──────────────────────────────────────────────

</script>

<script>
// Dynamic KML Stage Overlays
(function(){
  var _kmlPoly = [];
  var _kmlMark = [];

  function clearKml() {
    _kmlPoly.forEach(function(p){ p.setMap(null); });
    _kmlMark.forEach(function(m){ m.setMap(null); });
    _kmlPoly = []; _kmlMark = [];
    var old = document.getElementById("kml-legend");
    if (old) old.remove();
  }

  function rhRouteGeo(pts) {
    // pts: [[lat,lng],...] -> cumulative length (m) and a point/bearing at any distance
    var R = 6371000, rad = Math.PI / 180, cum = [0];
    function seg(a, b) { var dx = (b[1] - a[1]) * rad * Math.cos(a[0] * rad) * R, dy = (b[0] - a[0]) * rad * R; return Math.sqrt(dx * dx + dy * dy); }
    for (var i = 1; i < pts.length; i++) cum.push(cum[i - 1] + seg(pts[i - 1], pts[i]));
    return { len: cum[cum.length - 1],
      nearEnds: function (q, m, others) { return (others || [pts[0], pts[pts.length - 1]]).some(function (e) { return seg(q, e) < m; }); },
      at: function (d) {
      for (var i = 1; i < pts.length; i++) if (cum[i] >= d) {
        var a = pts[i - 1], b = pts[i], f = (d - cum[i - 1]) / ((cum[i] - cum[i - 1]) || 1);
        return [a[0] + (b[0] - a[0]) * f, a[1] + (b[1] - a[1]) * f];
      }
      return pts[pts.length - 1];
    } };
  }
  function rhEsc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]; }); }
  // Stage label chip, broadcast style: coloured block with SS number, then name and distance
  function rhChipSvg(code, name, km, col) {
    var t1 = rhEsc(code), t2 = rhEsc(name) + (km ? '  ·  ' + km : '');
    var w1 = Math.max(26, t1.length * 7.4 + 14), w2 = t2.length * 6.1 + 16, w = w1 + w2, h = 24;
    return { w: w, h: h, svg: '<svg xmlns="http://www.w3.org/2000/svg" width="' + w + '" height="' + h + '" viewBox="0 0 ' + w + ' ' + h + '">' +
      '<rect x="0.5" y="0.5" width="' + (w - 1) + '" height="' + (h - 1) + '" rx="4" fill="#0f1720" stroke="#fff" stroke-width="1"/>' +
      '<path d="M4.5 0.5 H' + w1 + ' V' + (h - 0.5) + ' H4.5 A4 4 0 0 1 0.5 ' + (h - 4.5) + ' V4.5 A4 4 0 0 1 4.5 0.5 Z" fill="' + col + '"/>' +
      '<text x="' + (w1 / 2) + '" y="16" font-family="Arial,sans-serif" font-weight="900" font-size="11.5" fill="#fff" text-anchor="middle">' + t1 + '</text>' +
      '<text x="' + (w1 + 8) + '" y="16" font-family="Arial,sans-serif" font-weight="700" font-size="10.5" fill="#fff">' + t2 + '</text></svg>' };
  }
  // Distance board along the route ("0.5 km")
  function rhKmSvg(txt, col) {
    var w = txt.length * 6 + 12, h = 16;
    return { w: w, h: h, svg: '<svg xmlns="http://www.w3.org/2000/svg" width="' + w + '" height="' + h + '" viewBox="0 0 ' + w + ' ' + h + '">' +
      '<rect x="0.75" y="0.75" width="' + (w - 1.5) + '" height="' + (h - 1.5) + '" rx="3" fill="#fff" stroke="' + col + '" stroke-width="1.5"/>' +
      '<text x="' + (w / 2) + '" y="11.5" font-family="Arial,sans-serif" font-weight="800" font-size="9.5" fill="#0f1720" text-anchor="middle">' + txt + '</text></svg>' };
  }
  function rhSplitLabel(label) {
    var m = String(label || '').match(/^\s*((?:SS|PS|SSS)\s*\d+(?:\s*\/\s*(?:SS|PS|SSS)?\s*\d+)*)\s*[-–:·]?\s*(.*)$/i);
    return m ? { code: m[1].replace(/\s+/g, '').toUpperCase(), name: m[2] || '' } : { code: 'SS', name: String(label || '') };
  }
  function rhFlagSvg(kind, col, mirror, code) {
    // Start = green flag, FF = chequered flag, with a tag in the stage colour naming the stage (SS1, SS2 ...).
    // mirror = flag flies to the left (used when another stage's flag stands just to the east)
    var x0 = mirror ? 4 : 8, px = mirror ? 33 : 7, f = '';
    if (kind === 'FF') {
      for (var r = 0; r < 3; r++) for (var c = 0; c < 4; c++)
        f += '<rect x="' + (x0 + c * 7) + '" y="' + (3 + r * 6) + '" width="7" height="6" fill="' + ((r + c) % 2 ? '#111' : '#fff') + '"/>';
      f += '<rect x="' + x0 + '" y="3" width="28" height="18" fill="none" stroke="#111" stroke-width="1.2"/>';
    } else {
      f = '<rect x="' + x0 + '" y="3" width="28" height="18" fill="#12a150" stroke="#0b6b35" stroke-width="1.2"/>' +
          '<text x="' + (x0 + 14) + '" y="15.2" font-family="Arial,sans-serif" font-weight="900" font-size="7.6" fill="#fff" text-anchor="middle" letter-spacing=".3">START</text>';
    }
    if (code) f += '<rect x="' + x0 + '" y="21" width="28" height="10" fill="' + (col || '#e10600') + '" stroke="#fff" stroke-width=".8"/>' +
      '<text x="' + (x0 + 14) + '" y="28.6" font-family="Arial,sans-serif" font-weight="900" font-size="7.6" fill="#fff" text-anchor="middle">' + rhEsc(code) + '</text>';
    else if (col) f += '<rect x="' + x0 + '" y="21" width="28" height="4" fill="' + col + '" stroke="#fff" stroke-width=".8"/>';
    return '<svg xmlns="http://www.w3.org/2000/svg" width="40" height="50" viewBox="0 0 40 50">' +
      '<line x1="' + px + '" y1="2" x2="' + px + '" y2="46" stroke="#fff" stroke-width="4.5" stroke-linecap="round"/>' +
      '<line x1="' + px + '" y1="2" x2="' + px + '" y2="46" stroke="#333" stroke-width="2.2" stroke-linecap="round"/>' +
      '<g style="filter:drop-shadow(0 1px 1.5px rgba(0,0,0,.45))">' + f + '</g>' +
      '<circle cx="' + px + '" cy="46" r="3.6" fill="' + (col || '#e10600') + '" stroke="#fff" stroke-width="1.6"/></svg>';
  }
  // Flags of the same kind within ~25 m: the western one flies left, the eastern one right, so both stay readable.
  // items: [{la, lo, k}] -> array of booleans (true = mirror)
  function rhFlagSides(items) {
    return items.map(function (a, i) {
      return items.some(function (b, j) {
        if (i === j || a.k !== b.k) return false;
        var dx = (b.lo - a.lo) * 111320 * Math.cos(a.la * Math.PI / 180), dy = (b.la - a.la) * 110574;
        return Math.sqrt(dx * dx + dy * dy) < 25 && (dx > 0.01 || (Math.abs(dx) <= 0.01 && j > i));
      });
    });
  }

  window.loadKmlForEvent = function(eventId) {
    clearKml();
    if (!eventId) return;
    fetch("/get_kml_routes.php?event_id=" + eventId)
      .then(function(r){ return r.json(); })
      .then(function(data){
        window._opsKmlRoutes = data.routes || [];
        if (!data.routes || !data.routes.length) return;
        var bounds = new google.maps.LatLngBounds();
        var allEnds = [];
        data.routes.forEach(function(s){ var a = s.path[0], b = s.path[s.path.length - 1]; allEnds.push([a.lat, a.lng], [b.lat, b.lng]); });
        data.routes.forEach(function(stage, si){
          // dark casing under the coloured line so it reads on road, terrain and satellite maps
          _kmlPoly.push(new google.maps.Polyline({ path: stage.path, geodesic: true,
            strokeColor: '#0f1720', strokeOpacity: 0.55, strokeWeight: 9, map: map, zIndex: 4 }));
          var ll = stage.path.map(function(p){ return [p.lat, p.lng]; }), geo = rhRouteGeo(ll);
          var sl = rhSplitLabel(stage.label), kmTxt = (geo.len / 1000).toFixed(2) + ' km';
          var chip = rhChipSvg(sl.code, sl.name, kmTxt, stage.color);
          _kmlMark.push(new google.maps.Marker({ position: stage.path[0], map: map, zIndex: 13, title: stage.label,
            icon: { url: "data:image/svg+xml;charset=UTF-8," + encodeURIComponent(chip.svg),
              scaledSize: new google.maps.Size(chip.w, chip.h), anchor: new google.maps.Point(chip.w / 2, chip.h + 54 + si * (chip.h + 4)) } }));
          for (var dkm = 500; dkm < geo.len - 150; dkm += 500) {
            var kb = rhKmSvg((dkm / 1000).toFixed(1) + ' km', stage.color), kp = geo.at(dkm);
            if (geo.nearEnds(kp, 12, allEnds)) continue;
            _kmlMark.push(new google.maps.Marker({ position: {lat: kp[0], lng: kp[1]}, map: map, zIndex: 9,
              title: stage.label + ': ' + (dkm / 1000).toFixed(1) + ' km from start',
              icon: { url: "data:image/svg+xml;charset=UTF-8," + encodeURIComponent(kb.svg),
                scaledSize: new google.maps.Size(kb.w, kb.h), anchor: new google.maps.Point(kb.w / 2, kb.h / 2) } }));
          }
          var poly = new google.maps.Polyline({
            path: stage.path, geodesic: true,
            strokeColor: stage.color, strokeOpacity: 1,
            strokeWeight: 5, map: map, zIndex: 5,
            // Direction of travel: white chevrons every 70 px (lanes overlap on a circuit)
            icons: [{ icon: { path: google.maps.SymbolPath.FORWARD_OPEN_ARROW, scale: 2.2,
                              strokeColor: '#ffffff', strokeOpacity: 1, strokeWeight: 2.2 },
                      offset: '35px', repeat: '70px' }]
          });
          _kmlPoly.push(poly);
          stage.path.forEach(function(pt){ bounds.extend(pt); });
        });
        var flagItems = data.markers.map(function(m){ return {la: m.pos.lat, lo: m.pos.lng, k: (m.label === 'S' || m.label === 'FF') ? m.label : '-'}; });
        var flagMir = rhFlagSides(flagItems);
        data.markers.forEach(function(m, mi){
          if (m.label === 'S' || m.label === 'FF') {
            var mir = flagMir[mi], fcode = rhSplitLabel(m.title).code;
            if (fcode === 'SS') fcode = '';
            _kmlMark.push(new google.maps.Marker({
              position: m.pos, map: map, title: m.title, zIndex: m.label === 'FF' ? 12 : 11,
              icon: { url: "data:image/svg+xml;charset=UTF-8," + encodeURIComponent(rhFlagSvg(m.label, m.bg, mir, fcode)),
                scaledSize: new google.maps.Size(40, 50), anchor: new google.maps.Point(mir ? 33 : 7, 46) }
            }));
            return;
          }
          var r = m.label.length > 1 ? 15 : 18;
          var fs = m.label.length > 2 ? 9 : m.label.length > 1 ? 11 : 14;
          var svg = '<svg xmlns="http://www.w3.org/2000/svg" width="' + (r*2) + '" height="' + (r*2) + '" viewBox="0 0 ' + (r*2) + ' ' + (r*2) + '">'
            + '<circle cx="' + r + '" cy="' + r + '" r="' + (r-1) + '" fill="' + m.bg + '" stroke="#fff" stroke-width="2"/>'
            + '<text x="' + r + '" y="' + (r+4) + '" font-family="Arial" font-weight="bold" font-size="' + fs + '" fill="#fff" text-anchor="middle">' + m.label + '</text>'
            + '</svg>';
          var mk = new google.maps.Marker({
            position: m.pos, map: map, title: m.title, zIndex: 10,
            icon: { url: "data:image/svg+xml;charset=UTF-8," + encodeURIComponent(svg),
              scaledSize: new google.maps.Size(r*2, r*2),
              anchor: new google.maps.Point(r, r) }
          });
          _kmlMark.push(mk);
        });
        var legend = document.createElement("div");
        legend.id = "kml-legend";
        legend.style.cssText = "background:rgba(255,255,255,0.93);padding:8px 12px;border-radius:8px;font-size:12px;font-family:Arial,sans-serif;line-height:1.6;box-shadow:0 2px 8px rgba(0,0,0,0.3);max-width:200px;";
        legend.innerHTML = "<b style='font-size:13px'>Stage Routes</b><br>";
        data.routes.forEach(function(stage){
          legend.innerHTML += "<span style='display:inline-block;width:20px;height:4px;background:" + stage.color + ";vertical-align:middle;margin-right:5px;border-radius:2px'></span>" + stage.label + "<br>";
        });
        map.controls[google.maps.ControlPosition.RIGHT_TOP].push(legend);
        if (!bounds.isEmpty()) map.fitBounds(bounds);
      })
      .catch(function(e){ console.warn("KML load failed:", e); });
  };

  function hookSelector() {
    var sel = document.getElementById("eventSelector");
    if (!sel) { setTimeout(hookSelector, 500); return; }
    sel.addEventListener("change", function(){ window.loadKmlForEvent(this.value); });
    setTimeout(function(){
      if (typeof map !== "undefined" && map && sel.value) {
        window.loadKmlForEvent(sel.value);
      }
    }, 1500);
  }
  hookSelector();

  // ── Cars on stage: started by the start marshal -> drive along the stage route; finished -> stop at the flag with the time ──
  (function () {
    var cars = {}, offset = 0, AVG_KMH = 55;
    function fmtT(s) { if (s == null) return ''; var m = Math.floor(s / 60), r = s - m * 60; return m + ':' + (r < 10 ? '0' : '') + r.toFixed(2); }
    function routeFor(c) {
      var rs = window._opsKmlRoutes || [];
      if (!rs.length) return null;
      var hit = rs.filter(function (r) { return rhSplitLabel(r.label).code === String(c.code).toUpperCase(); })[0];
      var lane = String(c.name || '').replace(/\(.*?\)/g, '').trim().toLowerCase();
      if (!hit && lane) hit = rs.filter(function (r) { return r.label.toLowerCase().indexOf(lane) >= 0; })[0];
      if (!hit && c.start_pt) {                                       // the route that starts nearest this stage's start
        var best = 1e9; rs.forEach(function (r) { var p = r.path[0], d = Math.abs(p.lat - c.start_pt.lat) + Math.abs(p.lng - c.start_pt.lng); if (d < best && d < 0.002) { best = d; hit = r; } });
      }
      if (!hit) {                                                     // lane letter ("Lane B", or SS1B): Lane A = 1st route, Lane B = 2nd
        var lm = String(c.name || '').match(/\blane\s*([A-Z])\b/i) || String(c.code).match(/\d([A-Z])$/i);
        if (lm) hit = rs[(lm[1].toUpperCase().charCodeAt(0) - 65) % rs.length];
      }
      if (!hit) { var n = parseInt(String(c.code).replace(/\D/g, ''), 10); if (n) hit = rs[(n - 1) % rs.length]; }   // Loop 2 runs the Loop 1 lanes
      if (!hit) return null;
      if (!hit._geo) { hit._geo = rhRouteGeo(hit.path.map(function (p) { return [p.lat, p.lng]; })); }
      return hit;
    }
    function icon(c, col, deg) {
      var num = rhEsc(c.car), w = 44, h = 44, tag = '';
      var svg = '<svg xmlns="http://www.w3.org/2000/svg" width="' + w + '" height="' + h + '" viewBox="0 0 44 44">' +
        '<g transform="rotate(' + Math.round(deg) + ' 22 22)"><path d="M22 1 L29 11 L15 11 Z" fill="' + col + '" stroke="#fff" stroke-width="1.5"/></g>' +
        '<circle cx="22" cy="22" r="13" fill="#0f1720" stroke="' + col + '" stroke-width="4"/>' +
        '<text x="22" y="26.5" font-family="Arial,sans-serif" font-weight="900" font-size="' + (num.length > 2 ? 10 : 12.5) + '" fill="#fff" text-anchor="middle">' + num + '</text></svg>';
      return { url: 'data:image/svg+xml;charset=UTF-8,' + encodeURIComponent(svg), scaledSize: new google.maps.Size(w, h), anchor: new google.maps.Point(22, 22) };
    }
    function finIcon(c, col) {
      var t = c.dnf ? 'DNF' : fmtT(c.elapsed), txt = '#' + rhEsc(c.car) + '  ' + rhEsc(c.code) + '  ' + t;
      var w = Math.round(txt.length * 7.2 + 20), h = 26;
      var svg = '<svg xmlns="http://www.w3.org/2000/svg" width="' + w + '" height="' + (h + 8) + '" viewBox="0 0 ' + w + ' ' + (h + 8) + '">' +
        '<rect x="1" y="1" width="' + (w - 2) + '" height="' + (h - 2) + '" rx="5" fill="' + (c.dnf ? '#d7263d' : '#0f1720') + '" stroke="' + col + '" stroke-width="2"/>' +
        '<path d="M' + (w / 2 - 6) + ' ' + (h - 1) + ' L' + (w / 2) + ' ' + (h + 7) + ' L' + (w / 2 + 6) + ' ' + (h - 1) + ' Z" fill="' + col + '"/>' +
        '<text x="' + (w / 2) + '" y="17.5" font-family="Arial,sans-serif" font-weight="900" font-size="12" fill="#fff" text-anchor="middle">🏁 ' + txt + '</text></svg>';
      return { url: 'data:image/svg+xml;charset=UTF-8,' + encodeURIComponent(svg), scaledSize: new google.maps.Size(w, h + 8), anchor: new google.maps.Point(w / 2, h + 8 + 34) };
    }
    // Distance along the route: the car drives the whole mapped route at average sprint pace and ends at the
    // flying finish (FF), where it waits until the finish marshal records its time
    function distFor(c, len, now) {
      var t = Math.max(0, (now - c.start_ms) / 1000), exp = len / (AVG_KMH / 3.6);
      return Math.min(1, t / exp) * len;
    }
    function frame() {
      if (typeof map === 'undefined' || !map) return;
      var now = Date.now() + offset;
      Object.keys(cars).forEach(function (k) {
        var c = cars[k], r = routeFor(c);
        if (!r) return;
        var g = r._geo, d = distFor(c, g.len, now);
        if (c.finished) {                                   // glide to the finish line over 1.5 s, then stay there
          if (c._fd == null) { c._fd = c._ld != null ? c._ld : g.len; c._ft = Date.now(); }
          d = c._fd + (g.len - c._fd) * Math.max(0, Math.min(1, (Date.now() - c._ft) / 1500));
        }
        c._ld = d;
        var p = g.at(d);
        var a = g.at(Math.max(0, Math.min(d, g.len - 6))), b = g.at(Math.min(g.len, Math.max(d, 6) + 6));   // heading along the route
        var head = Math.atan2((b[1] - a[1]) * Math.cos(a[0] * Math.PI / 180), b[0] - a[0]) * 180 / Math.PI;
        if (!c.m) c.m = new google.maps.Marker({ map: map, zIndex: 40, title: '#' + c.car + ' ' + c.driver + ' · ' + c.code });
        c.m.setPosition({ lat: p[0], lng: p[1] });
        var key = Math.round(head / 8);
        if (c._k !== key) { c._k = key; c.m.setIcon(typeof rallyCarMapIcon === 'function' ? rallyCarMapIcon(c.car, (head + 360) % 360) : icon(c, r.color, head)); }   // same top-down rally car as the trackers
        if (c.finished && d >= g.len && !c.f) {
          c.f = new google.maps.Marker({ map: map, zIndex: 41, position: { lat: p[0], lng: p[1] }, icon: finIcon(c, r.color),
            title: '#' + c.car + ' ' + c.driver + ' finished ' + c.code + (c.dnf ? ' (DNF)' : ' in ' + fmtT(c.elapsed)) });
        }
      });
    }
    function load() {
      var sel = document.getElementById('eventSelector');
      if (!sel || !sel.value) return;
      fetch('?ajax=stage_cars&event_id=' + encodeURIComponent(sel.value), { credentials: 'same-origin' })
        .then(function (r) { return r.json(); }).then(function (j) {
          if (!j || !j.success) return;
          offset = j.server_ms - Date.now();
          var seen = {};
          j.cars.forEach(function (c) {
            var k = c.code + '|' + c.car; seen[k] = 1;
            var o = cars[k];
            if (!o) { cars[k] = c; return; }
            var was = o.finished; Object.assign(o, { finished: c.finished, dnf: c.dnf, elapsed: c.elapsed, start_ms: c.start_ms, driver: c.driver });
            if (!was && c.finished) o._k = null;
          });
          Object.keys(cars).forEach(function (k) { if (!seen[k]) { var o = cars[k]; if (o.m) o.m.setMap(null); if (o.f) o.f.setMap(null); delete cars[k]; } });
        }).catch(function () {});
    }
    var es = document.getElementById('eventSelector');
    if (es) es.addEventListener('change', function () { Object.keys(cars).forEach(function (k) { var o = cars[k]; if (o.m) o.m.setMap(null); if (o.f) o.f.setMap(null); }); cars = {}; load(); });
    setTimeout(load, 2500); setInterval(load, 3000); setInterval(frame, 120);
  })();
})();
// End Dynamic KML Stage Overlays
</script>

<script>
// Stage Leaderboard (right sidebar): overall standings after the latest stage
// with times (all stages added up, same calculation as the public results page),
// with a switch to that stage's own times.
(function(){
  var state = { eventId: null, sectionId: 0, mode: 'overall', busy: false };
  function esc(t){ var d = document.createElement('div'); d.textContent = t == null ? '' : String(t); return d.innerHTML; }

  function render(d){
    var lb = document.getElementById('leaderboard'); if (!lb) return;
    var stages = d.stages || [];
    if (!stages.length) { lb.innerHTML = '<div style="color:var(--mist);text-align:center;padding:20px 0">No stage times yet</div>'; return; }
    var latest = stages[stages.length - 1].id;
    var cur = stages.filter(function(s){ return s.id === d.section_id; })[0] || stages[stages.length - 1];
    var h = '<div style="display:flex;gap:6px;margin-bottom:8px">';
    h += '<select id="lb-stage-sel" style="flex:1;min-width:0;padding:5px 8px;border-radius:6px;border:1px solid var(--border);background:var(--surface);color:var(--text);font-size:12px">';
    stages.forEach(function(s){ h += '<option value="' + s.id + '"' + (s.id === cur.id ? ' selected' : '') + '>' + esc(s.section_code) + ' ' + esc(s.section_name) + (s.id === latest ? ' (latest)' : '') + '</option>'; });
    h += '</select></div>';
    h += '<div style="display:flex;border:1px solid var(--border);border-radius:8px;overflow:hidden;margin-bottom:8px;font-size:11px;font-weight:700">';
    ['overall','stage'].forEach(function(m){
      var on = state.mode === m;
      h += '<button type="button" data-lbmode="' + m + '" style="flex:1;border:0;padding:6px 4px;cursor:pointer;background:' + (on ? 'var(--rally-orange)' : 'transparent') + ';color:' + (on ? '#fff' : 'var(--text)') + '">'
         + (m === 'overall' ? 'Overall after ' + esc(cur.section_code) : esc(cur.section_code) + ' times') + '</button>';
    });
    h += '</div>';
    var rows = state.mode === 'overall' ? (d.overall || []) : (d.stage || []);
    if (!rows.length) { h += '<div style="color:var(--mist);text-align:center;padding:16px">No results yet</div>'; lb.innerHTML = h; wire(); return; }
    h += '<div style="overflow-y:auto;max-height:320px"><table style="width:100%;border-collapse:collapse;font-size:11px">';
    h += '<thead><tr style="background:var(--surface-alt,#f5f5f5)"><th style="padding:5px 4px;text-align:left">#</th><th style="padding:5px 4px;text-align:left">Car</th><th style="padding:5px 4px;text-align:left">Driver</th><th style="padding:5px 4px;text-align:right">' + (state.mode === 'overall' ? 'Total' : 'Time') + '</th><th style="padding:5px 4px;text-align:right">Gap</th></tr></thead><tbody>';
    rows.forEach(function(r){
      var ranked = r.pos != null, col = ranked ? 'var(--rally-orange)' : '#ef5350';
      h += '<tr style="border-bottom:1px solid var(--border)">';
      h += '<td style="padding:4px;font-weight:800;color:' + (r.pos === 1 ? '#D4A017' : 'var(--rally-orange)') + '">' + (ranked ? r.pos : '&ndash;') + '</td>';
      h += '<td style="padding:4px;font-weight:700">' + esc(r.car_number) + '</td>';
      h += '<td style="padding:4px">' + esc(r.driver_name) + (r.class ? '<div style="color:var(--mist);font-size:10px">' + esc(r.class) + '</div>' : '')
         + (state.mode === 'overall' && r.missing && r.missing.length ? '<div style="color:#ef5350;font-size:10px">No time: ' + esc(r.missing.join(', ')) + '</div>' : '') + '</td>';
      h += '<td style="padding:4px;text-align:right;font-weight:700;font-family:monospace;color:' + col + '">' + esc(state.mode === 'overall' ? r.total_str : r.time_str)
         + (r.penalty > 0 ? '<div style="color:#ef5350;font-size:10px">+' + r.penalty + 's pen</div>' : '') + '</td>';
      h += '<td style="padding:4px;text-align:right;color:var(--mist);font-family:monospace">' + esc(r.gap_str) + '</td></tr>';
    });
    h += '</tbody></table></div>';
    if (state.mode === 'overall') h += '<div style="color:var(--mist);font-size:10px;margin-top:6px">Sum of all stages up to ' + esc(cur.section_code) + ', penalties included.</div>';
    lb.innerHTML = h; wire();
  }
  function wire(){
    var sel = document.getElementById('lb-stage-sel');
    if (sel) sel.onchange = function(){ state.sectionId = parseInt(this.value, 10); load(); };
    document.querySelectorAll('#leaderboard [data-lbmode]').forEach(function(b){ b.onclick = function(){ state.mode = this.dataset.lbmode; render(state.last); }; });
  }
  function load(){
    if (!state.eventId || state.busy) return;
    state.busy = true;
    // follow the latest stage unless a stage was picked by hand
    fetch('get_stage_leaderboard.php?action=overall&event_id=' + encodeURIComponent(state.eventId) + (state.sectionId ? '&section_id=' + state.sectionId : ''), { cache: 'no-store' })
      .then(function(r){ if (!r.ok) throw r; return r.json(); })
      .then(function(d){ state.last = d; render(d); })
      .catch(function(){ var lb = document.getElementById('leaderboard'); if (lb && !state.last) lb.innerHTML = '<div style="color:#ef5350;text-align:center;padding:16px">Could not load results</div>'; })
      .then(function(){ state.busy = false; });
  }
  window.loadMarshalLeaderboard = function(eventId){
    state.eventId = eventId; state.sectionId = 0; state.last = null;
    var lb = document.getElementById('leaderboard');
    if (!eventId || eventId === '0') { if (lb) lb.innerHTML = '<div style="color:var(--mist);text-align:center;padding:20px 0">Select an event</div>'; return; }
    if (lb) lb.innerHTML = '<div style="color:var(--mist);text-align:center;padding:16px">Loading results...</div>';
    load();
  };
  var lastRefresh = 0;
  window.refreshOverallLeaderboard = function(){ if (Date.now() - lastRefresh > 8000) { lastRefresh = Date.now(); load(); } };
  setInterval(load, 15000);
  document.addEventListener('DOMContentLoaded', function(){
    var evSel = document.getElementById('eventSelector');
    if (evSel) {
      evSel.addEventListener('change', function(){ window.loadMarshalLeaderboard(this.value); });
      setTimeout(function(){ window.loadMarshalLeaderboard(evSel.value); }, 800);
    }
  });
})();
// End Marshal Stage Leaderboard
</script>
<script>
// ── Control-room view: menu, stage tabs and cards, clocks, cursor coordinates ──
(function(){
  var S = { stages: [], event: null, sel: 0, hidden: {}, skew: 0, busy: false };
  function esc(t){ var d = document.createElement('div'); d.textContent = t == null ? '' : String(t); return d.innerHTML; }
  function pad(n){ return (n < 10 ? '0' : '') + n; }
  function hms(sec){ sec = Math.max(0, Math.floor(sec)); var h = Math.floor(sec / 3600), m = Math.floor(sec % 3600 / 60), s = sec % 60; return (h ? h + ':' + pad(m) : m) + ':' + pad(s); }
  function eat(ts, withSec){ return new Date(ts * 1000).toLocaleTimeString('en-GB', { timeZone: 'Africa/Kampala', hour: '2-digit', minute: '2-digit', second: withSec ? '2-digit' : undefined }); }
  function now(){ return Date.now() / 1000 + S.skew; }

  window.toggleOpsMenu = function(e){ e.stopPropagation(); var m = document.getElementById('opsMenu'); m.classList.toggle('open'); document.getElementById('opsMenuBtn').setAttribute('aria-expanded', m.classList.contains('open')); };
  document.addEventListener('click', function(e){ var m = document.getElementById('opsMenu'); if (m && !m.contains(e.target)) m.classList.remove('open'); });
  document.addEventListener('keydown', function(e){ if (e.key === 'Escape') { var m = document.getElementById('opsMenu'); if (m) m.classList.remove('open'); } });

  function themeIcon(){ var b = document.getElementById('opsTheme'); if (b) b.innerHTML = document.body.classList.contains('ops-light') ? '<i class="fas fa-moon"></i>' : '<i class="fas fa-sun"></i>'; }
  window.opsToggleTheme = function(){
    var light = document.body.classList.toggle('ops-light');
    try { localStorage.setItem('rh_dash_theme', light ? 'light' : 'dark'); } catch (e) {}
    themeIcon();
    if (typeof map !== 'undefined' && map) map.setMapTypeId(light ? 'roadmap' : 'hybrid');
  };
  document.addEventListener('DOMContentLoaded', themeIcon);

  window.opsPane = function(p){
    document.querySelectorAll('.ops-side-tabs button').forEach(function(b){ b.classList.toggle('on', b.dataset.pane === p); });
    document.getElementById('paneCrews').hidden = p !== 'crews';
    document.getElementById('paneLb').hidden = p !== 'lb';
    document.getElementById('opsSide').classList.remove('min');
  };

  function status(s){
    var t = now();
    if (s.on_stage > 0) return { cls: 'st-run', txt: 'Running', lbl: 'Elapsed', clk: s.due && t > s.due ? hms(t - s.due) : '—' };
    if (s.finished > 0) return { cls: 'st-done', txt: 'Completed', lbl: 'Finished', clk: s.finished + (s.started > s.finished ? '/' + s.started : '') };
    if (s.due && t < s.due) return { cls: 'st-up', txt: 'Upcoming', lbl: 'Countdown', clk: hms(s.due - t) };
    if (s.due) return { cls: 'st-due', txt: 'Due', lbl: 'Since first car', clk: hms(t - s.due) };
    return { cls: 'st-up', txt: 'Not started', lbl: '', clk: '' };
  }
  // cards shown: stages with cars on them, then the next stage to start, then the last one finished (max 3)
  function cardStages(){
    var t = now(), out = [], st = S.stages;
    st.forEach(function(s){ if (s.on_stage > 0) out.push(s); });
    var next = st.filter(function(s){ return !s.on_stage && !s.finished; })
                 .sort(function(a, b){ return (a.due || 9e12) - (b.due || 9e12); })[0];
    if (next) out.push(next);
    if (out.length < 2) { var done = st.filter(function(s){ return s.finished && !s.on_stage; }); if (done.length) out.unshift(done[done.length - 1]); }
    if (S.sel) { var x = st.filter(function(s){ return s.id === S.sel; })[0]; if (x && out.indexOf(x) < 0) out.unshift(x); }
    return out.filter(function(s){ return !S.hidden[s.id]; }).slice(0, 3);
  }
  function renderCards(){
    var box = document.getElementById('opsCards'); if (!box) return;
    var ev = S.event ? S.event.event_name : '';
    box.innerHTML = cardStages().map(function(s){
      var st = status(s), pct = s.started ? Math.round(s.finished / s.started * 100) : 0;
      return '<div class="ops-card' + (s.id === S.sel ? ' sel' : '') + '" data-sid="' + s.id + '">'
        + '<button class="c-x" title="Hide" data-hide="' + s.id + '">&times;</button>'
        + '<div class="c-ev">' + esc(ev) + '</div>'
        + '<div class="c-ss">' + esc(s.code) + ' ' + esc(s.name) + (s.km ? '<small>' + s.km.toFixed(2) + ' km</small>' : '') + '</div>'
        + '<div class="c-leg">Leg ' + (s.leg || 1) + (s.due ? ' · First car ' + eat(s.due) + ' EAT' : '') + '</div>'
        + '<div class="c-row"><div><div class="c-lbl">Status</div><div class="c-st ' + st.cls + '">' + st.txt + '</div></div>'
        + '<div><div class="c-lbl" style="text-align:right">' + st.lbl + '</div><div class="c-clk" data-clk="' + s.id + '">' + st.clk + '</div></div></div>'
        + '<div class="c-cnt"><span>Started <b>' + s.started + '</b></span><span>On stage <b>' + s.on_stage + '</b></span><span>Finished <b>' + s.finished + '</b></span></div>'
        + '<div class="c-bar"><i style="width:' + pct + '%"></i></div></div>';
    }).join('');
  }
  function renderTabs(){
    var box = document.getElementById('opsTabs'); if (!box) return;
    var h = '<button type="button" class="ops-tab' + (!S.sel ? ' on' : '') + '" data-sid="0">General View</button>';
    S.stages.forEach(function(s){ h += '<button type="button" class="ops-tab' + (S.sel === s.id ? ' on' : '') + '" data-sid="' + s.id + '" title="' + esc(s.name) + '">' + (s.on_stage ? '<span class="dot"></span>' : '') + esc(s.code) + '</button>'; });
    box.innerHTML = h;
  }
  document.addEventListener('click', function(e){
    var x = e.target.closest('[data-hide]'); if (x) { e.stopPropagation(); S.hidden[+x.dataset.hide] = 1; renderCards(); return; }
    var c = e.target.closest('.ops-card[data-sid], .ops-tab[data-sid]'); if (c) opsFocus(+c.dataset.sid);
  });

  function routeFor(s){
    var rs = window._opsKmlRoutes || [], code = String(s.code || '').toLowerCase(), name = String(s.name || '').toLowerCase();
    var re = new RegExp('(^|[^a-z0-9])' + code.replace(/[^a-z0-9]/g, '') + '([^0-9]|$)', 'i');
    return rs.filter(function(r){ var l = String(r.label || '').toLowerCase(); return (code && re.test(l)) || (name && l.indexOf(name) >= 0); })[0] || null;
  }
  window.opsFocus = function(sid){
    S.sel = sid; renderTabs(); renderCards();
    if (typeof map === 'undefined' || !map || !window.google) return;
    var b = new google.maps.LatLngBounds(), any = false;
    function add(p){ if (p && isFinite(p.lat) && isFinite(p.lng)) { b.extend(p); any = true; } }
    if (!sid) {
      (window._opsKmlRoutes || []).forEach(function(r){ r.path.forEach(add); });
      S.stages.forEach(function(s){ add(s.start); add(s.end); });
      if (!any && typeof fitAllSections === 'function') { fitAllSections(); return; }
    } else {
      var s = S.stages.filter(function(x){ return x.id === sid; })[0]; if (!s) return;
      var r = routeFor(s); if (r) r.path.forEach(add);
      add(s.start); add(s.end);
    }
    if (any) map.fitBounds(b, { top: 30, bottom: 50, left: window.innerWidth > 1000 ? 360 : 20, right: window.innerWidth > 1000 ? 330 : 20 });
  };
  window.opsFocusCar = function(dev){
    if (typeof carMarkers === 'undefined' || !carMarkers[dev] || !map) return;
    map.panTo(carMarkers[dev].getPosition()); if (map.getZoom() < 15) map.setZoom(15);
  };

  function load(){
    var sel = document.getElementById('eventSelector'), eid = sel ? sel.value : '';
    if (!eid || eid === '0' || S.busy) { if (!eid || eid === '0') { S.stages = []; S.event = null; renderTabs(); renderCards(); head(); } return; }
    S.busy = true;
    fetch('index.php?ajax=ops_stages&event_id=' + encodeURIComponent(eid), { cache: 'no-store', credentials: 'same-origin' })
      .then(function(r){ return r.json(); })
      .then(function(d){
        if (!d || !d.success) return;
        S.skew = d.server - Date.now() / 1000; S.event = d.event; S.stages = d.stages || [];
        if (S.sel && !S.stages.some(function(s){ return s.id === S.sel; })) S.sel = 0;
        renderTabs(); renderCards(); head();
      }).catch(function(){}).then(function(){ S.busy = false; });
  }
  function head(){
    var n = document.getElementById('opsEvName'), d = document.getElementById('opsEvDate');
    if (n) n.textContent = S.event ? S.event.event_name : 'All events';
    if (d) d.textContent = 'Today · ' + new Date().toLocaleDateString('en-GB', { timeZone: 'Africa/Kampala', weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' })
      + (S.event && S.event.event_date ? ' · Rally ' + new Date(S.event.event_date + 'T12:00:00').toLocaleDateString('en-GB', { day: 'numeric', month: 'short' }) : '');
  }
  function tick(){
    var sv = document.getElementById('opsServer'), lc = document.getElementById('opsLocal');
    if (sv) sv.textContent = eat(now(), true);
    if (lc) lc.textContent = new Date().toLocaleTimeString('en-GB');
    S.stages.forEach(function(s){ var el = document.querySelector('[data-clk="' + s.id + '"]'); if (el) el.textContent = status(s).clk; });
  }
  function hookMap(){
    if (typeof map === 'undefined' || !map || !window.google) { setTimeout(hookMap, 600); return; }
    var la = document.getElementById('opsLat'), lo = document.getElementById('opsLng'), z = document.getElementById('opsZoom');
    map.addListener('mousemove', function(e){ if (la) la.textContent = e.latLng.lat().toFixed(6) + '°'; if (lo) lo.textContent = e.latLng.lng().toFixed(6) + '°'; });
    map.addListener('zoom_changed', function(){ if (z) z.textContent = map.getZoom(); });
    if (z) z.textContent = map.getZoom();
  }
  document.addEventListener('DOMContentLoaded', function(){
    var sel = document.getElementById('eventSelector');
    if (sel) sel.addEventListener('change', function(){ S.sel = 0; S.hidden = {}; load(); });
    head(); load(); hookMap();
    setInterval(load, 15000); setInterval(tick, 1000); tick();
  });
})();
</script>
<?php if (fia_logged_in()) { require_once __DIR__ . '/fia_panel.php'; } ?>
<script>
/* ── Crew communications log ───────────────────────────────────────────── */
(function () {
  var items = [], filter = 'all', q = '', lastTop = null, first = true;
  var ICON = { sos:'🆘', impact:'💥', danger:'⚠️', section_stopped:'🛑', overtake:'⏩', ok:'✅', message:'💬', rc:'📨' };
  var LABEL = { sos:'SOS', impact:'CRASH', danger:'DANGER', section_stopped:'STOPPED ON STAGE', overtake:'OVERTAKE', ok:'OK / ALL CLEAR', message:'MESSAGE', rc:'RACE CONTROL → CAR' };
  function esc(t) { return String(t == null ? '' : t).replace(/[&<>"']/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
  function needs(r) { return r.dir === 'car' && !+r.handled && ['sos','impact','danger','section_stopped','message'].indexOf(r.type) >= 0; }
  function match(r) {
    if (filter === 'open' && !needs(r)) return false;
    if (filter === 'sos' && ['sos','impact'].indexOf(r.type) < 0) return false;
    if (filter === 'danger' && ['danger','section_stopped'].indexOf(r.type) < 0) return false;
    if (filter === 'overtake' && r.type !== 'overtake') return false;
    if (filter === 'msg' && ['message','rc','ok'].indexOf(r.type) < 0) return false;
    if (q) { var h = ((r.car || '') + ' ' + (r.driver || '') + ' ' + (r.text || '')).toLowerCase(); if (h.indexOf(q) < 0) return false; }
    return true;
  }
  function render() {
    var box = document.getElementById('comList'); if (!box) return;
    var list = items.filter(match);
    if (!list.length) { box.innerHTML = '<div class="com-empty">' + (items.length ? 'Nothing matches this filter.' : 'No crew communications in the last 12 hours.') + '</div>'; return; }
    box.innerHTML = list.map(function (r) {
      var open = needs(r), car = r.car ? '#' + esc(r.car) : '', t = String(r.t || '').slice(11, 19);
      var status;
      if (r.dir === 'rc') status = +r.handled ? '<span class="done">Answered ' + esc(String(r.handled_by || '').toUpperCase()) + ' ' + esc(String(r.handled_at || '').slice(11, 16)) + '</span>'
                                       : (r.delivered_at ? 'Delivered ' + esc(String(r.delivered_at).slice(11, 16)) + ', waiting for answer' : 'Waiting for the car to receive it');
      else if (+r.handled) status = '<span class="done">Handled' + (r.handled_by ? ' by ' + esc(r.handled_by) : '') + (r.handled_at ? ' ' + esc(String(r.handled_at).slice(11, 16)) : '') + '</span>';
      else status = open ? '<span class="wait">Needs follow-up</span>' : 'Logged';
      var acts = '';
      if (r.lat && r.lng && +r.lat !== 0) acts += '<button type="button" data-map="' + (+r.lat) + ',' + (+r.lng) + '">Map</button>';
      if (r.device_id) acts += '<button type="button" data-reply="' + (+r.device_id) + '" data-car="' + esc(r.car || '') + '">Message car</button>';
      if (r.dir === 'car' && !+r.handled) acts += '<button type="button" class="go" data-ack="' + (+r.id) + '">Handled</button>';
      return '<div class="com-row t-' + esc(r.type) + (open ? ' open' : '') + '"><div class="ci">' + (ICON[r.type] || '•') + '</div><div class="ct">' + esc(t) + '</div>' +
        '<div class="cm"><b>' + LABEL[r.type] + (car ? ' · ' + car : '') + (r.driver ? ' · ' + esc(r.driver) : '') + '</b><br>' + esc(r.text) + '<div class="cs">' + status + '</div></div>' +
        '<div class="ca">' + acts + '</div></div>';
    }).join('');
  }
  function beep() { try { var c = new (window.AudioContext || window.webkitAudioContext)(), o = c.createOscillator(), g = c.createGain(); o.frequency.value = 880; g.gain.value = .15; o.connect(g); g.connect(c.destination); o.start(); setTimeout(function () { o.stop(); }, 250); } catch (e) {} }
  function load() {
    fetch('index.php?ajax=comlog', { credentials: 'same-origin', cache: 'no-store' }).then(function (r) { return r.json(); }).then(function (d) {
      if (!d.success) return;
      items = d.items || [];
      var top = items.length ? items[0].dir + items[0].id : null;
      if (!first && top && top !== lastTop && items[0].dir === 'car') beep();
      lastTop = top; first = false;
      var b = document.getElementById('comOpen'); if (b) { b.hidden = !d.open; b.textContent = d.open + ' open'; }
      render(); alarm(d.server_time);
    }).catch(function () {});
  }
  /* ── Full-screen alarm: stays (red, pulsing, siren) until someone presses HANDLED ── */
  window.RH_COM_ALARM = true;
  var snooze = {}, shown = null, siren = null, actx = null;
  var RANK = { sos: 0, impact: 0, message: 1, section_stopped: 2, danger: 2 };
  function sirenOn() {
    if (siren) return;
    try {
      actx = actx || new (window.AudioContext || window.webkitAudioContext)(); if (actx.state === 'suspended') actx.resume();
      var o = actx.createOscillator(), g = actx.createGain(); o.type = 'sawtooth'; g.gain.value = .18; o.connect(g); g.connect(actx.destination); o.start();
      siren = setInterval(function () { o.frequency.setValueAtTime(o.frequency.value > 800 ? 600 : 1000, actx.currentTime); }, 420); siren.o = o;
    } catch (e) {}
  }
  function sirenOff() { if (siren) { clearInterval(siren); try { siren.o.stop(); } catch (e) {} siren = null; } }
  document.addEventListener('click', function () { try { actx = actx || new (window.AudioContext || window.webkitAudioContext)(); actx.resume(); } catch (e) {} }, { once: true });
  function ensureOverlay() {
    var el = document.getElementById('comAlarm'); if (el) return el;
    var st = document.createElement('style');
    st.textContent = '#comAlarm{position:fixed;inset:0;z-index:10000;display:none;flex-direction:column;align-items:center;justify-content:center;gap:14px;padding:24px;text-align:center;color:#fff;background:#C62828;animation:comPhase 1.1s ease-in-out infinite}' +
      '#comAlarm.show{display:flex}@keyframes comPhase{0%,100%{background:#D32F2F}50%{background:#5B0000}}' +
      '#comAlarm .ai{font-size:clamp(4rem,12vw,8rem);line-height:1}' +
      '#comAlarm .at{font:900 clamp(2.6rem,7vw,5.5rem) "Barlow Condensed",sans-serif;letter-spacing:.06em;line-height:1}' +
      '#comAlarm .ac{font:800 clamp(1.6rem,4vw,2.8rem) "Barlow Condensed",sans-serif;letter-spacing:.03em}' +
      '#comAlarm .ax{font:600 clamp(1rem,2.2vw,1.35rem) "Barlow",sans-serif;max-width:900px;opacity:.95}' +
      '#comAlarm .am{font:600 .95rem "Barlow",sans-serif;opacity:.85}' +
      '#comAlarm .ab{display:flex;gap:12px;flex-wrap:wrap;justify-content:center;margin-top:10px}' +
      '#comAlarm .ab button{border:0;border-radius:12px;padding:16px 26px;font:900 1.25rem "Barlow Condensed",sans-serif;letter-spacing:.06em;text-transform:uppercase;cursor:pointer;background:rgba(255,255,255,.18);color:#fff;border:2px solid rgba(255,255,255,.7)}' +
      '#comAlarm .ab button.h{background:#fff;color:#B71C1C;border-color:#fff}';
    document.head.appendChild(st);
    el = document.createElement('div'); el.id = 'comAlarm'; el.setAttribute('role', 'alertdialog'); el.setAttribute('aria-live', 'assertive');
    el.innerHTML = '<div class="ai" id="caI"></div><div class="at" id="caT"></div><div class="ac" id="caC"></div><div class="ax" id="caX"></div><div class="am" id="caM"></div>' +
      '<div class="ab"><button type="button" class="h" id="caH">Handled</button><button type="button" id="caMap">Show on map</button><button type="button" id="caMsg">Message car</button><button type="button" id="caL">Remind me in 1 min</button></div>';
    document.body.appendChild(el);
    el.querySelector('#caH').onclick = function () { if (!shown) return; var id = shown.id; hide(); post('index.php?ajax=comlog_ack', { id: id }).then(load); };
    el.querySelector('#caL').onclick = function () { if (!shown) return; snooze[shown.id] = Date.now() + 60000; hide(); };
    el.querySelector('#caMap').onclick = function () {
      if (!shown) return; var r = shown; snooze[r.id] = Date.now() + 60000; hide();
      if (r.lat && +r.lat !== 0) {
        if (typeof map !== 'undefined' && map && map.panTo) { map.panTo({ lat: +r.lat, lng: +r.lng }); map.setZoom(16); document.getElementById('map').scrollIntoView({ behavior: 'smooth', block: 'center' }); }
        else window.open('https://www.google.com/maps?q=' + r.lat + ',' + r.lng, '_blank');
      }
    };
    el.querySelector('#caMsg').onclick = function () {
      if (!shown || !shown.device_id) return; var r = shown;
      var m = prompt('Message to car #' + (r.car || '') + ' (the crew answers YES or NO):', 'Race Control: are you OK?');
      if (m && m.trim()) post('index.php?ajax=comlog_reply', { device_id: r.device_id, message: m.trim() }).then(load);
    };
    return el;
  }
  function hide() { var el = document.getElementById('comAlarm'); if (el) el.classList.remove('show'); shown = null; sirenOff(); }
  function alarm(now) {
    var nowMs = now ? Date.parse(now.replace(' ', 'T')) : Date.now();
    var open = items.filter(function (r) {
      return needs(r) && !(snooze[r.id] > Date.now()) && (nowMs - Date.parse(String(r.t).replace(' ', 'T'))) < 30 * 60000;
    }).sort(function (a, b) { return (RANK[a.type] - RANK[b.type]) || String(b.t).localeCompare(String(a.t)); });
    if (!open.length) { if (shown) hide(); return; }
    var r = open[0], el = ensureOverlay();
    shown = r;
    document.getElementById('caI').textContent = ICON[r.type] || '⚠️';
    document.getElementById('caT').textContent = LABEL[r.type];
    document.getElementById('caC').textContent = (r.car ? 'CAR #' + r.car : '') + (r.driver ? ' — ' + r.driver : '');
    document.getElementById('caX').textContent = r.text || '';
    document.getElementById('caM').textContent = 'Received ' + String(r.t).slice(11, 19) + (open.length > 1 ? '  ·  ' + (open.length - 1) + ' more open' : '');
    document.getElementById('caMap').style.display = (r.lat && +r.lat !== 0) ? '' : 'none';
    el.classList.add('show'); sirenOn();
  }

  function post(url, data) { var f = new FormData(); for (var k in data) f.append(k, data[k]); return fetch(url, { method: 'POST', body: f, credentials: 'same-origin' }).then(function (r) { return r.json(); }); }
  document.addEventListener('click', function (e) {
    var t = e.target.closest('#comFilters button');
    if (t) { filter = t.dataset.f; document.querySelectorAll('#comFilters button').forEach(function (b) { b.classList.toggle('on', b === t); }); render(); return; }
    t = e.target.closest('#comList button'); if (!t) return;
    if (t.dataset.ack) { t.disabled = true; post('index.php?ajax=comlog_ack', { id: t.dataset.ack }).then(load); }
    else if (t.dataset.map) {
      var p = t.dataset.map.split(',');
      if (typeof map !== 'undefined' && map && map.panTo) { map.panTo({ lat: +p[0], lng: +p[1] }); map.setZoom(16); document.getElementById('map').scrollIntoView({ behavior: 'smooth', block: 'center' }); }
      else window.open('https://www.google.com/maps?q=' + p[0] + ',' + p[1], '_blank');
    } else if (t.dataset.reply) {
      var m = prompt('Message to car ' + (t.dataset.car ? '#' + t.dataset.car : '') + ' (the crew answers YES or NO):');
      if (m && m.trim()) post('index.php?ajax=comlog_reply', { device_id: t.dataset.reply, message: m.trim() }).then(function (d) { if (!d.success) alert(d.error || 'Not sent'); load(); });
    }
  });
  document.addEventListener('input', function (e) { if (e.target.id === 'comSearch') { q = e.target.value.trim().toLowerCase(); render(); } });
  load(); setInterval(load, 4000);
})();
</script>
</body>
</html>%    