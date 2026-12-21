<?php
/**
 * SMS through Africa's Talking: backup for WhatsApp stage times.
 *
 * config/secrets.php:
 *   'at_username' => 'yourusername',   // 'sandbox' for the free test environment
 *   'at_api_key'  => '...',            // Africa's Talking > Settings > API Key
 *   'at_sender'   => 'RallyHub',       // optional: approved sender ID; leave out to use the shared number
 *
 * A stage time goes by SMS when WhatsApp is not set up, refuses it straight away, or
 * Meta reports it failed later (wa_webhook.php). Each send is logged in rhl_wa_log
 * as "sms sent" / "sms failed".
 */
require_once __DIR__ . '/rh_secrets.php';

function rh_sms_configured(): bool {
    return (string)rh_secret('at_username') !== '' && (string)rh_secret('at_api_key') !== '';
}

/** Text of the stage-time SMS (kept to one SMS, 160 characters, where possible). */
function rh_sms_text(array $p): string {
    [$driver, $stage, $event, $time] = array_pad(array_values($p), 4, '');
    $t = "Rally Hub: $driver, your time on $stage at $event is $time (provisional).";
    if (strlen($t) > 160) $t = "Rally Hub: $driver, $stage time $time (provisional).";
    return $t;
}

/** Sends one SMS. $to: digits with country code (2567…). Returns ['ok'=>bool, 'id'=>?, 'cost'=>?, 'error'=>?]. */
function rh_sms_send(string $to, string $text): array {
    if (!rh_sms_configured()) return ['ok' => false, 'error' => "SMS is not set up (at_username / at_api_key in config/secrets.php)"];
    if (!preg_match('/^\d{10,15}$/', $to)) return ['ok' => false, 'error' => 'Not a valid phone number: "' . $to . '"'];
    $user = (string)rh_secret('at_username');
    $base = (string)(rh_secret('at_api_base') ?: ($user === 'sandbox' ? 'https://api.sandbox.africastalking.com' : 'https://api.africastalking.com'));
    $f = ['username' => $user, 'to' => '+' . $to, 'message' => $text];
    if ((string)rh_secret('at_sender') !== '') $f['from'] = (string)rh_secret('at_sender');
    $ch = curl_init(rtrim($base, '/') . '/version1/messaging');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['apiKey: ' . rh_secret('at_api_key'), 'Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'],
        CURLOPT_POSTFIELDS => http_build_query($f),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $cerr = curl_error($ch);
    curl_close($ch);
    if ($body === false) return ['ok' => false, 'error' => 'Network: ' . $cerr];
    $j = json_decode((string)$body, true);
    $r = $j['SMSMessageData']['Recipients'][0] ?? null;
    // 100 Processed, 101 Sent, 102 Queued
    if ($r && in_array((int)($r['statusCode'] ?? 0), [100, 101, 102], true)) return ['ok' => true, 'id' => $r['messageId'] ?? null, 'cost' => $r['cost'] ?? null];
    $why = $r['status'] ?? ($j['SMSMessageData']['Message'] ?? trim(substr((string)$body, 0, 300)));
    return ['ok' => false, 'error' => "HTTP $code: $why"];
}

/**
 * SMS backup for one stage time; logs the result. Skips it when an SMS for the same
 * car, stage and time was already sent.
 */
function rh_sms_stage_time(PDO $pdo, string $car, ?int $sectionId, string $phone, array $params, ?float $elapsed): array {
    if (!rh_sms_configured()) return ['ok' => false, 'error' => 'SMS not set up'];
    if ($elapsed !== null && $sectionId !== null) {
        $d = $pdo->prepare("SELECT 1 FROM rhl_wa_log WHERE car_number = ? AND section_id = ? AND status IN ('sms sent','sms delivered') AND ABS(elapsed_seconds - ?) < 0.005 LIMIT 1");
        $d->execute([$car, $sectionId, $elapsed]);
        if ($d->fetch()) return ['ok' => true, 'id' => null];
    }
    $r = rh_sms_send($phone, rh_sms_text($params));
    $pdo->prepare("INSERT INTO rhl_wa_log (car_number, section_id, phone, message, elapsed_seconds, status, wa_message_id, error) VALUES (?,?,?,?,?,?,?,?)")
        ->execute([$car, $sectionId, $phone, implode(' | ', $params), $elapsed, $r['ok'] ? 'sms sent' : 'sms failed', $r['id'] ?? null, $r['ok'] ? ($r['cost'] ? 'cost ' . $r['cost'] : null) : $r['error']]);
    return $r;
}
