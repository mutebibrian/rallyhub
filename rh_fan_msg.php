<?php
/**
 * Messages to fans who sign up on fan.rally-hub.app (free trial or paid package):
 *   welcome  - free trial started          ends    - trial ends tomorrow
 *   thanks   - paid package is active       ended   - trial has ended
 *
 * SMS through Africa's Talking first; WhatsApp (approved template) only as a backup if the SMS cannot go.
 * WhatsApp templates (Meta Business > WhatsApp Manager > Message templates), names in config/secrets.php:
 *   'wa_tpl_fan_welcome' => e.g. 'fan_welcome'   body: {{1}} first name, {{2}} trial end date
 *   'wa_tpl_fan_thanks'  => e.g. 'fan_thanks'    body: {{1}} first name, {{2}} package, {{3}} end date
 *   'wa_tpl_fan_ends'    => e.g. 'fan_trial_ends'  body: {{1}} first name, {{2}} lowest price
 *   'wa_tpl_fan_ended'   => e.g. 'fan_trial_ended' body: {{1}} first name, {{2}} lowest price
 * Every message is logged in fan_messages.
 */
require_once __DIR__ . '/rh_secrets.php';
require_once __DIR__ . '/rh_sms.php';
require_once __DIR__ . '/rh_whatsapp.php';
require_once __DIR__ . '/rh_fan_pay.php';

const FAN_LINK = 'https://fan.rally-hub.app';

function fan_msg_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS fan_messages (
        id INT AUTO_INCREMENT PRIMARY KEY,
        sub_id INT NULL, phone VARCHAR(20) NOT NULL, kind VARCHAR(10) NOT NULL,
        channel VARCHAR(10) NOT NULL, status VARCHAR(10) NOT NULL, text TEXT NULL, error TEXT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY k_phone (phone), KEY k_sub (sub_id)
    ) DEFAULT CHARSET=utf8mb4");
}

/** $sub: a fan_subscriptions row. Returns ['ok'=>bool, 'channel'=>'whatsapp'|'sms'|'', 'error'=>?]. */
function fan_notify(PDO $pdo, array $sub, string $kind): array {
    fan_msg_schema($pdo);
    $phone = (string)$sub['phone'];
    $first = trim(explode(' ', trim((string)($sub['name'] ?? '')))[0] ?? '') ?: 'fan';
    $plans = fp_plans();
    $pkg = $plans[$sub['plan']]['name'] ?? 'fan';
    $until = !empty($sub['expires_at']) ? date('j M Y', strtotime((string)$sub['expires_at'])) : '';
    $price = number_format(min(array_map(fn($p) => (int)$p['price'], $plans)));
    $sms = [
        'welcome' => "Rally Hub: Welcome $first! Your free trial is on until $until. Live tracking, results and alerts: " . FAN_LINK,
        'thanks'  => "Rally Hub: Thank you $first for subscribing! Your $pkg package is active until $until. Enjoy the rally: " . FAN_LINK,
        'ends'    => "Rally Hub: Hi $first, your free trial ends tomorrow. Keep live tracking, results and alerts from UGX $price: " . FAN_LINK . "/?upgrade=1",
        'ended'   => "Rally Hub: Hi $first, your free trial has ended. Upgrade from UGX $price to keep live tracking, results and alerts: " . FAN_LINK . "/?upgrade=1",
    ][$kind] ?? null;
    if ($sms === null) return ['ok' => false, 'channel' => '', 'error' => "unknown message $kind"];
    $wa = [
        'welcome' => [$first, $until], 'thanks' => [$first, $pkg, $until],
        'ends' => [$first, 'UGX ' . $price], 'ended' => [$first, 'UGX ' . $price],
    ][$kind];
    $log = $pdo->prepare("INSERT INTO fan_messages (sub_id, phone, kind, channel, status, text, error) VALUES (?,?,?,?,?,?,?)");
    // SMS through Africa's Talking first; WhatsApp (approved template) only if the SMS cannot go
    $err = null;
    if (rh_sms_configured()) {
        $r = rh_sms_send($phone, $sms);
        $log->execute([$sub['id'] ?? null, $phone, $kind, 'sms', $r['ok'] ? 'sent' : 'failed', $sms, $r['ok'] ? null : $r['error']]);
        if ($r['ok']) return ['ok' => true, 'channel' => 'sms', 'error' => null];
        $err = 'SMS: ' . $r['error'];
    } else {
        $err = "SMS: not set up (at_username / at_api_key in config/secrets.php)";
        $log->execute([$sub['id'] ?? null, $phone, $kind, 'sms', 'failed', $sms, $err]);
    }
    $tpl = (string)rh_secret('wa_tpl_fan_' . $kind);
    if ($tpl !== '' && rh_wa_configured()) {
        $r = rh_wa_send_template($phone, $wa, $tpl);
        $log->execute([$sub['id'] ?? null, $phone, $kind, 'whatsapp', $r['ok'] ? 'sent' : 'failed', $tpl, $r['ok'] ? null : $r['error']]);
        if ($r['ok']) return ['ok' => true, 'channel' => 'whatsapp', 'error' => null];
        $err .= '; WhatsApp: ' . $r['error'];
    }
    return ['ok' => false, 'channel' => 'sms', 'error' => $err];
}
