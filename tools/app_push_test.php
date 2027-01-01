<?php
/**
 * Test alert to the Rally Hub fan app (Android/iPhone) on the phones that turned on alerts.
 *     php tools/app_push_test.php               lists the events and how many app phones have alerts on
 *     php tools/app_push_test.php --event=15 --reset   removes every app sign-up for that event (phones sign up again when they save Alerts)
 *     php tools/app_push_test.php --event=15    sends a test alert to those phones and shows Expo's answer for each
 * "InvalidCredentials" from Expo means the Firebase key (FCM V1 service account) is not uploaded to Expo yet.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
require 'config/database.php';
require_once 'rh_secrets.php';
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$opt = getopt('', ['event:', 'reset']);
try { $pdo->query("SELECT 1 FROM results_push_app LIMIT 1"); } catch (Throwable $e) { echo "No phone has turned on app alerts yet.\n"; exit; }

if (empty($opt['event'])) {
    $rows = $pdo->query("SELECT a.event_id, e.event_name AS name, COUNT(*) n, SUM(a.platform='android') android, SUM(a.platform='ios') ios
                         FROM results_push_app a LEFT JOIN rally_events e ON e.id = a.event_id GROUP BY a.event_id, e.event_name ORDER BY a.event_id")->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) { echo "No phone has turned on app alerts yet. In the app: Alerts, switch on, Save.\n"; exit; }
    foreach ($rows as $r) echo "Event {$r['event_id']} {$r['name']}: {$r['n']} phone(s) ({$r['android']} Android, {$r['ios']} iPhone)\n";
    echo "Send a test: php tools/app_push_test.php --event=<id>\n";
    exit;
}
$ev = (int)$opt['event'];
if (isset($opt['reset'])) {
    $d = $pdo->prepare("DELETE FROM results_push_app WHERE event_id = ?"); $d->execute([$ev]);
    echo "Removed {$d->rowCount()} app sign-up(s) for event $ev. On the phone: Alerts, switch on, Save. Then run the test again.\n"; exit;
}
$q = $pdo->prepare("SELECT token, platform, created_at FROM results_push_app WHERE event_id = ? ORDER BY created_at"); $q->execute([$ev]);
$subs = $q->fetchAll(PDO::FETCH_ASSOC);
if (!$subs) { echo "No app phone has alerts on for event $ev.\n"; exit(1); }
$msgs = array_map(fn($s) => ['to' => $s['token'], 'title' => 'TEST: Rally Hub alerts work', 'body' => 'This is a test from Rally Hub. You will get stage results like this.',
    'sound' => 'default', 'priority' => 'high', 'channelId' => 'results',
    'data' => ['url' => "results_public.php?event_id=$ev&view=overall", 'tag' => 'test']], $subs);
$h = ['Content-Type: application/json', 'Accept: application/json'];
if ($k = rh_secret('expo_access_token')) $h[] = 'Authorization: Bearer ' . $k;
$c = curl_init('https://exp.host/--/api/v2/push/send');
curl_setopt_array($c, [CURLOPT_POST => 1, CURLOPT_RETURNTRANSFER => 1, CURLOPT_HTTPHEADER => $h, CURLOPT_POSTFIELDS => json_encode($msgs), CURLOPT_TIMEOUT => 15]);
$res = curl_exec($c); $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE); curl_close($c);
if ($code !== 200) { echo "Expo answered HTTP $code: " . substr((string)$res, 0, 300) . "\n"; exit(1); }
$ids = [];
foreach (json_decode((string)$res, true)['data'] ?? [] as $i => $r) {
    $who = 'Phone ' . ($i + 1) . ' (' . ($subs[$i]['platform'] ?: '?') . ', signed up ' . $subs[$i]['created_at'] . ', token …' . substr(rtrim($subs[$i]['token'], ']'), -6) . ')';
    if (($r['status'] ?? '') === 'ok') { echo "$who: accepted by Expo\n"; $ids[$r['id']] = $who; }
    else echo "$who: ERROR " . ($r['details']['error'] ?? '') . ' ' . ($r['message'] ?? '') . "\n";
}
if (!$ids) exit(1);
// Expo hands it to Google/Apple a few seconds later; their answer comes in the receipt
sleep(6);
$c = curl_init('https://exp.host/--/api/v2/push/getReceipts');
curl_setopt_array($c, [CURLOPT_POST => 1, CURLOPT_RETURNTRANSFER => 1, CURLOPT_HTTPHEADER => $h, CURLOPT_POSTFIELDS => json_encode(['ids' => array_keys($ids)]), CURLOPT_TIMEOUT => 15]);
$rec = json_decode((string)curl_exec($c), true)['data'] ?? []; curl_close($c);
foreach ($ids as $id => $who) {
    $r = $rec[$id] ?? null;
    if (!$r) echo "$who: no receipt yet (try again in a minute)\n";
    elseif ($r['status'] === 'ok') echo "$who: DELIVERED to Google/Apple\n";
    else echo "$who: NOT delivered: " . ($r['details']['error'] ?? '') . ' ' . ($r['message'] ?? '') . "\n";
}
