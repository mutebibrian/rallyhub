<?php
/**
 * Fan packages: list payments and confirm KCB Pay payments from the KCB statement.
 *
 *   php tools/fan_pay_confirm.php                        waiting payments (newest first)
 *   php tools/fan_pay_confirm.php --all                  every payment of the last 30 days
 *   php tools/fan_pay_confirm.php --trials [--csv]       fans who took the free trial (name, phone)
 *   php tools/fan_pay_confirm.php --ref=RH1A2B3C4D5E --kcb-ref=FT26... [--apply]
 *        marks that payment paid (the fan's package starts); without --apply it only shows it.
 * Check the amount and the reference on the KCB statement before confirming.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require_once __DIR__ . '/../rh_db.php';
require_once __DIR__ . '/../rh_fan_pay.php';
$o = getopt('', ['ref:', 'kcb-ref:', 'apply', 'all', 'trials', 'csv']);
$pdo = rh_new_pdo(); $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
fp_schema($pdo);

if (isset($o['trials'])) {
    $rows = $pdo->query("SELECT created_at, name, phone, network, plan FROM fan_subscriptions WHERE provider = 'trial' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    if (isset($o['csv'])) { $f = fopen('php://output', 'w'); fputcsv($f, ['time', 'name', 'phone', 'network', 'package']); foreach ($rows as $r) fputcsv($f, array_values($r)); exit; }
    printf("%-19s  %-26s %-13s %-7s %s\n", 'TIME', 'NAME', 'PHONE', 'NETWORK', 'PACKAGE');
    foreach ($rows as $r) printf("%-19s  %-26s %-13s %-7s %s\n", $r['created_at'], mb_substr((string)$r['name'], 0, 26), $r['phone'], $r['network'] ?? '-', $r['plan']);
    exit(count($rows) . " fan(s) took the free trial.\n");
}
if (empty($o['ref'])) {
    $w = isset($o['all']) ? "created_at > NOW() - INTERVAL 30 DAY AND provider <> 'trial'" : "status = 'pending'";
    $rows = $pdo->query("SELECT ref, created_at, phone, name, method, plan, amount, status, provider, expires_at FROM fan_subscriptions WHERE $w ORDER BY id DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) exit(isset($o['all']) ? "No payments in the last 30 days.\n" : "No payments waiting.\n");
    printf("%-14s %-19s %-13s %-18s %-7s %-6s %8s  %-8s %s\n", 'REF', 'TIME', 'PHONE', 'NAME', 'METHOD', 'PLAN', 'UGX', 'STATUS', 'UNTIL');
    foreach ($rows as $r) printf("%-14s %-19s %-13s %-18s %-7s %-6s %8s  %-8s %s%s\n", $r['ref'], $r['created_at'], $r['phone'],
        mb_substr((string)$r['name'], 0, 18), $r['method'], $r['plan'], number_format($r['amount']), $r['status'], $r['expires_at'] ?? '-', $r['provider'] === 'test' ? '  (test)' : '');
    exit;
}
$q = $pdo->prepare("SELECT * FROM fan_subscriptions WHERE ref = ?"); $q->execute([strtoupper($o['ref'])]);
$s = $q->fetch(PDO::FETCH_ASSOC);
if (!$s) exit("No payment with reference {$o['ref']}\n");
printf("%s  %s  %s  %s  UGX %s  %s  status: %s\n", $s['ref'], $s['phone'], $s['name'], $s['plan'], number_format($s['amount']), $s['method'], $s['status']);
if ($s['status'] === 'paid') exit("Already paid; package until {$s['expires_at']}\n");
if (empty($o['kcb-ref'])) exit("Add --kcb-ref=<the transaction reference on the KCB statement>\n");
if (!isset($o['apply'])) exit("Preview only. Add --apply to confirm this payment.\n");
fp_mark_paid($pdo, $s['ref'], 'KCB-' . substr(preg_replace('/[^A-Za-z0-9-]/', '', $o['kcb-ref']), 0, 60));
$q->execute([$s['ref']]); $s = $q->fetch(PDO::FETCH_ASSOC);
echo "Confirmed: package active until {$s['expires_at']}\n";
