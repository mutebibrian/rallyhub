<?php
/**
 * entry_list.php — edit the entry list in one table: number, crew, car, class, division, drivetrain, nationality.
 * Changing a car number moves that car's times, penalties and alerts on the chosen event with it.
 * Crews are withdrawn (and can be restored), never deleted. Every change is logged in rh_entry_edits.
 * Who: admin, organiser, Clerk of the Course.
 */
require_once 'config/database.php';
if (session_status() === PHP_SESSION_NONE) session_start();
if (empty($_SESSION['logged_in']) || !in_array($_SESSION['role'] ?? '', ['admin', 'organiser', 'coc'], true)) { header('Location: login.php'); exit; }
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
date_default_timezone_set('Africa/Kampala');
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
$CSRF = $_SESSION['csrf'];
$WHO = (string)($_SESSION['name'] ?? $_SESSION['username'] ?? $_SESSION['role'] ?? 'admin');
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

$pdo->exec("CREATE TABLE IF NOT EXISTS rh_entry_edits (
    id INT AUTO_INCREMENT PRIMARY KEY, car_id INT NOT NULL, car_number VARCHAR(10) NULL, field VARCHAR(40) NOT NULL,
    old_value VARCHAR(255) NULL, new_value VARCHAR(255) NULL, event_id INT NULL,
    edited_by VARCHAR(100) NULL, edited_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY (car_id), KEY (edited_at))");

// Editable fields => [label, max length]
// Cup: a crew can also race in a cup such as the CRC, whatever its class or drive
try { if (!$pdo->query("SHOW COLUMNS FROM cars LIKE 'cup'")->fetch()) $pdo->exec("ALTER TABLE cars ADD COLUMN cup VARCHAR(30) NOT NULL DEFAULT ''"); } catch (Throwable $e) {}
$FIELDS = [
    'driver_name' => ['Driver', 100], 'co_driver_name' => ['Co-driver', 100], 'team_name' => ['Team', 100],
    'car_make' => ['Make', 50], 'car_model' => ['Model', 50], 'class_category' => ['Class', 30],
    'division' => ['Division', 20], 'drivetrain' => ['Drive', 10], 'cup' => ['Cup', 30], 'nationality' => ['Nat.', 10],
    'co_driver_nationality' => ['Co nat.', 3], 'seeding_number' => ['Seed', 6], 'whatsapp' => ['WhatsApp', 20],
];
$colInfo = $pdo->query("SHOW COLUMNS FROM cars")->fetchAll();
$COLS = []; foreach ($colInfo as $c) $COLS[$c['Field']] = strtoupper((string)$c['Null']) === 'NO';   // field => NOT NULL
$FIELDS = array_filter($FIELDS, fn($k) => isset($COLS[$k]), ARRAY_FILTER_USE_KEY);
$DRIVES = ['', '4WD', '2WD', 'CRC'];
$WCLS = ['driver_name' => 'w-l', 'co_driver_name' => 'w-l', 'team_name' => 'w-l', 'car_make' => 'w-mk', 'car_model' => 'w-m', 'class_category' => 'w-s', 'division' => 'w-s', 'drivetrain' => 'w-d', 'cup' => 'w-s', 'nationality' => 'w-xs', 'co_driver_nationality' => 'w-xs', 'seeding_number' => 'w-xs', 'whatsapp' => 'w-s'];

// Events (for moving times when a number changes): default the live event, else the latest
$events = [];
try { $events = $pdo->query("SELECT id, event_name, event_date FROM rally_events ORDER BY event_date DESC, id DESC LIMIT 30")->fetchAll(); } catch (Throwable $e) {}
$liveEv = 0;
try { $liveEv = (int)$pdo->query("SELECT event_id FROM rhl_active_event WHERE id = 1")->fetchColumn(); } catch (Throwable $e) {}
$eventId = (int)($_REQUEST['event_id'] ?? 0) ?: ($liveEv ?: (int)($events[0]['id'] ?? 0));

/** Tables holding a car number for one event: table => where clause */
function rh_entry_time_tables(PDO $pdo, int $eid): array {
    if (!$eid) return [];
    $q = $pdo->prepare("SELECT s.id FROM rhl_sections s JOIN rally_sections rs ON rs.id = s.rally_section_id WHERE rs.event_id = ?");
    $q->execute([$eid]); $in = implode(',', array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN))) ?: '0';
    $t = ['rhl_start_times' => "section_id IN ($in)", 'rhl_ff_times' => "section_id IN ($in)", 'rhl_alerts' => "section_id IN ($in)",
          'rhl_wa_log' => "section_id IN ($in)", 'rally_penalties' => "event_id = $eid", 'rally_tc_entries' => "event_id = $eid"];
    foreach ($t as $name => $w) if (!$pdo->query("SHOW TABLES LIKE " . $pdo->quote($name))->fetchColumn()) unset($t[$name]);
    return $t;
}
/** The active car holding this number ("5" also finds "05"), or null */
function rh_entry_holder(PDO $pdo, string $num, int $exceptId = 0): ?array {
    $q = $pdo->prepare("SELECT * FROM cars WHERE status = 'active' AND id <> ? AND (car_number = ? OR (car_number REGEXP '^[0-9]+$' AND ? REGEXP '^[0-9]+$' AND CAST(car_number AS UNSIGNED) = CAST(? AS UNSIGNED)))");
    $q->execute([$exceptId, $num, $num, $num]); return $q->fetch() ?: null;
}
function rh_entry_log(PDO $pdo, int $carId, ?string $num, string $field, $old, $new, int $eid, string $who): void {
    $pdo->prepare("INSERT INTO rh_entry_edits (car_id, car_number, field, old_value, new_value, event_id, edited_by) VALUES (?,?,?,?,?,?,?)")
        ->execute([$carId, $num, $field, $old === null ? null : mb_substr((string)$old, 0, 255), $new === null ? null : mb_substr((string)$new, 0, 255), $eid ?: null, $who]);
}
/** Clean one submitted value; returns [value, error] */
function rh_entry_clean(string $k, $v, array $COLS, array $DRIVES): array {
    $v = trim(preg_replace('/\s+/', ' ', (string)$v));
    if ($k === 'driver_name' && $v === '') return [null, 'The driver name cannot be empty.'];
    if ($k === 'drivetrain') { $v = strtoupper($v); if (!in_array($v, $DRIVES, true)) return [null, 'Drive must be 4WD, 2WD or CRC.']; }
    if ($k === 'nationality' || $k === 'co_driver_nationality') { $v = strtoupper($v); if ($v !== '' && !preg_match('/^[A-Z]{2,3}$/', $v)) return [null, 'Nationality: 2 or 3 letters, e.g. UG or UGA.']; }
    if ($k === 'seeding_number') { if ($v !== '' && !ctype_digit($v)) return [null, 'Seed must be a number.']; return [$v === '' ? null : (int)$v, null]; }
    if ($k === 'whatsapp') { $v = preg_replace('/[^\d+]/', '', $v); if ($v !== '' && !preg_match('/^\+?\d{9,15}$/', $v)) return [null, 'WhatsApp: 9 to 15 digits.']; }
    if ($v === '') return [($COLS[$k] ?? false) ? '' : null, null];
    return [$v, null];
}

// ── API (JSON) ───────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $out = function ($a) { echo json_encode($a); exit; };
    if (!hash_equals($CSRF, (string)($_POST['csrf'] ?? ''))) $out(['ok' => false, 'error' => 'Session expired: reload the page.']);
    $act = (string)($_POST['act'] ?? '');
    try {
        if ($act === 'save' || $act === 'add') {
            $id = (int)($_POST['id'] ?? 0);
            $car = null;
            if ($act === 'save') { $q = $pdo->prepare("SELECT * FROM cars WHERE id = ?"); $q->execute([$id]); $car = $q->fetch(); if (!$car) $out(['ok' => false, 'error' => 'Car not found.']); }
            $num = strtoupper(trim((string)($_POST['car_number'] ?? '')));
            if (!preg_match('/^[0-9A-Z]{1,6}$/', $num)) $out(['ok' => false, 'error' => 'Car number: 1 to 6 letters or digits.']);
            if ($act === 'save' && ($car['status'] ?? '') !== 'active' && $num !== (string)$car['car_number']) $out(['ok' => false, 'error' => 'Restore the crew before changing its number.']);
            if ($h = rh_entry_holder($pdo, $num, $id)) $out(['ok' => false, 'error' => "#$num is already used by " . $h['driver_name'] . '.']);
            $set = [];
            foreach ($FIELDS as $k => $_) {
                if (!array_key_exists($k, $_POST)) continue;
                [$v, $err] = rh_entry_clean($k, $_POST[$k], $COLS, $DRIVES);
                if ($err) $out(['ok' => false, 'error' => $err]);
                $set[$k] = $v;
            }
            if ($act === 'add' && empty($set['driver_name'])) $out(['ok' => false, 'error' => 'The driver name cannot be empty.']);
            $moved = [];
            $pdo->beginTransaction();
            if ($act === 'add') {
                $set['car_number'] = $num; $set['status'] = 'active';
                foreach ($COLS as $c => $nn) if ($nn && !array_key_exists($c, $set) && !in_array($c, ['id'], true)) {
                    $def = null; foreach ($colInfo as $ci) if ($ci['Field'] === $c) $def = $ci['Default'];
                    if ($def === null) $set[$c] = '';
                }
                $pdo->prepare("UPDATE cars SET car_number = CONCAT('old', id) WHERE status <> 'active' AND car_number = ?")->execute([$num]);
                $pdo->prepare("INSERT INTO cars (" . implode(',', array_keys($set)) . ") VALUES (" . implode(',', array_fill(0, count($set), '?')) . ")")->execute(array_values($set));
                $id = (int)$pdo->lastInsertId();
                rh_entry_log($pdo, $id, $num, 'added', null, trim($num . ' ' . ($set['driver_name'] ?? '')), $eventId, $WHO);
            } else {
                $changes = [];
                foreach ($set as $k => $v) if ((string)($car[$k] ?? '') !== (string)($v ?? '')) $changes[$k] = $v;
                $oldNum = (string)$car['car_number'];
                if ($num !== $oldNum) {
                    // move this car's times etc. on the chosen event to the new number
                    foreach (rh_entry_time_tables($pdo, $eventId) as $t => $w) {
                        $u = $pdo->prepare("UPDATE $t SET car_number = ? WHERE $w AND car_number = ?"); $u->execute([$num, $oldNum]);
                        if ($u->rowCount()) $moved[] = $u->rowCount() . ' ' . str_replace(['rhl_', 'rally_', '_'], ['', '', ' '], $t);
                    }
                    $pdo->prepare("UPDATE cars SET car_number = CONCAT('old', id) WHERE status <> 'active' AND car_number = ? AND id <> ?")->execute([$num, $id]);
                    $changes['car_number'] = $num;
                }
                if ($changes) {
                    $pdo->prepare("UPDATE cars SET " . implode(', ', array_map(fn($c) => "$c = ?", array_keys($changes))) . " WHERE id = ?")->execute([...array_values($changes), $id]);
                    foreach ($changes as $k => $v) rh_entry_log($pdo, $id, $num, $k, $car[$k] ?? null, $v, $eventId, $WHO);
                }
                // a cleared or changed team also goes on the car's tracker (results can pick the team up from there)
                if (array_key_exists('team_name', $changes)) {
                    try { $pdo->prepare("UPDATE devices SET team_name = ? WHERE car_number = ?")->execute([$changes['team_name'], $num]); } catch (Throwable $e) {}
                }
            }
            $pdo->commit();
            $q = $pdo->prepare("SELECT * FROM cars WHERE id = ?"); $q->execute([$id]);
            $out(['ok' => true, 'car' => $q->fetch(), 'moved' => $moved]);
        }
        if ($act === 'withdraw' || $act === 'restore') {
            $id = (int)($_POST['id'] ?? 0);
            $q = $pdo->prepare("SELECT * FROM cars WHERE id = ?"); $q->execute([$id]); $car = $q->fetch();
            if (!$car) $out(['ok' => false, 'error' => 'Car not found.']);
            if ($act === 'restore') {
                $num = (string)$car['car_number'];
                if (preg_match('/^old\d+$/', $num)) $out(['ok' => false, 'error' => 'This crew has no car number any more: add it again with a number.']);
                if ($h = rh_entry_holder($pdo, $num, $id)) $out(['ok' => false, 'error' => "#$num is now used by " . $h['driver_name'] . '.']);
            }
            $new = $act === 'withdraw' ? 'inactive' : 'active';
            $pdo->prepare("UPDATE cars SET status = ? WHERE id = ?")->execute([$new, $id]);
            rh_entry_log($pdo, $id, (string)$car['car_number'], 'status', $car['status'], $new, $eventId, $WHO);
            $out(['ok' => true]);
        }
        $out(['ok' => false, 'error' => 'Unknown action.']);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $out(['ok' => false, 'error' => 'Not saved: ' . $e->getMessage()]);
    }
}

// ── Page ─────────────────────────────────────────────────────────────────────
$showOut = !empty($_GET['withdrawn']);
$cars = $pdo->query("SELECT * FROM cars WHERE " . ($showOut ? "status <> 'active' AND car_number NOT LIKE 'old%'" : "status = 'active'") .
                    " ORDER BY CAST(car_number AS UNSIGNED), car_number")->fetchAll();
$nOut = (int)$pdo->query("SELECT COUNT(*) FROM cars WHERE status <> 'active' AND car_number NOT LIKE 'old%'")->fetchColumn();
$sugg = function ($col, $extra = []) use ($pdo, $COLS) {
    if (!isset($COLS[$col])) return $extra;
    $v = $pdo->query("SELECT DISTINCT TRIM($col) FROM cars WHERE TRIM(COALESCE($col,'')) <> '' ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
    return array_values(array_unique(array_merge($extra, $v)));
};
$classes = $sugg('class_category', ['NRC', 'RC2', 'Prem', '4WD', '2WD', 'CRC', 'CRC 2WD', 'FIA X Cars']);
$divs = $sugg('division', ['Prem', 'Div 1', 'Div 2', 'SPV Div 1', 'SPV Div 2']);
$makes = $sugg('car_make', ['Subaru', 'Mitsubishi', 'Toyota', 'Ford', 'Volkswagen', 'Skoda']);
$teams = $sugg('team_name');
$log = [];
try { $log = $pdo->query("SELECT * FROM rh_entry_edits ORDER BY id DESC LIMIT 40")->fetchAll(); } catch (Throwable $e) {}
$evName = ''; foreach ($events as $e) if ((int)$e['id'] === $eventId) $evName = $e['event_name'];
?><!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Entry List – Rally Hub</title>
<style>
:root { --red:#c8102e; --ink:#1a1a1a; --mut:#666; --line:#e2e2e2; --ok:#0a7d38; --bg:#f4f5f7; }
* { box-sizing:border-box; }
body { margin:0; font-family:system-ui,-apple-system,Segoe UI,Roboto,Arial,sans-serif; background:var(--bg); color:var(--ink); font-size:14px; }
header { background:#111; color:#fff; padding:10px 16px; display:flex; align-items:center; gap:14px; flex-wrap:wrap; position:sticky; top:0; z-index:5; }
header img { height:30px; } header h1 { font-size:18px; margin:0; flex:1; }
header a { color:#fff; text-decoration:none; opacity:.85; font-size:13px; }
.bar { display:flex; gap:10px; align-items:center; flex-wrap:wrap; padding:12px 16px; background:#fff; border-bottom:1px solid var(--line); }
.bar select, .bar input { padding:7px 9px; border:1px solid #ccc; border-radius:6px; font-size:14px; }
.bar .grow { flex:1; min-width:180px; }
.btn { border:0; border-radius:6px; padding:7px 12px; font-size:13px; font-weight:600; cursor:pointer; background:#e9e9e9; color:var(--ink); text-decoration:none; display:inline-block; }
.btn.p { background:var(--red); color:#fff; } .btn.s { background:var(--ok); color:#fff; } .btn:disabled { opacity:.45; cursor:default; }
.note { padding:8px 16px; font-size:13px; color:#5c4400; background:#fff3cd; }
.wrap { padding:12px 16px 40px; }
table { border-collapse:collapse; width:100%; background:#fff; box-shadow:0 1px 2px rgba(0,0,0,.06); }
th { position:sticky; top:52px; background:#2b2b2b; color:#fff; font-size:12px; text-align:left; padding:7px 5px; white-space:nowrap; z-index:2; }
td { padding:4px 4px; border-bottom:1px solid var(--line); vertical-align:middle; }
td input, td select { width:100%; padding:6px 6px; border:1px solid transparent; border-radius:5px; font-size:13.5px; background:transparent; }
td input:hover, td select:hover { border-color:#ddd; } td input:focus, td select:focus { border-color:#888; background:#fff; outline:none; }
td.num input { font-weight:700; color:var(--red); width:52px; text-align:center; }
td input { min-width:0; } td.w-l { width:15%; } td.w-m { width:10%; } td.w-s { width:6%; } td.w-xs { width:4%; } td.w-d { width:78px; } td.w-d select { min-width:70px; } td.w-mk { width:8%; }
@media (max-width: 1300px) and (min-width: 801px) { .wrap { overflow-x:auto; } table { min-width:1250px; } th { position:static; } }
tr.dirty td { background:#fff8e1; } tr.saved td { background:#e8f7ee; transition:background 1.5s; }
tr.err td { background:#fde8e8; }
tr.add td { background:#eef4ff; }
.msg { font-size:12px; color:var(--mut); white-space:nowrap; } .msg.e { color:#b00020; white-space:normal; } .msg.k { color:var(--ok); }
.acts { white-space:nowrap; }
.log { margin:22px 16px; background:#fff; padding:10px 14px; box-shadow:0 1px 2px rgba(0,0,0,.06); }
.log h2 { font-size:15px; margin:4px 0 8px; } .log div { font-size:12.5px; padding:3px 0; border-bottom:1px dashed #eee; }
.log b { color:var(--red); } .log s { color:#999; }
@media (max-width: 800px) {
  table, thead, tbody, tr, td { display:block; min-width:0; } thead { display:none; }
  tr { background:#fff; margin:0 0 12px; padding:8px; border-radius:8px; box-shadow:0 1px 3px rgba(0,0,0,.1); }
  td { border:0; display:grid; grid-template-columns:90px 1fr; align-items:center; gap:6px; padding:3px 0; }
  td::before { content:attr(data-l); font-size:12px; color:var(--mut); }
  td input, td select { border-color:#ddd; }
}
</style></head><body>
<header>
  <a href="control_centre.php"><img src="uploads/rallyhublogo.png" alt="Rally Hub"></a>
  <h1>Entry List</h1>
  <a href="time_entry.php">Stage Times</a><a href="admin_results.php">Results</a><a href="control_centre.php">Control Centre</a>
</header>
<form class="bar" method="get">
  <label>Event <select name="event_id" onchange="this.form.submit()">
    <?php foreach ($events as $e): ?><option value="<?= (int)$e['id'] ?>"<?= (int)$e['id'] === $eventId ? ' selected' : '' ?>><?= h($e['event_name']) ?><?= $e['event_date'] ? ' · ' . h(date('j M Y', strtotime($e['event_date']))) : '' ?></option><?php endforeach; ?>
  </select></label>
  <input class="grow" id="q" type="search" placeholder="Search number, name, car, team…" autocomplete="off">
  <?php if ($showOut): ?><a class="btn" href="?event_id=<?= $eventId ?>">← Entry list (<?= count($cars) ? '' : '' ?>active)</a>
  <?php else: ?><a class="btn" href="?event_id=<?= $eventId ?>&withdrawn=1">Withdrawn crews (<?= $nOut ?>)</a><?php endif; ?>
  <button type="button" class="btn s" id="saveAll" disabled>Save all changes</button>
</form>
<div class="note">Changing a car number moves that car's times, penalties and alerts on <b><?= h($evName ?: 'the selected event') ?></b> to the new number. Results, the fan site and marshal apps update on their next refresh.</div>
<div class="wrap">
<table id="t">
<thead><tr><th>No.</th><?php foreach ($FIELDS as $k => [$l]): ?><th><?= h($l) ?></th><?php endforeach; ?><th></th></tr></thead>
<tbody>
<?php if (!$showOut): ?>
<tr class="add" data-id="0">
  <td class="num" data-l="No."><input name="car_number" placeholder="No."></td>
  <?php foreach ($FIELDS as $k => [$l, $max]): ?><td class="<?= $WCLS[$k] ?? '' ?>" data-l="<?= h($l) ?>"><?php if ($k === 'drivetrain'): ?><select name="drivetrain"><?php foreach ($DRIVES as $d): ?><option value="<?= $d ?>"><?= $d === '' ? '–' : $d ?></option><?php endforeach; ?></select><?php else: ?><input name="<?= $k ?>" maxlength="<?= $max ?>" placeholder="<?= $k === 'driver_name' ? 'New crew: driver' : '' ?>"<?= in_array($k, ['class_category', 'division', 'car_make', 'team_name', 'cup'], true) ? ' list="dl_' . $k . '"' : '' ?>><?php endif; ?></td><?php endforeach; ?>
  <td class="acts"><button type="button" class="btn p" data-act="add">Add crew</button> <span class="msg"></span></td>
</tr>
<?php endif; ?>
<?php foreach ($cars as $c): ?>
<tr data-id="<?= (int)$c['id'] ?>">
  <td class="num" data-l="No."><input name="car_number" value="<?= h($c['car_number']) ?>"<?= $showOut ? ' readonly' : '' ?>></td>
  <?php foreach ($FIELDS as $k => [$l, $max]): $v = (string)($c[$k] ?? ''); ?><td class="<?= $WCLS[$k] ?? '' ?>" data-l="<?= h($l) ?>"><?php if ($k === 'drivetrain'): ?><select name="drivetrain"><?php foreach (array_unique(array_merge($DRIVES, [$v])) as $d): ?><option value="<?= h($d) ?>"<?= $d === strtoupper($v) || $d === $v ? ' selected' : '' ?>><?= $d === '' ? '–' : h($d) ?></option><?php endforeach; ?></select><?php else: ?><input name="<?= $k ?>" value="<?= h($v) ?>" maxlength="<?= $max ?>"<?= in_array($k, ['class_category', 'division', 'car_make', 'team_name', 'cup'], true) ? ' list="dl_' . $k . '"' : '' ?>><?php endif; ?></td><?php endforeach; ?>
  <td class="acts"><button type="button" class="btn s" data-act="save" disabled>Save</button>
    <?php if ($showOut): ?><button type="button" class="btn" data-act="restore">Restore</button><?php else: ?><button type="button" class="btn" data-act="withdraw" title="Take off the entry list (can be restored)">Withdraw</button><?php endif; ?>
    <span class="msg"></span></td>
</tr>
<?php endforeach; ?>
<?php if (!$cars): ?><tr><td colspan="<?= count($FIELDS) + 2 ?>" style="padding:20px;text-align:center;color:#888"><?= $showOut ? 'No withdrawn crews.' : 'No crews yet: add one in the blue row.' ?></td></tr><?php endif; ?>
</tbody></table>
</div>
<?php foreach (['class_category' => $classes, 'division' => $divs, 'car_make' => $makes, 'team_name' => $teams, 'cup' => $sugg('cup', ['CRC'])] as $k => $opts): ?>
<datalist id="dl_<?= $k ?>"><?php foreach ($opts as $o): ?><option value="<?= h($o) ?>"><?php endforeach; ?></datalist>
<?php endforeach; ?>
<div class="log"><h2>Recent changes</h2>
<?php if (!$log): ?><div style="color:#888">No changes yet.</div><?php endif; ?>
<?php foreach ($log as $l): $lab = $l['field'] === 'car_number' ? 'No.' : ($FIELDS[$l['field']][0] ?? $l['field']); ?>
  <div><?= h(date('j M H:i', strtotime($l['edited_at']))) ?> · <b>#<?= h($l['car_number']) ?></b> <?= h($lab) ?>:
    <?php if ($l['field'] === 'added'): ?>added <?= h($l['new_value']) ?><?php else: ?><s><?= h($l['old_value'] ?? '') === '' ? '–' : h($l['old_value']) ?></s> → <?= h($l['new_value'] ?? '') === '' ? '–' : h($l['new_value']) ?><?php endif; ?>
    · <?= h($l['edited_by']) ?></div>
<?php endforeach; ?>
</div>
<script>
(function () {
  var CSRF = <?= json_encode($CSRF) ?>, EV = <?= (int)$eventId ?>, saveAll = document.getElementById('saveAll');
  function vals(tr) { var o = {}; tr.querySelectorAll('input[name],select[name]').forEach(function (e) { o[e.name] = e.value; }); return o; }
  function snap(tr) { tr.dataset.orig = JSON.stringify(vals(tr)); }
  function dirty(tr) { return tr.dataset.id !== '0' && tr.dataset.orig !== JSON.stringify(vals(tr)); }
  function refresh(tr) {
    var d = dirty(tr); tr.classList.toggle('dirty', d);
    var b = tr.querySelector('[data-act=save]'); if (b) b.disabled = !d;
    saveAll.disabled = !document.querySelector('#t tr.dirty');
  }
  function msg(tr, t, cls) { var m = tr.querySelector('.msg'); m.textContent = t || ''; m.className = 'msg' + (cls ? ' ' + cls : ''); }
  function post(data) {
    var f = new FormData(); f.append('csrf', CSRF); f.append('event_id', EV);
    Object.keys(data).forEach(function (k) { f.append(k, data[k]); });
    return fetch('entry_list.php', { method: 'POST', body: f, credentials: 'same-origin' }).then(function (r) { return r.json(); });
  }
  function save(tr) {
    var add = tr.dataset.id === '0', v = vals(tr);
    if (!add && JSON.parse(tr.dataset.orig).car_number !== v.car_number &&
        !confirm('Change car #' + JSON.parse(tr.dataset.orig).car_number + ' to #' + v.car_number + '?\nIts times, penalties and alerts on this event move to #' + v.car_number + '.')) return Promise.resolve();
    v.act = add ? 'add' : 'save'; v.id = tr.dataset.id;
    msg(tr, 'Saving…'); tr.classList.remove('err');
    return post(v).then(function (r) {
      if (!r.ok) { tr.classList.add('err'); msg(tr, r.error, 'e'); return; }
      if (add) { location.reload(); return; }
      tr.querySelectorAll('input[name],select[name]').forEach(function (e) { if (r.car && e.name in r.car) e.value = r.car[e.name] == null ? '' : r.car[e.name]; });
      snap(tr); refresh(tr); tr.classList.add('saved'); setTimeout(function () { tr.classList.remove('saved'); }, 1600);
      msg(tr, 'Saved' + (r.moved && r.moved.length ? ' · moved ' + r.moved.join(', ') : ''), 'k');
    }).catch(function () { tr.classList.add('err'); msg(tr, 'Not saved: no connection. Try again.', 'e'); });
  }
  document.querySelectorAll('#t tbody tr[data-id]').forEach(function (tr) {
    snap(tr);
    tr.addEventListener('input', function () { refresh(tr); msg(tr, ''); });
    tr.addEventListener('change', function () { refresh(tr); });
    tr.addEventListener('keydown', function (e) { if (e.key === 'Enter' && e.target.tagName === 'INPUT') { e.preventDefault(); if (tr.dataset.id === '0' || dirty(tr)) save(tr); } });
    tr.addEventListener('click', function (e) {
      var b = e.target.closest('[data-act]'); if (!b) return;
      var a = b.dataset.act, num = tr.querySelector('[name=car_number]').value, drv = tr.querySelector('[name=driver_name]').value;
      if (a === 'save' || a === 'add') return save(tr);
      if (a === 'withdraw' && !confirm('Withdraw #' + num + ' ' + drv + ' from the entry list?\nTheir times are kept, and you can restore them from "Withdrawn crews".')) return;
      post({ act: a, id: tr.dataset.id }).then(function (r) { if (!r.ok) { msg(tr, r.error, 'e'); return; } tr.remove(); });
    });
  });
  saveAll.addEventListener('click', function () {
    var rows = Array.prototype.slice.call(document.querySelectorAll('#t tr.dirty'));
    rows.reduce(function (p, tr) { return p.then(function () { return save(tr); }); }, Promise.resolve());
  });
  window.addEventListener('beforeunload', function (e) { if (document.querySelector('#t tr.dirty')) { e.preventDefault(); e.returnValue = ''; } });
  document.getElementById('q').addEventListener('input', function () {
    var q = this.value.toLowerCase().trim();
    document.querySelectorAll('#t tbody tr[data-id]').forEach(function (tr) {
      if (tr.dataset.id === '0') return;
      var t = Object.values(vals(tr)).join(' ').toLowerCase(); tr.style.display = !q || t.indexOf(q) >= 0 ? '' : 'none';
    });
  });
})();
</script>
</body></html>
