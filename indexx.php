<?php
// index.php — Walts Rally Team - PROFESSIONAL UI v2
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
        
        $stmt = $pdo->prepare("
            SELECT 
                d.id, d.driver_name, d.vehicle_name, d.car_number,
                g.latitude, g.longitude, g.speed, g.angle, g.satellites,
                DATE_FORMAT(g.created_at, '%H:%i:%s') AS last_update,
                TIMESTAMPDIFF(MINUTE, g.created_at, NOW()) AS minutes_ago
            FROM devices d
            LEFT JOIN gps_data g ON g.id = (
                SELECT id FROM gps_data WHERE device_id = d.id ORDER BY created_at DESC LIMIT 1
            )
            WHERE d.status = 'active'
            ORDER BY d.driver_name
        ");
        $stmt->execute();
        $devices = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        $vehicles = []; $offline = [];
        foreach ($devices as $device) {
            $device['speed'] = $device['speed'] !== null ? floatval($device['speed']) : 0;
            $device['latitude'] = $device['latitude'] !== null ? floatval($device['latitude']) : null;
            $device['longitude'] = $device['longitude'] !== null ? floatval($device['longitude']) : null;
            if ($device['latitude'] && $device['longitude'] && $device['minutes_ago'] !== null && $device['minutes_ago'] <= 5) {
                $device['status'] = 'online'; $vehicles[] = $device;
            } else {
                $device['status'] = 'offline';
                $device['last_seen_human'] = $device['minutes_ago'] !== null ? $device['minutes_ago'] . ' min ago' : 'Never';
                $offline[] = $device;
            }
        }
        
        if ($eventId > 0) {
            $statsStmt = $pdo->prepare("SELECT COUNT(CASE WHEN st.status = 'completed' THEN 1 END) AS completed_sections, ROUND(COALESCE(AVG(CASE WHEN st.status = 'completed' THEN st.avg_speed END), 0), 1) AS avg_speed, MIN(CASE WHEN st.status = 'completed' THEN st.total_seconds END) AS fastest_time FROM section_times st JOIN rally_sections s ON st.section_id = s.id WHERE s.event_id = ?");
            $statsStmt->execute([$eventId]);
        } else {
            $statsStmt = $pdo->query("SELECT COUNT(CASE WHEN status = 'completed' THEN 1 END) AS completed_sections, ROUND(COALESCE(AVG(CASE WHEN status = 'completed' THEN avg_speed END), 0), 1) AS avg_speed, MIN(CASE WHEN status = 'completed' THEN total_seconds END) AS fastest_time FROM section_times");
        }
        $stats = $statsStmt->fetch(PDO::FETCH_ASSOC);
        $stats['completed_sections'] = $stats['completed_sections'] ?? 0;
        $stats['avg_speed'] = $stats['avg_speed'] ?? 0;
        $stats['fastest_time'] = $stats['fastest_time'] ?? null;
        $stats['total_vehicles'] = count($devices);
        $stats['online_vehicles'] = count($vehicles);
        $stats['offline_vehicles'] = count($offline);
        
        if ($eventId > 0) {
            $sectionsStmt = $pdo->prepare("SELECT s.id, s.section_name, s.section_code, s.start_lat, s.start_lng, s.end_lat, s.end_lng, s.start_radius, s.end_radius, s.distance_km, s.difficulty, s.surface, s.status, MIN(st.total_seconds) as fastest_time, (SELECT driver_name FROM devices d WHERE d.id = (SELECT device_id FROM section_times st2 WHERE st2.section_id = s.id AND st2.status = 'completed' ORDER BY st2.total_seconds ASC LIMIT 1)) as fastest_driver FROM rally_sections s LEFT JOIN section_times st ON s.id = st.section_id AND st.status = 'completed' WHERE s.status = 'active' AND s.event_id = ? GROUP BY s.id ORDER BY s.section_name");
            $sectionsStmt->execute([$eventId]);
        } else {
            $sectionsStmt = $pdo->query("SELECT s.id, s.section_name, s.section_code, s.start_lat, s.start_lng, s.end_lat, s.end_lng, s.start_radius, s.end_radius, s.distance_km, s.difficulty, s.surface, s.status, MIN(st.total_seconds) as fastest_time, (SELECT driver_name FROM devices d WHERE d.id = (SELECT device_id FROM section_times st2 WHERE st2.section_id = s.id AND st2.status = 'completed' ORDER BY st2.total_seconds ASC LIMIT 1)) as fastest_driver FROM rally_sections s LEFT JOIN section_times st ON s.id = st.section_id AND st.status = 'completed' WHERE s.status = 'active' GROUP BY s.id ORDER BY s.section_name");
        }
        $sections = $sectionsStmt->fetchAll(PDO::FETCH_ASSOC);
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

        echo json_encode(['success' => true, 'vehicles' => $vehicles, 'offline' => $offline, 'sections' => $sections, 'stats' => $stats, 'current_event_id' => $eventId, 'server_time' => date('Y-m-d H:i:s')]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

$events = []; $currentEventId = null;
try {
    $stmt = $pdo->query("SELECT id, event_name, event_date, status FROM rally_events ORDER BY event_date DESC");
    $events = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($events as $event) { if ($event['status'] == 'upcoming') { $currentEventId = $event['id']; break; } }
    if (!$currentEventId && count($events) > 0) $currentEventId = $events[0]['id'];
} catch (Exception $e) {}

$defaultLat = 0.3479; $defaultLng = 32.6488;
try {
    $latest = $pdo->query("SELECT latitude, longitude FROM gps_data ORDER BY created_at DESC LIMIT 1")->fetch();
    if ($latest && $latest['latitude'] && $latest['longitude']) { $defaultLat = floatval($latest['latitude']); $defaultLng = floatval($latest['longitude']); }
} catch (Exception $e) {}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0">
<title>WALTS RALLY — Command Centre</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@400;600;700;800;900&family=Barlow:wght@300;400;500;600&family=Share+Tech+Mono&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<style>
/* =========================================================
   DESIGN SYSTEM — CLEAN LIGHT / MOTORSPORT
   ========================================================= */
:root {
  --bg:          #f0f2f5;
  --bg2:         #ffffff;
  --bg3:         #f7f8fa;
  --panel:       #ffffff;
  --panel2:      #f4f5f8;
  --border:      rgba(0,0,0,0.08);
  --border2:     rgba(0,0,0,0.13);
  --orange:      #ea6c00;
  --orange2:     #f97316;
  --orange-dim:  rgba(234,108,0,0.10);
  --green:       #16a34a;
  --green-dim:   rgba(22,163,74,0.10);
  --red:         #dc2626;
  --red-dim:     rgba(220,38,38,0.10);
  --blue:        #2563eb;
  --blue-dim:    rgba(37,99,235,0.10);
  --yellow:      #b45309;
  --text:        #111827;
  --text2:       #4b5563;
  --text3:       #9ca3af;
  --mono:        'Share Tech Mono', monospace;
  --head:        'Barlow Condensed', sans-serif;
  --body:        'Barlow', sans-serif;
  --radius:      6px;
  --radius2:     12px;
  --shadow:      0 2px 12px rgba(0,0,0,0.08);
}

* { box-sizing: border-box; margin: 0; padding: 0; }

html, body {
  background: var(--bg);
  color: var(--text);
  font-family: var(--body);
  font-size: 14px;
  min-height: 100vh;
  overflow-x: hidden;
}

/* -- TOPBAR --------------------------------- */
.topbar {
  background: #ffffff;
  border-bottom: 1px solid var(--border2);
  box-shadow: 0 1px 6px rgba(0,0,0,0.07);
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 0 20px;
  height: 56px;
  position: sticky;
  top: 0;
  z-index: 500;
}

.brand {
  display: flex;
  align-items: center;
  gap: 12px;
}

.brand-mark {
  width: 36px;
  height: 36px;
  background: var(--orange);
  clip-path: polygon(50% 0%, 100% 25%, 100% 75%, 50% 100%, 0% 75%, 0% 25%);
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 15px;
  color: white;
  flex-shrink: 0;
}

.brand-name {
  font-family: var(--head);
  font-size: 1.5rem;
  font-weight: 900;
  letter-spacing: 0.08em;
  color: #fff;
  text-transform: uppercase;
}

.brand-tag {
  font-family: var(--mono);
  font-size: 0.65rem;
  color: var(--orange);
  letter-spacing: 0.15em;
  text-transform: uppercase;
  margin-top: -3px;
}

.topbar-nav {
  display: flex;
  gap: 2px;
}

.topbar-nav a {
  color: var(--text2);
  text-decoration: none;
  padding: 6px 14px;
  font-family: var(--head);
  font-weight: 600;
  font-size: 0.85rem;
  letter-spacing: 0.06em;
  text-transform: uppercase;
  border-radius: var(--radius);
  transition: all 0.15s;
}

.topbar-nav a:hover { color: var(--text); background: var(--bg3); }
.topbar-nav a.active { color: var(--orange); background: var(--orange-dim); }

.topbar-right {
  display: flex;
  align-items: center;
  gap: 12px;
}

.live-pill {
  display: flex;
  align-items: center;
  gap: 6px;
  background: var(--green-dim);
  border: 1px solid rgba(34,197,94,0.3);
  color: var(--green);
  padding: 4px 10px;
  border-radius: 20px;
  font-family: var(--mono);
  font-size: 0.7rem;
  letter-spacing: 0.1em;
}

.live-dot {
  width: 7px; height: 7px;
  border-radius: 50%;
  background: var(--green);
  animation: blink 1.2s ease-in-out infinite;
}

@keyframes blink {
  0%, 100% { opacity: 1; }
  50% { opacity: 0.3; }
}

.clock-display {
  font-family: var(--mono);
  font-size: 0.75rem;
  color: var(--text2);
  letter-spacing: 0.08em;
  background: var(--bg3);
  padding: 4px 10px;
  border-radius: var(--radius);
  border: 1px solid var(--border);
}

/* -- EVENT BAR -------------------------------- */
.event-bar {
  background: #ffffff;
  border-bottom: 1px solid var(--border);
  padding: 8px 20px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  flex-wrap: wrap;
}

.event-bar label {
  font-family: var(--head);
  font-weight: 700;
  font-size: 0.8rem;
  letter-spacing: 0.1em;
  text-transform: uppercase;
  color: var(--text3);
  white-space: nowrap;
}

.event-select {
  background: var(--bg3);
  border: 1px solid var(--border2);
  color: var(--text);
  padding: 6px 12px;
  border-radius: var(--radius);
  font-family: var(--body);
  font-size: 0.85rem;
  min-width: 240px;
  outline: none;
  cursor: pointer;
  transition: border-color 0.15s;
  box-shadow: 0 1px 3px rgba(0,0,0,0.05);
}

.event-select:focus { border-color: var(--orange); }

.signal-row {
  display: flex;
  gap: 16px;
  align-items: center;
}

.signal-item {
  display: flex;
  align-items: center;
  gap: 6px;
  font-family: var(--mono);
  font-size: 0.7rem;
  color: var(--text2);
}

.signal-dot {
  width: 8px; height: 8px;
  border-radius: 50%;
}

.sig-green { background: var(--green); }
.sig-red   { background: var(--red); }
.sig-gray  { background: var(--text3); }

/* -- LAYOUT ----------------------------------- */
.workspace {
  display: grid;
  grid-template-columns: 280px 1fr 280px;
  grid-template-rows: auto 1fr;
  gap: 0;
  height: calc(100vh - 56px - 45px);
  min-height: 600px;
}

.left-panel {
  background: var(--panel);
  border-right: 1px solid var(--border);
  overflow-y: auto;
  display: flex;
  flex-direction: column;
}

.map-area {
  position: relative;
  background: var(--bg);
}

.right-panel {
  background: var(--panel);
  border-left: 1px solid var(--border);
  overflow-y: auto;
  display: flex;
  flex-direction: column;
}

/* -- PANEL SECTIONS --------------------------- */
.panel-block {
  border-bottom: 1px solid var(--border);
}

.panel-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 10px 14px;
  background: var(--bg3);
  border-bottom: 1px solid var(--border);
  cursor: pointer;
  user-select: none;
}

.panel-head-title {
  font-family: var(--head);
  font-weight: 700;
  font-size: 0.75rem;
  letter-spacing: 0.12em;
  text-transform: uppercase;
  color: var(--text2);
}

.panel-head-title i {
  color: var(--orange);
  margin-right: 6px;
  width: 14px;
  text-align: center;
}

.panel-body {
  padding: 12px;
}

/* -- STAT GAUGES ------------------------------- */
.stats-strip {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 1px;
  background: #e5e7eb;
  border-bottom: 1px solid var(--border);
}

.stat-tile {
  background: var(--panel);
  padding: 14px 16px;
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.stat-tile:hover { background: #eef0f4; }

.stat-val {
  font-family: var(--head);
  font-size: 2rem;
  font-weight: 900;
  line-height: 1;
  color: var(--text);
}

.stat-val.orange { color: var(--orange); }
.stat-val.green  { color: var(--green); }
.stat-val.blue   { color: var(--blue); }
.stat-val.yellow { color: var(--yellow); }

.stat-lbl {
  font-family: var(--mono);
  font-size: 0.65rem;
  letter-spacing: 0.1em;
  text-transform: uppercase;
  color: var(--text3);
}

.stat-sub {
  font-size: 0.7rem;
  color: var(--text2);
  margin-top: 2px;
}

/* -- SPEED GAUGE ------------------------------- */
.speed-gauge-wrap {
  padding: 16px 14px;
  background: linear-gradient(135deg, #fff7ed, #fff);
  border-bottom: 1px solid var(--border);
}

.speed-gauge-label {
  font-family: var(--mono);
  font-size: 0.65rem;
  letter-spacing: 0.12em;
  text-transform: uppercase;
  color: var(--text3);
  margin-bottom: 8px;
}

.speed-bar-bg {
  height: 8px;
  background: #e5e7eb;
  border-radius: 4px;
  overflow: hidden;
  margin-bottom: 6px;
}

.speed-bar-fill {
  height: 100%;
  border-radius: 4px;
  background: linear-gradient(90deg, #16a34a, #ea6c00, #dc2626);
  transition: width 0.8s cubic-bezier(0.4,0,0.2,1);
}

.speed-nums {
  display: flex;
  justify-content: space-between;
  font-family: var(--mono);
  font-size: 0.6rem;
  color: var(--text3);
}

.speed-big {
  font-family: var(--head);
  font-size: 3rem;
  font-weight: 900;
  line-height: 1;
  color: var(--text);
  text-align: center;
  letter-spacing: -0.02em;
}

.speed-unit {
  font-family: var(--mono);
  font-size: 0.7rem;
  color: var(--text3);
  text-align: center;
  letter-spacing: 0.1em;
  text-transform: uppercase;
  margin-top: 2px;
}

/* -- VEHICLE CARDS ----------------------------- */
.vehicle-card {
  background: var(--bg3);
  border: 1px solid var(--border);
  border-radius: var(--radius);
  padding: 10px 12px;
  margin-bottom: 8px;
  position: relative;
  overflow: hidden;
  transition: border-color 0.2s, box-shadow 0.2s;
}

.vehicle-card:hover { border-color: var(--orange); box-shadow: 0 2px 8px rgba(234,108,0,0.12); }

.vehicle-card::before {
  content: '';
  position: absolute;
  left: 0; top: 0; bottom: 0;
  width: 3px;
  background: var(--green);
  border-radius: 2px 0 0 2px;
}

.vehicle-card.offline::before { background: var(--red); }

.vc-top {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 6px;
}

.vc-name {
  font-family: var(--head);
  font-weight: 700;
  font-size: 0.95rem;
  letter-spacing: 0.03em;
  color: var(--text);
}

.vc-num {
  font-family: var(--mono);
  font-size: 0.7rem;
  background: var(--orange-dim);
  color: var(--orange);
  border: 1px solid rgba(249,115,22,0.3);
  padding: 2px 6px;
  border-radius: 3px;
}

.vc-data {
  display: grid;
  grid-template-columns: 1fr 1fr 1fr;
  gap: 4px;
}

.vc-datum {
  display: flex;
  flex-direction: column;
  gap: 1px;
}

.vc-datum-val {
  font-family: var(--mono);
  font-size: 0.75rem;
  color: var(--text);
  font-weight: 600;
}
.vc-datum-lbl {
  font-size: 0.6rem;
  color: var(--text3);
  text-transform: uppercase;
  letter-spacing: 0.08em;
}

.badge-online {
  background: var(--green-dim);
  color: var(--green);
  border: 1px solid rgba(34,197,94,0.3);
  padding: 2px 7px;
  border-radius: 10px;
  font-size: 0.6rem;
  font-family: var(--mono);
  letter-spacing: 0.1em;
  text-transform: uppercase;
}

.badge-offline {
  background: var(--red-dim);
  color: var(--red);
  border: 1px solid rgba(239,68,68,0.3);
  padding: 2px 7px;
  border-radius: 10px;
  font-size: 0.6rem;
  font-family: var(--mono);
  letter-spacing: 0.1em;
  text-transform: uppercase;
}

/* -- TIMING TOWER ----------------------------- */
.timing-row {
  display: flex;
  align-items: center;
  padding: 8px 0;
  border-bottom: 1px solid var(--border);
  gap: 8px;
}

.timing-row:last-child { border-bottom: none; }

.timing-pos {
  font-family: var(--head);
  font-weight: 800;
  font-size: 1.1rem;
  width: 24px;
  text-align: center;
  flex-shrink: 0;
}

.timing-pos.p1 { color: var(--yellow); }
.timing-pos.p2 { color: var(--text2); }
.timing-pos.p3 { color: #cd7f32; }
.timing-pos.pn { color: var(--text3); }

.timing-info { flex: 1; min-width: 0; }

.timing-stage {
  font-family: var(--head);
  font-weight: 600;
  font-size: 0.85rem;
  color: var(--text);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
.timing-driver {
  font-size: 0.65rem;
  color: var(--text3);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.timing-time {
  font-family: var(--mono);
  font-size: 0.8rem;
  color: var(--orange);
  text-align: right;
  flex-shrink: 0;
}

.timing-dist {
  font-family: var(--mono);
  font-size: 0.6rem;
  color: var(--text3);
  text-align: right;
  white-space: nowrap;
}

/* -- MAP --------------------------------------- */
#map {
  width: 100%;
  height: 100%;
  background: #0d1117;
}

/* Map overlay controls */
.map-hud {
  position: absolute;
  inset: 0;
  pointer-events: none;
  z-index: 10;
}

.hud-tl {
  position: absolute;
  top: 14px;
  left: 14px;
  pointer-events: all;
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.hud-tr {
  position: absolute;
  top: 14px;
  right: 14px;
  pointer-events: all;
  display: flex;
  flex-direction: column;
  gap: 8px;
  align-items: flex-end;
}

.hud-bl {
  position: absolute;
  bottom: 30px;
  left: 14px;
  pointer-events: all;
}

.hud-br {
  position: absolute;
  bottom: 30px;
  right: 14px;
  pointer-events: all;
  display: flex;
  gap: 6px;
}

.map-btn {
  background: rgba(255,255,255,0.96);
  border: 1px solid var(--border2);
  color: var(--text2);
  padding: 7px 12px;
  border-radius: var(--radius);
  cursor: pointer;
  font-family: var(--head);
  font-size: 0.75rem;
  font-weight: 700;
  letter-spacing: 0.08em;
  text-transform: uppercase;
  display: flex;
  align-items: center;
  gap: 6px;
  transition: all 0.15s;
  white-space: nowrap;
  backdrop-filter: blur(8px);
  box-shadow: 0 1px 4px rgba(0,0,0,0.12);
}

.map-btn:hover { background: #fff; border-color: var(--orange); color: var(--orange); }
.map-btn.active { background: var(--orange-dim); border-color: var(--orange); color: var(--orange); }

.map-btn i { font-size: 0.75rem; width: 14px; text-align: center; }

.speed-hud {
  background: rgba(255,255,255,0.96);
  border: 1px solid var(--border2);
  border-radius: var(--radius);
  padding: 10px 16px;
  backdrop-filter: blur(8px);
  min-width: 100px;
  box-shadow: 0 1px 4px rgba(0,0,0,0.12);
}

.speed-hud-val {
  font-family: var(--head);
  font-size: 2.2rem;
  font-weight: 900;
  color: var(--text);
  line-height: 1;
  text-align: center;
}

.speed-hud-unit {
  font-family: var(--mono);
  font-size: 0.6rem;
  color: var(--text3);
  text-align: center;
  letter-spacing: 0.12em;
  text-transform: uppercase;
}

.map-legend {
  background: rgba(255,255,255,0.96);
  border: 1px solid var(--border2);
  border-radius: var(--radius);
  padding: 8px 12px;
  backdrop-filter: blur(8px);
  display: flex;
  flex-direction: column;
  gap: 5px;
  box-shadow: 0 1px 4px rgba(0,0,0,0.12);
}

.legend-row {
  display: flex;
  align-items: center;
  gap: 7px;
  font-size: 0.65rem;
  color: var(--text2);
  font-family: var(--mono);
  letter-spacing: 0.05em;
}

.legend-swatch {
  width: 12px;
  height: 12px;
  border-radius: 2px;
  flex-shrink: 0;
}

.status-hud {
  background: rgba(255,255,255,0.96);
  border: 1px solid var(--border2);
  border-radius: var(--radius);
  padding: 6px 12px;
  backdrop-filter: blur(8px);
  font-family: var(--mono);
  font-size: 0.65rem;
  color: var(--text2);
  letter-spacing: 0.08em;
  display: flex;
  align-items: center;
  gap: 8px;
  box-shadow: 0 1px 4px rgba(0,0,0,0.12);
}

/* -- STAGE PROGRESS --------------------------- */
.stage-progress-item {
  padding: 8px 0;
  border-bottom: 1px solid var(--border);
}

.stage-progress-item:last-child { border-bottom: none; }

.spi-top {
  display: flex;
  justify-content: space-between;
  align-items: center;
  margin-bottom: 5px;
}

.spi-name {
  font-family: var(--head);
  font-weight: 600;
  font-size: 0.85rem;
  color: var(--text);
}

.spi-tag {
  font-family: var(--mono);
  font-size: 0.6rem;
  padding: 2px 6px;
  border-radius: 3px;
}

.spi-tag.done { background: var(--green-dim); color: var(--green); border: 1px solid rgba(34,197,94,0.2); }
.spi-tag.pending { background: var(--blue-dim); color: var(--blue); border: 1px solid rgba(59,130,246,0.2); }

.spi-bar-bg {
  height: 4px;
  background: #e5e7eb;
  border-radius: 2px;
  overflow: hidden;
}

.spi-bar-fill {
  height: 100%;
  border-radius: 2px;
  background: linear-gradient(90deg, var(--blue), var(--orange));
  transition: width 0.6s ease;
}

.spi-meta {
  display: flex;
  justify-content: space-between;
  margin-top: 4px;
  font-size: 0.6rem;
  color: var(--text3);
  font-family: var(--mono);
}

/* -- ALERT FEED ------------------------------- */
.alert-feed {
  max-height: 200px;
  overflow-y: auto;
}

.alert-item {
  display: flex;
  gap: 8px;
  padding: 7px 0;
  border-bottom: 1px solid var(--border);
  align-items: flex-start;
}

.alert-item:last-child { border-bottom: none; }

.alert-icon {
  width: 20px;
  height: 20px;
  border-radius: 50%;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
  margin-top: 1px;
  font-size: 9px;
}

.ai-green { background: var(--green-dim); color: var(--green); }
.ai-orange { background: var(--orange-dim); color: var(--orange); }
.ai-red { background: var(--red-dim); color: var(--red); }
.ai-blue { background: var(--blue-dim); color: var(--blue); }

.alert-text {
  flex: 1;
  font-size: 0.72rem;
  color: var(--text2);
  line-height: 1.4;
}

.alert-text strong {
  color: var(--text);
  font-weight: 600;
}

.alert-time {
  font-family: var(--mono);
  font-size: 0.6rem;
  color: var(--text3);
  white-space: nowrap;
  flex-shrink: 0;
}

/* -- TELEMETRY GRID --------------------------- */
.telemetry-grid {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 6px;
}

.tele-item {
  background: var(--bg3);
  border: 1px solid var(--border);
  border-radius: var(--radius);
  padding: 8px 10px;
}

.tele-val {
  font-family: var(--mono);
  font-size: 1rem;
  color: var(--text);
  font-weight: 600;
}

.tele-lbl {
  font-size: 0.6rem;
  color: var(--text3);
  text-transform: uppercase;
  letter-spacing: 0.08em;
}

/* -- BOTTOM STATS BAR ------------------------ */
.bottom-stats-bar {
  background: #ffffff;
  border-top: 1px solid var(--border2);
  display: flex;
  align-items: center;
  padding: 0 20px;
  height: 40px;
  gap: 24px;
  overflow-x: auto;
  box-shadow: 0 -1px 4px rgba(0,0,0,0.05);
}

.bsb-item {
  display: flex;
  align-items: center;
  gap: 8px;
  white-space: nowrap;
  flex-shrink: 0;
}

.bsb-label {
  font-family: var(--mono);
  font-size: 0.6rem;
  color: var(--text3);
  letter-spacing: 0.1em;
  text-transform: uppercase;
}

.bsb-val {
  font-family: var(--mono);
  font-size: 0.75rem;
  color: var(--text);
  font-weight: 600;
}

.bsb-val.orange { color: var(--orange); }
.bsb-val.green { color: var(--green); }

.bsb-sep {
  width: 1px;
  height: 20px;
  background: var(--border);
  flex-shrink: 0;
}

/* -- SCROLLBAR -------------------------------- */
::-webkit-scrollbar { width: 4px; height: 4px; }
::-webkit-scrollbar-track { background: var(--bg3); }
::-webkit-scrollbar-thumb { background: #d1d5db; border-radius: 2px; }
::-webkit-scrollbar-thumb:hover { background: var(--orange); }

/* -- MOBILE NAV ------------------------------- */
.mobile-bottom-nav {
  display: none;
  position: fixed;
  bottom: 0; left: 0; right: 0;
  background: #ffffff;
  border-top: 1px solid var(--border2);
  z-index: 600;
  height: 56px;
  box-shadow: 0 -2px 8px rgba(0,0,0,0.08);
}

.mobile-bottom-nav .nav-inner {
  display: flex;
  height: 100%;
}

.mobile-bottom-nav a {
  flex: 1;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  color: var(--text3);
  text-decoration: none;
  gap: 3px;
  font-size: 9px;
  font-family: var(--head);
  font-weight: 700;
  letter-spacing: 0.06em;
  text-transform: uppercase;
  transition: color 0.15s;
}

.mobile-bottom-nav a i { font-size: 16px; }
.mobile-bottom-nav a.active { color: var(--orange); }

/* -- RESPONSIVE ------------------------------- */
@media (max-width: 1100px) {
  .workspace { grid-template-columns: 240px 1fr; }
  .right-panel { display: none; }
}

@media (max-width: 768px) {
  .workspace {
    grid-template-columns: 1fr;
    grid-template-rows: 280px 1fr;
    height: auto;
    min-height: auto;
  }
  .left-panel { display: none; }
  .right-panel { display: none; }
  .map-area { height: 280px; }
  .topbar-nav { display: none; }
  .mobile-bottom-nav { display: block; }
  body { padding-bottom: 56px; }
  .workspace { height: calc(100vh - 56px - 45px - 56px); }
}

/* -- MISC UTILS ------------------------------- */
.empty-state {
  color: var(--text3);
  text-align: center;
  padding: 24px 12px;
  font-size: 0.78rem;
  font-family: var(--mono);
}

.empty-state i {
  font-size: 24px;
  display: block;
  margin-bottom: 8px;
  opacity: 0.4;
}

.section-divider {
  font-family: var(--head);
  font-weight: 700;
  font-size: 0.65rem;
  letter-spacing: 0.15em;
  text-transform: uppercase;
  color: var(--text3);
  padding: 10px 14px 6px;
  border-bottom: 1px solid var(--border);
}

.spin { animation: spin 1s linear infinite; }
@keyframes spin { to { transform: rotate(360deg); } }

.fade-in {
  animation: fadeIn 0.3s ease;
}
@keyframes fadeIn {
  from { opacity: 0; transform: translateY(4px); }
  to   { opacity: 1; transform: translateY(0); }
}
</style>
</head>
<body>

<!-- --- TOPBAR --------------------------------------- -->
<div class="topbar">
  <div class="brand">
    <div class="brand-mark"><i class="fas fa-flag-checkered"></i></div>
    <div>
      <div class="brand-name">Walts Rally</div>
      <div class="brand-tag">Command Centre</div>
    </div>
  </div>

  <nav class="topbar-nav">
    <a href="index.php" class="active">Dashboard</a>
    <a href="devices.php">Devices</a>
    <a href="sections.php">Stages</a>
    <a href="events.php">Events</a>
    <a href="results.php">Results</a>
    <a href="add_section.php">+ Add Stage</a>
  </nav>

  <div class="topbar-right">
    <div class="live-pill">
      <div class="live-dot"></div>
      <span id="liveStatusText">CONNECTING</span>
    </div>
    <div class="clock-display" id="clockDisplay">--:--:--</div>
  </div>
</div>

<!-- --- EVENT BAR ------------------------------------ -->
<div class="event-bar">
  <label><i class="fas fa-calendar-alt" style="color:var(--orange);margin-right:6px;"></i>Rally Event</label>
  <select id="eventSelector" class="event-select" onchange="changeEvent()">
    <option value="0">— All Events —</option>
    <?php foreach ($events as $event): ?>
      <option value="<?php echo $event['id']; ?>" <?php echo ($event['id'] == $currentEventId) ? 'selected' : ''; ?>>
        <?php echo htmlspecialchars($event['event_name']); ?>
        (<?php echo date('d M Y', strtotime($event['event_date'])); ?>)
      </option>
    <?php endforeach; ?>
  </select>
  <div class="signal-row">
    <div class="signal-item">
      <div class="signal-dot sig-green" id="sigGps"></div>
      <span id="sigGpsLabel">GPS</span>
    </div>
    <div class="signal-item">
      <div class="signal-dot sig-gray" id="sigData"></div>
      <span>DATA</span>
    </div>
    <div class="signal-item">
      <div class="signal-dot sig-green"></div>
      <span>SERVER</span>
    </div>
    <div class="signal-item">
      <span style="font-size:0.65rem;color:var(--text3);">Refresh: 5s</span>
    </div>
  </div>
</div>

<!-- --- MAIN WORKSPACE ------------------------------- -->
<div class="workspace">

  <!-- LEFT PANEL ----------------------------------- -->
  <div class="left-panel">

    <!-- Speed Gauge -->
    <div class="speed-gauge-wrap">
      <div class="speed-gauge-label"><i class="fas fa-tachometer-alt" style="color:var(--orange);margin-right:4px;"></i>Live Speed</div>
      <div class="speed-big" id="leftSpeed">0</div>
      <div class="speed-unit">km / h</div>
      <div style="margin-top:10px;">
        <div class="speed-bar-bg">
          <div class="speed-bar-fill" id="speedBar" style="width:0%;"></div>
        </div>
        <div class="speed-nums">
          <span>0</span><span>50</span><span>100</span><span>150</span><span>200+</span>
        </div>
      </div>
    </div>

    <!-- KPI Tiles -->
    <div class="stats-strip">
      <div class="stat-tile">
        <div class="stat-val orange" id="kpiOnline">0</div>
        <div class="stat-lbl">Online Cars</div>
        <div class="stat-sub" id="kpiOffline">— offline</div>
      </div>
      <div class="stat-tile">
        <div class="stat-val green" id="kpiSections">0</div>
        <div class="stat-lbl">Stages Done</div>
        <div class="stat-sub" id="kpiStages">of — stages</div>
      </div>
      <div class="stat-tile">
        <div class="stat-val yellow" id="kpiFastest">—:——</div>
        <div class="stat-lbl">Best Time</div>
        <div class="stat-sub">this event</div>
      </div>
      <div class="stat-tile">
        <div class="stat-val blue" id="kpiAvgSpeed">0</div>
        <div class="stat-lbl">Avg Speed</div>
        <div class="stat-sub">km/h overall</div>
      </div>
    </div>

    <!-- Vehicle Status -->
    <div class="panel-block">
      <div class="panel-head">
        <div class="panel-head-title"><i class="fas fa-car"></i> Vehicles</div>
      </div>
      <div class="panel-body" id="vehicleList">
        <div class="empty-state"><i class="fas fa-satellite-dish"></i>Waiting for GPS signal…</div>
      </div>
    </div>

    <!-- Telemetry -->
    <div class="panel-block">
      <div class="panel-head">
        <div class="panel-head-title"><i class="fas fa-chart-line"></i> Telemetry</div>
      </div>
      <div class="panel-body">
        <div class="telemetry-grid">
          <div class="tele-item">
            <div class="tele-val" id="teleLat">—.——</div>
            <div class="tele-lbl">Latitude</div>
          </div>
          <div class="tele-item">
            <div class="tele-val" id="teleLng">—.——</div>
            <div class="tele-lbl">Longitude</div>
          </div>
          <div class="tele-item">
            <div class="tele-val" id="teleSats">—</div>
            <div class="tele-lbl">Satellites</div>
          </div>
          <div class="tele-item">
            <div class="tele-val" id="teleHeading">—°</div>
            <div class="tele-lbl">Heading</div>
          </div>
          <div class="tele-item">
            <div class="tele-val" id="teleUpdate">—</div>
            <div class="tele-lbl">Last Update</div>
          </div>
          <div class="tele-item">
            <div class="tele-val" id="teleStatus">—</div>
            <div class="tele-lbl">Status</div>
          </div>
        </div>
      </div>
    </div>

  </div>

  <!-- MAP AREA -------------------------------------- -->
  <div class="map-area">
    <div id="map"></div>

    <div class="map-hud">

      <!-- Top Left: map type + controls -->
      <div class="hud-tl">
        <button class="map-btn" onclick="toggleSatellite()" id="btnSat">
          <i class="fas fa-satellite"></i> Satellite
        </button>
        <button class="map-btn" onclick="toggleTrafficLayer()" id="btnTraffic">
          <i class="fas fa-road"></i> Traffic
        </button>
        <button class="map-btn" onclick="fitAllSections()">
          <i class="fas fa-expand-arrows-alt"></i> Fit Stages
        </button>
      </div>

      <!-- Top Right: zoom + center -->
      <div class="hud-tr">
        <div class="status-hud" id="mapStatus">
          <i class="fas fa-circle-notch spin" style="color:var(--orange);"></i>
          Connecting…
        </div>
        <button class="map-btn" onclick="centerOnCar()">
          <i class="fas fa-crosshairs"></i> Track Car
        </button>
        <button class="map-btn" onclick="zoomIn()"><i class="fas fa-plus"></i> Zoom In</button>
        <button class="map-btn" onclick="zoomOut()"><i class="fas fa-minus"></i> Zoom Out</button>
      </div>

      <!-- Bottom Left: speed HUD -->
      <div class="hud-bl">
        <div class="speed-hud">
          <div class="speed-hud-val" id="mapSpeed">0</div>
          <div class="speed-hud-unit">km/h</div>
        </div>
      </div>

      <!-- Bottom Right: legend -->
      <div class="hud-br">
        <div class="map-legend">
          <div class="legend-row"><div class="legend-swatch" style="background:#f97316;"></div> Stage route</div>
          <div class="legend-row"><div class="legend-swatch" style="background:#22c55e;border-radius:50%;"></div> Start zone</div>
          <div class="legend-row"><div class="legend-swatch" style="background:#ef4444;border-radius:50%;"></div> Finish zone</div>
          <div class="legend-row"><div class="legend-swatch" style="background:#f97316;border-radius:50%;"></div> Rally car</div>
        </div>
      </div>
    </div>
  </div>

  <!-- RIGHT PANEL ----------------------------------- -->
  <div class="right-panel">

    <!-- Timing Tower -->
    <div class="panel-block">
      <div class="panel-head">
        <div class="panel-head-title"><i class="fas fa-stopwatch"></i> Timing Tower</div>
      </div>
      <div class="panel-body" id="timingTower">
        <div class="empty-state"><i class="fas fa-flag-checkered"></i>No stage times yet</div>
      </div>
    </div>

    <!-- Stage Progress -->
    <div class="panel-block">
      <div class="panel-head">
        <div class="panel-head-title"><i class="fas fa-route"></i> Stage Progress</div>
      </div>
      <div class="panel-body" id="stageProgress">
        <div class="empty-state"><i class="fas fa-map"></i>No stages loaded</div>
      </div>
    </div>

    <!-- Alert / Event Feed -->
    <div class="panel-block">
      <div class="panel-head">
        <div class="panel-head-title"><i class="fas fa-bell"></i> Event Feed</div>
        <button onclick="clearAlerts()" style="background:none;border:none;color:var(--text3);font-size:0.65rem;cursor:pointer;font-family:var(--mono);">CLEAR</button>
      </div>
      <div class="panel-body" style="padding-bottom:6px;">
        <div class="alert-feed" id="alertFeed">
          <div class="alert-item">
            <div class="alert-icon ai-blue"><i class="fas fa-info"></i></div>
            <div class="alert-text"><strong>System ready</strong> — waiting for GPS data</div>
            <div class="alert-time" id="startTime">—</div>
          </div>
        </div>
      </div>
    </div>

  </div>
</div>

<!-- --- BOTTOM STATS BAR ---------------------------- -->
<div class="bottom-stats-bar">
  <div class="bsb-item">
    <div class="bsb-label">Event</div>
    <div class="bsb-val" id="bsbEvent">—</div>
  </div>
  <div class="bsb-sep"></div>
  <div class="bsb-item">
    <div class="bsb-label">Vehicles Online</div>
    <div class="bsb-val green" id="bsbOnline">0</div>
  </div>
  <div class="bsb-sep"></div>
  <div class="bsb-item">
    <div class="bsb-label">Stages</div>
    <div class="bsb-val" id="bsbStages">0 active</div>
  </div>
  <div class="bsb-sep"></div>
  <div class="bsb-item">
    <div class="bsb-label">Fastest Time</div>
    <div class="bsb-val orange" id="bsbFastest">—</div>
  </div>
  <div class="bsb-sep"></div>
  <div class="bsb-item">
    <div class="bsb-label">Server Time</div>
    <div class="bsb-val" id="bsbServerTime">—</div>
  </div>
  <div class="bsb-sep"></div>
  <div class="bsb-item">
    <div class="bsb-label">Next Refresh</div>
    <div class="bsb-val" id="bsbRefreshCountdown">5s</div>
  </div>
</div>

<!-- --- MOBILE BOTTOM NAV --------------------------- -->
<div class="mobile-bottom-nav">
  <div class="nav-inner">
    <a href="index.php" class="active"><i class="fas fa-tachometer-alt"></i>Home</a>
    <a href="devices.php"><i class="fas fa-microchip"></i>Devices</a>
    <a href="sections.php"><i class="fas fa-route"></i>Stages</a>
    <a href="add_section.php"><i class="fas fa-plus-circle"></i>Add</a>
    <a href="results.php"><i class="fas fa-chart-line"></i>Results</a>
  </div>
</div>

<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script>
// ----------------------------------------------------
// WALTS RALLY — COMMAND CENTRE JS
// ----------------------------------------------------

const POLL_INTERVAL = 5000;
let map, carMarker, trafficLayer, trailPolyline, trailPath = [];
let currentCarPosition = null, firstLoad = true;
let currentEventId = null, sectionLayers = [], satelliteMode = false;
let refreshTimer = null, countdown = 5;
let prevVehicleCount = 0, prevSectionCount = 0;
let alertsEnabled = true;

// -- Utilities --------------------------------------
function formatTime(s) {
  if (!s || s === 0) return '--:--';
  const m = Math.floor(s / 60), ss = Math.floor(s % 60);
  return `${m}:${ss.toString().padStart(2,'0')}`;
}

function escapeHtml(t) { return t ? $('<div>').text(t).html() : ''; }

function now() {
  const d = new Date();
  return d.toTimeString().substring(0,8);
}

function pushAlert(icon, cls, msg) {
  const feed = $('#alertFeed');
  const item = `<div class="alert-item fade-in">
    <div class="alert-icon ${cls}"><i class="fas fa-${icon}"></i></div>
    <div class="alert-text">${msg}</div>
    <div class="alert-time">${now()}</div>
  </div>`;
  feed.prepend(item);
  // Keep max 30 alerts
  feed.children().slice(30).remove();
}

function clearAlerts() { $('#alertFeed').empty(); }

// -- Clock ------------------------------------------
function updateClock() {
  const d = new Date();
  $('#clockDisplay').text(d.toTimeString().substring(0,8));
  $('#startTime').text(d.toTimeString().substring(0,8));
}
setInterval(updateClock, 1000);
updateClock();

// -- Countdown -------------------------------------
function startCountdown() {
  countdown = Math.round(POLL_INTERVAL / 1000);
  clearInterval(refreshTimer);
  refreshTimer = setInterval(() => {
    countdown--;
    $('#bsbRefreshCountdown').text(countdown + 's');
    if (countdown <= 0) countdown = Math.round(POLL_INTERVAL / 1000);
  }, 1000);
}

// -- Car icon --------------------------------------
function createCarIcon() {
  return {
    url: '/icon.png',
    scaledSize: new google.maps.Size(48, 48),
    anchor: new google.maps.Point(24, 24),
    origin: new google.maps.Point(0, 0)
  };
}

// -- Draw stage ------------------------------------
function drawStage(section) {
  const layers = [];
  const sp = { lat: parseFloat(section.start_lat), lng: parseFloat(section.start_lng) };
  const ep = { lat: parseFloat(section.end_lat),   lng: parseFloat(section.end_lng) };
  if (isNaN(sp.lat) || isNaN(sp.lng) || isNaN(ep.lat) || isNaN(ep.lng)) return [];

  layers.push(new google.maps.Polyline({
    path: [sp, ep], geodesic: true, strokeColor: '#fff',
    strokeOpacity: 0.15, strokeWeight: 12, map
  }));
  layers.push(new google.maps.Polyline({
    path: [sp, ep], geodesic: true, strokeColor: '#f97316',
    strokeOpacity: 0.95, strokeWeight: 4, map,
    icons: [{ icon: { path: 'M 0,-1 0,1', strokeOpacity: 1, scale: 3 }, offset: '0', repeat: '30px' }]
  }));

  const sR = section.start_radius || 30, eR = section.end_radius || 30;
  layers.push(new google.maps.Circle({ center: sp, radius: sR, fillColor: '#22c55e', fillOpacity: 0.18, strokeColor: '#22c55e', strokeOpacity: 0.8, strokeWeight: 2, map }));
  layers.push(new google.maps.Circle({ center: ep, radius: eR, fillColor: '#ef4444', fillOpacity: 0.18, strokeColor: '#ef4444', strokeOpacity: 0.8, strokeWeight: 2, map }));

  const startM = new google.maps.Marker({
    position: sp, map,
    icon: { url: 'https://maps.google.com/mapfiles/ms/icons/green-dot.png', scaledSize: new google.maps.Size(32,32) },
    title: section.section_name + ' — START'
  });
  const endM = new google.maps.Marker({
    position: ep, map,
    icon: { url: 'https://maps.google.com/mapfiles/ms/icons/red-dot.png', scaledSize: new google.maps.Size(32,32) },
    title: section.section_name + ' — FINISH'
  });

  [startM, endM].forEach(m => layers.push(m));
  return layers;
}

function clearSections() {
  sectionLayers.forEach(l => { if (l.setMap) l.setMap(null); });
  sectionLayers = [];
}

function displaySections(sections) {
  clearSections();
  sections.forEach(s => sectionLayers.push(...drawStage(s)));
}

// -- Update car marker + trail ----------------------
function updateCarMarker(lat, lng, speed, heading) {
  if (!map) return;
  const pos = { lat: parseFloat(lat), lng: parseFloat(lng) };
  const icon = createCarIcon();

  if (carMarker) {
    carMarker.setPosition(pos);
    carMarker.setIcon(icon);
  } else {
    carMarker = new google.maps.Marker({
      position: pos, map, icon,
      title: 'Rally Car', zIndex: 100,
      animation: google.maps.Animation.DROP
    });
    carMarker.addListener('click', () => {
      new google.maps.InfoWindow({
        content: `<div style="background:#fff;color:#111827;padding:12px;border-radius:6px;font-family:'Barlow',sans-serif;border:1px solid #e5e7eb;">
          <div style="font-family:'Barlow Condensed',sans-serif;font-size:1.1rem;font-weight:800;color:#ea6c00;margin-bottom:8px;">?? RALLY CAR</div>
          <div style="font-size:0.8rem;line-height:1.8;color:#374151;">
            <div><strong>Speed:</strong> ${Math.round(speed)} km/h</div>
            <div><strong>Heading:</strong> ${Math.round(heading || 0)}°</div>
            <div><strong>Lat:</strong> ${parseFloat(lat).toFixed(6)}</div>
            <div><strong>Lng:</strong> ${parseFloat(lng).toFixed(6)}</div>
          </div>
        </div>`
      }).open(map, carMarker);
    });
  }

  // Trail
  trailPath.push(pos);
  if (trailPath.length > 200) trailPath.shift();
  if (trailPolyline) {
    trailPolyline.setPath(trailPath);
  } else {
    trailPolyline = new google.maps.Polyline({
      path: trailPath, geodesic: true,
      strokeColor: '#fb923c', strokeOpacity: 0.5, strokeWeight: 2, map
    });
  }

  currentCarPosition = pos;
  const spd = Math.round(speed);
  const pct = Math.min(spd / 200 * 100, 100);
  $('#mapSpeed, #leftSpeed').text(spd);
  $('#speedBar').css('width', pct + '%');
}

// -- Vehicle panel ---------------------------------
function updateVehicleList(vehicles, offline) {
  if (!vehicles.length && !offline.length) {
    $('#vehicleList').html('<div class="empty-state"><i class="fas fa-satellite-dish"></i>No devices found</div>');
    return;
  }

  let html = '';
  vehicles.forEach(v => {
    html += `<div class="vehicle-card fade-in">
      <div class="vc-top">
        <div class="vc-name">${escapeHtml(v.driver_name || 'Unknown')}</div>
        <span class="badge-online">ONLINE</span>
      </div>
      <div class="vc-data">
        <div class="vc-datum">
          <div class="vc-datum-val">${Math.round(v.speed || 0)}</div>
          <div class="vc-datum-lbl">km/h</div>
        </div>
        <div class="vc-datum">
          <div class="vc-datum-val">${v.satellites || '—'}</div>
          <div class="vc-datum-lbl">Sats</div>
        </div>
        <div class="vc-datum">
          <div class="vc-datum-val">${v.last_update || '—'}</div>
          <div class="vc-datum-lbl">Updated</div>
        </div>
      </div>
    </div>`;
  });

  offline.forEach(v => {
    html += `<div class="vehicle-card offline fade-in">
      <div class="vc-top">
        <div class="vc-name">${escapeHtml(v.driver_name || 'Unknown')}</div>
        <span class="badge-offline">OFFLINE</span>
      </div>
      <div style="font-size:0.65rem;color:var(--text3);font-family:'Share Tech Mono',monospace;margin-top:4px;">
        Last seen: ${v.last_seen_human || 'Never'}
      </div>
    </div>`;
  });

  $('#vehicleList').html(html);
}

// -- Telemetry panel -------------------------------
function updateTelemetry(v) {
  if (!v) return;
  $('#teleLat').text(parseFloat(v.latitude).toFixed(5));
  $('#teleLng').text(parseFloat(v.longitude).toFixed(5));
  $('#teleSats').text(v.satellites || '—');
  $('#teleHeading').text(v.angle ? Math.round(v.angle) + '°' : '—');
  $('#teleUpdate').text(v.last_update || '—');
  $('#teleStatus').text(v.minutes_ago <= 1 ? 'LIVE' : v.minutes_ago + 'm ago');
  $('#sigGps').css('background', v.minutes_ago <= 2 ? 'var(--green)' : 'var(--red)');
}

// -- Timing tower ----------------------------------
function updateTimingTower(sections) {
  const sorted = [...sections]
    .filter(s => s.fastest_time && s.fastest_time > 0)
    .sort((a, b) => a.fastest_time - b.fastest_time);

  if (!sorted.length) {
    $('#timingTower').html('<div class="empty-state"><i class="fas fa-flag-checkered"></i>No times yet</div>');
    return;
  }

  let html = '';
  sorted.slice(0, 10).forEach((s, i) => {
    const posClass = i === 0 ? 'p1' : i === 1 ? 'p2' : i === 2 ? 'p3' : 'pn';
    html += `<div class="timing-row">
      <div class="timing-pos ${posClass}">${i + 1}</div>
      <div class="timing-info">
        <div class="timing-stage">${escapeHtml(s.section_name)}</div>
        <div class="timing-driver">?? ${escapeHtml(s.fastest_driver || 'Unknown')}</div>
      </div>
      <div>
        <div class="timing-time">${formatTime(s.fastest_time)}</div>
        <div class="timing-dist">${s.distance_km} km</div>
      </div>
    </div>`;
  });

  $('#timingTower').html(html);
}

// -- Stage progress ---------------------------------
function updateStageProgress(sections) {
  if (!sections.length) {
    $('#stageProgress').html('<div class="empty-state"><i class="fas fa-map"></i>No stages loaded</div>');
    return;
  }

  let html = '';
  sections.forEach(s => {
    const done = s.fastest_time && s.fastest_time > 0;
    const pct  = done ? 100 : 0; // Can be made dynamic if section completion % is tracked
    html += `<div class="stage-progress-item">
      <div class="spi-top">
        <div class="spi-name">${escapeHtml(s.section_name)}</div>
        <div class="spi-tag ${done ? 'done' : 'pending'}">${done ? 'DONE' : 'PENDING'}</div>
      </div>
      <div class="spi-bar-bg"><div class="spi-bar-fill" style="width:${pct}%"></div></div>
      <div class="spi-meta">
        <span>${s.distance_km || '—'} km · ${s.surface || 'Mixed'}</span>
        <span>${done ? formatTime(s.fastest_time) : '—:——'}</span>
      </div>
    </div>`;
  });

  $('#stageProgress').html(html);
}

// -- Map controls ----------------------------------
function centerOnCar() { if (currentCarPosition && map) { map.setCenter(currentCarPosition); map.setZoom(15); } }
function zoomIn()      { if (map) map.setZoom(map.getZoom() + 1); }
function zoomOut()     { if (map) map.setZoom(map.getZoom() - 1); }

function toggleSatellite() {
  satelliteMode = !satelliteMode;
  map.setMapTypeId(satelliteMode ? 'satellite' : 'roadmap');
  $('#btnSat').toggleClass('active', satelliteMode);
}

function toggleTrafficLayer() {
  if (!trafficLayer) trafficLayer = new google.maps.TrafficLayer();
  const active = !!trafficLayer.getMap();
  trafficLayer.setMap(active ? null : map);
  $('#btnTraffic').toggleClass('active', !active);
}

function fitAllSections() {
  if (!sectionLayers.length || !map) return;
  const bounds = new google.maps.LatLngBounds();
  sectionLayers.forEach(l => {
    if (l.getPath) l.getPath().forEach(p => bounds.extend(p));
    if (l.getBounds) { const b = l.getBounds(); bounds.extend(b.getNorthEast()); bounds.extend(b.getSouthWest()); }
  });
  if (!bounds.isEmpty()) map.fitBounds(bounds);
}

function changeEvent() {
  currentEventId = $('#eventSelector').val();
  fetchAndUpdate();
}

// -- Main data fetch -------------------------------
function fetchAndUpdate() {
  let url = 'index.php?ajax=1';
  if (currentEventId && parseInt(currentEventId) !== 0) url += '&event_id=' + currentEventId;

  $('#sigData').css('background', 'var(--yellow)');

  $.ajax({
    url, method: 'GET', dataType: 'json', timeout: 15000,
    success: function(r) {
      if (!r.success) {
        $('#mapStatus').html('<i class="fas fa-exclamation-circle" style="color:var(--red);"></i> Error');
        $('#sigData').css('background', 'var(--red)');
        return;
      }

      $('#sigData').css('background', 'var(--green)');

      // KPIs
      const stats = r.stats || {};
      $('#kpiOnline').text(stats.online_vehicles || 0);
      $('#kpiOffline').text((stats.offline_vehicles || 0) + ' offline');
      $('#kpiSections').text(stats.completed_sections || 0);
      $('#kpiStages').text('of ' + (r.sections?.length || 0) + ' stages');
      $('#kpiAvgSpeed').text(Math.round(stats.avg_speed || 0));
      if (stats.fastest_time) $('#kpiFastest').text(formatTime(stats.fastest_time));
      $('#bsbFastest').text(stats.fastest_time ? formatTime(stats.fastest_time) : '—');
      $('#bsbOnline').text(stats.online_vehicles || 0);
      $('#bsbStages').text((r.sections?.length || 0) + ' active');
      $('#bsbServerTime').text(r.server_time ? r.server_time.substring(11,19) : '—');
      $('#bsbEvent').text($('#eventSelector option:selected').text().split('(')[0].trim() || '—');

      // Sections
      if (r.sections && r.sections.length > 0) {
        displaySections(r.sections);
        updateTimingTower(r.sections);
        updateStageProgress(r.sections);
        // Alert on new sections
        if (r.sections.length !== prevSectionCount && prevSectionCount > 0) {
          pushAlert('route', 'ai-blue', `<strong>${r.sections.length} stages</strong> loaded for this event`);
        }
        prevSectionCount = r.sections.length;
      } else {
        clearSections();
        updateTimingTower([]);
        updateStageProgress([]);
      }

      // Vehicles
      const vehicles = r.vehicles || [];
      const offline  = r.offline || [];
      updateVehicleList(vehicles, offline);

      // Alerts for vehicle status changes
      if (vehicles.length !== prevVehicleCount) {
        if (vehicles.length > prevVehicleCount) {
          pushAlert('car', 'ai-green', `<strong>${vehicles[0]?.driver_name || 'Vehicle'}</strong> came online`);
        } else if (prevVehicleCount > 0) {
          pushAlert('exclamation-triangle', 'ai-orange', `A vehicle went <strong>offline</strong>`);
        }
        prevVehicleCount = vehicles.length;
      }

      if (vehicles.length > 0) {
        const v = vehicles[0];
        const lat = parseFloat(v.latitude), lng = parseFloat(v.longitude), spd = parseFloat(v.speed) || 0;
        if (!isNaN(lat) && !isNaN(lng) && lat !== 0 && lng !== 0) {
          updateCarMarker(lat, lng, spd, v.angle);
          updateTelemetry(v);
          if (firstLoad && map) {
            map.setCenter({ lat, lng });
            map.setZoom(14);
            firstLoad = false;
            pushAlert('satellite-dish', 'ai-green', `<strong>GPS locked</strong> — tracking started`);
          }
          // Speed alerts
          if (spd > 120) pushAlert('tachometer-alt', 'ai-red', `High speed detected: <strong>${Math.round(spd)} km/h</strong>`);
        }
        $('#liveStatusText').text(vehicles.length + ' LIVE');
        $('#mapStatus').html(`<i class="fas fa-circle" style="color:var(--green);font-size:8px;"></i>&nbsp; ${vehicles.length} online · ${r.sections?.length || 0} stages`);
      } else {
        $('#liveStatusText').text('NO SIGNAL');
        $('#mapStatus').html(`<i class="fas fa-circle" style="color:var(--text3);font-size:8px;"></i>&nbsp; Waiting for GPS…`);
      }

      startCountdown();
    },
    error: function() {
      $('#mapStatus').html('<i class="fas fa-exclamation-circle" style="color:var(--red);"></i> Connection lost');
      $('#liveStatusText').text('OFFLINE');
      $('#sigData').css('background', 'var(--red)');
      pushAlert('wifi', 'ai-red', '<strong>Connection lost</strong> — retrying…');
    }
  });
}

// -- Map init --------------------------------------
function initMap() {
  const lightStyle = [
    { featureType: 'water', elementType: 'geometry', stylers: [{ color: '#c9e8f5' }] },
    { featureType: 'landscape', elementType: 'geometry', stylers: [{ color: '#f5f5f2' }] },
    { featureType: 'road', elementType: 'geometry', stylers: [{ color: '#ffffff' }] },
    { featureType: 'road.highway', elementType: 'geometry', stylers: [{ color: '#e8e0d4' }] },
    { featureType: 'road.highway', elementType: 'geometry.stroke', stylers: [{ color: '#d6cfc3' }] },
    { featureType: 'poi.park', elementType: 'geometry', stylers: [{ color: '#d5e8c4' }] },
    { featureType: 'transit', stylers: [{ visibility: 'off' }] },
    { featureType: 'administrative', elementType: 'labels.text.fill', stylers: [{ color: '#6b7280' }] },
    { featureType: 'road', elementType: 'labels.text.fill', stylers: [{ color: '#374151' }] },
    { featureType: 'poi', elementType: 'labels', stylers: [{ visibility: 'simplified' }] }
  ];

  map = new google.maps.Map(document.getElementById('map'), {
    center: { lat: <?php echo $defaultLat; ?>, lng: <?php echo $defaultLng; ?> },
    zoom: 13,
    styles: lightStyle,
    mapTypeId: 'roadmap',
    zoomControl: false,
    fullscreenControl: true,
    streetViewControl: false,
    mapTypeControl: false,
    gestureHandling: 'greedy',
    backgroundColor: '#f0f2f5'
  });

  currentEventId = $('#eventSelector').val();  fetchAndUpdate();
  setInterval(fetchAndUpdate, POLL_INTERVAL);
}

// Expose globals for Google Maps callback
window.initMap     = initMap;
window.changeEvent = changeEvent;
window.centerOnCar = centerOnCar;
window.fitAllSections = fitAllSections;
window.zoomIn      = zoomIn;
window.zoomOut     = zoomOut;
window.toggleSatellite   = toggleSatellite;
window.toggleTrafficLayer = toggleTrafficLayer;
window.clearAlerts = clearAlerts;
</script>

<script src="https://maps.googleapis.com/maps/api/js?key=AIzaSyDM4WIGpXLJc-hCul4tXMkn1-ZhX5bIcVA&callback=initMap&loading=async" async defer></script>
</body>
</html>