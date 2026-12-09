<?php
/**
 * spectators.php — public spectator guide (no login).
 *
 *   spectators.php            the event running now, else the next rally by date
 *   spectators.php?event=14   a specific event
 *
 * Shows the stage routes, the official viewing points, spectator access roads, parking,
 * the service park, and when the first car is due on each stage.
 * Spectator layers come from kml/spectators/<event>.kml (Google My Maps export: points,
 * lines and areas). Stage routes come from the stages themselves (tools/set_stage_route.php).
 * No live car positions, alerts or crew data are shown here.
 */
require_once __DIR__ . '/rh_db.php';
$pdo = rh_new_pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
header('Cache-Control: public, max-age=60');

// ── Event: ?event=ID, else running now, else the next rally by date, else the newest ──
$events = $pdo->query("SELECT id, event_name, event_date, status, location FROM rally_events ORDER BY event_date DESC")->fetchAll();
$ev = null; $want = (int)($_GET['event'] ?? 0);
foreach ($events as $e) if ((int)$e['id'] === $want) { $ev = $e; break; }
if (!$ev) foreach ($events as $e) if (in_array(strtolower((string)$e['status']), ['active', 'live', 'running', 'ongoing', 'in_progress'], true)) { $ev = $e; break; }
if (!$ev) { $from = date('Y-m-d', strtotime('-2 days'));
    foreach ($events as $e) { if (in_array(strtolower((string)$e['status']), ['done', 'completed', 'finished', 'cancelled', 'canceled', 'archived'], true)) continue;
        if ((string)$e['event_date'] >= $from && (!$ev || (string)$e['event_date'] < (string)$ev['event_date'])) $ev = $e; } }
if (!$ev && $events) $ev = $events[0];
$eid = $ev ? (int)$ev['id'] : 0;

require_once __DIR__ . '/rh_spectator_lib.php';
['stages' => $stages, 'routes' => $routes, 'spots' => $spots, 'lines' => $lines, 'areas' => $areas] = rh_spectator_data($pdo, $eid);
$byCode = []; foreach ($stages as $s) $byCode[$s['section_code']] = $s;
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES);
$day = fn($d) => $d ? date('D j M', strtotime($d)) : '';
$data = ['routes' => $routes, 'spots' => $spots, 'lines' => $lines, 'areas' => $areas];
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Spectator Guide — <?= $h($ev['event_name'] ?? 'Rally Hub') ?></title>
<meta name="description" content="Official viewing points, access roads, parking and stage times for spectators.">
<link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.min.css">
<style>
:root{--bg:#f4f5f7;--card:#fff;--ink:#16181d;--mut:#5d6472;--line:#e2e5ea;--red:#c62828;--yel:#f2b705;--grn:#1f8a4c;--blu:#1565c0}
@media (prefers-color-scheme:dark){:root{--bg:#111317;--card:#1a1d23;--ink:#eceef2;--mut:#9aa2b1;--line:#2a2e37}}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--ink);font:15px/1.45 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}
header{background:#111;color:#fff;padding:14px 16px}header h1{margin:0;font-size:18px;letter-spacing:.2px}header p{margin:2px 0 0;color:#c9ced8;font-size:13px}
#map{height:58vh;min-height:320px;border-bottom:1px solid var(--line)}
main{max-width:900px;margin:0 auto;padding:14px 16px 40px}
h2{font-size:16px;margin:22px 0 10px}
.chips{display:flex;flex-wrap:wrap;gap:6px;margin-top:12px}
.chip{display:inline-flex;align-items:center;gap:6px;border:1px solid var(--line);background:var(--card);color:var(--ink);border-radius:999px;padding:6px 11px;font-size:13px;cursor:pointer}
.chip.off{opacity:.45}.sw{width:12px;height:12px;border-radius:3px;display:inline-block}
.card{background:var(--card);border:1px solid var(--line);border-radius:10px;padding:12px 14px;margin-bottom:10px}
.spot{display:flex;gap:12px;align-items:flex-start}.spot .ic{flex:0 0 34px;height:34px;border-radius:50%;display:grid;place-items:center;font-weight:700;color:#111;background:var(--yel)}
.spot b{display:block}.spot .m{color:var(--mut);font-size:13px}.spot .act{margin-top:8px;display:flex;gap:8px;flex-wrap:wrap}
.btn{border:0;border-radius:8px;padding:7px 12px;font-size:13px;font-weight:600;text-decoration:none;cursor:pointer;background:var(--blu);color:#fff}.btn.g{background:transparent;color:var(--ink);border:1px solid var(--line)}
table{width:100%;border-collapse:collapse;background:var(--card);border:1px solid var(--line);border-radius:10px;overflow:hidden}
th,td{padding:9px 10px;border-bottom:1px solid var(--line);text-align:left;font-size:14px}th{font-size:12px;color:var(--mut);text-transform:uppercase;letter-spacing:.4px}
td.t{font-variant-numeric:tabular-nums;font-weight:700;white-space:nowrap}tr:last-child td{border-bottom:0}
.safety li{margin:4px 0}.note{color:var(--mut);font-size:13px}
.loc{position:absolute;z-index:500;right:10px;top:10px;background:#fff;color:#111;border:1px solid #ccc;border-radius:8px;padding:7px 10px;font-weight:600;font-size:13px;cursor:pointer}
.lbl{background:transparent;border:0;box-shadow:none;font-weight:700;color:#111;text-shadow:0 0 3px #fff,0 0 3px #fff}
@media (max-width:560px){th:nth-child(3),td:nth-child(3){display:none}}
</style>
</head>
<body>
<header>
  <h1><?= $h($ev['event_name'] ?? 'Rally') ?> — Spectator Guide</h1>
  <p><?= $ev ? $h($day($ev['event_date'])) . ($ev['location'] ? ' · ' . $h($ev['location']) : '') : 'No event' ?> · Watch only from official viewing points</p>
</header>
<div style="position:relative"><div id="map"></div><button class="loc" id="locBtn" type="button">📍 Where am I?</button></div>
<main>
  <div class="chips" id="chips">
    <button class="chip" data-l="stages"><span class="sw" style="background:var(--red)"></span>Stages (cars racing)</button>
    <button class="chip" data-l="view"><span class="sw" style="background:var(--yel)"></span>Viewing points</button>
    <button class="chip" data-l="roads"><span class="sw" style="background:var(--grn)"></span>Spectator roads</button>
    <button class="chip" data-l="parking"><span class="sw" style="background:#1565c0"></span>Parking</button>
    <button class="chip" data-l="service"><span class="sw" style="background:#7b1fa2"></span>Service park</button>
  </div>

  <h2>Viewing points</h2>
  <?php $vs = array_filter($spots, fn($s) => $s['kind'] === 'view'); if (!$vs): ?><p class="note">Viewing points will be published here before the rally.</p><?php endif; ?>
  <?php $n = 0; foreach ($spots as $i => $sp): if ($sp['kind'] !== 'view') continue; $n++;
      $rs = array_map(fn($k) => $routes[$k], $sp['routes']); ?>
  <div class="card spot">
    <div class="ic"><?= $n ?></div>
    <div style="flex:1">
      <b><?= $h($sp['name']) ?></b>
      <?php if ($rs): ?><div class="m">Watch <?= $h(implode(' and ', array_map(fn($r) => implode(' · ', $r['codes']) . ' ' . $r['name'], $rs))) ?><?= $sp['km'] !== null ? ' · ' . ($sp['km'] < 1 ? round($sp['km'] * 1000) . ' m' : $sp['km'] . ' km') . ' from the stage road' : '' ?></div>
        <div class="m">First car: <?php $tt = []; foreach ($rs as $r) foreach ($r['codes'] as $c) if (!empty($byCode[$c]['due_time'])) $tt[$byCode[$c]['due_date'] . ' ' . $byCode[$c]['due_time'] . $c] = $c . ' ' . $day($byCode[$c]['due_date']) . ' ' . $byCode[$c]['due_time']; ksort($tt); echo $h($tt ? implode(' · ', $tt) : 'time to be confirmed'); ?></div>
      <?php endif; ?>
      <?php if ($sp['desc']): ?><div class="m"><?= $h($sp['desc']) ?></div><?php endif; ?>
      <div class="act">
        <a class="btn" target="_blank" rel="noopener" href="https://www.google.com/maps/dir/?api=1&destination=<?= $sp['lat'] ?>,<?= $sp['lng'] ?>">Directions</a>
        <button class="btn g" type="button" onclick="showSpot(<?= $i ?>)">Show on map</button>
      </div>
    </div>
  </div>
  <?php endforeach; ?>

  <h2>Stage times</h2>
  <table>
    <thead><tr><th>Stage</th><th>Name</th><th>Km</th><th>First car</th></tr></thead>
    <tbody>
    <?php foreach ($stages as $s): ?>
      <tr><td><b><?= $h($s['section_code']) ?></b></td><td><?= $h($s['section_name']) ?></td><td><?= $s['distance_km'] !== null ? number_format((float)$s['distance_km'], 2) : '' ?></td>
        <td class="t"><?= $s['due_time'] ? $h($day($s['due_date'])) . ' ' . $h($s['due_time']) : '—' ?></td></tr>
    <?php endforeach; if (!$stages): ?><tr><td colspan="4" class="note">The stage list will be published soon.</td></tr><?php endif; ?>
    </tbody>
  </table>
  <p class="note">Times are for the first car; the other cars follow, usually 2–3 minutes apart. Times can change on the day.</p>

  <?php $sv = array_filter($spots, fn($s) => $s['kind'] !== 'view'); if ($sv || $areas): ?>
  <h2>Service park &amp; facilities</h2>
  <div class="card"><?php $o = []; foreach ($areas as $a) $o[] = $a['name']; foreach ($sv as $s) $o[] = $s['name']; echo $h(implode(' · ', array_unique($o))); ?></div>
  <?php endif; ?>

  <h2>Stay safe</h2>
  <div class="card safety"><ul>
    <li>Watch only from the official viewing points. Never stand on the stage road, on the outside of a bend, or below the level of the road.</li>
    <li>Use the green spectator roads to reach a viewing point. <b>Never walk or drive on a stage</b> — it is closed and cars race on it at full speed.</li>
    <li>Arrive early: roads onto the stages close well before the first car.</li>
    <li>Keep children and animals close. Follow every instruction from marshals and police.</li>
    <li>If a red flag is shown or a car stops, stay where you are and let the marshals act.</li>
  </ul></div>
  <p class="note">Rally Hub · <a href="results_public.php" style="color:inherit">Live results</a></p>
</main>
<script src="https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.min.js"></script>
<script>
const D = <?= json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
const map = L.map('map', {zoomControl: true});
const street = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {maxZoom: 19, attribution: '© OpenStreetMap'});
const sat = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', {maxZoom: 19, attribution: 'Imagery © Esri'});
street.addTo(map); L.control.layers({'Map': street, 'Satellite': sat}, null, {position: 'bottomleft'}).addTo(map);
const G = {stages: L.layerGroup(), view: L.layerGroup(), roads: L.layerGroup(), parking: L.layerGroup(), service: L.layerGroup()};
const all = [];
const esc = s => String(s).replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
const badge = (txt, bg, fg) => L.divIcon({className: '', iconSize: [28, 28], iconAnchor: [14, 14],
  html: `<div style="width:28px;height:28px;border-radius:50%;background:${bg};color:${fg};border:2px solid #fff;box-shadow:0 1px 4px rgba(0,0,0,.4);display:grid;place-items:center;font:700 12px system-ui">${txt}</div>`});
D.routes.forEach(r => {
  const lbl = r.codes.join(' · ') + ' ' + r.name;
  L.polyline(r.pts, {color: '#fff', weight: 8, opacity: .8}).addTo(G.stages);
  L.polyline(r.pts, {color: '#c62828', weight: 5}).bindTooltip(esc(lbl) + ' — closed road, cars racing', {sticky: true}).addTo(G.stages);
  L.marker(r.pts[0], {icon: badge('S', '#1f8a4c', '#fff')}).bindPopup('<b>Start</b> ' + esc(lbl)).addTo(G.stages);
  L.marker(r.pts[r.pts.length - 1], {icon: badge('F', '#111', '#fff')}).bindPopup('<b>Finish</b> ' + esc(lbl)).addTo(G.stages);
  all.push(...r.pts);
});
D.lines.forEach(l => { L.polyline(l.pts, {color: '#1f8a4c', weight: 4, dashArray: '8 6'}).bindTooltip(esc(l.name) + ' (spectator access)', {sticky: true}).addTo(G.roads); all.push(...l.pts); });
D.areas.forEach(a => {
  const c = a.kind === 'parking' ? '#1565c0' : a.kind === 'service' ? '#7b1fa2' : '#f2b705';
  const g = a.kind === 'parking' ? G.parking : a.kind === 'view' ? G.view : G.service;
  L.polygon(a.pts, {color: c, weight: 2, fillOpacity: .25}).bindTooltip(esc(a.name), {sticky: true}).addTo(g);
  if (a.kind === 'parking') L.marker(a.pts[0], {icon: badge('P', '#1565c0', '#fff')}).bindPopup(esc(a.name)).addTo(g);
});
const spotMk = []; let vn = 0;
D.spots.forEach((s, i) => {
  const v = s.kind === 'view';
  const m = L.marker([s.lat, s.lng], {icon: v ? badge(++vn, '#f2b705', '#111') : badge('•', '#7b1fa2', '#fff')})
    .bindPopup(`<b>${esc(s.name)}</b><br><a target="_blank" rel="noopener" href="https://www.google.com/maps/dir/?api=1&destination=${s.lat},${s.lng}">Directions</a>`)
    .addTo(v ? G.view : G.service);
  spotMk[i] = m; all.push([s.lat, s.lng]);
});
Object.values(G).forEach(g => g.addTo(map));
// Fit to the spectator area; a stage far away (> 60 km, e.g. a wrong old route) does not zoom the map out
let fit = all;
if (D.spots.length) { const c = L.latLngBounds(D.spots.map(s => [s.lat, s.lng])).getCenter(); fit = all.filter(p => c.distanceTo(L.latLng(p)) < 60000); }
if (fit.length) map.fitBounds(L.latLngBounds(fit).pad(0.05)); else map.setView([0.35, 32.6], 9);
function showSpot(i) { const m = spotMk[i]; if (!m) return; document.getElementById('map').scrollIntoView({behavior: 'smooth'}); map.setView(m.getLatLng(), 15); m.openPopup(); }
document.querySelectorAll('#chips .chip').forEach(b => b.onclick = () => {
  const g = G[b.dataset.l]; if (map.hasLayer(g)) { map.removeLayer(g); b.classList.add('off'); } else { map.addLayer(g); b.classList.remove('off'); }
});
let me = null;
document.getElementById('locBtn').onclick = () => {
  if (!navigator.geolocation) return alert('Location is not available on this device.');
  navigator.geolocation.getCurrentPosition(p => {
    const ll = [p.coords.latitude, p.coords.longitude];
    if (me) me.setLatLng(ll); else me = L.circleMarker(ll, {radius: 8, color: '#fff', weight: 3, fillColor: '#1565c0', fillOpacity: 1}).bindPopup('You are here').addTo(map);
    map.setView(ll, 14); me.openPopup();
  }, () => alert('Could not get your location. Allow location access and try again.'), {enableHighAccuracy: true, timeout: 10000});
};
</script>
</body>
</html>
