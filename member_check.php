<?php
/**
 * Supporter card check for Rally Hub partners: the QR code on a fan's card in the app opens this page.
 *   https://tracking.rally-hub.app/member_check.php?ref=RH1A2B3C4D5E
 * Shows only whether the package is valid, the package name, until when, and the fan's first name.
 */
require_once __DIR__ . '/rh_db.php';
require_once __DIR__ . '/rh_fan_pay.php';
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
$ref = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($_GET['ref'] ?? '')));
$row = null;
if ($ref !== '') {
    try {
        $pdo = rh_new_pdo([PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]); fp_schema($pdo);
        // the card carries the ref of one package; the fan may have a newer one since, so check by the same phone
        $q = $pdo->prepare("SELECT s2.plan, s2.expires_at, s2.provider, s1.name FROM fan_subscriptions s1
            JOIN fan_subscriptions s2 ON s2.token = s1.token AND s2.status = 'paid' AND s2.expires_at > NOW()
            WHERE s1.ref = ? ORDER BY s2.expires_at DESC LIMIT 1");
        $q->execute([$ref]); $row = $q->fetch() ?: null;
        if (!$row) { $q = $pdo->prepare("SELECT name FROM fan_subscriptions WHERE ref = ?"); $q->execute([$ref]); $known = (bool)$q->fetch(); }
    } catch (Throwable $e) { $row = null; }
}
$plans = fp_plans();
$ok = (bool)$row;
$first = $row ? htmlspecialchars(explode(' ', trim((string)$row['name']))[0] ?: 'Fan') : '';
$plan = $row ? htmlspecialchars(($row['provider'] === 'trial' ? 'Free trial · ' : '') . ($plans[$row['plan']]['name'] ?? $row['plan'])) : '';
$until = $row ? date('j M Y, H:i', strtotime($row['expires_at'])) : '';
?><!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Rally Hub supporter card</title>
<style>body{margin:0;font-family:-apple-system,Roboto,Arial,sans-serif;background:#F4F5F8;color:#0F172A;display:flex;min-height:100vh;align-items:center;justify-content:center}
.c{background:#fff;border-radius:20px;padding:28px 24px;max-width:360px;width:88%;text-align:center;box-shadow:0 12px 30px rgba(15,23,42,.12);border-top:6px solid <?= $ok ? '#16A34A' : '#E10600' ?>}
.i{font-size:54px;line-height:1}.t{font-size:24px;font-weight:900;margin:10px 0 4px}.s{color:#64748B;font-size:15px}.p{font-size:18px;font-weight:800;margin-top:14px}
.r{margin-top:16px;font:600 12px monospace;color:#94A3B8}</style></head><body><div class="c">
<?php if ($ok): ?>
<div class="i">✅</div><div class="t">Valid member</div><div class="s"><?= $first ?></div>
<div class="p"><?= $plan ?></div><div class="s">until <?= $until ?></div>
<?php else: ?>
<div class="i">❌</div><div class="t">Not valid</div><div class="s"><?= !empty($known) ? 'This package has ended.' : 'No Rally Hub package with this card.' ?></div>
<?php endif; ?>
<div class="r">Rally Hub · <?= htmlspecialchars($ref) ?> · checked <?= date('j M H:i') ?></div></div></body></html>
