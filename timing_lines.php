<?php
/**
 * timing_lines.php: draw each stage's start line and flying-finish line for GPS line timing.
 * A line is two points, one at each edge of the road. The tracker server times a car by the
 * moment its path crosses the finish line (tracker_timing_lib.php).
 * Who: admin, organiser, Clerk of the Course.
 */
require_once 'config/database.php';
if (session_status() === PHP_SESSION_NONE) session_start();
if (empty($_SESSION['logged_in']) || !in_array($_SESSION['role'] ?? '', ['admin', 'organiser', 'coc'], true)) { header('Location: login.php'); exit; }
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
require_once __DIR__ . '/tracker_timing_lib.php';
date_default_timezone_set('Africa/Kampala');
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
$CSRF = $_SESSION['csrf'];
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

$ready = rtl_schema_ready($pdo);
$msg = ''; $err = '';
$FIELDS = ['ff_lat1', 'ff_lng1', 'ff_lat2', 'ff_lng2', 'sl_lat1', 'sl_lng1', 'sl_lat2', 'sl_lng2'];

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($CSRF, (string)($_POST['csrf'] ?? ''))) { http_response_code(400); exit('Session expired: reload the page.'); }
    $sid = (int)($_POST['section_id'] ?? 0);
    $vals = [];
    foreach ($FIELDS as $f) {
        $v = trim((string)($_POST[$f] ?? ''));
        if ($v === '') { $vals[$f] = null; continue; }
        if (!is_numeric($v)) { $err = "Not a number: $f = " . h($v); break; }
        $v = (float)$v;
        if ((strpos($f, 'lat') !== false && abs($v) > 90) || abs($v) > 180) { $err = "Out of range: $f"; break; }
        $vals[$f] = $v;
    }
    foreach (['ff_', 'sl_'] as $p) {   // a line needs both of its points, or none
        $set = array_filter([$vals[$p . 'lat1'] ?? null, $vals[$p . 'lng1'] ?? null, $vals[$p . 'lat2'] ?? null, $vals[$p . 'lng2'] ?? null], function ($x) { return $x !== null; });
        if ($set && count($set) < 4) $err = ($p === 'ff_' ? 'Finish' : 'Start') . ' line: give both road edges (2 points) or clear it.';
    }
    $margin = max(0, min(50, (int)($_POST['line_margin_m'] ?? 10)));
    $ws = trim((string)($_POST['window_start'] ?? '')); $we = trim((string)($_POST['window_end'] ?? ''));
    $ws = $ws === '' ? null : date('Y-m-d H:i:s', strtotime(str_replace('T', ' ', $ws)));
    $we = $we === '' ? null : date('Y-m-d H:i:s', strtotime(str_replace('T', ' ', $we)));
    if (!$err && $sid) {
        $sets = implode(', ', array_map(function ($f) { return "$f = ?"; }, $FIELDS));
        $pdo->prepare("UPDATE rally_sections SET $sets, line_margin_m = ?, window_start = ?, window_end = ? WHERE id = ?")
            ->execute(array_merge(array_values($vals), [$margin, $ws, $we, $sid]));
        $msg = 'Saved. The tracker server uses the new lines within 30 seconds.';
    }
}

$events = $pdo->query("SELECT id, event_name, event_date FROM rally_events ORDER BY event_date DESC, id DESC")->fetchAll(PDO::FETCH_ASSOC);
$eid = (int)($_GET['event_id'] ?? ($_POST['event_id'] ?? ($events[0]['id'] ?? 0)));
$sections = [];
if ($eid) {
    $q = $pdo->prepare("SELECT * FROM rally_sections WHERE event_id = ? ORDER BY day_number, sort_order, section_code, id");
    $q->execute([$eid]); $sections = $q->fetchAll(PDO::FETCH_ASSOC);
}
$sid = (int)($_GET['section_id'] ?? ($_POST['section_id'] ?? ($sections[0]['id'] ?? 0)));
$sec = null; foreach ($sections as $s) if ((int)$s['id'] === $sid) $sec = $s;
$route = $sec && !empty($sec['route_waypoints']) ? json_decode($sec['route_waypoints'], true) : [];
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Timing lines · Rally Hub</title>
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.7.1/dist/leaflet.css">
<style>
body{font-family:Arial,Helvetica,sans-serif;margin:0;background:#f4f5f7;color:#141820}
header{background:#141820;color:#fff;padding:12px 18px;display:flex;gap:16px;align-items:center;flex-wrap:wrap}
header a{color:#fff}
main{max-width:1200px;margin:0 auto;padding:16px}
.card{background:#fff;border-radius:10px;padding:14px 16px;margin-bottom:14px;box-shadow:0 1px 6px rgba(0,0,0,.06)}
.grid{display:grid;grid-template-columns:1fr 360px;gap:14px}
@media(max-width:900px){.grid{grid-template-columns:1fr}}
#map{height:560px;border-radius:10px}
table{border-collapse:collapse;width:100%;font-size:14px}td,th{border-bottom:1px solid #e5e7eb;padding:6px 8px;text-align:left}
.ok{color:#0a7a3e;font-weight:bold}.no{color:#b5101f}
.btn{display:inline-block;border:0;border-radius:6px;padding:7px 11px;margin:2px 0;cursor:pointer;font-size:13px;background:#e5e7eb}
.btn.on{outline:3px solid #E8192C}.btn.red{background:#E8192C;color:#fff}.btn.blue{background:#1d4ed8;color:#fff}.btn.green{background:#0a7a3e;color:#fff}
input[type=text],input[type=number],input[type=datetime-local],select{width:100%;box-sizing:border-box;padding:6px;border:1px solid #cbd0d8;border-radius:6px;font-size:13px}
.pair{display:grid;grid-template-columns:1fr 1fr;gap:6px}
.msg{background:#e8f6ee;border:1px solid #0a7a3e;padding:10px;border-radius:8px}.err{background:#fff4f4;border:1px solid #b5101f;padding:10px;border-radius:8px}
small,.help{color:#555;font-size:12px}
h3{margin:12px 0 6px;font-size:15px}
</style></head><body>
<header><strong>Rally Hub · GPS timing lines</strong><a href="index.php">Dashboard</a><a href="time_entry.php">Time entry</a></header>
<main>
<?php if (!$ready): ?>
  <div class="card err"><b>GPS line timing is not set up yet.</b> On the server run:<br>
  <code>cd /var/www/html && php tools/tracker_timing_setup.php --apply && systemctl restart teltonika.service</code></div>
<?php else: ?>
<?php if ($msg): ?><div class="card msg"><?= h($msg) ?></div><?php endif; ?>
<?php if ($err): ?><div class="card err"><?= $err ?></div><?php endif; ?>
<div class="card">
  <form method="get" style="display:flex;gap:10px;flex-wrap:wrap;align-items:end">
    <label style="min-width:280px">Event<br><select name="event_id" onchange="this.form.submit()">
      <?php foreach ($events as $e): ?><option value="<?= (int)$e['id'] ?>" <?= (int)$e['id'] === $eid ? 'selected' : '' ?>><?= h($e['event_name']) ?> (<?= h($e['event_date']) ?>)</option><?php endforeach; ?>
    </select></label>
  </form>
  <table style="margin-top:10px"><tr><th>Stage</th><th>Status</th><th>Finish line</th><th>Start line</th><th></th></tr>
  <?php foreach ($sections as $s): $hasF = rtl_has_line($s, 'ff_'); $hasS = rtl_has_line($s, 'sl_'); ?>
    <tr<?= (int)$s['id'] === $sid ? ' style="background:#fff7d6"' : '' ?>>
      <td><b><?= h($s['section_code']) ?></b> <?= h($s['section_name']) ?></td><td><?= h($s['status']) ?></td>
      <td class="<?= $hasF ? 'ok' : 'no' ?>"><?= $hasF ? round(rtl_dist($s['ff_lat1'], $s['ff_lng1'], $s['ff_lat2'], $s['ff_lng2'])) . ' m line' : 'not drawn (finish circle used)' ?></td>
      <td class="<?= $hasS ? 'ok' : 'no' ?>"><?= $hasS ? round(rtl_dist($s['sl_lat1'], $s['sl_lng1'], $s['sl_lat2'], $s['sl_lng2'])) . ' m line' : 'not drawn (start circle used)' ?></td>
      <td><a href="?event_id=<?= $eid ?>&section_id=<?= (int)$s['id'] ?>">Edit lines</a></td></tr>
  <?php endforeach; ?>
  </table>
</div>

<?php if ($sec): ?>
<div class="grid">
  <div class="card"><div id="map"></div>
    <p class="help">Choose a point button on the right, then click the map at that edge of the road. Points can be dragged.
    Use the satellite view to see the road edges. For the best result, stand at each road edge on the day with a phone GPS and type the coordinates.</p></div>
  <div class="card">
    <form method="post" id="f">
      <input type="hidden" name="csrf" value="<?= h($CSRF) ?>"><input type="hidden" name="event_id" value="<?= $eid ?>"><input type="hidden" name="section_id" value="<?= $sid ?>">
      <h3 style="margin-top:0"><?= h($sec['section_code'] . ' ' . $sec['section_name']) ?></h3>
      <h3>Flying-finish line <small>(at the finish board)</small></h3>
      <button type="button" class="btn" data-pt="ff1">Set road edge 1</button> <button type="button" class="btn" data-pt="ff2">Set road edge 2</button>
      <div class="pair"><input type="text" name="ff_lat1" placeholder="edge 1 latitude" value="<?= h($sec['ff_lat1']) ?>"><input type="text" name="ff_lng1" placeholder="edge 1 longitude" value="<?= h($sec['ff_lng1']) ?>"></div>
      <div class="pair" style="margin-top:4px"><input type="text" name="ff_lat2" placeholder="edge 2 latitude" value="<?= h($sec['ff_lat2']) ?>"><input type="text" name="ff_lng2" placeholder="edge 2 longitude" value="<?= h($sec['ff_lng2']) ?>"></div>
      <button type="button" class="btn blue" id="autoFF">Draw across the road at the finish point</button>
      <button type="button" class="btn" data-clear="ff">Clear</button>
      <h3>Start line <small>(GPS start if no marshal time, and jump starts)</small></h3>
      <button type="button" class="btn" data-pt="sl1">Set road edge 1</button> <button type="button" class="btn" data-pt="sl2">Set road edge 2</button>
      <div class="pair"><input type="text" name="sl_lat1" placeholder="edge 1 latitude" value="<?= h($sec['sl_lat1']) ?>"><input type="text" name="sl_lng1" placeholder="edge 1 longitude" value="<?= h($sec['sl_lng1']) ?>"></div>
      <div class="pair" style="margin-top:4px"><input type="text" name="sl_lat2" placeholder="edge 2 latitude" value="<?= h($sec['sl_lat2']) ?>"><input type="text" name="sl_lng2" placeholder="edge 2 longitude" value="<?= h($sec['sl_lng2']) ?>"></div>
      <button type="button" class="btn blue" id="autoSL">Draw across the road at the start point</button>
      <button type="button" class="btn" data-clear="sl">Clear</button>
      <h3>Settings</h3>
      <label>Road width for the automatic line (m)<input type="number" id="width" value="20" min="6" max="60"></label>
      <label>Extra length at each end for GPS error (m)<input type="number" name="line_margin_m" value="<?= h($sec['line_margin_m'] ?? 10) ?>" min="0" max="50"></label>
      <label>Only time between (optional: use when stages share a road)<input type="datetime-local" name="window_start" value="<?= $sec['window_start'] ? h(str_replace(' ', 'T', substr($sec['window_start'], 0, 16))) : '' ?>"></label>
      <label>and<input type="datetime-local" name="window_end" value="<?= $sec['window_end'] ? h(str_replace(' ', 'T', substr($sec['window_end'], 0, 16))) : '' ?>"></label>
      <p><button class="btn green" type="submit">Save lines</button></p>
      <p class="help">Times use the official start from the marshal app and the moment the car crosses the finish line. A marshal-app finish time stays the official time; the GPS time fills gaps and checks it.</p>
    </form>
  </div>
</div>
<script src="https://unpkg.com/leaflet@1.7.1/dist/leaflet.js"></script>
<script>
(function(){
  var S = <?= json_encode(['start' => [$sec['start_lat'], $sec['start_lng']], 'end' => [$sec['end_lat'], $sec['end_lng']], 'route' => $route]) ?>;
  var f = document.getElementById('f');
  var centre = S.end[0] ? S.end : (S.start[0] ? S.start : [0.3476, 32.5825]);
  var map = L.map('map').setView(centre, 17);
  var osm = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {maxZoom: 20, attribution: '© OpenStreetMap'});
  var sat = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', {maxZoom: 20, attribution: 'Imagery © Esri'}).addTo(map);
  L.control.layers({'Satellite': sat, 'Map': osm}).addTo(map);
  var route = (S.route || []).map(function(p){ return [p.lat, p.lng]; });
  if (route.length) L.polyline(route, {color: '#ffd400', weight: 3}).addTo(map);
  if (S.start[0]) L.circleMarker(S.start, {radius: 7, color: '#0a7a3e'}).addTo(map).bindTooltip('Start point');
  if (S.end[0]) L.circleMarker(S.end, {radius: 7, color: '#E8192C'}).addTo(map).bindTooltip('Finish point');

  var marks = {}, lines = {}, active = null;
  function inp(n){ return f.elements[n]; }
  function get(k){ var p = k.slice(0, 2), i = k.slice(2); var la = parseFloat(inp(p + '_lat' + i).value), ln = parseFloat(inp(p + '_lng' + i).value); return isNaN(la) || isNaN(ln) ? null : [la, ln]; }
  function set(k, ll){ var p = k.slice(0, 2), i = k.slice(2); inp(p + '_lat' + i).value = ll ? ll[0].toFixed(7) : ''; inp(p + '_lng' + i).value = ll ? ll[1].toFixed(7) : ''; draw(); }
  function draw(){
    ['ff1', 'ff2', 'sl1', 'sl2'].forEach(function(k){
      var ll = get(k), col = k[0] === 'f' ? '#E8192C' : '#0a7a3e';
      if (marks[k]) { map.removeLayer(marks[k]); delete marks[k]; }
      if (ll) { marks[k] = L.marker(ll, {draggable: true, title: k}).addTo(map).bindTooltip((k[0] === 'f' ? 'Finish' : 'Start') + ' edge ' + k[2], {permanent: true, direction: 'top'});
                marks[k].on('dragend', function(e){ var p = e.target.getLatLng(); set(k, [p.lat, p.lng]); }); }
    });
    ['ff', 'sl'].forEach(function(p){
      if (lines[p]) { map.removeLayer(lines[p]); delete lines[p]; }
      var a = get(p + '1'), b = get(p + '2');
      if (a && b) lines[p] = L.polyline([a, b], {color: p === 'ff' ? '#E8192C' : '#0a7a3e', weight: 5}).addTo(map).bindTooltip(Math.round(map.distance(a, b)) + ' m');
    });
  }
  document.querySelectorAll('[data-pt]').forEach(function(b){ b.onclick = function(){ document.querySelectorAll('[data-pt]').forEach(function(x){ x.classList.remove('on'); }); active = b.dataset.pt; b.classList.add('on'); }; });
  document.querySelectorAll('[data-clear]').forEach(function(b){ b.onclick = function(){ set(b.dataset.clear + '1', null); set(b.dataset.clear + '2', null); }; });
  map.on('click', function(e){ if (!active) return; set(active, [e.latlng.lat, e.latlng.lng]); var nxt = {ff1: 'ff2', sl1: 'sl2'}[active]; document.querySelectorAll('[data-pt]').forEach(function(x){ x.classList.remove('on'); }); active = null; if (nxt) document.querySelector('[data-pt="' + nxt + '"]').click(); });
  ['ff_lat1','ff_lng1','ff_lat2','ff_lng2','sl_lat1','sl_lng1','sl_lat2','sl_lng2'].forEach(function(n){ inp(n).addEventListener('change', draw); });

  // a line at right angles to the road, through the finish (or start) point; road direction from the stage route
  function auto(p, pt){
    if (!pt || !pt[0]) { alert('This stage has no ' + (p === 'ff' ? 'finish' : 'start') + ' point. Click the two road edges instead.'); return; }
    if (route.length < 2) { alert('This stage has no route drawn, so the road direction is unknown. Click the two road edges instead.'); return; }
    var best = 0, bd = 1e18;
    route.forEach(function(r, i){ var d = map.distance(r, pt); if (d < bd) { bd = d; best = i; } });
    var a = route[Math.max(0, best - 1)], b = route[Math.min(route.length - 1, best + 1)];
    var k = Math.cos(pt[0] * Math.PI / 180), dx = (b[1] - a[1]) * k, dy = b[0] - a[0], len = Math.sqrt(dx * dx + dy * dy);
    if (!len) { alert('Could not work out the road direction here.'); return; }
    var half = (parseFloat(document.getElementById('width').value) || 20) / 2, m = half / 111320;
    var nx = -dy / len, ny = dx / len;                  // unit vector across the road
    set(p + '1', [pt[0] + ny * m, pt[1] + nx * m / k]);
    set(p + '2', [pt[0] - ny * m, pt[1] - nx * m / k]);
    map.setView(pt, 18);
  }
  document.getElementById('autoFF').onclick = function(){ auto('ff', S.end); };
  document.getElementById('autoSL').onclick = function(){ auto('sl', S.start); };
  draw();
  var all = []; ['ff1','ff2','sl1','sl2'].forEach(function(k){ var ll = get(k); if (ll) all.push(ll); });
  if (all.length) map.fitBounds(L.latLngBounds(all).pad(1.5));
})();
</script>
<?php endif; ?>
<?php endif; ?>
</main></body></html>
