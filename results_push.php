<?php
/**
 * Public endpoint for results alerts (no login): the phone's push subscription and which cars it follows.
 *   GET  results_push.php?api=key                                   → {"key": VAPID public key}
 *   POST results_push.php?api=sub    {sub, event_id, cars: "*"|["03","4"], topics: ["cars","event"]}
 *   POST results_push.php?api=unsub  {sub, event_id}
 *   POST results_push.php?api=app_sub    {token, platform, event_id, cars}   (Rally Hub fan app)
 *   POST results_push.php?api=app_unsub  {token, event_id}
 */
require_once 'config/database.php';
require_once __DIR__ . '/results_push_lib.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');
$api = (string)($_GET['api'] ?? '');

if ($api === 'key') { $v = rh_vapid(); echo json_encode(['key' => $v['public'] ?? null]); exit; }

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($api, ['app_sub', 'app_unsub'], true)) {
    require_once __DIR__ . '/rh_expo_push.php';
    $in = json_decode((string)file_get_contents('php://input', false, null, 0, 8192), true);
    $tok = (string)($in['token'] ?? ''); $eventId = (int)($in['event_id'] ?? 0);
    if (!rh_expo_token_ok($tok) || !$eventId) { http_response_code(400); echo '{"ok":false,"error":"bad request"}'; exit; }
    $q = $pdo->prepare("SELECT 1 FROM rally_events WHERE id = ?"); $q->execute([$eventId]);
    if (!$q->fetch()) { http_response_code(404); echo '{"ok":false}'; exit; }
    rp_schema($pdo);
    if ($api === 'app_unsub') { $pdo->prepare("DELETE FROM results_push_app WHERE token = ? AND event_id = ?")->execute([$tok, $eventId]); echo '{"ok":true}'; exit; }
    $cars = $in['cars'] ?? '*';
    if (is_array($cars)) {
        $cars = array_values(array_unique(array_filter(array_map(fn($c) => preg_replace('/[^A-Za-z0-9]/', '', (string)$c), $cars), fn($c) => $c !== '' && strlen($c) <= 6)));
        $cars = $cars ? implode(',', array_slice($cars, 0, 40)) : '*';
    } else $cars = '*';
    $plat = in_array($in['platform'] ?? '', ['ios', 'android'], true) ? $in['platform'] : '';
    $topics = rp_topics($in['topics'] ?? null);
    $pdo->prepare("INSERT INTO results_push_app (token, platform, event_id, cars, topics) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE cars = VALUES(cars), platform = VALUES(platform), topics = VALUES(topics)")
        ->execute([$tok, $plat, $eventId, $cars, $topics]);
    echo json_encode(['ok' => true, 'cars' => $cars, 'topics' => $topics]); exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !in_array($api, ['sub', 'unsub'], true)) { http_response_code(400); echo '{"ok":false}'; exit; }
$in = json_decode((string)file_get_contents('php://input', false, null, 0, 8192), true);
$sub = rh_push_parse_sub($in['sub'] ?? null);
$eventId = (int)($in['event_id'] ?? 0);
if (!$sub || !$eventId) { http_response_code(400); echo '{"ok":false,"error":"bad request"}'; exit; }
$q = $pdo->prepare("SELECT 1 FROM rally_events WHERE id = ?"); $q->execute([$eventId]);
if (!$q->fetch()) { http_response_code(404); echo '{"ok":false}'; exit; }
rp_schema($pdo);
[$ep, $p256, $auth] = $sub;
$hash = hash('sha256', $ep);

if ($api === 'unsub') {
    $pdo->prepare("DELETE FROM results_push_subs WHERE ep_hash = ? AND event_id = ?")->execute([$hash, $eventId]);
    echo '{"ok":true}'; exit;
}
$cars = $in['cars'] ?? '*';
if (is_array($cars)) {
    $cars = array_values(array_unique(array_filter(array_map(fn($c) => preg_replace('/[^A-Za-z0-9]/', '', (string)$c), $cars), fn($c) => $c !== '' && strlen($c) <= 6)));
    $cars = $cars ? implode(',', array_slice($cars, 0, 40)) : '*';
} else $cars = '*';
$topics = rp_topics($in['topics'] ?? null);
$pdo->prepare("INSERT INTO results_push_subs (ep_hash, endpoint, p256dh, auth, event_id, cars, topics) VALUES (?,?,?,?,?,?,?)
               ON DUPLICATE KEY UPDATE endpoint = VALUES(endpoint), p256dh = VALUES(p256dh), auth = VALUES(auth), cars = VALUES(cars), topics = VALUES(topics)")
    ->execute([$hash, $ep, $p256, $auth, $eventId, $cars, $topics]);
echo json_encode(['ok' => true, 'cars' => $cars, 'topics' => $topics]);
