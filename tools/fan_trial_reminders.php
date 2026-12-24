<?php
/**
 * Free-trial reminders by SMS (Africa's Talking, as for stage times):
 *   - "ends tomorrow"  once, when a trial has less than 24 hours left
 *   - "has ended"      once, in the 3 days after a trial ends
 * Fans who have bought a package in the meantime get nothing. Each SMS costs about UGX 27.
 *
 *   php tools/fan_trial_reminders.php            preview: who would get which message, sends nothing
 *   php tools/fan_trial_reminders.php --apply    sends
 * Every hour, automatically (crontab -e):
 *   17 * * * * cd /var/www/html && php tools/fan_trial_reminders.php --apply >> /var/log/rallyhub_trial_sms.log 2>&1
 * Messages are sent between 08:00 and 20:00 only (EAT); outside those hours the run waits.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../rh_db.php';
require_once __DIR__ . '/../rh_secrets.php';
require_once __DIR__ . '/../rh_fan_pay.php';
require_once __DIR__ . '/../rh_sms.php';
date_default_timezone_set('Africa/Kampala');
$APPLY = in_array('--apply', $argv, true);
$pdo = rh_new_pdo(); $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
fp_schema($pdo);

$hour = (int)date('G');
if ($APPLY && ($hour < 8 || $hour >= 20)) { echo date('Y-m-d H:i') . " outside 08:00-20:00, nothing sent\n"; exit; }

$LINK = 'https://fan.rally-hub.app/?upgrade=1';
$price = number_format((int)(fp_plans()['rally']['price'] ?? 2000));
$paid = "AND NOT EXISTS (SELECT 1 FROM fan_subscriptions p WHERE p.phone = t.phone AND p.provider <> 'trial' AND p.status = 'paid' AND p.expires_at > NOW())";
$rows = $pdo->query("SELECT t.id, t.name, t.phone, t.expires_at, t.notice,
        CASE WHEN t.expires_at > NOW() THEN 'soon' ELSE 'ended' END AS kind
    FROM fan_subscriptions t
    WHERE t.provider = 'trial' $paid AND (
          (t.expires_at > NOW() AND t.expires_at <= NOW() + INTERVAL 1 DAY AND t.notice = '')
       OR (t.expires_at <= NOW() AND t.expires_at > NOW() - INTERVAL 3 DAY AND t.notice <> 'ended'))
    ORDER BY t.expires_at")->fetchAll();

echo ($APPLY ? "=== SENDING ===" : "=== PREVIEW: nothing is sent. Add --apply ===") . "  " . date('Y-m-d H:i') . "\n";
if (!$rows) { echo "No reminders due.\n"; exit; }
if ($APPLY && !rh_sms_configured()) { echo "SMS is not set up (at_username / at_api_key), nothing sent.\n"; exit(1); }
$mark = $pdo->prepare("UPDATE fan_subscriptions SET notice = ? WHERE id = ?");
$sent = 0;
foreach ($rows as $r) {
    $first = trim(explode(' ', trim((string)$r['name']))[0] ?? '') ?: 'fan';
    $text = $r['kind'] === 'soon'
        ? "Rally Hub: Hi $first, your free trial ends tomorrow. Keep live tracking, results and alerts from UGX $price: $LINK"
        : "Rally Hub: Hi $first, your free trial has ended. Upgrade from UGX $price to keep live tracking, results and alerts: $LINK";
    printf("  %-5s %-13s %-20s ends %s\n", $r['kind'], $r['phone'], mb_substr((string)$r['name'], 0, 20), $r['expires_at']);
    if (!$APPLY) continue;
    $res = rh_sms_send((string)$r['phone'], $text);
    if ($res['ok']) { $mark->execute([$r['kind'], $r['id']]); $sent++; }
    else echo "    not sent: {$res['error']}\n";
}
echo $APPLY ? "$sent SMS sent.\n" : count($rows) . " reminder(s) due. Run with --apply to send.\n";
