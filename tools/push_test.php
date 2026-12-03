<?php
/**
 * Send a test push alert to every phone following a car:
 *     php tools/push_test.php 14
 *     php tools/push_test.php          (lists the cars phones are following)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
require 'config/database.php';
require_once 'rh_webpush.php';
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
rh_push_schema($pdo);
if (!rh_vapid()) { echo "No push keys: run  php tools/make_vapid.php\n"; exit(1); }
$car = $argv[1] ?? '';
if ($car === '') {
    $rows = $pdo->query("SELECT car_number, COUNT(*) n, MAX(seen_at) last FROM push_subs GROUP BY car_number ORDER BY car_number")->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) { echo "No phone has turned on alerts yet.\n"; exit; }
    foreach ($rows as $r) echo "Car #{$r['car_number']}: {$r['n']} phone(s), last opened {$r['last']}\n";
    exit;
}
$st = $pdo->prepare("SELECT * FROM push_subs WHERE car_number = ?");
$st->execute([$car]);
$subs = $st->fetchAll(PDO::FETCH_ASSOC);
if (!$subs) { echo "No phone follows car #$car yet. Open the car on the phone and tap 'Turn on alerts'.\n"; exit(1); }
foreach ($subs as $r) {
    $code = rh_push_send(['endpoint' => $r['endpoint'], 'p256dh' => $r['p256dh'], 'auth' => $r['auth']],
        ['title' => "TEST: #$car stopped on stage", 'body' => 'This is a test from Rally Hub. Your alerts work.', 'car' => $car, 'key' => '', 'kind' => 'stopped'],
        'test' . $car, 120);
    $host = parse_url($r['endpoint'], PHP_URL_HOST);
    $res = $code === 201 ? 'sent' : (in_array($code, [404, 410], true) ? 'phone unsubscribed (removed)' : "failed (HTTP $code)");
    echo "Phone {$r['id']} ($host): $res\n";
    if ($code === 404 || $code === 410) $pdo->prepare("DELETE FROM push_subs WHERE id = ?")->execute([$r['id']]);
}
