<?php
/**
 * WhatsApp Cloud API webhook (public URL given to Meta).
 *  GET  - Meta's one-time check: answers hub.challenge when hub.verify_token matches
 *         secrets 'wa_verify_token'.
 *  POST - delivery reports (sent / delivered / read / failed + error) update rhl_wa_log
 *         by message id; messages drivers send to the business number are logged as
 *         'received'. When secrets 'wa_app_secret' is set, the X-Hub-Signature-256
 *         header is checked and unsigned or wrongly signed posts are ignored.
 */
require_once __DIR__ . '/rh_whatsapp.php';

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $want = (string)(rh_secret('wa_verify_token') ?? '');
    if (($_GET['hub_mode'] ?? '') === 'subscribe' && $want !== '' && hash_equals($want, (string)($_GET['hub_verify_token'] ?? ''))) {
        header('Content-Type: text/plain');
        echo (string)($_GET['hub_challenge'] ?? '');
    } else {
        http_response_code(403);
        echo 'Forbidden';
    }
    exit;
}

$raw = file_get_contents('php://input');
$secret = (string)(rh_secret('wa_app_secret') ?? '');
if ($secret !== '') {
    $sig = $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '';
    if (!hash_equals('sha256=' . hash_hmac('sha256', $raw, $secret), $sig)) { http_response_code(403); exit; }
}
http_response_code(200);
echo 'OK';
$data = json_decode($raw, true);
if (!is_array($data)) exit;

require_once __DIR__ . '/config/database.php';
if (!isset($pdo) || !($pdo instanceof PDO)) exit;
rh_wa_schema($pdo);

$rank = ['sent' => 1, 'delivered' => 2, 'read' => 3, 'failed' => 4];
foreach ($data['entry'] ?? [] as $entry) {
    foreach ($entry['changes'] ?? [] as $ch) {
        $v = $ch['value'] ?? [];
        foreach ($v['statuses'] ?? [] as $s) {
            $id = (string)($s['id'] ?? '');
            $st = strtolower((string)($s['status'] ?? ''));
            if ($id === '' || $st === '') continue;
            $err = null;
            if (!empty($s['errors'][0])) {
                $e = $s['errors'][0];
                $err = '#' . ($e['code'] ?? '?') . ' ' . ($e['title'] ?? '') . (isset($e['error_data']['details']) ? ' - ' . $e['error_data']['details'] : '');
            }
            $q = $pdo->prepare("SELECT id, status, car_number, section_id, phone, message, elapsed_seconds FROM rhl_wa_log WHERE wa_message_id = ? ORDER BY id DESC LIMIT 1");
            $q->execute([$id]);
            if ($row = $q->fetch(PDO::FETCH_ASSOC)) {
                // reports can arrive out of order: never step back (read -> delivered)
                if (($rank[$st] ?? 0) >= ($rank[$row['status']] ?? 0) || $st === 'failed') {
                    $pdo->prepare("UPDATE rhl_wa_log SET status = ?, error = COALESCE(?, error) WHERE id = ?")->execute([$st, $err, $row['id']]);
                }
                // when it reached the phone / was read (Meta's own time), to see any delay
                if (in_array($st, ['delivered', 'read'], true) && !empty($s['timestamp'])) {
                    try { $pdo->prepare("UPDATE rhl_wa_log SET {$st}_at = COALESCE({$st}_at, FROM_UNIXTIME(?)) WHERE id = ?")->execute([(int)$s['timestamp'], $row['id']]); } catch (Throwable $e) {}
                }
                // a stage time WhatsApp could not deliver: send it by SMS instead
                if ($st === 'failed' && $row['status'] !== 'failed' && $row['section_id'] !== null && $row['elapsed_seconds'] !== null && rh_sms_configured()) {
                    try { rh_sms_stage_time($pdo, (string)$row['car_number'], (int)$row['section_id'], ltrim((string)$row['phone'], '+'), explode(' | ', (string)$row['message']), (float)$row['elapsed_seconds']); }
                    catch (Throwable $e) { error_log('SMS backup: ' . $e->getMessage()); }
                }
            } else {
                // a message sent outside Rally Hub's log (e.g. a manual test) - record the report anyway
                $pdo->prepare("INSERT INTO rhl_wa_log (car_number, section_id, phone, message, elapsed_seconds, status, wa_message_id, error) VALUES ('-', NULL, ?, NULL, NULL, ?, ?, ?)")
                    ->execute(['+' . ($s['recipient_id'] ?? ''), $st, $id, $err]);
            }
        }
        foreach ($v['messages'] ?? [] as $m) {
            $from = '+' . preg_replace('/\D/', '', (string)($m['from'] ?? ''));
            $text = $m['text']['body'] ?? ('[' . ($m['type'] ?? 'message') . ']');
            $car = $pdo->prepare("SELECT car_number FROM cars WHERE whatsapp = ? AND status = 'active' LIMIT 1");
            $car->execute([$from]);
            $pdo->prepare("INSERT INTO rhl_wa_log (car_number, section_id, phone, message, elapsed_seconds, status, wa_message_id, error) VALUES (?, NULL, ?, ?, NULL, 'received', ?, NULL)")
                ->execute([(string)($car->fetchColumn() ?: '-'), $from, mb_substr((string)$text, 0, 1000), (string)($m['id'] ?? '')]);
            // STOP / START: the crew turns stage-time messages off or back on (as the template tells them)
            $word = strtoupper(trim(preg_replace('/[^A-Za-z ]/', '', (string)$text)));
            $off = in_array($word, ['STOP', 'UNSUBSCRIBE', 'STOP MESSAGES'], true);
            $on  = in_array($word, ['START', 'SUBSCRIBE'], true);
            if ($off || $on) {
                try {
                    rh_wa_schema($pdo);
                    $pdo->prepare("UPDATE cars SET wa_optout = ? WHERE whatsapp = ?")->execute([$off ? 1 : 0, $from]);
                    rh_wa_send_text(ltrim($from, '+'), $off
                        ? 'Rally Hub: you will no longer receive stage time messages. Reply START to receive them again.'
                        : 'Rally Hub: stage time messages are on again. Reply STOP to turn them off.');
                } catch (Throwable $e) {}
            }
        }
    }
}
