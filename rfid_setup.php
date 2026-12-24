<?php
// RFID at the flying finish: link each car's windscreen sticker to the car, put each reader on a
// stage finish, and see what the readers send. Admins / organisers / clerk of the course.
session_start();
if (empty($_SESSION['logged_in']) || !in_array($_SESSION['role'] ?? '', ['admin', 'organiser', 'coc'], true)) { header('Location: login.php'); exit; }
require_once 'config/database.php';
require_once __DIR__ . '/rh_secrets.php';
require_once __DIR__ . '/rh_rfid.php';
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
rfid_schema($pdo);
if (empty($_SESSION['rfid_csrf'])) $_SESSION['rfid_csrf'] = bin2hex(random_bytes(16));
$csrf = $_SESSION['rfid_csrf'];
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

$msg = ''; $err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) $err = 'Form expired — reload the page and try again.';
    elseif (isset($_POST['save_tags'])) {
        $n = 0; $dup = [];
        $del = $pdo->prepare("DELETE FROM rhl_rfid_tags WHERE car_number = ?");
        $put = $pdo->prepare("INSERT INTO rhl_rfid_tags (epc, car_number) VALUES (?, ?) ON DUPLICATE KEY UPDATE car_number = VALUES(car_number)");
        $seen = [];
        foreach ((array)($_POST['tag'] ?? []) as $car => $raw) {
            $car = (string)$car; $del->execute([$car]);
            foreach (preg_split('/[\s,;]+/', (string)$raw) as $e) {
                $e = rfid_epc($e); if ($e === '') continue;
                if (isset($seen[$e])) { $dup[] = "…" . substr($e, -6) . " (cars $seen[$e] and $car)"; continue; }
                $seen[$e] = $car; $put->execute([$e, $car]); $n++;
            }
        }
        // reads of tags that are now linked become passes of that car
        $pdo->exec("UPDATE rhl_rfid_reads r JOIN rhl_rfid_tags t ON t.epc = r.epc SET r.car_number = t.car_number, r.status = 'new' WHERE r.status = 'unknown'");
        $msg = "$n sticker(s) saved."; if ($dup) $err = 'Same sticker on two cars, kept the first: ' . implode('; ', $dup);
    } elseif (isset($_POST['assign'])) {
        $e = rfid_epc((string)$_POST['epc']); $car = trim((string)$_POST['car']);
        if ($e && $car !== '') {
            $pdo->prepare("INSERT INTO rhl_rfid_tags (epc, car_number) VALUES (?, ?) ON DUPLICATE KEY UPDATE car_number = VALUES(car_number)")->execute([$e, $car]);
            $pdo->prepare("UPDATE rhl_rfid_reads SET car_number = ?, status = 'ignored' WHERE epc = ? AND status = 'unknown'")->execute([$car, $e]);
            $msg = "Sticker …" . substr($e, -6) . " linked to car #$car.";
        }
    } elseif (isset($_POST['save_readers'])) {
        $u = $pdo->prepare("UPDATE rhl_rfid_readers SET label = ?, section_id = ? WHERE reader_id = ?");
        foreach ((array)($_POST['rd'] ?? []) as $id => $v) $u->execute([trim((string)($v['label'] ?? '')) ?: null, (int)($v['section'] ?? 0) ?: null, (string)$id]);
        $pdo->exec("UPDATE rhl_rfid_reads r JOIN rhl_rfid_readers d ON d.reader_id = r.reader_id SET r.section_id = d.section_id WHERE r.status IN ('new','unknown') AND r.read_at > NOW() - INTERVAL 10 MINUTE");
        $msg = 'Readers saved.';
    }
}

$cars = $pdo->query("SELECT car_number, driver_name FROM cars WHERE status = 'active' ORDER BY CAST(car_number AS UNSIGNED), car_number")->fetchAll(PDO::FETCH_ASSOC);
$tags = [];
foreach ($pdo->query("SELECT epc, car_number FROM rhl_rfid_tags ORDER BY epc") as $t) $tags[$t['car_number']][] = $t['epc'];
$readers = $pdo->query("SELECT *, TIMESTAMPDIFF(SECOND, last_seen, NOW()) AS ago FROM rhl_rfid_readers ORDER BY reader_id")->fetchAll(PDO::FETCH_ASSOC);
$stages = $pdo->query("SELECT s.id, s.section_code, s.section_name, e.event_name FROM rhl_sections s
    JOIN rally_sections rs ON rs.id = s.rally_section_id LEFT JOIN rally_events e ON e.id = rs.event_id
    WHERE rs.status <> 'cancelled' ORDER BY rs.event_id DESC, rs.sort_order, s.id")->fetchAll(PDO::FETCH_ASSOC);
$unknown = $pdo->query("SELECT epc, MAX(read_at) AS at, SUM(hits) AS hits, MAX(reader_id) AS reader_id FROM rhl_rfid_reads WHERE status = 'unknown' AND read_at > NOW() - INTERVAL 1 DAY GROUP BY epc ORDER BY at DESC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC);
$log = $pdo->query("SELECT r.*, s.section_code FROM rhl_rfid_reads r LEFT JOIN rhl_sections s ON s.id = r.section_id ORDER BY r.id DESC LIMIT 40")->fetchAll(PDO::FETCH_ASSOC);
$keySet = (string)rh_secret('rfid_key') !== '';
$withTag = count(array_filter($cars, fn($c) => !empty($tags[$c['car_number']])));
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>RFID finish — Rally Hub</title>
<link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2">
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;700;800&family=Barlow:wght@400;500;600&display=swap" rel="stylesheet">
<style>
:root{--bg:#F4F1EA;--panel:#fff;--line:rgba(0,0,0,.09);--green:#1E9E5A;--red:#D7263D;--amber:#D9831E;--mist:#6B7280;--text:#1F242B}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--text);font-family:Barlow,Arial,sans-serif}
.wrap{max-width:1000px;margin:0 auto;padding:16px}a{color:#2563eb}
h1{font-family:'Barlow Condensed',sans-serif;text-transform:uppercase;font-size:1.6rem;margin:6px 0 4px}
h2{font-family:'Barlow Condensed',sans-serif;text-transform:uppercase;font-size:1.15rem;margin:0 0 8px}
.sub{color:var(--mist);margin-bottom:14px}
.card{background:var(--panel);border:1px solid var(--line);border-radius:12px;padding:14px;margin:0 0 14px;overflow:auto}
table{width:100%;border-collapse:collapse;font-size:.95rem}th,td{padding:7px 8px;border-bottom:1px solid var(--line);text-align:left;vertical-align:middle}
th{font-size:.78rem;text-transform:uppercase;color:var(--mist)}
input[type=text],select{padding:7px 9px;border:1px solid #cbd5e1;border-radius:7px;font:inherit;width:100%}
input.epc{font-family:ui-monospace,Menlo,monospace;font-size:.85rem}
.btn{padding:9px 14px;border:0;border-radius:8px;background:var(--green);color:#fff;font:inherit;font-weight:700;cursor:pointer}
.ok{background:#dcfce7;color:#166534;padding:9px 12px;border-radius:8px;margin:0 0 12px}.bad{background:#fee2e2;color:#991b1b;padding:9px 12px;border-radius:8px;margin:0 0 12px}
.on{color:var(--green);font-weight:700}.off{color:var(--red);font-weight:700}
code{background:#f1f5f9;padding:1px 5px;border-radius:4px;font-size:.85rem}
.mono{font-family:ui-monospace,Menlo,monospace;font-size:.82rem}
.steps li{margin:0 0 4px}
</style>
</head>
<body>
<div class="wrap">
  <a href="control_centre.php">&larr; Control centre</a>
  <h1>RFID at the flying finish</h1>
  <div class="sub">A UHF reader at the finish line reads each car's windscreen sticker. The finish marshal's app shows "Car #12 passed" and the marshal confirms it with one tap; the time is the moment the reader saw the car at the line.</div>
  <?php if ($msg): ?><div class="ok"><?= h($msg) ?></div><?php endif; ?>
  <?php if ($err): ?><div class="bad"><?= h($err) ?></div><?php endif; ?>

  <div class="card">
    <h2>Set-up checklist</h2>
    <ol class="steps">
      <li>Reader key on the server: <?= $keySet ? '<span class="on">set</span>' : '<span class="off">missing</span> — add <code>\'rfid_key\' =&gt; \'a long random text\'</code> to config/secrets.php' ?></li>
      <li>Stickers linked to cars: <b><?= $withTag ?> of <?= count($cars) ?></b> (below)</li>
      <li>Reader box running <code>tools/rfid_bridge.py</code> and put on a stage finish: <?= $readers ? count($readers) . ' reader(s) seen' : '<span class="off">no reader has connected yet</span>' ?></li>
      <li>Test: walk a sticker past the antenna — it appears under "Recent reads", and in the finish marshal's app.</li>
    </ol>
  </div>

  <div class="card">
    <h2>Readers</h2>
    <?php if (!$readers): ?><p class="sub" style="margin:0">A reader appears here the first time its box sends a read.</p>
    <?php else: ?>
    <form method="post"><input type="hidden" name="csrf" value="<?= h($csrf) ?>">
      <table><tr><th>Reader</th><th>Name</th><th>Finish of stage</th><th>Last seen</th></tr>
      <?php foreach ($readers as $r): ?>
        <tr><td class="mono"><?= h($r['reader_id']) ?></td>
          <td><input type="text" name="rd[<?= h($r['reader_id']) ?>][label]" value="<?= h($r['label']) ?>" placeholder="e.g. Lane A finish"></td>
          <td><select name="rd[<?= h($r['reader_id']) ?>][section]"><option value="">— not on a stage —</option>
            <?php foreach ($stages as $s): ?><option value="<?= (int)$s['id'] ?>" <?= (int)$r['section_id'] === (int)$s['id'] ? 'selected' : '' ?>><?= h($s['section_code'] . ' ' . $s['section_name'] . ' · ' . $s['event_name']) ?></option><?php endforeach; ?>
          </select></td>
          <td><?= $r['last_seen'] ? '<span class="' . ($r['ago'] < 30 ? 'on' : 'off') . '">' . ($r['ago'] < 30 ? 'online' : h($r['last_seen'])) . '</span>' : '—' ?></td></tr>
      <?php endforeach; ?></table>
      <p style="margin:10px 0 0"><button class="btn" name="save_readers" value="1">Save readers</button></p>
    </form>
    <?php endif; ?>
  </div>

  <?php if ($unknown): ?>
  <div class="card">
    <h2>New stickers seen (not linked to a car)</h2>
    <p class="sub" style="margin:0 0 8px">Quickest way to link: hold one car's sticker near the antenna, then pick the car here.</p>
    <table><tr><th>Sticker</th><th>Last seen</th><th>Link to car</th></tr>
    <?php foreach ($unknown as $u): ?>
      <tr><td class="mono">…<?= h(substr($u['epc'], -10)) ?></td><td><?= h(substr($u['at'], 11, 8)) ?> · <?= h($u['reader_id']) ?></td>
      <td><form method="post" style="display:flex;gap:6px"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="epc" value="<?= h($u['epc']) ?>">
        <select name="car"><?php foreach ($cars as $c): ?><option value="<?= h($c['car_number']) ?>">#<?= h($c['car_number'] . ' ' . $c['driver_name']) ?></option><?php endforeach; ?></select>
        <button class="btn" name="assign" value="1">Link</button></form></td></tr>
    <?php endforeach; ?></table>
  </div>
  <?php endif; ?>

  <div class="card">
    <h2>Stickers on the cars</h2>
    <p class="sub" style="margin:0 0 8px">The sticker number (EPC) is printed on the sticker or shown by the reader. A car may have two stickers (separate them with a space).</p>
    <form method="post"><input type="hidden" name="csrf" value="<?= h($csrf) ?>">
      <table><tr><th style="width:70px">Car</th><th>Driver</th><th>Sticker number(s)</th></tr>
      <?php foreach ($cars as $c): ?>
        <tr><td><b>#<?= h($c['car_number']) ?></b></td><td><?= h($c['driver_name']) ?></td>
          <td><input class="epc" type="text" name="tag[<?= h($c['car_number']) ?>]" value="<?= h(implode(' ', $tags[$c['car_number']] ?? [])) ?>" placeholder="E2801170200…"></td></tr>
      <?php endforeach; ?></table>
      <p style="margin:10px 0 0"><button class="btn" name="save_tags" value="1">Save stickers</button></p>
    </form>
  </div>

  <div class="card">
    <h2>Recent reads</h2>
    <?php if (!$log): ?><p class="sub" style="margin:0">Nothing read yet.</p><?php else: ?>
    <table><tr><th>Time</th><th>Reader</th><th>Stage</th><th>Car</th><th>Sticker</th><th>Reads</th><th>Signal</th><th>Status</th></tr>
    <?php foreach ($log as $l): ?>
      <tr><td class="mono"><?= h(substr($l['read_at'], 11, 12)) ?></td><td><?= h($l['reader_id']) ?></td><td><?= h($l['section_code'] ?: '—') ?></td>
        <td><?= $l['car_number'] ? '#' . h($l['car_number']) : '<span class="off">unknown</span>' ?></td><td class="mono">…<?= h(substr($l['epc'], -6)) ?></td>
        <td><?= (int)$l['hits'] ?></td><td><?= $l['rssi'] !== null ? h($l['rssi']) . ' dBm' : '—' ?></td>
        <td><?= h(['new' => 'waiting for marshal', 'used' => 'finish recorded', 'ignored' => 'dismissed', 'unknown' => 'sticker not linked'][$l['status']] ?? $l['status']) ?></td></tr>
    <?php endforeach; ?></table>
    <?php endif; ?>
  </div>
</div>
</body>
</html>
