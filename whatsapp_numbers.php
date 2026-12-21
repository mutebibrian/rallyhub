<?php
// Crews' WhatsApp numbers + what was sent. Stage times go out automatically when the
// flying-finish marshal records a time (see rh_whatsapp.php for the Meta set-up).
session_start();
if (empty($_SESSION['logged_in']) || !in_array($_SESSION['role'] ?? '', ['admin', 'organiser', 'coc'], true)) { header('Location: login.php'); exit; }
require_once 'config/database.php';
require_once __DIR__ . '/rh_whatsapp.php';
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
rh_wa_schema($pdo);
if (empty($_SESSION['wa_csrf'])) $_SESSION['wa_csrf'] = bin2hex(random_bytes(16));
$csrf = $_SESSION['wa_csrf'];
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

$msg = ''; $err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) { $err = 'Form expired — reload the page and try again.'; }
    elseif (isset($_POST['save'])) {
        $bad = []; $n = 0;
        $u = $pdo->prepare("UPDATE cars SET whatsapp = ? WHERE id = ?");
        foreach ((array)($_POST['wa'] ?? []) as $id => $raw) {
            $raw = trim((string)$raw);
            $norm = $raw === '' ? '' : rh_wa_normalize($raw);
            if ($raw !== '' && $norm === '') { $bad[] = $raw; continue; }
            $u->execute([$norm === '' ? null : '+' . $norm, (int)$id]); $n++;
        }
        $msg = "Saved $n number(s)." . ($bad ? ' Not saved (not a phone number): ' . implode(', ', $bad) : '');
    } elseif (isset($_POST['test_sms'])) {
        $c = $pdo->prepare("SELECT car_number, driver_name, whatsapp FROM cars WHERE id = ?");
        $c->execute([(int)$_POST['test_sms']]);
        $cr = $c->fetch(PDO::FETCH_ASSOC);
        $to = rh_wa_normalize((string)($cr['whatsapp'] ?? ''));
        if (!$cr || $to === '') $err = 'No number saved for that car.';
        else {
            $r = rh_sms_stage_time($pdo, (string)$cr['car_number'], null, $to, [$cr['driver_name'] ?: 'Car ' . $cr['car_number'], 'TEST stage', 'Rally Hub test', '0:00.00'], null);
            if ($r['ok']) $msg = 'Test SMS sent to car ' . $cr['car_number'] . ' (+' . $to . ').'; else $err = 'Test SMS to car ' . $cr['car_number'] . ' failed: ' . $r['error'];
        }
    } elseif (isset($_POST['test'])) {
        $c = $pdo->prepare("SELECT car_number, driver_name, whatsapp FROM cars WHERE id = ?");
        $c->execute([(int)$_POST['test']]);
        $cr = $c->fetch(PDO::FETCH_ASSOC);
        $to = rh_wa_normalize((string)($cr['whatsapp'] ?? ''));
        if (!$cr || $to === '') $err = 'No WhatsApp number saved for that car.';
        else {
            $r = rh_wa_send_template($to, [$cr['driver_name'] ?: 'Car ' . $cr['car_number'], 'TEST stage', 'Rally Hub test message', '0:00.00']);
            $pdo->prepare("INSERT INTO rhl_wa_log (car_number, section_id, phone, message, elapsed_seconds, status, wa_message_id, error) VALUES (?,NULL,?,?,NULL,?,?,?)")
                ->execute([$cr['car_number'], $to, 'TEST', $r['ok'] ? 'test sent' : 'test failed', $r['id'] ?? null, $r['error'] ?? null]);
            if ($r['ok']) $msg = 'WhatsApp test sent to car ' . $cr['car_number'] . ' (+' . $to . ').'; else $err = 'WhatsApp test to car ' . $cr['car_number'] . ' failed: ' . $r['error'];
            // results also go by SMS (sms_mode = always): the test does too, so both can be checked with one press
            if (rh_sms_configured() && (string)rh_secret('sms_mode') === 'always') {
                $s = rh_sms_stage_time($pdo, (string)$cr['car_number'], null, $to, [$cr['driver_name'] ?: 'Car ' . $cr['car_number'], 'TEST stage', 'Rally Hub test', '0:00.00'], null);
                if ($s['ok']) $msg = trim(($msg ?? '') . ' SMS test sent too.'); else $err = trim(($err ?? '') . ' SMS test failed: ' . $s['error']);
            }
        }
    }
}
$cars = $pdo->query("SELECT id, car_number, driver_name, co_driver_name, class_category, whatsapp, wa_optout FROM cars WHERE status = 'active' ORDER BY CAST(car_number AS UNSIGNED), car_number")->fetchAll(PDO::FETCH_ASSOC);
$last = [];
foreach ($pdo->query("SELECT car_number, status, created_at FROM rhl_wa_log ORDER BY id") as $r) $last[$r['car_number']] = $r;
$log = $pdo->query("SELECT l.*, s.section_code FROM rhl_wa_log l LEFT JOIN rhl_sections s ON s.id = l.section_id ORDER BY l.id DESC LIMIT 60")->fetchAll(PDO::FETCH_ASSOC);
$withNo = count(array_filter($cars, fn($c) => trim((string)$c['whatsapp']) !== ''));
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>WhatsApp numbers — Rally Hub</title>
<link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2">
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;700;800&family=Barlow:wght@400;500;600&display=swap" rel="stylesheet">
<style>
:root{--bg:#F4F1EA;--panel:#fff;--panel-2:#F7F3EC;--line:rgba(0,0,0,.09);--amber:#D9831E;--green:#1E9E5A;--red:#D7263D;--mist:#6B7280;--text:#1F242B}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--text);font-family:Barlow,Arial,sans-serif}
.wrap{max-width:1000px;margin:0 auto;padding:16px}
h1{font-family:'Barlow Condensed',sans-serif;text-transform:uppercase;font-size:1.6rem;margin:6px 0 4px}
.sub{color:var(--mist);margin-bottom:14px;font-size:.95rem}
.card{background:var(--panel);border:1px solid var(--line);border-radius:10px;margin-bottom:16px;overflow:hidden}
.card h2{margin:0;padding:10px 14px;background:var(--panel-2);font-family:'Barlow Condensed',sans-serif;text-transform:uppercase;font-size:1rem;border-bottom:1px solid var(--line)}
.box{padding:12px 14px}
table{width:100%;border-collapse:collapse;font-size:.92rem}th,td{padding:8px 10px;border-bottom:1px solid var(--line);text-align:left;vertical-align:middle}
th{font-family:'Barlow Condensed',sans-serif;text-transform:uppercase;font-size:.75rem;color:var(--mist);background:var(--panel-2)}
.car{font-weight:800;color:var(--amber);font-family:monospace;font-size:1.05rem}
input[type=tel]{width:100%;max-width:200px;padding:7px 9px;border:1px solid #ccc;border-radius:6px;font-size:1rem}
button{background:var(--amber);color:#fff;border:0;border-radius:6px;padding:8px 16px;font-weight:700;cursor:pointer;font-family:'Barlow Condensed',sans-serif;text-transform:uppercase;letter-spacing:.03em}
button.sm{padding:5px 10px;font-size:.8rem;background:#555}
.ok{background:#e3f5ea;color:#155d36;padding:10px 14px;border-radius:8px;margin-bottom:12px}.bad{background:#fbe5e8;color:#8a1626;padding:10px 14px;border-radius:8px;margin-bottom:12px}
.pill{display:inline-block;padding:2px 8px;border-radius:12px;font-size:.78rem;font-weight:600}.p-sent{background:#e3f5ea;color:#155d36}.p-failed{background:#fbe5e8;color:#8a1626}
.muted{color:var(--mist);font-size:.85rem}
@media(max-width:640px){.hide-sm{display:none}td,th{padding:7px 6px}}
</style>
</head>
<body>
<div class="wrap">
  <a href="cars.php" class="muted">← Cars &amp; crews</a>
  <h1>WhatsApp stage times</h1>
  <div class="sub">When the flying-finish marshal records a car's time, the crew gets it on WhatsApp straight away — or by SMS if WhatsApp can't deliver it.</div>

  <?php if ($msg): ?><div class="ok"><?= h($msg) ?></div><?php endif; ?>
  <?php if ($err): ?><div class="bad"><?= h($err) ?></div><?php endif; ?>

  <div class="card"><h2>Status</h2><div class="box">
    <?php if (rh_wa_configured()): ?>
      ✅ WhatsApp is set up — template <b><?= h(rh_secret('wa_template') ?: 'stage_time') ?></b> (<?= h(rh_secret('wa_template_lang') ?: 'en') ?>). Times are sent automatically.
    <?php else: ?>
      ⚠️ <b>Not sending yet.</b> Add <code>wa_token</code> and <code>wa_phone_number_id</code> to <code>config/secrets.php</code> on the server (see <code>config/secrets.example.php</code>). Numbers can be saved now.
    <?php endif; ?>
    <div style="margin-top:6px"><?php if (rh_sms_configured()): ?>✅ SMS backup is set up (Africa's Talking<?= rh_secret('at_username') === 'sandbox' ? ', <b>sandbox: test only, real phones get nothing</b>' : '' ?>) — a time WhatsApp cannot deliver is sent by SMS.<?php else: ?>⚪ SMS backup not set up (add <code>at_username</code> and <code>at_api_key</code> to <code>config/secrets.php</code>).<?php endif; ?></div>
    <div class="muted" style="margin-top:6px"><?= $withNo ?> of <?= count($cars) ?> crews have a number. Only crews who agreed to receive messages should be added.</div>
  </div></div>

  <form method="post" class="card"><h2>Numbers (entry list)</h2>
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
    <table>
      <thead><tr><th>Car</th><th>Driver</th><th class="hide-sm">Class</th><th>WhatsApp number</th><th class="hide-sm">Last message</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($cars as $c): $l = $last[$c['car_number']] ?? null; ?>
        <tr>
          <td class="car"><?= h($c['car_number']) ?></td>
          <td><?= h($c['driver_name']) ?></td>
          <td class="hide-sm"><?= h($c['class_category']) ?></td>
          <td><input type="tel" name="wa[<?= (int)$c['id'] ?>]" value="<?= h($c['whatsapp']) ?>" placeholder="0772 123456" inputmode="tel"><?php if (!empty($c['wa_optout'])): ?> <span title="The crew replied STOP. They get no stage times until they reply START." style="color:#c62828;font-size:12px;font-weight:bold">replied STOP</span><?php endif; ?></td>
          <td class="hide-sm"><?php if ($l): ?><span class="pill <?= strpos($l['status'], 'fail') !== false ? 'p-failed' : 'p-sent' ?>"><?= h($l['status']) ?></span> <span class="muted"><?= h(date('j M H:i', strtotime($l['created_at']))) ?></span><?php endif; ?></td>
          <td><?php if (trim((string)$c['whatsapp']) !== '' && rh_wa_configured()): ?><button class="sm" name="test" value="<?= (int)$c['id'] ?>" formnovalidate>Test</button><?php endif; ?> <?php if (trim((string)$c['whatsapp']) !== '' && rh_sms_configured()): ?><button class="sm" name="test_sms" value="<?= (int)$c['id'] ?>" formnovalidate>SMS</button><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$cars): ?><tr><td colspan="6" class="muted">No active crews on the entry list.</td></tr><?php endif; ?>
      </tbody>
    </table>
    <div class="box"><button name="save" value="1">Save numbers</button> <span class="muted">Ugandan numbers can be typed as 0772 123456; others with + and the country code.</span></div>
  </form>

  <div class="card"><h2>Messages sent (latest first)</h2>
    <table>
      <thead><tr><th>Time</th><th>Car</th><th>Stage</th><th class="hide-sm">To</th><th>Result</th><th title="Seconds from the time being captured (or the Test press) until WhatsApp reported it on the crew's phone">On phone after</th></tr></thead>
      <tbody>
      <?php foreach ($log as $r): ?>
        <tr>
          <td class="muted"><?= h(date('j M H:i:s', strtotime($r['created_at']))) ?></td>
          <td class="car"><?= h($r['car_number']) ?></td>
          <td><?= h($r['section_code'] ?: ($r['message'] === 'TEST' || strpos((string)$r['message'], 'TEST stage') !== false ? 'test' : '')) ?><?= $r['elapsed_seconds'] !== null ? ' · ' . h(rh_wa_fmt((float)$r['elapsed_seconds'])) : '' ?></td>
          <td class="hide-sm muted">+<?= h(ltrim((string)$r['phone'], '+')) ?></td>
          <td><span class="pill <?= strpos($r['status'], 'fail') !== false ? 'p-failed' : 'p-sent' ?>"><?= h($r['status']) ?></span><?= $r['error'] ? '<div class="muted">' . h($r['error']) . '</div>' : '' ?></td>
          <td><?php $t0 = strtotime((string)($r['captured_at'] ?? '') ?: (string)$r['created_at']); $t1 = !empty($r['delivered_at']) ? strtotime($r['delivered_at']) : (!empty($r['read_at']) ? strtotime($r['read_at']) : null);
            if ($t1 !== null) { $d = max(0, $t1 - $t0); ?><b style="color:<?= $d <= 10 ? '#1E9E5A' : ($d <= 30 ? '#D9831E' : '#c62828') ?>"><?= $d ?> s</b><?php } else echo '<span class="muted">–</span>'; ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$log): ?><tr><td colspan="6" class="muted">Nothing sent yet.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
</body>
</html>
