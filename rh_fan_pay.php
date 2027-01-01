<?php
/**
 * Fan packages: prices, benefits, the subscriptions table and marking a payment as paid.
 * Used by api/fan_pay.php (the fan site) and tools/fan_pay_confirm.php (confirming KCB Pay payments).
 */
/** Packages: one place for prices and benefits. */
function fp_plans(): array {
    return [
        'rally' => ['name' => 'Per Rally', 'price' => 2000, 'period' => 'one rally', 'badge' => '',
            'benefits' => ['Live GPS tracking of every car on the map',
                           'Best viewing points on every stage, with directions',
                           'Stage times and positions the moment they happen',
                           'Alerts when your favourite driver finishes a stage',
                           'Full results with stage-by-stage times']],
        'month' => ['name' => 'Monthly', 'price' => 5000, 'period' => '30 days', 'badge' => 'Most popular',
            'benefits' => ['Every rally, sprint and autocross for 30 days',
                           'Everything in Per Rally, at every event',
                           'Follow up to 5 favourite drivers',
                           'Start lists and viewing points before each event',
                           'Discounts from Rally Hub partners: fuel, food and merchandise']],
        'year'  => ['name' => 'Yearly', 'price' => 20000, 'period' => '12 months', 'badge' => 'Best value · save 40,000/=',
            'benefits' => ['Every event for a whole season (12 months)',
                           'Everything in Monthly',
                           'Monthly prize draw: Rally Hub merchandise and VIP passes',
                           'Meet the drivers at the service park (selected events)',
                           'Rally Hub Supporter badge and early access to new features']],
    ];
}
/** Ways to pay. KCB Pay: KCB Bank Uganda merchant collections (USSD, KCB app, mobile money, card). */
function fp_methods(): array {
    return [
        'kcb'    => ['name' => 'KCB Pay',      'color' => '#0b7a3e', 'ink' => '#fff'],
    ];
}
/**
 * Partner offers shown on the supporter card in the app. Partners scan the card's QR code
 * (member_check.php) to see that the package is valid. Add one line per partner, e.g.
 *   ['name' => 'Shell Kampala Road', 'offer' => '5% off fuel', 'where' => 'Show your card at the till'],
 */
function fp_partners(): array {
    return [];
}
/** Free trial: every package free for this many days from sign-up (name + phone, no payment). */
const FP_TRIAL_DAYS = 10;

function fp_free(): array { return ['Event schedule and countdown', 'Final results', 'Venue map and directions']; }

function fp_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS fan_subscriptions (
        id INT AUTO_INCREMENT PRIMARY KEY,
        ref VARCHAR(24) NOT NULL UNIQUE,
        token CHAR(40) NOT NULL,
        phone VARCHAR(20) NOT NULL,
        network VARCHAR(10) DEFAULT NULL,
        method VARCHAR(10) DEFAULT NULL,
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
    $has = $pdo->query("SHOW COLUMNS FROM fan_subscriptions LIKE 'method'")->fetch();
    if (!$has) $pdo->exec("ALTER TABLE fan_subscriptions ADD COLUMN method VARCHAR(10) DEFAULT NULL AFTER network");
    // free-trial reminders already sent by SMS: '' / 'soon' (ends within a day) / 'ended'
    if (!$pdo->query("SHOW COLUMNS FROM fan_subscriptions LIKE 'notice'")->fetch())
        $pdo->exec("ALTER TABLE fan_subscriptions ADD COLUMN notice VARCHAR(8) NOT NULL DEFAULT '' AFTER expires_at");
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
    if ($s['provider'] !== 'test') {   // thank the fan (WhatsApp or SMS); never let a message problem undo the payment
        try {
            require_once __DIR__ . '/rh_fan_msg.php';
            $q->execute([$ref]);
            fan_notify($pdo, $q->fetch(PDO::FETCH_ASSOC), 'thanks');
        } catch (Throwable $e) { error_log('[fan thanks] ' . $e->getMessage()); }
    }
}
