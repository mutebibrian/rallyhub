<?php
/**
 * coverage_report.php — communications coverage report (FIA Regional Rally Tracking spec 2.2.4).
 *
 * Before the rally, drive the stages with the same tracking hardware as the event. This page
 * takes that test drive (event, time window, cars) and shows, per stage, which parts of the
 * route had live coverage and where the black spots are, so the organiser can plan radio
 * marshals and Race Control knows where a car may go quiet.
 *
 * A logged position is "live" if it reached the server within LIVE_DELAY_SEC of being recorded
 * (FIA table 2-5: 15 s between transmissions on stage, cellular). Positions that arrived later
 * were buffered in the tracker because there was no signal there: a black spot.
 */
require_once __DIR__ . '/rh_guard.php';
rh_require_staff(['admin', 'organiser', 'coc'], false);
require_once __DIR__ . '/rh_db.php';
require_once __DIR__ . '/rh_route.php';
$pdo = rh_new_pdo([PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);

const LIVE_DELAY_SEC = 15;     // FIA table 2-5, cellular, on stage
const SEG_M          = 100;    // route split into 100 m pieces
const MATCH_M        = 150;    // a position belongs to the route if within 150 m
const REQUIRED_PCT   = 90;     // FIA 2.2.4

$events  = $pdo->query("SELECT id, event_name, event_date FROM rally_events ORDER BY event_date DESC")->fetchAll();
$eventId = (int)($_GET['event_id'] ?? ($events[0]['id'] ?? 0));
$evName  = ''; foreach ($events as $e) if ($e['id'] == $eventId) $evName = $e['event_name'];
$devices = $pdo->query("SELECT * FROM devices ORDER BY (car_number IS NULL OR car_number = ''), CAST(car_number AS UNSIGNED), car_number")->fetchAll();
$devLabel = fn($d) => ($d['car_number'] ?? '') !== '' ? '#' . $d['car_number'] . ' ' . ($d['driver_name'] ?? '') : 'Tracker ' . ($d['imei'] ?? $d['id']);
$from    = $_GET['from'] ?? '';
$to      = $_GET['to'] ?? '';
$pick    = array_map('intval', (array)($_GET['dev'] ?? []));
$ran     = $from !== '' && $to !== '' && strtotime($to) > strtotime($from);

/** Resample a route into ~SEG_M pieces: list of [lat,lng] points at the piece boundaries. */
function resample(array $pts): array {
    $out = [$pts[0]]; $carry = 0.0;
    for ($i = 1; $i < count($pts); $i++) {
        [$a1, $o1] = $pts[$i - 1]; [$a2, $o2] = $pts[$i];
        $len = rh_km($a1, $o1, $a2, $o2) * 1000;
        $pos = SEG_M - $carry;
        while ($pos <= $len) {
            $t = $pos / $len; $out[] = [$a1 + ($a2 - $a1) * $t, $o1 + ($o2 - $o1) * $t]; $pos += SEG_M;
        }
        $carry = $len - ($pos - SEG_M);
    }
    if (end($out) !== end($pts)) $out[] = end($pts);
    return $out;
}

$stages = []; $totalLen = 0; $totalCov = 0; $totalDriven = 0;
if ($ran && $eventId) {
    $tsFrom = strtotime($from); $tsTo = strtotime($to);
    $gpsCols = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'gps_data'")->fetchAll(PDO::FETCH_COLUMN);
    $hasTs = in_array('timestamp', $gpsCols, true);
    $tExpr = $hasTs ? "COALESCE(NULLIF(`timestamp`, 0), UNIX_TIMESTAMP(created_at))" : "UNIX_TIMESTAMP(created_at)";
    $devSql = $pick ? ' AND device_id IN (' . implode(',', $pick) . ')' : '';
    $st = $pdo->prepare("SELECT latitude, longitude, $tExpr AS t, UNIX_TIMESTAMP(created_at) AS rx
                         FROM gps_data WHERE $tExpr BETWEEN ? AND ? AND latitude IS NOT NULL AND latitude <> 0 $devSql");
    $st->execute([$tsFrom, $tsTo]);
    $fixes = $st->fetchAll();

    $secs = $pdo->prepare("SELECT * FROM rally_sections WHERE event_id = ?");
    $secs->execute([$eventId]);
    $secRows = $secs->fetchAll();
    usort($secRows, fn($a, $b) => strnatcasecmp($a['section_code'] ?: $a['section_name'], $b['section_code'] ?: $b['section_name']));

    foreach ($secRows as $sec) {
        $route = rh_route_points($sec);
        if (count($route) < 2 && !empty($sec['start_lat']) && !empty($sec['end_lat']))
            $route = [[(float)$sec['start_lat'], (float)$sec['start_lng']], [(float)$sec['end_lat'], (float)$sec['end_lng']]];
        if (count($route) < 2) { $stages[] = ['sec' => $sec, 'noroute' => true]; continue; }
        $pts  = resample($route);
        $n    = count($pts) - 1;                               // pieces
        $live = array_fill(0, $n, 0); $late = array_fill(0, $n, 0);
        // bounding box (+ margin) to skip far-away fixes quickly
        $la = array_column($pts, 0); $lo = array_column($pts, 1); $m = 0.002;
        [$minA, $maxA, $minO, $maxO] = [min($la) - $m, max($la) + $m, min($lo) - $m, max($lo) + $m];
        foreach ($fixes as $f) {
            $fa = (float)$f['latitude']; $fo = (float)$f['longitude'];
            if ($fa < $minA || $fa > $maxA || $fo < $minO || $fo > $maxO) continue;
            $best = INF; $bi = -1;
            for ($i = 0; $i < $n; $i++) {                      // nearest piece midpoint
                $d = rh_km($fa, $fo, ($pts[$i][0] + $pts[$i + 1][0]) / 2, ($pts[$i][1] + $pts[$i + 1][1]) / 2) * 1000;
                if ($d < $best) { $best = $d; $bi = $i; }
            }
            if ($bi < 0 || $best > MATCH_M) continue;
            ($f['rx'] - $f['t'] <= LIVE_DELAY_SEC) ? $live[$bi]++ : $late[$bi]++;
        }
        $state = []; $cov = $black = 0;
        for ($i = 0; $i < $n; $i++) {
            $state[$i] = $live[$i] ? 'ok' : ($late[$i] ? 'black' : 'none');
            if ($state[$i] === 'ok') $cov++; elseif ($state[$i] === 'black') $black++;
        }
        // group consecutive black pieces into spots
        $spots = [];
        for ($i = 0; $i < $n; $i++) {
            if ($state[$i] !== 'black') continue;
            $j = $i; while ($j + 1 < $n && $state[$j + 1] === 'black') $j++;
            $spots[] = ['from_km' => $i * SEG_M / 1000, 'to_km' => ($j + 1) * SEG_M / 1000,
                        'lat' => $pts[$i][0], 'lng' => $pts[$i][1]];
            $i = $j;
        }
        $driven = $cov + $black;
        $stages[] = ['sec' => $sec, 'pts' => $pts, 'state' => $state, 'pieces' => $n, 'cov' => $cov, 'black' => $black,
                     'driven' => $driven, 'pct' => $driven ? round($cov * 100 / $driven, 1) : null,
                     'driven_pct' => round($driven * 100 / $n, 1), 'km' => round($n * SEG_M / 1000, 1), 'spots' => $spots];
        $totalLen += $n; $totalCov += $cov; $totalDriven += $driven;
    }
}
$overall = $totalDriven ? round($totalCov * 100 / $totalDriven, 1) : null;
$h = fn($s) => htmlspecialchars((string)$s);
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Coverage Report — Rally Hub</title><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;700;800;900&family=Barlow:wght@400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.min.css">
<script src="https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.min.js"></script>
<style>
body{margin:0;background:#F0EDE6;color:#1A1D23;font-family:'Barlow',system-ui,sans-serif}
.wrap{max-width:1100px;margin:0 auto;padding:24px 16px 60px}
h1{font-family:'Barlow Condensed',sans-serif;font-weight:900;font-size:1.9rem;text-transform:uppercase;letter-spacing:.03em;margin:0}
.sub{color:#6B7280;margin:4px 0 18px}
.card{background:#fff;border:1px solid rgba(0,0,0,.08);border-radius:12px;padding:18px;box-shadow:0 1px 8px rgba(0,0,0,.04);margin-bottom:16px}
.card h2{font-family:'Barlow Condensed',sans-serif;font-size:1.05rem;font-weight:800;letter-spacing:.06em;text-transform:uppercase;margin:0 0 10px}
.row{display:grid;grid-template-columns:1.2fr 1fr 1fr;gap:12px}
label{display:block;font-family:'Barlow Condensed',sans-serif;font-weight:700;font-size:.78rem;letter-spacing:.06em;text-transform:uppercase;color:#6B7280;margin-bottom:4px}
select,input{width:100%;box-sizing:border-box;padding:10px 12px;border:1px solid rgba(0,0,0,.15);border-radius:8px;font:inherit;background:#fff}
.devs{display:flex;flex-wrap:wrap;gap:6px 14px;margin-top:10px;font-size:.92rem}
.btn{margin-top:14px;background:#D9831E;color:#fff;border:0;border-radius:8px;padding:11px 20px;font-family:'Barlow Condensed',sans-serif;font-weight:800;letter-spacing:.05em;text-transform:uppercase;cursor:pointer}
.btn.ghost{background:#fff;color:#111318;border:1px solid rgba(0,0,0,.15)}
.summary{display:flex;gap:14px;flex-wrap:wrap;align-items:center}
.big{font-family:'Barlow Condensed',sans-serif;font-weight:900;font-size:2.4rem;line-height:1}
.pass{color:#1E9E5A}.fail{color:#D7263D}
.chip{display:inline-block;padding:2px 9px;border-radius:20px;font-family:'Barlow Condensed',sans-serif;font-weight:700;font-size:.8rem}
.chip.pass{background:#E8F5EE}.chip.fail{background:#FDECEA}
table{width:100%;border-collapse:collapse;font-size:.92rem}
th{text-align:left;font-family:'Barlow Condensed',sans-serif;font-size:.78rem;letter-spacing:.06em;text-transform:uppercase;color:#6B7280;background:#F7F4EF;padding:8px}
td{padding:8px;border-top:1px solid rgba(0,0,0,.06)}
.map{height:340px;border-radius:10px;margin-top:10px;border:1px solid rgba(0,0,0,.08)}
.key{display:flex;gap:14px;font-size:.85rem;color:#4B5563;margin-top:8px}
.key i{display:inline-block;width:18px;height:4px;border-radius:2px;vertical-align:middle;margin-right:5px}
.note{font-size:.88rem;color:#4B5563;line-height:1.5}
@media(max-width:700px){.row{grid-template-columns:1fr}}
@media print{.rh-topbar,form,.btn{display:none!important}body{background:#fff}.card{box-shadow:none;break-inside:avoid}}
</style>
</head>
<body>
<?php $rh_title = 'Coverage Report'; include __DIR__ . '/rh_topbar.php'; ?>
<div class="wrap">
  <h1>Communications Coverage Report</h1>
  <p class="sub">FIA 2.2.4 — coverage of the stages from a test drive with the event's tracking hardware.</p>

  <form class="card" method="get">
    <div class="row">
      <div><label>Event</label><select name="event_id"><?php foreach ($events as $e): ?><option value="<?= (int)$e['id'] ?>" <?= $e['id'] == $eventId ? 'selected' : '' ?>><?= $h($e['event_name']) ?></option><?php endforeach; ?></select></div>
      <div><label>Test drive from</label><input type="datetime-local" name="from" value="<?= $h($from) ?>" required></div>
      <div><label>to</label><input type="datetime-local" name="to" value="<?= $h($to) ?>" required></div>
    </div>
    <div class="devs"><b style="font-family:'Barlow Condensed',sans-serif;text-transform:uppercase;letter-spacing:.05em;color:#6B7280">Trackers used (none ticked = all):</b>
      <?php foreach ($devices as $d): ?><label style="all:unset;cursor:pointer"><input type="checkbox" name="dev[]" value="<?= (int)$d['id'] ?>" <?= in_array((int)$d['id'], $pick, true) ? 'checked' : '' ?> style="width:auto"> <?= $h($devLabel($d)) ?></label><?php endforeach; ?>
    </div>
    <button class="btn" type="submit">Build report</button>
    <?php if ($ran): ?><button class="btn ghost" type="button" onclick="window.print()">Print / save as PDF</button><?php endif; ?>
  </form>

  <?php if ($ran): ?>
  <div class="card">
    <div class="summary">
      <div>
        <div style="font-family:'Barlow Condensed',sans-serif;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:#6B7280">Overall stage coverage</div>
        <div class="big <?= $overall !== null && $overall >= REQUIRED_PCT ? 'pass' : 'fail' ?>"><?= $overall === null ? '—' : $overall . '%' ?></div>
      </div>
      <div class="note"><?= $h($evName) ?> · test drive <?= $h(date('j M Y H:i', strtotime($from))) ?>–<?= $h(date('H:i', strtotime($to))) ?><br>
        FIA requirement: at least <?= REQUIRED_PCT ?>% of stage areas covered.
        <?php if ($overall !== null): ?><span class="chip <?= $overall >= REQUIRED_PCT ? 'pass' : 'fail' ?>"><?= $overall >= REQUIRED_PCT ? 'Meets requirement' : 'Below requirement' ?></span><?php endif; ?>
        <?php if ($totalLen && $totalDriven < $totalLen * 0.9): ?><br><b>Note:</b> only <?= round($totalDriven * 100 / $totalLen) ?>% of the stage routes were driven in this window — drive the full stages for a complete report.<?php endif; ?>
      </div>
    </div>
  </div>

  <?php foreach ($stages as $k => $s): $sec = $s['sec']; ?>
  <div class="card">
    <h2><?= $h(trim(($sec['section_code'] ?? '') . ' ' . $sec['section_name'])) ?>
      <?php if (empty($s['noroute']) && $s['pct'] !== null): ?><span class="chip <?= $s['pct'] >= REQUIRED_PCT ? 'pass' : 'fail' ?>"><?= $s['pct'] ?>% covered</span><?php endif; ?></h2>
    <?php if (!empty($s['noroute'])): ?>
      <div class="note">No route or start/finish coordinates stored for this stage — add them on the stage page to include it.</div>
    <?php else: ?>
      <div class="note"><?= $s['km'] ?> km · driven <?= $s['driven_pct'] ?>% · covered <?= $s['cov'] * SEG_M / 1000 ?> km · black spots <?= $s['black'] * SEG_M / 1000 ?> km</div>
      <div class="map" id="map<?= $k ?>"></div>
      <div class="key"><span><i style="background:#1E9E5A"></i>Live coverage</span><span><i style="background:#D7263D"></i>Black spot (data delayed)</span><span><i style="background:#9CA3AF"></i>Not driven</span></div>
      <?php if ($s['spots']): ?>
      <table style="margin-top:10px"><tr><th>Black spot</th><th>From km</th><th>To km</th><th>Starts at</th></tr>
        <?php foreach ($s['spots'] as $i => $b): ?><tr><td><?= $i + 1 ?></td><td><?= number_format($b['from_km'], 1) ?></td><td><?= number_format($b['to_km'], 1) ?></td><td><?= number_format($b['lat'], 5) ?>, <?= number_format($b['lng'], 5) ?></td></tr><?php endforeach; ?>
      </table>
      <?php endif; ?>
      <script>
      (function(){
        var pts = <?= json_encode($s['pts']) ?>, st = <?= json_encode($s['state']) ?>;
        var colour = {ok:'#1E9E5A', black:'#D7263D', none:'#9CA3AF'};
        if (!window.L) { document.getElementById('map<?= $k ?>').innerHTML = '<div class="note" style="padding:12px">Map library could not load.</div>'; return; }
        var m = L.map('map<?= $k ?>', {scrollWheelZoom:false});
        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {maxZoom:18, attribution:'© OpenStreetMap'}).addTo(m);
        for (var i = 0; i < st.length; i++) L.polyline([pts[i], pts[i+1]], {color: colour[st[i]], weight: 6, opacity: .9}).addTo(m);
        L.circleMarker(pts[0], {radius:7, color:'#111', fillColor:'#1E9E5A', fillOpacity:1}).bindTooltip('Start').addTo(m);
        L.circleMarker(pts[pts.length-1], {radius:7, color:'#111', fillColor:'#111', fillOpacity:1}).bindTooltip('Finish').addTo(m);
        m.fitBounds(L.latLngBounds(pts), {padding:[20,20]});
      })();
      </script>
    <?php endif; ?>
  </div>
  <?php endforeach; ?>
  <?php if (!$stages): ?><div class="card note">This event has no stages.</div><?php endif; ?>
  <?php endif; ?>

  <div class="card note">
    <h2>How this is measured</h2>
    Each stage route is split into <?= SEG_M ?> m pieces. Every position logged by the selected trackers in the test-drive window
    within <?= MATCH_M ?> m of the route is matched to its piece. A position counts as live coverage if it reached the server within
    <?= LIVE_DELAY_SEC ?> s of being recorded (FIA table 2-5, cellular, on stage). A piece with only late positions is a black spot:
    the tracker stored the data because it had no signal there. Coverage = live pieces ÷ driven pieces.
    Use the same tracker model, SIM network and antenna set-up as on the event.
  </div>
</div>
</body>
</html>
