<?php
/**
 * Map for the Rally Hub fan app: stage roads, viewing points, spectator roads and areas, and
 * the first-car time of each stage. Public, read-only, no cars.
 *   GET api/fan_map.php?id=15
 * Live car positions (members only): api/fan_cars.php
 */
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Cache-Control: public, max-age=60');
$id = (int)($_GET['id'] ?? 0);
if (!$id) { http_response_code(400); echo '{"error":"event id missing"}'; exit; }
$dir = sys_get_temp_dir() . '/rh_fan_app_cache';
$file = $dir . '/map_' . $id . '.json';
$mt = @filemtime($file);
if ($mt && time() - $mt < 120 && ($c = @file_get_contents($file)) !== false && $c !== '') { echo $c; exit; }
require_once __DIR__ . '/../rh_db.php';
require_once __DIR__ . '/../rh_spectator_lib.php';
try {
    $pdo = rh_new_pdo([PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $q = $pdo->prepare("SELECT id FROM rally_events WHERE id = ?"); $q->execute([$id]);
    if (!$q->fetch()) { http_response_code(404); echo '{"error":"event not found"}'; exit; }
    $d = rh_spectator_data($pdo, $id);
    // stage roads far from the viewing points (> 60 km, e.g. an old wrong route) are left out
    $vs = array_values(array_filter($d['spots'], fn($x) => $x['kind'] === 'view'));
    $keep = array_keys($d['routes']);
    if ($vs) {
        $cLa = array_sum(array_column($vs, 'lat')) / count($vs); $cLo = array_sum(array_column($vs, 'lng')) / count($vs);
        $keep = array_keys(array_filter($d['routes'], fn($r) => hypot(($r['pts'][0][0] - $cLa) * 110.57, ($r['pts'][0][1] - $cLo) * 111.32) < 60));
    }
    $stageBy = [];
    foreach ($d['stages'] as $s) $stageBy[$s['section_code']] = $s;
    $routes = [];
    foreach ($keep as $ri) {
        $r = $d['routes'][$ri];
        $times = [];
        foreach ($r['codes'] as $code) { $s = $stageBy[$code] ?? null;
            $times[] = ['code' => $code, 'date' => $s['due_date'] ?? null, 'time' => $s['due_time'] ?? null]; }
        $routes[] = ['i' => $ri, 'codes' => $r['codes'], 'name' => $r['name'], 'stages' => $times, 'pts' => $r['pts']];
    }
    $spots = array_map(fn($s) => ['name' => $s['name'], 'desc' => $s['desc'], 'kind' => $s['kind'], 'lat' => $s['lat'], 'lng' => $s['lng'],
        'routes' => array_values(array_intersect($s['routes'], $keep)), 'km' => $s['km']], $d['spots']);
    $out = json_encode(['event_id' => $id, 'routes' => $routes, 'spots' => $spots, 'lines' => $d['lines'], 'areas' => $d['areas']],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    $t = $file . '.' . getmypid(); if (@file_put_contents($t, $out) !== false) @rename($t, $file);
    echo $out;
} catch (Throwable $e) { error_log('[fan_map] ' . $e->getMessage()); http_response_code(500); echo '{"error":"temporarily unavailable"}'; }
