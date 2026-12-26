<?php
/**
 * time_entry.php — type a car's start and finish time on a stage (e.g. from the paper time sheets).
 * Saves to the same tables as the marshal app (rhl_start_times / rhl_ff_times), so live results,
 * the fan site and the results sheet update straight away. Time taken = finish − start.
 * Every change is logged in rhl_time_edits (old and new values, who, when).
 * Who: admin, organiser, Clerk of the Course.
 */
require_once 'config/database.php';
if (session_status() === PHP_SESSION_NONE) session_start();
if (empty($_SESSION['logged_in']) || !in_array($_SESSION['role'] ?? '', ['admin', 'organiser', 'coc'], true)) { header('Location: login.php'); exit; }
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
date_default_timezone_set('Africa/Kampala');
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
$CSRF = $_SESSION['csrf'];
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

/** marshal_id for rows typed in by the office: an admin marshal account (the marshals' recent-times board needs a real one) */
function rh_office_marshal_id(PDO $pdo): int {
    static $id = null; if ($id !== null) return $id;
    try { $id = (int)($pdo->query("SELECT id FROM rhl_marshal_users ORDER BY (role = 'admin') DESC, (checkpoint_type = 'admin') DESC, id LIMIT 1")->fetchColumn() ?: 0); }
    catch (Throwable $e) { $id = 0; }
    return $id;
}
$WHO = (string)($_SESSION['name'] ?? $_SESSION['username'] ?? $_SESSION['role'] ?? 'admin');

$pdo->exec("CREATE TABLE IF NOT EXISTS rhl_time_edits (
    id INT AUTO_INCREMENT PRIMARY KEY, section_id INT NOT NULL, car_number VARCHAR(10) NOT NULL,
    old_start DATETIME(3) NULL, old_finish DATETIME(3) NULL, old_elapsed DECIMAL(8,3) NULL, old_dnf TINYINT NULL,
    new_start DATETIME(3) NULL, new_finish DATETIME(3) NULL, new_elapsed DECIMAL(8,3) NULL, new_dnf TINYINT NULL,
    edited_by VARCHAR(100) NULL, edited_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY (section_id, car_number))");

/** "14:00:35.3", "14:00:35", "14.00.35.300" -> "HH:MM:SS.mmm", or null if empty, false if not a time */
function rh_clock(string $t) {
    $t = trim($t); if ($t === '') return null;
    if (!preg_match('/^(\d{1,2})[:.](\d{2})[:.](\d{2})(?:[.,:](\d{1,3}))?$/', $t, $m) || $m[1] > 23 || $m[2] > 59 || $m[3] > 59) return false;
    return sprintf('%02d:%02d:%02d.%03d', $m[1], $m[2], $m[3], (int)str_pad($m[4] ?? '0', 3, '0'));
}
function rh_stage(PDO $pdo, int $sid): ?array {
    $q = $pdo->prepare("SELECT s.id, rs.event_id, rs.section_code, rs.section_name, e.event_date FROM rhl_sections s
                        JOIN rally_sections rs ON rs.id = s.rally_section_id LEFT JOIN rally_events e ON e.id = rs.event_id WHERE s.id = ?");
    $q->execute([$sid]); return $q->fetch(PDO::FETCH_ASSOC) ?: null;
}
function rh_times(PDO $pdo, int $sid, string $car): array {
    $a = $pdo->prepare("SELECT id, start_time FROM rhl_start_times WHERE section_id = ? AND car_number = ?"); $a->execute([$sid, $car]);
    $b = $pdo->prepare("SELECT id, ff_time, elapsed_seconds, is_dnf FROM rhl_ff_times WHERE section_id = ? AND car_number = ?"); $b->execute([$sid, $car]);
    return [$a->fetch(PDO::FETCH_ASSOC) ?: null, $b->fetch(PDO::FETCH_ASSOC) ?: null];
}

// ---------- Save (AJAX) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $out = function ($ok, $msg, $extra = []) { echo json_encode(['ok' => $ok, 'msg' => $msg] + $extra); exit; };
    if (!hash_equals($CSRF, (string)($_POST['csrf'] ?? ''))) $out(false, 'Page expired: reload it and try again.');
    $sid = (int)($_POST['section_id'] ?? 0); $car = trim((string)($_POST['car'] ?? ''));
    $stage = rh_stage($pdo, $sid);
    if (!$stage || $car === '' || !preg_match('/^[A-Za-z0-9]{1,10}$/', $car)) $out(false, 'Unknown stage or car.');
    $clear = ($_POST['action'] ?? '') === 'clear';
    $start = $clear ? null : rh_clock((string)($_POST['start'] ?? ''));
    $fin   = $clear ? null : rh_clock((string)($_POST['finish'] ?? ''));
    $dnf   = !$clear && !empty($_POST['dnf']);
    if ($start === false || $fin === false) $out(false, 'Type times as HH:MM:SS or HH:MM:SS.mmm, e.g. 14:00:35.300');
    if ($fin && !$start) $out(false, 'Give the start time too.');
    [$st, $ff] = rh_times($pdo, $sid, $car);
    $day = substr((string)($st['start_time'] ?? $ff['ff_time'] ?? ''), 0, 10) ?: ((string)($stage['event_date'] ?? '') ?: date('Y-m-d'));
    $day = substr($day, 0, 10);
    $newStart = $start ? "$day $start" : null; $newFin = $fin ? "$day $fin" : null; $elapsed = null;
    if ($newStart && $newFin) {
        $s = (float)DateTime::createFromFormat('Y-m-d H:i:s.v', $newStart)->format('U.v');
        $f = (float)DateTime::createFromFormat('Y-m-d H:i:s.v', $newFin)->format('U.v');
        $elapsed = round($f - $s, 3);
        if ($elapsed <= 0) $out(false, 'Finish must be after start.');
        if ($elapsed > 3 * 3600) $out(false, 'Time taken is over 3 hours: check the times.');
    }
    if ($dnf) $elapsed = null;
    if ($dnf && !$newStart) $out(false, 'Give the start time too (a DNF needs the start).');
    $finAt = $newFin ?? $newStart;   // DNF without a finish: the finish column cannot be empty, results ignore it for a DNF
    $MID = rh_office_marshal_id($pdo);
    $pdo->beginTransaction();
    try {
        if ($newStart) {
            if ($st) $pdo->prepare("UPDATE rhl_start_times SET start_time = ? WHERE id = ?")->execute([$newStart, $st['id']]);
            else     $pdo->prepare("INSERT INTO rhl_start_times (section_id, car_number, marshal_id, start_time) VALUES (?,?,?,?)")->execute([$sid, $car, $MID, $newStart]);
        } elseif ($st) $pdo->prepare("DELETE FROM rhl_start_times WHERE id = ?")->execute([$st['id']]);
        if ($newFin || $dnf) {
            if ($ff) $pdo->prepare("UPDATE rhl_ff_times SET ff_time = ?, elapsed_seconds = ?, is_dnf = ? WHERE id = ?")->execute([$finAt, $elapsed, $dnf ? 1 : 0, $ff['id']]);
            else     $pdo->prepare("INSERT INTO rhl_ff_times (section_id, car_number, marshal_id, ff_time, elapsed_seconds, is_dnf, is_jump_start) VALUES (?,?,?,?,?,?,0)")->execute([$sid, $car, $MID, $finAt, $elapsed, $dnf ? 1 : 0]);
        } elseif ($ff) $pdo->prepare("DELETE FROM rhl_ff_times WHERE id = ?")->execute([$ff['id']]);
        $pdo->prepare("INSERT INTO rhl_time_edits (section_id, car_number, old_start, old_finish, old_elapsed, old_dnf, new_start, new_finish, new_elapsed, new_dnf, edited_by)
                       VALUES (?,?,?,?,?,?,?,?,?,?,?)")
            ->execute([$sid, $car, $st['start_time'] ?? null, $ff['ff_time'] ?? null, $ff['elapsed_seconds'] ?? null, $ff ? (int)$ff['is_dnf'] : null,
                       $newStart, $newFin, $elapsed, ($newFin || $dnf) ? ($dnf ? 1 : 0) : null, $WHO]);
        $pdo->commit();
    } catch (Throwable $ex) { $pdo->rollBack(); $out(false, 'Not saved: ' . $ex->getMessage()); }
    $out(true, $clear ? 'Cleared' : 'Saved', ['elapsed' => $elapsed, 'dnf' => $dnf]);
}

// ---------- Page ----------
$events = $pdo->query("SELECT id, event_name, event_date FROM rally_events ORDER BY id DESC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC);
$eid = (int)($_GET['event_id'] ?? 0);
if (!$eid) { try { $eid = (int)$pdo->query("SELECT event_id FROM rhl_active_event WHERE id = 1")->fetchColumn(); } catch (Throwable $e) {} }
if (!$eid && $events) $eid = (int)$events[0]['id'];
$q = $pdo->prepare("SELECT s.id, rs.id AS rs_id, rs.section_code, rs.section_name FROM rhl_sections s JOIN rally_sections rs ON rs.id = s.rally_section_id
                    WHERE rs.event_id = ? ORDER BY rs.section_code, s.id");
$q->execute([$eid]); $stages = $q->fetchAll(PDO::FETCH_ASSOC);
$sid = (int)($_GET['stage'] ?? ($stages[0]['id'] ?? 0));
$stage = null; foreach ($stages as $s) if ((int)$s['id'] === $sid) $stage = $s;
if (!$stage && $stages) { $stage = $stages[0]; $sid = (int)$stage['id']; }

$rows = [];
if ($stage) {
    foreach ($pdo->query("SELECT car_number, driver_name, co_driver_name FROM cars WHERE status = 'active'") as $c)
        $rows[(string)$c['car_number']] = ['car' => (string)$c['car_number'], 'driver' => $c['driver_name'], 'co' => $c['co_driver_name'], 'start' => null, 'finish' => null, 'el' => null, 'dnf' => 0];
    $t = $pdo->prepare("SELECT car_number, start_time FROM rhl_start_times WHERE section_id = ?"); $t->execute([$sid]);
    foreach ($t as $r) { $k = (string)$r['car_number']; $rows[$k] = ($rows[$k] ?? ['car' => $k, 'driver' => '(not on the entry list)', 'co' => '', 'finish' => null, 'el' => null, 'dnf' => 0]); $rows[$k]['start'] = $r['start_time']; }
    $t = $pdo->prepare("SELECT car_number, ff_time, elapsed_seconds, is_dnf FROM rhl_ff_times WHERE section_id = ?"); $t->execute([$sid]);
    foreach ($t as $r) { $k = (string)$r['car_number']; $rows[$k] = ($rows[$k] ?? ['car' => $k, 'driver' => '(not on the entry list)', 'co' => '', 'start' => null]); $rows[$k]['finish'] = $r['ff_time']; $rows[$k]['el'] = $r['elapsed_seconds']; $rows[$k]['dnf'] = (int)$r['is_dnf']; }
    uksort($rows, fn($a, $b) => [ctype_digit($a) ? (int)$a : PHP_INT_MAX, $a] <=> [ctype_digit($b) ? (int)$b : PHP_INT_MAX, $b]);
    // Times from GPS or the older manual page win over these: warn on those cars
    $over = [];
    try {
        $o = $pdo->prepare("SELECT d.car_number FROM section_times st JOIN devices d ON d.id = st.device_id WHERE st.event_id = ? AND st.section_id = ? AND st.status IN ('completed','notional','dnf','dns')
                            UNION SELECT d.car_number FROM results_manual r JOIN devices d ON d.id = r.device_id WHERE r.event_id = ? AND r.section_id = ?");
        $o->execute([$eid, $stage['rs_id'], $eid, $stage['rs_id']]);
        foreach ($o->fetchAll(PDO::FETCH_COLUMN) as $c) $over[(string)$c] = true;
    } catch (Throwable $e) {}
}
$clk = fn($dt) => $dt ? substr((string)$dt, 11, 12) : '';
$fmtEl = fn($s) => $s === null || $s === '' ? '' : sprintf('%d:%06.3f', intdiv((int)floor((float)$s), 60), fmod((float)$s, 60));
?><!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Stage Times · Rally Hub</title><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2">
<style>
*{box-sizing:border-box}body{margin:0;font-family:'Barlow','Segoe UI',system-ui,sans-serif;background:#F0EDE6;color:#1a1a1a}
header{background:#111;color:#fff;padding:12px 16px;display:flex;align-items:center;gap:12px;flex-wrap:wrap}
header h1{font-size:18px;margin:0;letter-spacing:.5px}header a{color:#ffb4a8;font-size:13px;text-decoration:none;margin-left:auto}
.wrap{max-width:1000px;margin:0 auto;padding:12px}
.bar{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:10px}
select{font:inherit;padding:8px 10px;border-radius:8px;border:1px solid #ccc;background:#fff}
.stg{display:inline-block;padding:8px 12px;border-radius:8px;background:#fff;border:1px solid #ccc;color:#111;text-decoration:none;font-weight:700;font-size:14px}
.stg.on{background:#C8102E;border-color:#C8102E;color:#fff}
.help{font-size:13px;color:#555;margin:6px 0 12px;line-height:1.4}
.find{width:100%;max-width:260px;font:inherit;padding:8px 10px;border-radius:8px;border:1px solid #ccc}
table{width:100%;border-collapse:collapse;background:#fff;border-radius:10px;overflow:hidden;box-shadow:0 1px 3px rgba(0,0,0,.08)}
th{background:#222;color:#fff;font-size:12px;text-transform:uppercase;letter-spacing:.5px;padding:8px 6px;text-align:left}
td{padding:6px;border-bottom:1px solid #eee;vertical-align:middle;font-size:14px}
td.car{font-weight:800;font-size:16px;width:48px;text-align:center}
td.drv small{display:block;color:#777;font-size:12px}
input.t{font:600 15px ui-monospace,Menlo,Consolas,monospace;width:128px;padding:7px 8px;border:1px solid #bbb;border-radius:7px}
input.t.bad{border-color:#C8102E;background:#fff0f0}
td.el{font:700 15px ui-monospace,Menlo,Consolas,monospace;white-space:nowrap}
button{font:inherit;font-weight:700;border:0;border-radius:7px;padding:8px 12px;cursor:pointer}
.save{background:#C8102E;color:#fff}.save:disabled{background:#bbb}.clr{background:#eee;color:#444;margin-left:4px}
.msg{font-size:12px;display:block;margin-top:3px}.ok{color:#137a2f}.err{color:#C8102E}
tr.dirty{background:#fff8e1}.warn{color:#9a5b00;font-size:12px;display:block}
@media (max-width:700px){thead{display:none}table,tbody,tr,td{display:block;width:100%}tr{padding:8px;border-bottom:6px solid #F0EDE6}
td{border:0;padding:3px 0}td.car{width:auto;text-align:left;font-size:18px}td[data-l]::before{content:attr(data-l);display:inline-block;width:86px;font-size:12px;color:#777;text-transform:uppercase}
input.t{width:150px}}
</style></head><body>
<header><h1>⏱ Stage Times</h1><span style="font-size:13px;color:#bbb">Type start and finish times: live results update on save</span><a href="control_centre.php">← Control Centre</a></header>
<div class="wrap">
<form class="bar" method="get">
  <select name="event_id" onchange="this.form.submit()">
  <?php foreach ($events as $e): ?><option value="<?= (int)$e['id'] ?>" <?= (int)$e['id'] === $eid ? 'selected' : '' ?>><?= h($e['event_name']) ?> <?= h($e['event_date']) ?></option><?php endforeach; ?>
  </select>
</form>
<div class="bar">
<?php foreach ($stages as $s): ?><a class="stg <?= (int)$s['id'] === $sid ? 'on' : '' ?>" href="?event_id=<?= $eid ?>&stage=<?= (int)$s['id'] ?>"><?= h($s['section_code']) ?> <span style="font-weight:400"><?= h($s['section_name']) ?></span></a><?php endforeach; ?>
<?php if (!$stages): ?><span>No stages on this event.</span><?php endif; ?>
</div>
<?php if ($stage): ?>
<p class="help">Type clock times as <b>HH:MM:SS.mmm</b> (e.g. <b>14:00:35.300</b>; <b>14:00:35</b> also works), then press <b>Save</b> on that row. Time taken = finish − start.
Tick <b>DNF</b> if the car did not finish. <b>Clear</b> removes the car's times on this stage. Every change is logged with the old times.</p>
<input class="find" id="find" placeholder="Find car number or name…">
<table><thead><tr><th>Car</th><th>Crew</th><th>Start</th><th>Finish</th><th>DNF</th><th>Time taken</th><th></th></tr></thead><tbody>
<?php foreach ($rows as $r): ?>
<tr data-car="<?= h($r['car']) ?>" data-find="<?= h(strtolower($r['car'] . ' ' . $r['driver'] . ' ' . $r['co'])) ?>">
  <td class="car">#<?= h($r['car']) ?></td>
  <td class="drv"><?= h($r['driver']) ?><?php if ($r['co']): ?><small><?= h($r['co']) ?></small><?php endif; ?>
    <?php if (!empty($over[$r['car']])): ?><span class="warn">⚠ A GPS or older manual time exists for this car on this stage and is shown in results instead.</span><?php endif; ?></td>
  <td data-l="Start"><input class="t st" inputmode="decimal" placeholder="HH:MM:SS.mmm" value="<?= h($clk($r['start'])) ?>"></td>
  <td data-l="Finish"><input class="t ff" inputmode="decimal" placeholder="HH:MM:SS.mmm" value="<?= $r['dnf'] ? '' : h($clk($r['finish'])) ?>"></td>
  <td data-l="DNF"><input type="checkbox" class="dnf" <?= $r['dnf'] ? 'checked' : '' ?>></td>
  <td class="el" data-l="Taken"><?= $r['dnf'] ? 'DNF' : h($fmtEl($r['el'])) ?></td>
  <td><button class="save" type="button">Save</button><button class="clr" type="button">Clear</button><span class="msg"></span></td>
</tr>
<?php endforeach; ?>
</tbody></table>
<?php endif; ?>
</div>
<script>
(function () {
  var CSRF = <?= json_encode($CSRF) ?>, SID = <?= (int)$sid ?>;
  var RX = /^(\d{1,2})[:.](\d{2})[:.](\d{2})(?:[.,:](\d{1,3}))?$/;
  function secs(v) { var m = RX.exec(v.trim()); if (!m || +m[1] > 23 || +m[2] > 59 || +m[3] > 59) return null;
    return +m[1] * 3600 + +m[2] * 60 + +m[3] + (m[4] ? +(m[4] + '00').slice(0, 3) / 1000 : 0); }
  function fmt(s) { var m = Math.floor(s / 60), r = (s - m * 60).toFixed(3); return m + ':' + (r < 10 ? '0' : '') + r; }
  function calc(tr) {
    var st = tr.querySelector('.st'), ff = tr.querySelector('.ff'), dnf = tr.querySelector('.dnf').checked, el = tr.querySelector('.el');
    var a = st.value.trim() ? secs(st.value) : 0, b = ff.value.trim() ? secs(ff.value) : 0;
    st.classList.toggle('bad', a === null); ff.classList.toggle('bad', b === null || (a && b && b <= a));
    el.textContent = dnf ? 'DNF' : (a && b && b > a ? fmt(b - a) : '');
  }
  function snap(tr) { return tr.querySelector('.st').value.trim() + '|' + tr.querySelector('.ff').value.trim() + '|' + tr.querySelector('.dnf').checked; }
  function mark(tr) { tr.classList.toggle('dirty', snap(tr) !== tr._saved); }
  document.querySelectorAll('tbody tr').forEach(function (tr) {
    var msg = tr.querySelector('.msg'); tr._saved = snap(tr);
    tr.querySelectorAll('input').forEach(function (i) { i.addEventListener('input', function () { mark(tr); msg.textContent = ''; calc(tr); });
      i.addEventListener('change', function () { mark(tr); calc(tr); });
      i.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); send(tr, 'save'); } }); });
    tr.querySelector('.save').onclick = function () { send(tr, 'save'); };
    tr.querySelector('.clr').onclick = function () { if (confirm('Remove car #' + tr.dataset.car + "'s start and finish on this stage?")) send(tr, 'clear'); };
  });
  function send(tr, action) {
    var b = tr.querySelector('.save'), msg = tr.querySelector('.msg'), fd = new FormData();
    fd.append('csrf', CSRF); fd.append('section_id', SID); fd.append('car', tr.dataset.car); fd.append('action', action);
    fd.append('start', tr.querySelector('.st').value); fd.append('finish', tr.querySelector('.ff').value);
    if (tr.querySelector('.dnf').checked) fd.append('dnf', '1');
    b.disabled = true; msg.className = 'msg'; msg.textContent = 'Saving…';
    fetch(location.pathname, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) {
      msg.className = 'msg ' + (j.ok ? 'ok' : 'err'); msg.textContent = j.ok ? '✓ ' + j.msg : j.msg;
      if (j.ok) {
        if (action === 'clear') { tr.querySelector('.st').value = ''; tr.querySelector('.ff').value = ''; tr.querySelector('.dnf').checked = false; }
        tr._saved = snap(tr); tr.classList.remove('dirty');
        tr.querySelector('.el').textContent = j.dnf ? 'DNF' : (j.elapsed ? fmt(+j.elapsed) : ''); }
    }).catch(function () { msg.className = 'msg err'; msg.textContent = 'Not saved: no connection. Try again.'; })
      .finally(function () { b.disabled = false; });
  }
  var f = document.getElementById('find');
  if (f) f.addEventListener('input', function () { var q = f.value.trim().toLowerCase();
    document.querySelectorAll('tbody tr').forEach(function (tr) { tr.style.display = !q || tr.dataset.find.indexOf(q) >= 0 ? '' : 'none'; }); });
  window.addEventListener('beforeunload', function (e) { if (document.querySelector('tr.dirty')) { e.preventDefault(); e.returnValue = ''; } });
})();
</script>
</body></html>
