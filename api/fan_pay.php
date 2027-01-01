<?php
/**
 * Fan packages for fan.rally-hub.app: plans, subscribing, and checking a device's membership.
 *
 *   GET  ?a=plans                         packages, prices and benefits (the welcome screen shows these)
 *   POST ?a=subscribe  plan, method, phone, name, event_id → starts a payment; returns the subscription
 *                      (KCB Pay: returns the reference and how to pay; confirmed later by the cashier)
 *   POST ?a=trial      plan, name, phone, event_id → free trial for FP_TRIAL_DAYS days (no payment)
 *   GET  ?a=status&token=…                this device's active packages
 *   POST ?a=webhook                       reserved for the payment provider's notifications
 *
 * Payment provider: config/secrets.php 'fan_pay_provider'. Until one is connected it is 'test':
 * a subscription is marked paid straight away, no money moves, and the record says provider 'test'.
 * The provider's keys go in config/secrets.php on the server, never in this file.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
if (preg_match('~^https://(fan|www|results)\.rally-hub\.app$|^https://rally-hub\.app$|^http://(localhost|127\.0\.0\.1)(:\d+)?$~', $origin)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }

require_once __DIR__ . '/../rh_db.php';
require_once __DIR__ . '/../rh_secrets.php';
require_once __DIR__ . '/../rh_fan_pay.php';

function fp_out(array $a, int $code = 200): void { http_response_code($code); echo json_encode($a, JSON_UNESCAPED_UNICODE); exit; }

$a = $_GET['a'] ?? 'plans';
$provider = (string)(rh_secret('fan_pay_provider') ?: 'test');

if ($a === 'plans') fp_out(['plans' => fp_plans(), 'methods' => fp_methods(), 'free' => fp_free(), 'currency' => 'UGX', 'test' => $provider === 'test', 'trial_days' => FP_TRIAL_DAYS, 'partners' => fp_partners()]);

try { $pdo = rh_new_pdo(); $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); fp_schema($pdo); }
catch (Throwable $e) { error_log('[fan_pay] ' . $e->getMessage()); fp_out(['ok' => false, 'error' => 'Service unavailable, please try again.'], 503); }

if ($a === 'status') {
    $token = (string)($_GET['token'] ?? '');
    $subs = fp_active($pdo, $token);
    $out = ['ok' => true, 'member' => (bool)$subs, 'subscriptions' => $subs];
    if (!empty($_GET['ref']) && preg_match('/^[a-f0-9]{40}$/', $token)) {   // one payment of this device
        $q = $pdo->prepare("SELECT status FROM fan_subscriptions WHERE ref = ? AND token = ?");
        $q->execute([(string)$_GET['ref'], $token]);
        $out['payment'] = $q->fetchColumn() ?: null;
    }
    fp_out($out);
}

if ($a === 'subscribe') {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fp_out(['ok' => false, 'error' => 'POST only'], 405);
    $in = json_decode((string)file_get_contents('php://input'), true) ?: $_POST;
    $plans = fp_plans();
    $plan = (string)($in['plan'] ?? '');
    if (!isset($plans[$plan])) fp_out(['ok' => false, 'error' => 'Choose a package.'], 400);
    $ph = fp_phone((string)($in['phone'] ?? ''));
    if (!$ph) fp_out(['ok' => false, 'error' => 'Enter a Ugandan mobile number, e.g. 0772 123456.'], 400);
    [$phone, $net] = $ph;
    $method = 'kcb';                       // KCB Pay is the only payment method
    $name = trim(mb_substr(preg_replace('/[\x00-\x1F<>]/u', '', (string)($in['name'] ?? '')), 0, 80));
    $eventId = (int)($in['event_id'] ?? 0) ?: null;
    $token = (string)($in['token'] ?? '');
    if (!preg_match('/^[a-f0-9]{40}$/', $token)) $token = bin2hex(random_bytes(20));
    $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);

    // at most 6 attempts per number or address in 10 minutes
    $q = $pdo->prepare("SELECT COUNT(*) FROM fan_subscriptions WHERE (phone = ? OR ip = ?) AND created_at > NOW() - INTERVAL 10 MINUTE");
    $q->execute([$phone, $ip]);
    if ((int)$q->fetchColumn() >= 6) fp_out(['ok' => false, 'error' => 'Too many attempts. Please wait a few minutes.'], 429);

    $ref = 'RH' . strtoupper(bin2hex(random_bytes(5)));
    $pdo->prepare("INSERT INTO fan_subscriptions (ref, token, phone, network, method, name, plan, event_id, amount, provider, ip) VALUES (?,?,?,?,?,?,?,?,?,?,?)")
        ->execute([$ref, $token, $phone, $net, $method, $name ?: null, $plan, $plan === 'rally' ? $eventId : null, $plans[$plan]['price'], $provider, $ip]);

    if ($provider !== 'test' && $method === 'kcb') {
        // KCB Pay: the fan pays to Rally Hub's KCB merchant code with the reference; the cashier
        // confirms it from the KCB statement with tools/fan_pay_confirm.php (or a KCB callback later).
        $code = trim((string)rh_secret('kcb_merchant_code'));
        if ($code === '') fp_out(['ok' => false, 'error' => 'Payments open soon. Please try again later.'], 503);
        fp_out(['ok' => true, 'pending' => true, 'ref' => $ref, 'token' => $token, 'status' => 'pending',
                'kcb' => ['ussd' => (string)(rh_secret('kcb_ussd') ?: '*244*9#'), 'merchant_code' => $code,
                          'amount' => $plans[$plan]['price'], 'reference' => $ref]]);
    }
    if ($provider !== 'test') {
        // A real provider is connected here: start its checkout / mobile-money prompt and return
        // its redirect URL or "check your phone" state; its webhook then calls fp_mark_paid().
        fp_out(['ok' => false, 'error' => 'Payments are not available yet. Please try again later.', 'ref' => $ref], 503);
    }
    fp_mark_paid($pdo, $ref, 'TEST-' . $ref);
    fp_out(['ok' => true, 'test' => true, 'ref' => $ref, 'token' => $token, 'status' => 'paid', 'subscriptions' => fp_active($pdo, $token)]);
}

if ($a === 'trial') {
    // Free trial: name + phone, no payment; the package is on until FP_TRIAL_UNTIL
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fp_out(['ok' => false, 'error' => 'POST only'], 405);
    $in = json_decode((string)file_get_contents('php://input'), true) ?: $_POST;
    $plans = fp_plans();
    $plan = (string)($in['plan'] ?? '');
    if (!isset($plans[$plan])) fp_out(['ok' => false, 'error' => 'Choose a package.'], 400);
    $name = trim(mb_substr(preg_replace('/[\x00-\x1F<>]/u', '', (string)($in['name'] ?? '')), 0, 80));
    if (mb_strlen($name) < 2) fp_out(['ok' => false, 'error' => 'Enter your name.'], 400);
    $ph = fp_phone((string)($in['phone'] ?? ''));
    if (!$ph) fp_out(['ok' => false, 'error' => 'Enter a Ugandan mobile number, e.g. 0772 123456.'], 400);
    [$phone, $net] = $ph;
    $token = (string)($in['token'] ?? '');
    if (!preg_match('/^[a-f0-9]{40}$/', $token)) $token = bin2hex(random_bytes(20));
    $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $eventId = (int)($in['event_id'] ?? 0) ?: null;

    // one trial per phone number: the same number on another phone gets the same trial there too;
    // once it has ended, the number cannot start another one
    $q = $pdo->prepare("SELECT ref, expires_at > NOW() AS active FROM fan_subscriptions WHERE phone = ? AND provider = 'trial' ORDER BY id DESC LIMIT 1");
    $q->execute([$phone]);
    $old = $q->fetch(PDO::FETCH_ASSOC);
    if ($old && !$old['active']) fp_out(['ok' => false, 'used' => true, 'error' => 'This number has already used its free trial. Choose a package to keep everything.'], 409);
    if ($old) {
        $ref = $old['ref'];
        $pdo->prepare("UPDATE fan_subscriptions SET token = ?, name = ?, plan = ? WHERE ref = ?")->execute([$token, $name, $plan, $ref]);
    } else {
        $q = $pdo->prepare("SELECT COUNT(*) FROM fan_subscriptions WHERE ip = ? AND created_at > NOW() - INTERVAL 10 MINUTE");
        $q->execute([$ip]);
        if ((int)$q->fetchColumn() >= 20) fp_out(['ok' => false, 'error' => 'Too many attempts. Please wait a few minutes.'], 429);
        $ref = 'RT' . strtoupper(bin2hex(random_bytes(5)));
        $pdo->prepare("INSERT INTO fan_subscriptions (ref, token, phone, network, method, name, plan, event_id, amount, status, provider, ip, paid_at, starts_at, expires_at)
                       VALUES (?,?,?,?,'trial',?,?,?,0,'paid','trial',?,NOW(),NOW(),NOW() + INTERVAL " . (int)FP_TRIAL_DAYS . " DAY)")
            ->execute([$ref, $token, $phone, $net, $name, $plan, $eventId, $ip]);
        // new trial: answer the fan now, then send the welcome message (WhatsApp or SMS)
        require_once __DIR__ . '/../rh_fan_msg.php';
        $id = (int)$pdo->lastInsertId();
        rh_reply_then(['ok' => true, 'trial' => true, 'ref' => $ref, 'token' => $token, 'subscriptions' => fp_active($pdo, $token)], function () use ($pdo, $id) {
            $q = $pdo->prepare("SELECT * FROM fan_subscriptions WHERE id = ?"); $q->execute([$id]);
            if ($sub = $q->fetch(PDO::FETCH_ASSOC)) fan_notify($pdo, $sub, 'welcome');
        });
    }
    fp_out(['ok' => true, 'trial' => true, 'ref' => $ref, 'token' => $token, 'subscriptions' => fp_active($pdo, $token)]);
}

if ($a === 'webhook') {
    // To be written for the chosen provider: verify its signature, then fp_mark_paid($pdo, $ref, $providerRef).
    fp_out(['ok' => false, 'error' => 'No payment provider connected'], 501);
}

fp_out(['ok' => false, 'error' => 'Unknown request'], 400);

