<?php
/**
 * Messages to fans who subscribe (free trial or paid package), sent by SMS through Africa's Talking.
 *
 * On the server, from /var/www/html:
 *   php tools/fan_sms_check.php                          last 30 messages: sent or failed, and why
 *   php tools/fan_sms_check.php --test=0772123456        sends one test SMS to that number
 *   php tools/fan_sms_check.php --resend                 lists subscribers of the last 7 days who never got their message
 *   php tools/fan_sms_check.php --resend --apply         sends them their message now
 *   --days=14                                            with --resend: look further back
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../rh_db.php';
require_once __DIR__ . '/../rh_fan_msg.php';
$o = getopt('', ['test:', 'resend', 'apply', 'days:']);
$pdo = rh_new_pdo([PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
fp_schema($pdo); fan_msg_schema($pdo);

echo "Africa's Talking SMS: " . (rh_sms_configured() ? "set up (user " . rh_secret('at_username') . (rh_secret('at_sender') ? ', sender ' . rh_secret('at_sender') : ', shared number') . ")" : "NOT set up: add at_username and at_api_key to config/secrets.php") . "\n\n";

if (isset($o['test'])) {
    $p = fp_phone((string)$o['test']);
    if (!$p) { fwrite(STDERR, "Not a Uganda mobile number: {$o['test']}\n"); exit(1); }
    $r = rh_sms_send($p[0], 'Rally Hub: test message. Fans who subscribe get their welcome and thank-you messages like this one.');
    echo $r['ok'] ? "Sent to +{$p[0]}" . (!empty($r['cost']) ? " (cost {$r['cost']})" : '') . "\n" : "FAILED: {$r['error']}\n";
    exit($r['ok'] ? 0 : 1);
}

if (isset($o['resend'])) {
    $days = max(1, (int)($o['days'] ?? 7));
    $rows = $pdo->query("SELECT s.* FROM fan_subscriptions s
        WHERE s.status = 'paid' AND s.provider <> 'test' AND s.created_at > NOW() - INTERVAL $days DAY AND s.expires_at > NOW()
          AND NOT EXISTS (SELECT 1 FROM fan_messages m WHERE m.sub_id = s.id AND m.status = 'sent' AND m.kind IN ('welcome','thanks'))
        ORDER BY s.id")->fetchAll();
    if (!$rows) { echo "Everyone who subscribed in the last $days days got their message.\n"; exit; }
    echo (isset($o['apply']) ? "=== SENDING ===" : "=== PREVIEW: add --apply to send ===") . "\n";
    foreach ($rows as $s) {
        $kind = $s['provider'] === 'trial' ? 'welcome' : 'thanks';
        printf("%-19s %-22s +%-13s %-8s ", $s['created_at'], mb_substr((string)$s['name'], 0, 22), $s['phone'], $kind);
        if (!isset($o['apply'])) { echo "\n"; continue; }
        $r = fan_notify($pdo, $s, $kind);
        echo $r['ok'] ? "sent ({$r['channel']})\n" : "FAILED: {$r['error']}\n";
    }
    exit;
}

$rows = $pdo->query("SELECT m.created_at, m.phone, m.kind, m.channel, m.status, m.error, s.name FROM fan_messages m
    LEFT JOIN fan_subscriptions s ON s.id = m.sub_id ORDER BY m.id DESC LIMIT 30")->fetchAll();
if (!$rows) { echo "No messages yet.\n"; exit; }
echo "Last messages (newest first):\n";
foreach ($rows as $r) printf("%-19s %-20s +%-13s %-8s %-8s %-6s %s\n", $r['created_at'], mb_substr((string)$r['name'], 0, 20), $r['phone'], $r['kind'], $r['channel'], $r['status'], (string)$r['error']);
$f = (int)$pdo->query("SELECT COUNT(*) FROM fan_messages WHERE status = 'failed' AND created_at > NOW() - INTERVAL 7 DAY")->fetchColumn();
if ($f) echo "\n$f failed in the last 7 days. 'InsufficientBalance' means the Africa's Talking account needs a top-up. Then: php tools/fan_sms_check.php --resend\n";
