<?php
/**
 * Live car positions for the Rally Hub fan app. Fan members only (free trial or package).
 *   GET api/fan_cars.php?id=15&token=<fan token>
 * Only while the event runs (today / live), only cars on its entry list, only positions from the last
 * 15 minutes. Crew safety signals (OK / SOS) are never shown to the public (FIA 2.3.3 / 2.3.5):
 * a car is only "stage" or "road", moving or stopped.
 */
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Cache-Control: no-store');
$id = (int)($_GET['id'] ?? 0);
$token = (string)($_GET['token'] ?? '');
if (!$id || !preg_match('/^[a-f0-9]{40}$/', $token)) { http_response_code(400); echo '{"error":"bad request"}'; exit; }
require_once __DIR__ . '/../rh_db.php';
require_once __DIR__ . '/../rh_fan_pay.php';
require_once __DIR__ . '/../rh_fan_app_lib.php';
try {
    $pdo = rh_new_pdo([PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    fp_schema($pdo);
    if (!fp_active($pdo, $token)) { http_response_code(402); echo '{"error":"members only","member":false}'; exit; }
    $q = $pdo->prepare("SELECT id, event_name, event_date, status FROM rally_events WHERE id = ?"); $q->execute([$id]);
    $ev = $q->fetch();
    if (!$ev) { http_response_code(404); echo '{"error":"event not found"}'; exit; }
    $state = fa_event_state($ev);
    if (!in_array($state, ['today', 'live'], true)) { echo json_encode(['state' => $state, 'cars' => [], 'note' => 'Cars show on the map while the event runs.']); exit; }

    // shared copy for 4 seconds (the membership check above runs for every phone)
    $dir = sys_get_temp_dir() . '/rh_fan_app_cache'; $file = $dir . '/cars_' . $id . '.json';
    $mt = @filemtime($file);
    if ($mt && time() - $mt < 4 && ($c = @file_get_contents($file)) !== false && $c !== '') { echo $c; exit; }

    // cars of this event: the ones with a start time or a stage time in it, else every active car
    $cars = [];
    try { $q = $pdo->prepare("SELECT DISTINCT st.device_id FROM section_times st JOIN rally_sections s ON s.id = st.section_id WHERE s.event_id = ?");
          $q->execute([$id]); $cars = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN)); } catch (Throwable $e) {}
    $rows = $pdo->query("SELECT g.device_id, g.latitude AS lat, g.longitude AS lng, g.speed, g.created_at AS t, d.car_number, d.driver_name
        FROM gps_data g JOIN devices d ON d.id = g.device_id
        WHERE g.id IN (SELECT MAX(id) FROM gps_data GROUP BY device_id) AND d.status = 'active'
          AND g.created_at >= NOW() - INTERVAL 15 MINUTE")->fetchAll();
    $onStage = [];
    try { $onStage = array_flip(array_map('intval', $pdo->query("SELECT DISTINCT device_id FROM active_section_runs WHERE status = 'in_progress'")->fetchAll(PDO::FETCH_COLUMN))); } catch (Throwable $e) {}
    $out = [];
    foreach ($rows as $r) {
        if ($cars && !in_array((int)$r['device_id'], $cars, true)) continue;
        if (abs((float)$r['lat']) < 0.0001 && abs((float)$r['lng']) < 0.0001) continue;
        $out[] = ['car' => (string)$r['car_number'], 'driver' => (string)$r['driver_name'],
            'lat' => round((float)$r['lat'], 5), 'lng' => round((float)$r['lng'], 5), 'kmh' => (int)round((float)$r['speed']),
            'stage' => isset($onStage[(int)$r['device_id']]), 'moving' => (float)$r['speed'] >= 5, 'at' => (string)$r['t']];
    }
    usort($out, fn($a, $b) => (int)$a['car'] <=> (int)$b['car']);
    $json = json_encode(['state' => $state, 'server' => date('c'), 'cars' => $out], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    $t = $file . '.' . getmypid(); if (@file_put_contents($t, $json) !== false) @rename($t, $file);
    echo $json;
} catch (Throwable $e) { error_log('[fan_cars] ' . $e->getMessage()); http_response_code(500); echo '{"error":"temporarily unavailable"}'; }
