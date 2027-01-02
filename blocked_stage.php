<?php
session_start();
if (empty($_SESSION['logged_in']) || !in_array($_SESSION['role'] ?? '', ['admin', 'organiser', 'coc'])) { header('Location: login.php'); exit; }
/**
 * blocked_stage.php — notional times for a stopped or blocked stage.
 *
 * When a stage is stopped (a car blocking the road, an accident, a red flag), the Clerk of the
 * Course gives each affected crew a notional time for the WHOLE stage.
 *
 *   1. Pick the event and the stage.
 *   2. Tick the affected crews (every crew on the entry list, whatever timed them).
 *   3. Pick the method. The page suggests each crew's time:
 *        - Fastest time: the fastest stage time of the crews who finished (not ticked), or
 *        - Fastest in class: the same, within the crew's class (falls back to overall).
 *      The Clerk of the Course can type a different time for any crew before saving.
 *   4. Optionally mark where the road was blocked on the map, as a record.
 *   5. Save: each time goes to section_times with status 'notional', the method and the reason.
 *      In the results a notional time replaces any other time of that crew on that stage.
 *
 * Nothing here changes a finisher's time. Times that were already shown to fans show up in the
 * results change history when they change.
 */
require_once __DIR__ . '/rh_db.php';
require_once __DIR__ . '/results_lib.php';
$pdo = rh_new_pdo([PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function fmt_t($s): string {
    if ($s === null || $s === '' || (float)$s <= 0) return '—';
    $s = round((float)$s, 1); $m = (int)floor($s / 60); $r = $s - $m * 60;
    return sprintf('%d:%04.1f', $m, $r);
}
/** "3:05.4", "185.4", "1:02:03" → seconds, or null */
function parse_t(string $v): ?float {
    $v = trim(str_replace(',', '.', $v)); if ($v === '') return null;
    $p = explode(':', $v); $s = 0.0;
    foreach ($p as $x) { if (!is_numeric($x)) return null; $s = $s * 60 + (float)$x; }
    return $s > 0 ? round($s, 1) : null;
}

if (empty($_SESSION['bs_token'])) $_SESSION['bs_token'] = bin2hex(random_bytes(16));
$token = $_SESSION['bs_token'];

// Columns this page writes (older databases may not have them)
try {
    $colTypes = array_column($pdo->query("SHOW COLUMNS FROM section_times")->fetchAll(PDO::FETCH_ASSOC), 'Type', 'Field');
    foreach (['avg_speed' => 'DECIMAL(6,1) NULL', 'penalty_reason' => 'VARCHAR(255) NULL', 'blockage_km' => 'DECIMAL(8,3) NULL',
              'blockage_lat' => 'DECIMAL(10,7) NULL', 'blockage_lng' => 'DECIMAL(10,7) NULL', 'notional_reason' => 'TEXT NULL',
              'best_ref_seconds' => 'DECIMAL(10,3) NULL', 'created_at' => 'DATETIME NULL'] as $c => $def)
        if (!isset($colTypes[$c])) $pdo->exec("ALTER TABLE section_times ADD COLUMN $c $def");
    // The reason holds the method and the reference crew: a short VARCHAR would cut it
    if (isset($colTypes['notional_reason']) && preg_match('/char\((\d+)\)/i', $colTypes['notional_reason'], $m) && (int)$m[1] < 500)
        $pdo->exec("ALTER TABLE section_times MODIFY COLUMN notional_reason TEXT NULL");
} catch (Throwable $e) { error_log('[blocked_stage] schema: ' . $e->getMessage()); }

$events  = $pdo->query("SELECT id, event_name, event_date FROM rally_events ORDER BY event_date DESC, id DESC")->fetchAll(PDO::FETCH_ASSOC);
$eventId = (int)($_GET['event_id'] ?? ($events[0]['id'] ?? 0));
[$sections, $devices, $results] = $eventId ? rh_results_load($pdo, $eventId) : [[], [], []];
$sectionId = (int)($_GET['section_id'] ?? ($sections[0]['id'] ?? 0));
$section = null; foreach ($sections as $s) if ((int)$s['id'] === $sectionId) $section = $s;
$stageRows = $section ? ($results[$sectionId] ?? []) : [];

$message = ''; $error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $section) {
    if (!hash_equals($token, (string)($_POST['token'] ?? ''))) {
        $error = 'The page was open too long. Reload it and try again.';
    } elseif (isset($_POST['remove_id'])) {
        $q = $pdo->prepare("DELETE FROM section_times WHERE id = ? AND section_id = ? AND status = 'notional'");
        $q->execute([(int)$_POST['remove_id'], $sectionId]);
        $message = $q->rowCount() ? 'Notional time removed. The crew\'s own time (if any) counts again.' : 'Nothing was removed.';
    } elseif (isset($_POST['save_notional'])) {
        $times  = $_POST['time'] ?? [];
        $picked = array_map('intval', $_POST['crew'] ?? []);
        $method = ($_POST['method'] ?? 'fastest') === 'class' ? 'class' : 'fastest';
        $reason = trim((string)($_POST['reason'] ?? '')) ?: 'Stage stopped';
        $bKm  = is_numeric($_POST['blockage_km'] ?? '') ? (float)$_POST['blockage_km'] : null;
        $bLat = is_numeric($_POST['blockage_lat'] ?? '') ? (float)$_POST['blockage_lat'] : null;
        $bLng = is_numeric($_POST['blockage_lng'] ?? '') ? (float)$_POST['blockage_lng'] : null;
        $devById = []; foreach ($devices as $d) $devById[(int)$d['id']] = $d;
        // Finishers: crews with their own time on this stage that are not being given a notional time
        $fin = [];
        foreach ($stageRows as $did => $r)
            if (($r['status'] ?? '') === 'classified' && ($r['time_source'] ?? '') !== 'notional' && (float)$r['time_seconds'] > 0 && !in_array((int)$did, $picked, true))
                $fin[] = ['car' => $r['car_number'], 'cls' => (string)($r['class'] ?? ''), 't' => (float)$r['time_seconds']];
        usort($fin, fn($a, $b) => $a['t'] <=> $b['t']);
        $saved = 0; $skipped = [];
        $pdo->beginTransaction();
        try {
            foreach ($picked as $did) {
                if (!isset($devById[$did])) continue;
                $d = $devById[$did];
                $ref = null;
                if ($method === 'class') foreach ($fin as $f) if ($f['cls'] !== '' && $f['cls'] === (string)$d['class']) { $ref = $f; break; }
                $refNote = $ref ? "fastest time in class {$ref['cls']}" : 'fastest time';
                if (!$ref) $ref = $fin[0] ?? null;
                $typed = parse_t((string)($times[$did] ?? ''));
                $sugg  = $ref ? round($ref['t'], 1) : null;
                $t = $typed ?? $sugg;
                if (!$t) { $skipped[] = '#' . $d['car_number']; continue; }
                $how = ($typed !== null && $typed != $sugg)
                    ? 'time set by the Clerk of the Course' . ($sugg ? ' (suggested ' . fmt_t($sugg) . ')' : '')
                    : "$refNote on the stage (car #{$ref['car']}, " . fmt_t($ref['t']) . ')';
                $pdo->prepare("DELETE FROM section_times WHERE device_id = ? AND section_id = ? AND status = 'notional'")->execute([$did, $sectionId]);
                $pdo->prepare("INSERT INTO section_times (device_id, section_id, event_id, start_time, end_time, total_seconds, avg_speed,
                        penalty_seconds, penalty_reason, blockage_km, blockage_lat, blockage_lng, notional_reason, best_ref_seconds, status, created_at)
                        VALUES (?, ?, ?, NOW(), NOW(), ?, ?, 0, NULL, ?, ?, ?, ?, ?, 'notional', NOW())")
                    ->execute([$did, $sectionId, $eventId, $t,
                        (float)($section['distance_km'] ?? 0) > 0 ? round((float)$section['distance_km'] / ($t / 3600), 1) : 0,
                        $bKm, $bLat, $bLng, "$reason. Notional time: $how.", $sugg]);
                $saved++;
            }
            $pdo->commit();
            $message = "$saved notional time(s) saved." . ($skipped ? ' No time for ' . implode(', ', $skipped) . ': no crew has finished this stage yet, so type a time for them.' : '');
        } catch (Throwable $e) { $pdo->rollBack(); $error = 'Not saved: ' . $e->getMessage(); }
        [$sections, $devices, $results] = rh_results_load($pdo, $eventId);
        foreach ($sections as $s) if ((int)$s['id'] === $sectionId) $section = $s;
        $stageRows = $results[$sectionId] ?? [];
    }
}

// Notional times already saved on this stage
$existing = [];
if ($section) {
    $q = $pdo->prepare("SELECT st.*, d.driver_name, d.car_number, d.class FROM section_times st JOIN devices d ON d.id = st.device_id
        WHERE st.section_id = ? AND st.status = 'notional' ORDER BY CAST(d.car_number AS UNSIGNED)");
    $q->execute([$sectionId]); $existing = $q->fetchAll(PDO::FETCH_ASSOC);
}

// The reason last used on this stage, without the method part, so saving again keeps it
$lastReason = 'Stage stopped';
foreach ($existing as $n) { $r = preg_replace('/\. Notional time: .*$/s', '', (string)$n['notional_reason']); if ($r !== '') { $lastReason = $r; break; } }

// Crew list: every crew on the entry list, with what they have on this stage now
$crews = [];
foreach ($devices as $d) {
    $r = $stageRows[$d['id']] ?? null;
    $state = !$r ? 'none' : (($r['time_source'] ?? '') === 'notional' ? 'notional' : ($r['status'] === 'classified' ? 'time' : $r['status']));
    $crews[] = ['id' => (int)$d['id'], 'car' => $d['car_number'], 'name' => $d['driver_name'], 'co' => $d['co_driver'] ?? '', 'cls' => (string)($d['class'] ?? ''),
        'state' => $state, 't' => $r ? (float)$r['time_seconds'] : 0, 'src' => $r['time_source'] ?? ''];
}
// Cars timed by the marshal app that are not on the entry list cannot get a notional time
$unlisted = [];
foreach ($stageRows as $did => $r) if (!is_numeric($did)) $unlisted[] = $r['car_number'];
$srcName = ['completed' => 'tracker', 'rhl' => 'marshal app', 'manual' => 'manual', 'restart' => 'restart', 'notional' => 'notional'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Blocked Stage — Rally Hub</title>
<link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2">
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
<style>
:root{--red:#E10600;--navy:#0B1530;--ink:#0F172A;--mute:#64748B;--line:#E2E8F0;--bg:#F3F5F9;--ok:#16A34A;--amber:#D97706;--blue:#1D4ED8}
*{box-sizing:border-box}body{margin:0;font:14px/1.5 Inter,system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:var(--bg);color:var(--ink)}
header{background:var(--navy);color:#fff;padding:10px 22px;display:flex;align-items:center;gap:14px;box-shadow:0 2px 0 var(--red)}
header img{height:34px;background:#fff;border-radius:6px;padding:2px 6px}header h1{font-size:17px;margin:0}header .sp{flex:1}header a{color:#CBD5E1;text-decoration:none;font-weight:600}
main{max-width:1180px;margin:0 auto;padding:20px 22px 60px}
.card{background:#fff;border-radius:14px;padding:18px 20px;margin-bottom:16px;box-shadow:0 1px 2px rgba(15,23,42,.05),0 4px 14px rgba(15,23,42,.06)}
.card h2{font-size:16px;margin:0 0 6px;display:flex;align-items:center;gap:8px}.card h2:before{content:"";width:4px;height:16px;border-radius:2px;background:var(--red)}
.hint{color:var(--mute);font-size:12.5px;margin:0 0 10px}
.row{display:flex;gap:12px;flex-wrap:wrap;align-items:end}.row>div{flex:1;min-width:200px}
label{display:block;font-weight:600;font-size:12.5px;color:#334155}
select,input[type=text],input[type=number],textarea{width:100%;padding:9px 11px;border:1px solid #CBD5E1;border-radius:10px;font:inherit;margin-top:4px;background:#fff}
textarea{min-height:60px}
button{background:var(--red);color:#fff;border:0;border-radius:10px;padding:10px 18px;font:inherit;font-weight:700;cursor:pointer}button:disabled{opacity:.45;cursor:default}
button.sec{background:#fff;color:var(--ink);border:1px solid #CBD5E1}button.sm{padding:5px 10px;font-size:12.5px}
.msg{background:#DCFCE7;color:#14532D;padding:11px 15px;border-radius:12px;margin-bottom:14px;font-weight:600}.err{background:#FEE2E2;color:#7F1D1D;padding:11px 15px;border-radius:12px;margin-bottom:14px}
.warn{background:#FEF3C7;color:#78350F;padding:10px 14px;border-radius:10px;margin:8px 0;font-size:13px}
.tw{overflow-x:auto}table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:8px 10px;border-bottom:1px solid var(--line);vertical-align:middle}
th{font-size:11px;color:var(--mute);text-transform:uppercase;letter-spacing:.5px;background:#F8FAFC}
td.mono,.mono{font-variant-numeric:tabular-nums;font-family:ui-monospace,SFMono-Regular,Menlo,monospace}
tr.on td{background:#FFF7ED}
.tag{display:inline-block;padding:1px 8px;border-radius:999px;font-size:11.5px;font-weight:700;background:#E2E8F0;color:#334155}
.tag.green{background:#DCFCE7;color:#166534}.tag.red{background:#FEE2E2;color:#991B1B}.tag.blue{background:#DBEAFE;color:var(--blue)}
.methods{display:flex;gap:10px;flex-wrap:wrap;margin:6px 0 4px}.methods label{display:flex;gap:8px;align-items:flex-start;border:1px solid var(--line);border-radius:12px;padding:10px 12px;flex:1;min-width:240px;cursor:pointer;font-weight:500}
.methods input{margin-top:3px;accent-color:var(--red)}.methods b{display:block}
.t-in{width:110px;padding:6px 8px;margin:0}.sugg{color:var(--mute);font-size:12px}
input[type=checkbox]{width:18px;height:18px;accent-color:var(--red)}
@media (max-width:640px){.hm{display:none}main{padding:14px 10px 50px}.card{padding:14px}th,td{padding:7px 6px}.t-in{width:88px}header h1{font-size:15px}}
#map{height:340px;border-radius:12px;margin:8px 0}
.savebar{border-top:1px solid var(--line);padding:14px 0 0;margin-top:14px;display:flex;gap:12px;align-items:center;flex-wrap:wrap}
</style>
</head>
<body>
<header><a href="index.php"><img src="uploads/rallyhublogo.png" alt="Rally Hub"></a><h1>Blocked stage · notional times</h1><div class="sp"></div><a href="control_centre.php">&larr; Control Centre</a></header>
<main>
<?php if ($message): ?><div class="msg"><?= h($message) ?></div><?php endif; ?>
<?php if ($error): ?><div class="err"><?= h($error) ?></div><?php endif; ?>

<div class="card">
  <h2>Event and stage</h2>
  <form method="get" class="row">
    <div><label>Event<select name="event_id" onchange="this.form.section_id.value='';this.form.submit()">
      <?php foreach ($events as $e): ?><option value="<?= (int)$e['id'] ?>" <?= (int)$e['id'] === $eventId ? 'selected' : '' ?>><?= h($e['event_name']) ?> · <?= h($e['event_date']) ?></option><?php endforeach; ?>
    </select></label></div>
    <div><label>Stage<select name="section_id" onchange="this.form.submit()">
      <?php foreach ($sections as $s): ?><option value="<?= (int)$s['id'] ?>" <?= (int)$s['id'] === $sectionId ? 'selected' : '' ?>><?= h($s['section_code']) ?> <?= h($s['section_name']) ?> · <?= h($s['distance_km']) ?> km</option><?php endforeach; ?>
    </select></label></div>
  </form>
  <?php if (!$sections): ?><p class="warn">This event has no stages (cancelled stages are not listed: they do not count in the results).</p><?php endif; ?>
</div>

<?php if ($section): ?>
<form method="post" id="nf">
<input type="hidden" name="token" value="<?= h($token) ?>">
<div class="card">
  <h2>1 · Crews affected</h2>
  <p class="hint">Tick every crew that was stopped or held up. Each one gets a notional time for the <b>whole stage</b>. A notional time replaces any other time of that crew on this stage (tracker, marshal app or manual). Crews you do not tick keep their own time and are used to work out the suggestion.</p>
  <?php if ($unlisted): ?><p class="warn">Car(s) <?= h(implode(', ', array_map(fn($c) => "#$c", $unlisted))) ?> have a marshal-app time but are not on the entry list (Cars/Crews), so they cannot get a notional time until they are added there.</p><?php endif; ?>
  <div class="methods">
    <label><input type="radio" name="method" value="fastest" checked><span><b>Fastest time</b><span class="sugg">The fastest stage time of the crews who finished.</span></span></label>
    <label><input type="radio" name="method" value="class"><span><b>Fastest time in the crew's class</b><span class="sugg">The fastest finisher in the same class. If nobody in that class finished, the overall fastest.</span></span></label>
  </div>
  <p class="hint">The Clerk of the Course decides. To give a crew a different time, type it in its box (m:ss.s, for example 3:12.5). A crew that already has a notional time shows it in its box; clear the box to use the suggestion.</p>
  <div class="tw"><table>
    <thead><tr><th><input type="checkbox" id="all" title="Tick all"></th><th>Car</th><th>Crew</th><th class="hm">Class</th><th>On this stage now</th><th>Notional time</th></tr></thead>
    <tbody>
    <?php foreach ($crews as $c): ?>
      <tr data-id="<?= $c['id'] ?>">
        <td><input type="checkbox" name="crew[]" value="<?= $c['id'] ?>" class="pick" <?= $c['state'] === 'notional' ? 'checked' : '' ?>></td>
        <td><b>#<?= h($c['car']) ?></b></td>
        <td><?= h($c['name']) ?><?= $c['co'] ? '<br><span class="sugg">' . h($c['co']) . '</span>' : '' ?></td>
        <td class="hm"><?= h($c['cls']) ?></td>
        <td><?php
          if ($c['state'] === 'time') echo '<span class="mono">' . fmt_t($c['t']) . '</span> <span class="tag green">' . h($srcName[$c['src']] ?? $c['src']) . '</span>';
          elseif ($c['state'] === 'notional') echo '<span class="mono">' . fmt_t($c['t']) . '</span> <span class="tag blue">notional</span>';
          elseif ($c['state'] === 'none') echo '<span class="sugg">no time</span>';
          else echo '<span class="tag red">' . h(strtoupper($c['state'])) . '</span>';
        ?></td>
        <td><input type="text" class="t-in mono" name="time[<?= $c['id'] ?>]" inputmode="decimal" placeholder="—" value="<?= $c['state'] === 'notional' ? h(fmt_t($c['t'])) : '' ?>" disabled> <span class="sugg" id="s<?= $c['id'] ?>"></span></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</div>

<div class="card">
  <h2>2 · Where the road was blocked (record only)</h2>
  <p class="hint">Optional. Click the map where the stage was blocked. This is kept with the notional times as a record; it does not change the times.<?= empty($section['route_waypoints']) ? ' This stage has no route line, so the km is a straight line from the start and only approximate: correct it if you know the road km.' : ' The km is measured along the stage route.' ?></p>
  <div id="map"></div>
  <div class="row">
    <div><label>Km from the start<input type="number" step="0.01" min="0" name="blockage_km" id="bkm"></label></div>
    <div><label>Latitude<input type="text" name="blockage_lat" id="blat" readonly></label></div>
    <div><label>Longitude<input type="text" name="blockage_lng" id="blng" readonly></label></div>
  </div>
  <label style="margin-top:10px">Reason<textarea name="reason" placeholder="e.g. Stage stopped at 14:32 after car #12 went off and blocked the road at km 8.4"><?= h($lastReason) ?></textarea></label>
  <div class="savebar">
    <button type="submit" name="save_notional" value="1" id="save" disabled>Save notional times</button>
    <span class="sugg" id="count">No crew ticked.</span>
  </div>
</div>
</form>

<div class="card">
  <h2>Notional times on <?= h($section['section_code']) ?></h2>
  <?php if (!$existing): ?><p class="hint">None yet.</p><?php else: ?>
  <div class="tw"><table>
    <thead><tr><th>Car</th><th>Crew</th><th>Time</th><th>Why</th><th>Blocked at</th><th>Saved</th><th></th></tr></thead>
    <tbody><?php foreach ($existing as $n): ?>
      <tr><td><b>#<?= h($n['car_number']) ?></b></td><td><?= h($n['driver_name']) ?></td><td class="mono"><?= fmt_t($n['total_seconds']) ?></td>
        <td style="max-width:420px"><?= h($n['notional_reason']) ?></td>
        <td class="mono"><?= $n['blockage_km'] !== null ? h(number_format((float)$n['blockage_km'], 2)) . ' km' : '—' ?></td>
        <td class="sugg"><?= h(substr((string)$n['created_at'], 0, 16)) ?></td>
        <td><form method="post" onsubmit="return confirm('Remove the notional time of car #<?= h($n['car_number']) ?>?')"><input type="hidden" name="token" value="<?= h($token) ?>"><input type="hidden" name="remove_id" value="<?= (int)$n['id'] ?>"><button class="sec sm">Remove</button></form></td></tr>
    <?php endforeach; ?></tbody>
  </table></div>
  <?php endif; ?>
</div>
<?php endif; ?>
</main>

<?php if ($section): ?>
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script>
const CREWS = <?= json_encode(array_map(fn($c) => ['id' => $c['id'], 'car' => $c['car'], 'cls' => $c['cls'], 't' => $c['state'] === 'time' ? $c['t'] : 0], $crews)) ?>;
const STAGE = <?= json_encode(['a' => [(float)($section['start_lat'] ?? 0), (float)($section['start_lng'] ?? 0)], 'b' => [(float)($section['end_lat'] ?? 0), (float)($section['end_lng'] ?? 0)], 'km' => (float)($section['distance_km'] ?? 0), 'route' => (string)($section['route_waypoints'] ?? '')]) ?>;
const fmt = s => { if (!s) return '—'; s = Math.round(s * 10) / 10; const m = Math.floor(s / 60); return m + ':' + (s - m * 60).toFixed(1).padStart(4, '0'); };
const picks = [...document.querySelectorAll('.pick')];
function picked() { return new Set(picks.filter(p => p.checked).map(p => +p.value)); }
function refresh() {
  const on = picked(), method = document.querySelector('input[name=method]:checked').value;
  const fin = CREWS.filter(c => c.t > 0 && !on.has(c.id)).sort((a, b) => a.t - b.t);
  let missing = 0;
  CREWS.forEach(c => {
    const row = document.querySelector('tr[data-id="' + c.id + '"]'), inp = row.querySelector('.t-in'), s = document.getElementById('s' + c.id);
    const isOn = on.has(c.id); row.classList.toggle('on', isOn); inp.disabled = !isOn;
    if (!isOn) { s.textContent = ''; inp.placeholder = '—'; return; }
    let ref = method === 'class' ? fin.find(f => f.cls && f.cls === c.cls) : null, note = ref ? 'fastest in ' + c.cls : 'fastest';
    if (!ref) ref = fin[0];
    if (ref) { inp.placeholder = fmt(ref.t); s.textContent = note + ': #' + ref.car; }
    else { inp.placeholder = 'type a time'; s.textContent = 'nobody finished yet'; if (!inp.value.trim()) missing++; }
  });
  document.getElementById('save').disabled = !on.size;
  document.getElementById('count').textContent = on.size ? on.size + ' crew(s) ticked. ' + (missing ? missing + ' still need a time typed in.' : 'Empty boxes use the suggested time.') : 'No crew ticked.';
}
picks.forEach(p => p.addEventListener('change', refresh));
document.querySelectorAll('input[name=method]').forEach(p => p.addEventListener('change', refresh));
document.getElementById('all').addEventListener('change', e => { picks.forEach(p => p.checked = e.target.checked); refresh(); });
refresh();

// Map: the stage, and a click marks the blockage (km along the route when the stage has one)
function decode(str) { const pts = []; let i = 0, lat = 0, lng = 0; while (i < str.length) { for (const k of [0, 1]) { let b, sh = 0, r = 0; do { b = str.charCodeAt(i++) - 63; r |= (b & 31) << sh; sh += 5; } while (b >= 32); const d = (r & 1) ? ~(r >> 1) : (r >> 1); if (k) lng += d; else lat += d; } pts.push([lat / 1e5, lng / 1e5]); } return pts; }
function hav(a, b) { const R = 6371, t = Math.PI / 180, dl = (b[0] - a[0]) * t, dn = (b[1] - a[1]) * t; const x = Math.sin(dl / 2) ** 2 + Math.cos(a[0] * t) * Math.cos(b[0] * t) * Math.sin(dn / 2) ** 2; return R * 2 * Math.atan2(Math.sqrt(x), Math.sqrt(1 - x)); }
let route = []; try { if (STAGE.route) route = decode(STAGE.route); } catch (e) { route = []; }
const okA = STAGE.a[0] && STAGE.a[1];
if (window.L && (okA || route.length)) {
  const map = L.map('map'); L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; OpenStreetMap' }).addTo(map);
  const line = route.length > 1 ? route : [STAGE.a, STAGE.b].filter(p => p[0] && p[1]);
  if (line.length > 1) { L.polyline(line, { color: '#E10600', weight: 4 }).addTo(map); map.fitBounds(line, { padding: [20, 20] }); } else map.setView(line[0], 14);
  if (okA) L.marker(STAGE.a, { title: 'Start' }).addTo(map).bindTooltip('Start');
  let mk = null;
  map.on('click', e => {
    const p = [e.latlng.lat, e.latlng.lng]; let km;
    if (route.length > 1) { let best = 1e9, acc = 0; km = 0; for (let i = 0; i < route.length; i++) { if (i) acc += hav(route[i - 1], route[i]); const d = hav(route[i], p); if (d < best) { best = d; km = acc; } } }
    else km = Math.min(hav(STAGE.a, p), STAGE.km || 1e9);
    if (mk) mk.setLatLng(e.latlng); else mk = L.circleMarker(e.latlng, { radius: 9, color: '#0B1530', fillColor: '#F59E0B', fillOpacity: 1 }).addTo(map);
    document.getElementById('bkm').value = km.toFixed(2); document.getElementById('blat').value = p[0].toFixed(6); document.getElementById('blng').value = p[1].toFixed(6);
  });
} else document.getElementById('map').outerHTML = '<p class="warn">This stage has no start point or route on the map. Type the km if you know it.</p>';
</script>
<?php endif; ?>
</body>
</html>
