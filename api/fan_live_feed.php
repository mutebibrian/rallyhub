<?php
// Public live feed for the fan site: the latest starts and finishes of an event (last 30 minutes).
// GET ?event_id=15  ->  {"server": "...", "items": [{"id":"s123","kind":"start"|"finish"|"dnf","car","driver","code","stage","at","time"}...]}
// The fan site polls it to pop up "#4 started SS1 Lane A" / "#4 finished SS1 Lane A in 1:42.37" while the page is open.
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Cache-Control: no-cache');
require_once __DIR__ . '/../rh_db.php';
$eid = (int)($_GET['event_id'] ?? 0);
$tz = new DateTimeZone('Africa/Kampala');
$now = new DateTime('now', $tz);
$out = ['server' => $now->format('Y-m-d H:i:s'), 'items' => []];
if ($eid > 0) {
    try {
        $pdo = rh_new_pdo([PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $since = (clone $now)->modify('-30 minutes')->format('Y-m-d H:i:s');   // times are stored in Kampala time
        $driver = "(SELECT c.driver_name FROM cars c WHERE c.car_number = x.car_number ORDER BY (c.status = 'active') DESC LIMIT 1)";
        $q = $pdo->prepare("SELECT x.id, x.car_number, x.start_time AS at, s.section_code, s.section_name, $driver AS driver
            FROM rhl_start_times x JOIN rhl_sections s ON s.id = x.section_id JOIN rally_sections rs ON rs.id = s.rally_section_id
            WHERE rs.event_id = ? AND x.start_time > ? ORDER BY x.start_time DESC LIMIT 40");
        $q->execute([$eid, $since]);
        foreach ($q->fetchAll() as $r) $out['items'][] = ['id' => 's' . $r['id'] . '-' . substr((string)$r['at'], 11, 12), 'kind' => 'start', 'car' => (string)$r['car_number'],
            'driver' => (string)($r['driver'] ?? ''), 'code' => (string)$r['section_code'], 'stage' => (string)$r['section_name'], 'at' => (string)$r['at'], 'time' => null];
        $q = $pdo->prepare("SELECT x.id, x.car_number, COALESCE(x.ff_time, x.created_at) AS at, x.elapsed_seconds, x.is_dnf, s.section_code, s.section_name, $driver AS driver
            FROM rhl_ff_times x JOIN rhl_sections s ON s.id = x.section_id JOIN rally_sections rs ON rs.id = s.rally_section_id
            WHERE rs.event_id = ? AND COALESCE(x.ff_time, x.created_at) > ? ORDER BY at DESC LIMIT 40");
        $q->execute([$eid, $since]);
        foreach ($q->fetchAll() as $r) $out['items'][] = ['id' => 'f' . $r['id'], 'kind' => !empty($r['is_dnf']) ? 'dnf' : 'finish', 'car' => (string)$r['car_number'],
            'driver' => (string)($r['driver'] ?? ''), 'code' => (string)$r['section_code'], 'stage' => (string)$r['section_name'], 'at' => (string)$r['at'],
            'time' => $r['elapsed_seconds'] !== null && empty($r['is_dnf']) ? (float)$r['elapsed_seconds'] : null];
        usort($out['items'], fn($a, $b) => strcmp($b['at'], $a['at']));
        $out['items'] = array_slice($out['items'], 0, 30);
    } catch (Throwable $e) { error_log('[fan_live_feed] ' . $e->getMessage()); }
}
echo json_encode($out, JSON_UNESCAPED_UNICODE);
