<?php
// Fan subscribers: everyone who took the free trial or bought a fan package (fan.rally-hub.app),
// with name and phone number. Admins / organisers only. CSV download for SMS campaigns and sponsors.
session_start();
if (empty($_SESSION['logged_in']) || !in_array($_SESSION['role'] ?? '', ['admin', 'organiser'], true)) { header('Location: login.php'); exit; }
require_once 'config/database.php';
require_once __DIR__ . '/rh_fan_pay.php';
require_once __DIR__ . '/rh_fan_msg.php';
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
fp_schema($pdo);
fan_msg_schema($pdo);
$lastMsg = [];   // latest message per phone
foreach ($pdo->query("SELECT m.phone, m.kind, m.channel, m.status, m.created_at FROM fan_messages m JOIN (SELECT MAX(id) id FROM fan_messages GROUP BY phone) l ON l.id = m.id") as $m) $lastMsg[$m['phone']] = $m;
$msgName = ['welcome' => 'Welcome', 'thanks' => 'Thank you', 'ends' => 'Trial ends', 'ended' => 'Trial ended'];
date_default_timezone_set('Africa/Kampala');
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

$show = in_array($_GET['show'] ?? '', ['all', 'trial', 'trial_ended', 'paid', 'pending'], true) ? $_GET['show'] : 'all';
$q = trim((string)($_GET['q'] ?? ''));
$planNames = array_map(fn($p) => $p['name'], fp_plans());

// one line per phone number: their latest record
$rows = $pdo->query("SELECT s.* FROM fan_subscriptions s
    JOIN (SELECT phone, MAX(id) id FROM fan_subscriptions GROUP BY phone) l ON l.id = s.id
    ORDER BY s.id DESC")->fetchAll(PDO::FETCH_ASSOC);
$now = time();
foreach ($rows as &$r) {
    $exp = $r['expires_at'] ? strtotime($r['expires_at']) : 0;
    $isTrial = $r['provider'] === 'trial';
    if ($r['status'] !== 'paid') $r['kind'] = 'pending';
    elseif ($isTrial) $r['kind'] = $exp > $now ? 'trial' : 'trial_ended';
    else $r['kind'] = $exp > $now ? 'paid' : 'paid_ended';
    $r['days'] = $exp > $now ? (int)ceil(($exp - $now) / 86400) : 0;
}
unset($r);
$count = ['all' => count($rows)];
foreach ($rows as $r) $count[$r['kind']] = ($count[$r['kind']] ?? 0) + 1;
$revenue = (int)$pdo->query("SELECT COALESCE(SUM(amount),0) FROM fan_subscriptions WHERE status = 'paid' AND provider NOT IN ('trial','test')")->fetchColumn();

$list = array_values(array_filter($rows, function ($r) use ($show, $q) {
    if ($show === 'paid' && !in_array($r['kind'], ['paid', 'paid_ended'], true)) return false;
    if (!in_array($show, ['all', 'paid'], true) && $r['kind'] !== $show) return false;
    if ($q !== '' && stripos($r['name'] . ' ' . $r['phone'] . ' 0' . substr($r['phone'], 3), $q) === false) return false;
    return true;
}));
$label = ['trial' => 'Free trial', 'trial_ended' => 'Trial ended', 'paid' => 'Paid', 'paid_ended' => 'Paid, ended', 'pending' => 'Waiting payment'];

if (($_GET['csv'] ?? '') === '1') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="rallyhub_fans_' . $show . '_' . date('Ymd') . '.csv"');
    $f = fopen('php://output', 'w');
    fputcsv($f, ['Name', 'Phone', 'Network', 'Package', 'Type', 'Signed up', 'Ends', 'Days left', 'Amount UGX', 'Reference']);
    foreach ($list as $r) fputcsv($f, [$r['name'], '+' . $r['phone'], $r['network'], $planNames[$r['plan']] ?? $r['plan'], $label[$r['kind']],
        $r['created_at'], $r['expires_at'], $r['days'], $r['amount'], $r['ref']]);
    exit;
}
$qs = fn($a) => '?' . http_build_query(array_filter(array_merge(['show' => $show, 'q' => $q], $a), fn($v) => $v !== '' && $v !== 'all'));
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Fan subscribers — Rally Hub</title>
<link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2">
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;700;800&family=Barlow:wght@400;500;600&display=swap" rel="stylesheet">
<style>
:root{--bg:#F4F1EA;--panel:#fff;--line:rgba(0,0,0,.09);--amber:#D9831E;--green:#1E9E5A;--red:#D7263D;--blue:#2563eb;--mist:#6B7280;--text:#1F242B}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--text);font-family:Barlow,Arial,sans-serif}
.wrap{max-width:1100px;margin:0 auto;padding:16px}
a{color:var(--blue)}
.top{display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap}
h1{font-family:'Barlow Condensed',sans-serif;text-transform:uppercase;font-size:1.6rem;margin:6px 0 4px}
.sub{color:var(--mist);margin-bottom:14px;font-size:.95rem}
.tiles{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px;margin:0 0 14px}
.tile{background:var(--panel);border:1px solid var(--line);border-radius:12px;padding:12px 14px}
.tile b{display:block;font-family:'Barlow Condensed',sans-serif;font-size:1.9rem;line-height:1}
.tile span{color:var(--mist);font-size:.85rem}
.bar{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin:0 0 12px}
.tabs a{display:inline-block;padding:7px 12px;border-radius:999px;background:#fff;border:1px solid var(--line);color:var(--text);text-decoration:none;font-weight:600;font-size:.9rem;margin:0 4px 4px 0}
.tabs a.on{background:var(--text);color:#fff;border-color:var(--text)}
form.s{display:flex;gap:6px;margin-left:auto}
input[type=search]{padding:8px 10px;border:1px solid var(--line);border-radius:8px;font:inherit;min-width:200px}
.btn{display:inline-block;padding:8px 12px;border-radius:8px;border:0;background:var(--green);color:#fff;font-weight:700;text-decoration:none;font:inherit;cursor:pointer}
.btn.dark{background:var(--text)}
.card{background:var(--panel);border:1px solid var(--line);border-radius:12px;overflow:auto}
table{width:100%;border-collapse:collapse;font-size:.95rem}
th,td{padding:9px 10px;border-bottom:1px solid var(--line);text-align:left;white-space:nowrap}
th{font-size:.78rem;text-transform:uppercase;letter-spacing:.04em;color:var(--mist);background:#faf8f4;position:sticky;top:0}
td.name{white-space:normal;font-weight:600}
.pill{display:inline-block;padding:2px 8px;border-radius:999px;font-size:.8rem;font-weight:700}
.k-trial{background:#dbeafe;color:#1e40af}.k-trial_ended{background:#fee2e2;color:#991b1b}.k-paid{background:#dcfce7;color:#166534}.k-paid_ended{background:#f3f4f6;color:#4b5563}.k-pending{background:#fef3c7;color:#92400e}
.soon{color:var(--red);font-weight:700}
.empty{padding:30px;text-align:center;color:var(--mist)}
@media(max-width:640px){form.s{margin-left:0;width:100%}input[type=search]{flex:1;min-width:0}.hide-m{display:none}}
</style>
</head>
<body>
<div class="wrap">
  <div class="top"><a href="control_centre.php">&larr; Control centre</a><a class="btn dark" href="<?= h($qs(['csv' => '1'])) ?>">Download CSV</a></div>
  <h1>Fan subscribers</h1>
  <div class="sub">Fans who took the <?= (int)FP_TRIAL_DAYS ?>-day free trial or bought a package on fan.rally-hub.app. One line per phone number (their latest package).</div>

  <div class="tiles">
    <div class="tile"><b><?= (int)$count['all'] ?></b><span>Fans signed up</span></div>
    <div class="tile"><b><?= (int)($count['trial'] ?? 0) ?></b><span>On free trial now</span></div>
    <div class="tile"><b><?= (int)($count['trial_ended'] ?? 0) ?></b><span>Trial ended, not upgraded</span></div>
    <div class="tile"><b><?= (int)($count['paid'] ?? 0) ?></b><span>Paid, active</span></div>
    <div class="tile"><b><?= number_format($revenue) ?></b><span>UGX received</span></div>
  </div>

  <div class="bar">
    <div class="tabs">
      <?php foreach (['all' => 'All', 'trial' => 'Free trial', 'trial_ended' => 'Trial ended', 'paid' => 'Paid', 'pending' => 'Waiting payment'] as $k => $t): ?>
        <a class="<?= $show === $k ? 'on' : '' ?>" href="<?= h($qs(['show' => $k])) ?>"><?= h($t) ?> (<?= (int)($k === 'paid' ? ($count['paid'] ?? 0) + ($count['paid_ended'] ?? 0) : ($count[$k] ?? 0)) ?>)</a>
      <?php endforeach; ?>
    </div>
    <form class="s" method="get"><input type="hidden" name="show" value="<?= h($show) ?>"><input type="search" name="q" value="<?= h($q) ?>" placeholder="Search name or number"><button class="btn dark">Search</button></form>
  </div>

  <div class="card">
  <?php if (!$list): ?>
    <div class="empty"><?= $rows ? 'Nobody matches.' : 'No fans have signed up yet.' ?></div>
  <?php else: ?>
    <table>
      <thead><tr><th>#</th><th>Name</th><th>Phone</th><th class="hide-m">Network</th><th>Package</th><th>Status</th><th class="hide-m">Signed up</th><th>Ends</th><th class="hide-m">Paid UGX</th><th class="hide-m">Last message</th></tr></thead>
      <tbody>
      <?php foreach ($list as $i => $r): $local = '0' . substr($r['phone'], 3); ?>
        <tr>
          <td><?= $i + 1 ?></td>
          <td class="name"><?= h($r['name'] ?: '—') ?></td>
          <td><a href="tel:+<?= h($r['phone']) ?>"><?= h(substr($local, 0, 4) . ' ' . substr($local, 4)) ?></a></td>
          <td class="hide-m"><?= h($r['network'] ?: '—') ?></td>
          <td><?= h($planNames[$r['plan']] ?? $r['plan']) ?></td>
          <td><span class="pill k-<?= h($r['kind']) ?>"><?= h($label[$r['kind']]) ?></span><?= $r['provider'] === 'test' ? ' <small>(test)</small>' : '' ?></td>
          <td class="hide-m"><?= h(date('j M Y, H:i', strtotime($r['created_at']))) ?></td>
          <td><?php if ($r['expires_at']): ?><span class="<?= $r['days'] > 0 && $r['days'] <= 2 ? 'soon' : '' ?>"><?= h(date('j M Y', strtotime($r['expires_at']))) ?></span><?= $r['days'] > 0 ? ' <small>(' . $r['days'] . ' day' . ($r['days'] === 1 ? '' : 's') . ')</small>' : '' ?><?php else: ?>—<?php endif; ?></td>
          <td class="hide-m"><?= $r['amount'] ? number_format((int)$r['amount']) : '—' ?></td>
          <td class="hide-m"><?php if ($m = $lastMsg[$r['phone']] ?? null): ?><?= h($msgName[$m['kind']] ?? $m['kind']) ?> <small>by <?= h($m['channel'] === 'whatsapp' ? 'WhatsApp' : 'SMS') ?><?= $m['status'] === 'sent' ? '' : ', <b style="color:var(--red)">failed</b>' ?>, <?= h(date('j M H:i', strtotime($m['created_at']))) ?></small><?php else: ?>—<?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
  </div>
</div>
</body>
</html>
