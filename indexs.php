<?php
// index.php — Rally Hub
require_once 'config/database.php';
session_start();

// ============================================================
//  AJAX MODE — called with ?ajax=1, returns JSON map data
// ============================================================
if (isset($_GET['ajax']) && $_GET['ajax'] === '1') {
    header('Content-Type: application/json');
    header('Cache-Control: no-cache, must-revalidate');
    
    try {
        $eventId = isset($_GET['event_id']) ? intval($_GET['event_id']) : 0;
        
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
            WHERE d.status = 'active'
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
            
            if ($device['latitude'] && $device['longitude'] && $device['minutes_ago'] !== null && $device['minutes_ago'] <= 5) {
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


// Get events for dropdown
$events = [];
$currentEventId = null;
try {
    $stmt = $pdo->query("SELECT id, event_name, event_date, status FROM rally_events ORDER BY event_date DESC");
    $events = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($events as $event) {
        if ($event['status'] == 'upcoming') {
            $currentEventId = $event['id'];
            break;
        }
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
    <title>Rally Hub — Live Tracking</title>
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
        .lb-time {
            font-family: 'JetBrains Mono', monospace; font-weight: 700;
            font-size: 0.9rem; color: var(--green); flex-shrink: 0;
        }

        /* -- TIMES TABLE ------------------------------------ */
        .times-panel { margin-top: 14px; }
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
        .alert-banner .alert-icon { font-size: 1.1rem; margin-top: 1px; color: var(--green); flex-shrink: 0; }
        .alert-banner.type-section_stopped .alert-icon,
        .alert-banner.type-sos .alert-icon { color: var(--red); }
        .alert-banner.type-overtake .alert-icon { color: var(--amber); }
        .alert-banner.type-danger .alert-icon   { color: #F57F17; }
        .alert-banner.type-ok .alert-icon       { color: var(--green); }
        .alert-banner .alert-text { flex: 1; font-size: 0.82rem; line-height: 1.35; }
        .alert-banner .alert-time { font-family: 'JetBrains Mono', monospace; font-size: 0.68rem; color: var(--mist); margin-top: 3px; }
        .alert-banner .alert-dismiss { background: none; border: none; color: var(--mist); cursor: pointer; padding: 0 2px; font-size: 0.9rem; }
        .alert-banner .alert-dismiss:hover { color: var(--text); }
        @keyframes slideIn { from { opacity:0; transform:translateY(-8px); } to { opacity:1; transform:translateY(0); } }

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
    </style>

</head>
<body>

<div class="alert-stack" id="alertStack"></div>

<!-- TOP BAR -->
<nav class="topbar">
    <a class="topbar-brand" href="index.php">
        <i class="fas fa-flag-checkered"></i>
        RALLY HUB
        <span class="live-dot"></span>
    </a>
    <div class="topbar-nav">
        <a href="index.php" class="active">Dashboard</a>
        <a href="cars.php">Cars/Crews</a>
        <a href="devices.php">Devices</a>
        <a href="sections.php">Sections</a>
        <a href="events.php">Events</a>
        <a href="roadbook.php">Roadbook</a>
        <a href="results.php">Results</a>
        <a href="add_section.php" class="nav-cta"><i class="fas fa-plus"></i> Add Stage</a>
    </div>
</nav>

<div class="page-wrap">

    <!-- Event selector -->
    <div class="event-bar">
        <i class="fas fa-calendar-alt"></i>
        <label>Rally Event</label>
        <select id="eventSelector" onchange="changeEvent()">
            <option value="0">All Events</option>
            <?php foreach ($events as $event): ?>
                <option value="<?php echo $event['id']; ?>" <?php echo ($event['id'] == $currentEventId) ? 'selected' : ''; ?>>
                    <?php echo htmlspecialchars($event['event_name']); ?>
                    (<?php echo date('d M Y', strtotime($event['event_date'])); ?>)
                </option>
            <?php endforeach; ?>
        </select>
    </div>

    <!-- Stat tiles -->
    <div class="stats-row">
        <div class="stat-tile is-green">
            <div class="tile-icon"><i class="fas fa-car"></i></div>
            <div class="tile-value" id="activeCars">0</div>
            <div class="tile-label">Active Vehicles</div>
        </div>
        <div class="stat-tile">
            <div class="tile-icon"><i class="fas fa-flag-checkered"></i></div>
            <div class="tile-value" id="completedSections">0</div>
            <div class="tile-label">Sections Done</div>
        </div>
        <div class="stat-tile">
            <div class="tile-icon"><i class="fas fa-tachometer-alt"></i></div>
            <div class="tile-value" id="currentSpeed">0</div>
            <div class="tile-label">Speed (km/h)</div>
        </div>
        <div class="stat-tile is-green">
            <div class="tile-icon"><i class="fas fa-clock"></i></div>
            <div class="tile-value" id="fastestTime">—</div>
            <div class="tile-label">Fastest Time</div>
        </div>
    </div>

    <!-- Main grid: map + sidebar -->
    <div class="main-grid">

        <!-- Map panel -->
        <div class="panel map-wrap">
            <div class="panel-head">
                <div class="panel-title"><i class="fas fa-map-marked-alt"></i> Live Tracking</div>
                <span id="mapStatus" class="map-badge"><span class="live-indicator"></span> Loading…</span>
            </div>
            <div style="position:relative;">
                <div id="map"></div>

                <div class="speed-badge">
                    <i class="fas fa-tachometer-alt"></i>
                    <span id="liveSpeed">0</span> <span style="font-size:0.7rem;color:var(--mist);font-family:Barlow,sans-serif;font-weight:400;">km/h</span>
                </div>

                <div class="map-controls">
                    <button onclick="centerOnCar()" title="Centre on Car"><i class="fas fa-location-crosshairs"></i></button>
                    <button onclick="zoomIn()" title="Zoom In"><i class="fas fa-plus"></i></button>
                    <button onclick="zoomOut()" title="Zoom Out"><i class="fas fa-minus"></i></button>
                    <button onclick="toggleSatellite()" title="Satellite"><i class="fas fa-satellite"></i></button>
                    <button onclick="fitAllSections()" title="Show All Stages"><i class="fas fa-route"></i></button>
                </div>

                <div class="map-legend">
                    <span><span class="leg-dot" style="background:#D9831E;"></span>Route</span>
                    <span><span class="leg-dot" style="background:#1E9E5A;"></span>Start</span>
                    <span><span class="leg-dot" style="background:#D7263D;"></span>Finish</span>
                    <span><span class="leg-dot" style="background:#D9831E;"></span>Car</span>
                </div>
            </div>
        </div>

        <!-- Sidebar -->
        <div class="sidebar">

            <!-- Vehicle status -->
            <div class="panel">
                <div class="panel-head">
                    <div class="panel-title"><i class="fas fa-satellite-dish"></i> Vehicle Status</div>
                </div>
                <div class="panel-body" id="vehicleStatus">
                    <div style="color:var(--mist);text-align:center;padding:20px 0;">Loading…</div>
                </div>
            </div>

            <!-- Leaderboard -->
            <div class="panel">
                <div class="panel-head">
                    <div class="panel-title"><i class="fas fa-trophy"></i> Stage Leaderboard</div>
                </div>
                <div class="panel-body" id="leaderboard">
                    <div style="color:var(--mist);text-align:center;padding:20px 0;">Select an event</div>
                </div>
            </div>

        </div>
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
</nav>

<button class="fab" onclick="fetchAndUpdate()" title="Refresh"><i class="fas fa-rotate"></i></button>


<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.datatables.net/1.11.5/js/jquery.dataTables.min.js"></script>

<script>
// ============================================================
// RALLY TRACKING SYSTEM - USING CUSTOM CAR ICON
// ============================================================

const POLL_INTERVAL = 5000;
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
        } else if (type === 'danger') {
            beep(900, t, 0.22, 0.4); beep(900, t+0.28, 0.22, 0.4);
        } else if (type === 'overtake') {
            const osc = ctx.createOscillator(), gain = ctx.createGain();
            osc.connect(gain); gain.connect(ctx.destination); osc.type = 'sine';
            osc.frequency.setValueAtTime(600, t); osc.frequency.linearRampToValueAtTime(1000, t+0.2);
            gain.gain.setValueAtTime(0.3, t); gain.gain.exponentialRampToValueAtTime(0.001, t+0.25);
            osc.start(t); osc.stop(t+0.25);
        } else {
            beep(800, t, 0.15, 0.2); beep(600, t+0.18, 0.2, 0.15);
        }
    } catch(e) {}
}

function sendBrowserNotif(type, who, message) {
    if (!('Notification' in window) || Notification.permission !== 'granted') return;
    const cfg = {
        sos:      { title: '?? SOS ALERT',        tag: 'sos'      },
        danger:   { title: '?? DANGER reported',   tag: 'danger'   },
        overtake: { title: '? Overtake request',   tag: 'overtake' },
        ok:       { title: '? All clear — OK',     tag: 'ok'       },
    };
    const c = cfg[type] || { title: 'Rally Hub Alert', tag: 'alert' };
    try {
        const n = new Notification(c.title, {
            body: who + '\n' + message, tag: c.tag,
            requireInteraction: (type === 'sos' || type === 'danger'),
        });
        n.onclick = () => { window.focus(); n.close(); };
    } catch(e) {}
}

function flashScreen(type) {
    const colors = { sos:'rgba(198,40,40,0.88)', danger:'rgba(245,127,23,0.82)' };
    if (!colors[type]) return;
    const el = document.createElement('div');
    el.style.cssText = `position:fixed;inset:0;background:${colors[type]};z-index:9999;display:flex;align-items:center;justify-content:center;flex-direction:column;gap:16px;animation:flashFade 2.5s forwards;pointer-events:none;`;
    el.innerHTML = type === 'sos'
        ? '<div style="font-size:5rem;">??</div><div style="font-family:Barlow Condensed,sans-serif;font-size:2.5rem;font-weight:900;color:#fff;text-transform:uppercase;letter-spacing:0.1em;">SOS ALERT</div>'
        : '<div style="font-size:5rem;">??</div><div style="font-family:Barlow Condensed,sans-serif;font-size:2.5rem;font-weight:900;color:#fff;text-transform:uppercase;letter-spacing:0.1em;">DANGER</div>';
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
    $.get('index.php?ajax=ack&id=' + id);
}

function renderNewAlerts(alerts) {
    if (!alerts || !alerts.length) return;
    alerts.slice().reverse().forEach(a => {
        if (shownAlertIds.has(a.id)) return;
        shownAlertIds.add(a.id);
        const iconMap = { sos:'fa-circle-exclamation', danger:'fa-triangle-exclamation', overtake:'fa-forward', ok:'fa-circle-check', section_stopped:'fa-triangle-exclamation' };
        const icon = iconMap[a.alert_type] || 'fa-flag-checkered';
        const who  = a.driver_name || a.vehicle_name || ('Device ' + a.device_id);
        const el = $(`
            <div class="alert-banner type-${a.alert_type}" id="alert-${a.id}">
                <i class="fas ${icon} alert-icon"></i>
                <div class="alert-text">
                    <strong>${escapeHtml(who)}</strong><br>${escapeHtml(a.alert_value)}
                    <div class="alert-time">${a.created_at}</div>
                </div>
                <button class="alert-dismiss" onclick="dismissAlert(${a.id})"><i class="fas fa-xmark"></i></button>
            </div>
        `);
        $('#alertStack').prepend(el);
        playAlertTone(a.alert_type);
        sendBrowserNotif(a.alert_type, who, a.alert_value);
        if (a.alert_type === 'sos' || a.alert_type === 'danger') flashScreen(a.alert_type);
    });
}

function formatTime(seconds) {
    if (!seconds || seconds === 0) return '--:--';
    const mins = Math.floor(seconds / 60);
    const secs = Math.floor(seconds % 60);
    return `${mins}:${secs.toString().padStart(2, '0')}`;
}

// ============================================================
// CUSTOM CAR ICON - USING YOUR icon.png FILE
// ============================================================
function createCarIcon() {
    // Your custom icon is in the same folder as index.php
    const iconUrl = '/icon.png';
    
    console.log('Loading car icon from:', iconUrl);
    
    return {
        url: iconUrl,
        scaledSize: new google.maps.Size(50, 50),  // Width: 50px, Height: 50px
        anchor: new google.maps.Point(25, 25),     // Center of the icon
        origin: new google.maps.Point(0, 0)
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
        // Stored encoded polyline — decode and draw instantly, no network call
        try {
            const path = google.maps.geometry.encoding.decodePath(section.route_waypoints);
            drawRouteOnMap(path, section.id);
        } catch(e) {
            console.warn('Bad stored route for', section.section_name, '— refetching');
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
    layers.push(new google.maps.Marker({
        position: startPoint, map,
        icon: { url: 'https://maps.google.com/mapfiles/ms/icons/green-dot.png', scaledSize: new google.maps.Size(36, 36) },
        title: `${section.section_name} - START`,
        label: { text: 'S', color: 'white', fontWeight: 'bold', fontSize: '14px' }
    }));

    // -- Finish marker ------------------------------------------------------
    layers.push(new google.maps.Marker({
        position: endPoint, map,
        icon: { url: 'https://maps.google.com/mapfiles/ms/icons/red-dot.png', scaledSize: new google.maps.Size(36, 36) },
        title: `${section.section_name} - FINISH`,
        label: { text: 'F', color: 'white', fontWeight: 'bold', fontSize: '14px' }
    }));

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


function updateCarMarker(lat, lng, speed) {
    if (!map) return;
    const newPos = { lat: parseFloat(lat), lng: parseFloat(lng) };
    const icon = createCarIcon();
    
    if (carMarker) {
        carMarker.setPosition(newPos);
        carMarker.setIcon(icon);
    } else {
        carMarker = new google.maps.Marker({
            position: newPos, map: map, icon: icon,
            title: 'Walter Kibande - Car #44', zIndex: 100,
            animation: google.maps.Animation.DROP
        });
        carMarker.addListener('click', function() {
            const content = `<div style="padding: 12px;"><h5 style="color:#1a1a1a; border-bottom: 2px solid #D9831E; padding-bottom: 4px; display:inline-block;">Walter Kibande</h5><p class="mono" style="font-size:0.85rem; color:#333;"><strong>Speed:</strong> ${Math.round(speed)} km/h<br><strong>Position:</strong> ${lat.toFixed(6)}, ${lng.toFixed(6)}</p></div>`;
            new google.maps.InfoWindow({ content: content }).open(map, carMarker);
        });
    }
    currentCarPosition = newPos;
    $('#liveSpeed').text(Math.round(speed));
    $('#currentSpeed').text(Math.round(speed));
}

function updateLeaderboard(sections) {
    const sorted = [...sections].filter(s => s.fastest_time && s.fastest_time > 0)
                                .sort((a, b) => a.fastest_time - b.fastest_time);
    if (!sorted.length) {
        $('#leaderboard').html('<div style="color:var(--mist);text-align:center;padding:20px 0;">No stage times yet</div>');
        return;
    }
    const posClass = ['p1','p2','p3'];
    let html = '';
    sorted.slice(0, 8).forEach((s, i) => {
        const pc = posClass[i] || '';
        html += `<div class="lb-row">
            <div class="lb-pos ${pc}">${i+1}</div>
            <div>
                <div class="lb-name">${escapeHtml(s.section_name)}</div>
                <div class="lb-sub">${escapeHtml(s.fastest_driver||'—')} · ${s.distance_km}km</div>
            </div>
            <div class="lb-time">${formatTime(s.fastest_time)}</div>
        </div>`;
    });
    $('#leaderboard').html(html);
}

function escapeHtml(text) { if (!text) return ''; return $('<div>').text(text).html(); }

function changeEvent() {
    currentEventId = $('#eventSelector').val();
    fetchAndUpdate();
    if (dataTable) dataTable.ajax.url('get_section_times.php?event_id=' + currentEventId).load();
}

function fetchAndUpdate() {
    let url = 'index.php?ajax=1';
    if (currentEventId && parseInt(currentEventId) !== 0) url += '&event_id=' + currentEventId;
    
    $.ajax({
        url: url, method: 'GET', dataType: 'json', timeout: 15000,
        success: function(response) {
            if (!response.success) { 
                $('#mapStatus').html('<span class="live-indicator red"></span> Error');
                return; 
            }
            
            $('#activeCars').text(response.stats.online_vehicles || 0);
            $('#completedSections').text(response.stats.completed_sections || 0);
            if (response.stats.fastest_time) $('#fastestTime').text(formatTime(response.stats.fastest_time));

            renderNewAlerts(response.alerts);
            
            if (response.sections && response.sections.length > 0) {
                displaySections(response.sections);
                updateLeaderboard(response.sections);
            } else {
                clearSections();
                $('#leaderboard').html('<p class="text-muted text-center my-3">No stages available for this event</p>');
            }
            
            const vehicles = response.vehicles || [];
            if (vehicles.length > 0) {
                let vehicleHtml = '';
                vehicles.forEach(v => {
                    vehicleHtml += `<div class="vehicle-row">
                        <div class="v-icon"><i class="fas fa-car-side"></i></div>
                        <div>
                            <div class="v-name">${escapeHtml(v.driver_name || 'Unknown')}</div>
                            <div class="v-meta">${parseFloat(v.latitude).toFixed(5)}, ${parseFloat(v.longitude).toFixed(5)}<br>${v.speed||0} km/h · ${v.last_update||'—'}</div>
                        </div>
                        <span class="v-badge online">Online</span>
                    </div>`;
                });
                if (response.offline && response.offline.length) {
                    response.offline.forEach(v => {
                        vehicleHtml += `<div class="vehicle-row">
                            <div class="v-icon offline"><i class="fas fa-car-side"></i></div>
                            <div>
                                <div class="v-name">${escapeHtml(v.driver_name || 'Unknown')}</div>
                                <div class="v-meta">${v.last_seen_human||'Never seen'}</div>
                            </div>
                            <span class="v-badge offline">Offline</span>
                        </div>`;
                    });
                }
                if (!vehicleHtml) vehicleHtml = '<div style="color:var(--mist);text-align:center;padding:20px 0;">No active vehicles</div>';
                $('#vehicleStatus').html(vehicleHtml);
                
                const v = vehicles[0];
                let lat = parseFloat(v.latitude), lng = parseFloat(v.longitude), speed = parseFloat(v.speed) || 0;
                if (!isNaN(lat) && !isNaN(lng) && lat !== 0 && lng !== 0) {
                    updateCarMarker(lat, lng, speed);
                    if (firstLoad && map) { map.setCenter({ lat: lat, lng: lng }); map.setZoom(14); firstLoad = false; }
                }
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
function toggleSatellite() { if (map) map.setMapTypeId(map.getMapTypeId() === 'roadmap' ? 'satellite' : 'roadmap'); }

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
        zoom: 13, mapTypeId: 'roadmap', zoomControl: false, fullscreenControl: true, streetViewControl: false, mapTypeControl: true, gestureHandling: 'greedy',
        styles: lightMapStyle
    });
    currentEventId = $('#eventSelector').val();
    fetchAndUpdate();
    setInterval(fetchAndUpdate, POLL_INTERVAL);
}

$(document).ready(function() {
    dataTable = $('#sectionTimesTable').DataTable({
        pageLength: 10, responsive: true, ordering: true, order: [[2, 'asc']],
        ajax: { url: 'get_section_times.php', data: function(d) { d.event_id = currentEventId; }, dataSrc: 'times' },
        columns: [
            { data: 'driver_name', defaultContent: 'Unknown' },
            { data: 'section_name', defaultContent: 'Unknown' },
            { data: 'total_seconds', render: v => `<span class="mono">${formatTime(v)}</span>` },
            { data: 'avg_speed', render: v => `<span class="mono">${v ? parseFloat(v).toFixed(1) : '0'}</span>` },
            { data: 'status', render: v => v === 'completed' ? '<span class="badge bg-success">Completed</span>' : '<span class="badge bg-warning">Pending</span>' }
        ]
    });
});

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
</body>
</html>