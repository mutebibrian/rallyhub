<?php
/**
 * Fan packages for fan.rally-hub.app: plans, subscribing, and checking a device's membership.
 *
 *   GET  ?a=plans                         packages, prices and benefits (the welcome screen shows these)
 *   POST ?a=subscribe  plan, phone, name, event_id   → starts a payment; returns the subscription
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

function fp_out(array $a, int $code = 200): void { http_response_code($code); echo json_encode($a, JSON_UNESCAPED_UNICODE); exit; }

/** Packages: one place for prices and benefits. */
function fp_plans(): array {
    return [
        'rally' => ['name' => 'Per Rally', 'price' => 2000, 'period' => 'one rally', 'badge' => '',
            'benefits' => ['Live GPS tracking of every car on the map', 'Stage times and positions the moment they happen',
                           'Alerts when your favourite driver finishes a stage', 'Full results with stage-by-stage times']],
        'month' => ['name' => 'Monthly', 'price' => 5000, 'period' => '30 days', 'badge' => 'Most popular',
            'benefits' => ['Every rally, sprint and autocross for 30 days', 'Everything in Per Rally, at every event',
                           'Follow up to 5 favourite drivers', 'Start lists and spectator points before each event']],
        'year'  => ['name' => 'Yearly', 'price' => 20000, 'period' => '12 months', 'badge' => 'Best value · save 40,000/=',
            'benefits' => ['Every event for a whole season (12 months)', 'Everything in Monthly', 'Rally Hub Supporter badge',
                           'Early access to new features']],
    ];
}
function fp_free(): array { return ['Event schedule and countdown', 'Final results', 'Spectator map and directions']; }

function fp_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS fan_subscriptions (
        id INT AUTO_INCREMENT PRIMARY KEY,
        ref VARCHAR(24) NOT NULL UNIQUE,
        token CHAR(40) NOT NULL,
        phone VARCHAR(20) NOT NULL,
        network VARCHAR(10) DEFAULT NULL,
        name VARCHAR(80) DEFAULT NULL,
        plan VARCHAR(10) NOT NULL,
        event_id INT DEFAULT NULL,
        amount INT NOT NULL,
        currency CHAR(3) NOT NULL DEFAULT 'UGX',
        status VARCHAR(12) NOT NULL DEFAULT 'pending',
        provider VARCHAR(20) NOT NULL,
        provider_ref VARCHAR(80) DEFAULT NULL,
        ip VARCHAR(45) DEFAULT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        paid_at DATETIME DEFAULT NULL,
        starts_at DATETIME DEFAULT NULL,
        expires_at DATETIME DEFAULT NULL,
        KEY k_token (token), KEY k_phone (phone), KEY k_status (status)
    ) DEFAULT CHARSET=utf8mb4");
}

/** Ugandan mobile number → 2567XXXXXXXX and its network, or null. */
function fp_phone(string $in): ?array {
    $d = preg_replace('/\D+/', '', $in);
    if (preg_match('/^0(7\d{8})$/', $d, $m)) $d = '256' . $m[1];
    elseif (preg_match('/^(7\d{8})$/', $d, $m)) $d = '256' . $m[1];
    if (!preg_match('/^256(7\d)\d{7}$/', $d, $m)) return null;
    $p = (int)$m[1];
    $net = in_array($p, [76, 77, 78, 79], true) ? 'MTN' : (in_array($p, [70, 74, 75], true) ? 'Airtel' : null);
    return [$d, $net];
}

/** Active packages of a device token. */
function fp_active(PDO $pdo, string $token): array {
    if (!preg_match('/^[a-f0-9]{40}$/', $token)) return [];
    $q = $pdo->prepare("SELECT ref, plan, event_id, amount, status, provider, starts_at, expires_at FROM fan_subscriptions
                        WHERE token = ? AND status = 'paid' AND expires_at > NOW() ORDER BY expires_at DESC");
    $q->execute([$token]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

$a = $_GET['a'] ?? 'plans';
$provider = (string)(rh_secret('fan_pay_provider') ?: 'test');

if ($a === 'plans') fp_out(['plans' => fp_plans(), 'free' => fp_free(), 'currency' => 'UGX', 'test' => $provider === 'test']);

try { $pdo = rh_new_pdo(); $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); fp_schema($pdo); }
catch (Throwable $e) { error_log('[fan_pay] ' . $e->getMessage()); fp_out(['ok' => false, 'error' => 'Service unavailable, please try again.'], 503); }

if ($a === 'status') {
    $subs = fp_active($pdo, (string)($_GET['token'] ?? ''));
    fp_out(['ok' => true, 'member' => (bool)$subs, 'subscriptions' => $subs]);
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
    $pdo->prepare("INSERT INTO fan_subscriptions (ref, token, phone, network, name, plan, event_id, amount, provider, ip) VALUES (?,?,?,?,?,?,?,?,?,?)")
        ->execute([$ref, $token, $phone, $net, $name ?: null, $plan, $plan === 'rally' ? $eventId : null, $plans[$plan]['price'], $provider, $ip]);

    if ($provider !== 'test') {
        // A real provider is connected here: start its checkout / mobile-money prompt and return
        // its redirect URL or "check your phone" state; its webhook then calls fp_mark_paid().
        fp_out(['ok' => false, 'error' => 'Payments are not available yet. Please try again later.', 'ref' => $ref], 503);
    }
    fp_mark_paid($pdo, $ref, 'TEST-' . $ref);
    fp_out(['ok' => true, 'test' => true, 'ref' => $ref, 'token' => $token, 'status' => 'paid', 'subscriptions' => fp_active($pdo, $token)]);
}

if ($a === 'webhook') {
    // To be written for the chosen provider: verify its signature, then fp_mark_paid($pdo, $ref, $providerRef).
    fp_out(['ok' => false, 'error' => 'No payment provider connected'], 501);
}

fp_out(['ok' => false, 'error' => 'Unknown request'], 400);

/** Marks a subscription paid and sets its period (a new period starts when the current one of that plan ends). */
function fp_mark_paid(PDO $pdo, string $ref, string $providerRef): void {
    $q = $pdo->prepare("SELECT * FROM fan_subscriptions WHERE ref = ?"); $q->execute([$ref]);
    $s = $q->fetch(PDO::FETCH_ASSOC);
    if (!$s || $s['status'] === 'paid') return;
    $start = new DateTime('now', new DateTimeZone('Africa/Kampala'));
    if ($s['plan'] !== 'rally') {   // renewing: continue from the end of the current period
        $c = $pdo->prepare("SELECT MAX(expires_at) FROM fan_subscriptions WHERE token = ? AND plan = ? AND status = 'paid' AND expires_at > NOW()");
        $c->execute([$s['token'], $s['plan']]);
        if ($m = $c->fetchColumn()) $start = new DateTime($m, new DateTimeZone('Africa/Kampala'));
    }
    $end = clone $start;
    if ($s['plan'] === 'month') $end->modify('+30 days');
    elseif ($s['plan'] === 'year') $end->modify('+365 days');
    else {                          // one rally: until the end of the day after the event (else 3 days)
        $d = null;
        if ($s['event_id']) { $e = $pdo->prepare("SELECT event_date FROM rally_events WHERE id = ?"); $e->execute([$s['event_id']]); $d = $e->fetchColumn(); }
        $end = $d && strtotime($d) > time() - 86400 ? new DateTime(date('Y-m-d', strtotime($d)) . ' 23:59:59 +1 day', new DateTimeZone('Africa/Kampala')) : $end->modify('+3 days');
    }
    $pdo->prepare("UPDATE fan_subscriptions SET status = 'paid', provider_ref = ?, paid_at = NOW(), starts_at = ?, expires_at = ? WHERE ref = ?")
        ->execute([$providerRef, $start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s'), $ref]);
}
