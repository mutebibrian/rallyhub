<?php
session_start();
if(empty($_SESSION['logged_in'])){header('Location: login.php');exit;}
/**
 * timing_board.php — Rally Hub
 * Live timing board: all drivers × all stages + road section TC times + penalties
 * Auto-refreshes every 15 seconds during active events.
 */
require_once 'config/database.php';

$events  = $pdo->query("SELECT id, event_name, event_date, location, status FROM rally_events ORDER BY event_date DESC")->fetchAll(PDO::FETCH_ASSOC);
$eventId = intval($_GET['event_id'] ?? ($events[0]['id'] ?? 0));

$currentEvent = null;
foreach ($events as $e) { if ($e['id'] == $eventId) { $currentEvent = $e; break; } }
$isLive = $currentEvent && $currentEvent['status'] === 'active';

// ── Stages ────────────────────────────────────────────────────────────────
$stages = [];
if ($eventId) {
    $s = $pdo->prepare("SELECT id, section_name, section_code, distance_km, surface FROM rally_sections WHERE event_id=? AND status='active' ORDER BY section_name");
    $s->execute([$eventId]);
    $stages = $s->fetchAll(PDO::FETCH_ASSOC);
    usort($stages, fn($a, $b) => strnatcasecmp($a['section_code'] ?: $a['section_name'], $b['section_code'] ?: $b['section_name']));
}

// ── Time Controls ─────────────────────────────────────────────────────────
$tcs = [];
if ($eventId) {
    try {
        $s = $pdo->prepare("SELECT * FROM time_controls WHERE event_id=? ORDER BY order_number");
        $s->execute([$eventId]);
        $tcs = $s->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) { $tcs = []; }
}

// ── Drivers ───────────────────────────────────────────────────────────────
$drivers = $pdo->query("SELECT id, driver_name, co_driver, car_number, vehicle_name, team_name FROM devices WHERE status='active' ORDER BY car_number")->fetchAll(PDO::FETCH_ASSOC);

// ── Section times ─────────────────────────────────────────────────────────
$allTimes = [];
if ($eventId && !empty($stages)) {
    $sids = implode(',', array_map('intval', array_column($stages, 'id')));
    $rows = $pdo->query("SELECT device_id, section_id, total_seconds, avg_speed, penalty_seconds, status, blockage_km, start_time FROM section_times WHERE section_id IN ($sids)")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) $allTimes[$r['device_id']][$r['section_id']] = $r;
}

// ── Marshal app finish times (rhl_ff_times), matched by stage + car number ──
$marshalTimes = [];
if ($eventId && !empty($stages)) {
    try {
        $sids = implode(',', array_map('intval', array_column($stages, 'id')));
        $byCar = [];
        foreach ($drivers as $d) if ($d['car_number'] !== null && $d['car_number'] !== '') $byCar[(string)$d['car_number']] = $d['id'];
        $rows = $pdo->query("
            SELECT s.rally_section_id AS section_id, f.car_number, f.elapsed_seconds, f.is_dnf, f.ff_time
            FROM rhl_ff_times f JOIN rhl_sections s ON s.id = f.section_id
            WHERE s.rally_section_id IN ($sids) AND f.status <> 'cancelled'
        ")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $did = $byCar[(string)$r['car_number']] ?? null;
            if ($did) $marshalTimes[$did][$r['section_id']] = $r;
        }
    } catch (PDOException $e) { $marshalTimes = []; }   // marshal app tables not present
}

// Official stage result for a car: marshal time if recorded, otherwise the tracker time.
// Returns null (no time), ['dnf'=>true,...] or ['secs'=>float,'src'=>'marshal'|'gps','notional'=>bool,'pen'=>int]
function officialTime($did, $sid) {
    global $allTimes, $marshalTimes;
    $t = $allTimes[$did][$sid] ?? null;
    $m = $marshalTimes[$did][$sid] ?? null;
    $pen = $t ? (int)$t['penalty_seconds'] : 0;
    if ($m && (int)$m['is_dnf'] === 1) return ['dnf' => true, 'src' => 'marshal'];
    if ($m && (float)$m['elapsed_seconds'] > 0) return ['secs' => (float)$m['elapsed_seconds'], 'src' => 'marshal', 'notional' => false, 'pen' => $pen];
    if ($t && $t['status'] === 'dnf') return ['dnf' => true, 'src' => 'gps'];
    if ($t && in_array($t['status'], ['completed','notional']) && $t['total_seconds'] > 0)
        return ['secs' => (float)$t['total_seconds'], 'src' => 'gps', 'notional' => $t['status'] === 'notional', 'pen' => $pen];
    return null;
}

// ── TC check-ins ──────────────────────────────────────────────────────────
$allCheckins = [];
if ($eventId && !empty($tcs)) {
    try {
        $rows = $pdo->query("SELECT device_id, tc_id, actual_checkin, road_section_seconds, allocated_seconds, time_diff_seconds, penalty_seconds, checkin_method FROM tc_checkins WHERE event_id=$eventId")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) $allCheckins[$r['device_id']][$r['tc_id']] = $r;
    } catch (PDOException $e) { $allCheckins = []; }
}

// ── Overall calculation ───────────────────────────────────────────────────
$overallData = [];
foreach ($drivers as $d) {
    $did = $d['id'];
    $stageSecs = $roadPen = $stagePen = $stagesRun = 0;
    foreach ($stages as $st) {
        $o = officialTime($did, $st['id']);
        if ($o && empty($o['dnf'])) {
            $stageSecs += $o['secs'];
            $stagePen  += $o['pen'];
            $stagesRun++;
        }
    }
    foreach ($allCheckins[$did] ?? [] as $ci) $roadPen += intval($ci['penalty_seconds']);
    $overallData[$did] = [
        'stage_secs'  => $stageSecs,
        'road_pen'    => $roadPen,
        'stage_pen'   => $stagePen,
        'total_secs'  => $stageSecs + $roadPen + $stagePen,
        'stages_run'  => $stagesRun,
    ];
}

// Sort — more stages completed first (a car with fewer stages can't lead on a
// smaller total), then by total time; cars with no time go last.
uasort($overallData, function($a,$b){
    if ($a['stages_run'] !== $b['stages_run']) return $b['stages_run'] <=> $a['stages_run'];
    return $a['total_secs'] <=> $b['total_secs'];
});

$orderedIds = array_keys($overallData);
$driverById = [];
foreach ($drivers as $d) $driverById[$d['id']] = $d;

// Leader time
$leaderSecs = null;
foreach ($orderedIds as $did) {
    if ($overallData[$did]['total_secs'] > 0) { $leaderSecs = $overallData[$did]['total_secs']; break; }
}

// Fastest per stage
$fastestPerStage = [];
foreach ($stages as $st) {
    $best = PHP_INT_MAX;
    foreach ($drivers as $d) {
        $t = $allTimes[$d['id']][$st['id']] ?? null;
        if ($t && $t['status'] === 'completed' && $t['total_seconds'] > 0 && $t['total_seconds'] < $best) $best = $t['total_seconds'];
    }
    $fastestPerStage[$st['id']] = $best < PHP_INT_MAX ? $best : null;
}

// Position on each stage (completed times only)
$stageRank = [];
foreach ($stages as $st) {
    $list = [];
    foreach ($drivers as $d) {
        $o = officialTime($d['id'], $st['id']);
        if ($o && empty($o['dnf'])) $list[$d['id']] = $o['secs'];
    }
    asort($list); $r = 0;
    foreach ($list as $did => $_) $stageRank[$st['id']][$did] = ++$r;
}

// Summary figures for the header cards
$classified = 0; foreach ($overallData as $o) if ($o['stages_run'] > 0) $classified++;
$stagesDone = 0; foreach ($stages as $st) if (!empty($stageRank[$st['id']])) $stagesDone++;
$leaderId = null; $secondSecs = null;
foreach ($orderedIds as $did) {
    if ($overallData[$did]['stages_run'] <= 0) continue;
    if ($leaderId === null) { $leaderId = $did; continue; }
    $secondSecs = $overallData[$did]['total_secs']; break;
}
$leader = $leaderId ? ($driverById[$leaderId] ?? null) : null;
$lastStage = null; foreach ($stages as $st) if (!empty($stageRank[$st['id']])) $lastStage = $st;

function fmtT($s) {
    if (!$s || $s <= 0) return '--';
    $s = (int)round($s); $h = intdiv($s, 3600); $m = intdiv($s % 3600, 60); $ss = $s % 60;
    return $h ? sprintf('%d:%02d:%02d', $h, $m, $ss) : sprintf('%d:%02d', $m, $ss);
}
function fmtGapT($s,$l) { if (!$s||!$l) return ''; $d=$s-$l; if($d<=0) return 'Leader'; return '+'.fmtT($d); }
function h($s) { return htmlspecialchars((string)$s); }
function fmtTenths($s) { if (!$s || $s <= 0) return '--'; $m = floor($s / 60); return sprintf('%d:%04.1f', $m, $s - $m * 60); }
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Timing Board — Rally Hub</title><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;700;800;900&family=Barlow:wght@400;500;600;700&family=JetBrains+Mono:wght@500;700&display=swap" rel="stylesheet">
<style>
:root{
  --bg:#F0EDE6;--surface:#FFF;--surface2:#F7F4EF;--line:rgba(0,0,0,.08);--line2:rgba(0,0,0,.14);
  --amber:#D9831E;--amber-dk:#B8691A;--amber-lt:#FEF3E2;
  --green:#1E9E5A;--green-lt:#E8F5EE;--red:#D7263D;--red-lt:#FDECEA;--blue:#1565C0;--blue-lt:#E3F0FF;
  --gold:#C9A227;--silver:#8C9BA0;--bronze:#A0633A;
  --mist:#6B7280;--text:#1A1D23;--heading:#111318;
  --mono:'JetBrains Mono',ui-monospace,monospace;--cond:'Barlow Condensed',sans-serif;
}
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
body{background:var(--bg);color:var(--text);font-family:'Barlow',system-ui,sans-serif;font-size:14px;min-height:100vh}
a{color:inherit}

/* top bar (house style) */
.topbar{background:#fff;border-bottom:1px solid var(--line);box-shadow:0 1px 8px rgba(0,0,0,.05);display:flex;align-items:center;gap:24px;padding:0 20px;height:58px;position:sticky;top:0;z-index:50}
.topbar .logo{height:34px;width:auto;display:block}
.topbar nav{display:flex;align-items:center;flex:1;overflow-x:auto;height:100%}
.topbar nav a{color:var(--mist);text-decoration:none;padding:0 12px;height:100%;display:flex;align-items:center;font-family:var(--cond);font-weight:600;font-size:.8rem;text-transform:uppercase;letter-spacing:.06em;border-bottom:3px solid transparent;white-space:nowrap}
.topbar nav a:hover{color:var(--amber)}
.topbar nav a.active{color:var(--amber);border-bottom-color:var(--amber)}

.wrap{padding:22px 20px 40px;max-width:1700px;margin:0 auto}

/* page header */
.head{display:flex;align-items:flex-end;justify-content:space-between;gap:16px;flex-wrap:wrap;margin-bottom:18px}
.eyebrow{font-family:var(--cond);font-weight:700;font-size:.78rem;letter-spacing:.12em;text-transform:uppercase;color:var(--amber)}
.title{font-family:var(--cond);font-weight:900;font-size:2rem;line-height:1.05;text-transform:uppercase;letter-spacing:.02em;color:var(--heading)}
.meta{display:flex;align-items:center;gap:14px;flex-wrap:wrap;margin-top:6px;color:var(--mist);font-size:.88rem}
.meta i{color:var(--amber);margin-right:5px}
.status{display:inline-flex;align-items:center;gap:6px;padding:3px 10px;border-radius:20px;font-family:var(--cond);font-weight:700;font-size:.75rem;letter-spacing:.08em;text-transform:uppercase}
.status.live{background:var(--red);color:#fff}
.status.live::before{content:'';width:7px;height:7px;border-radius:50%;background:#fff;animation:blink 1s infinite}
.status.final{background:var(--green-lt);color:var(--green)}
.status.upcoming{background:var(--surface2);color:var(--mist);border:1px solid var(--line)}
@keyframes blink{50%{opacity:.3}}
.actions{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
.sel{background:#fff;border:1px solid var(--line2);border-radius:8px;padding:9px 12px;font:inherit;font-weight:600;color:var(--heading);min-width:200px}
.sel:focus{outline:none;border-color:var(--amber);box-shadow:0 0 0 3px var(--amber-lt)}
.btn{display:inline-flex;align-items:center;gap:7px;padding:9px 14px;border-radius:8px;border:1px solid var(--line2);background:#fff;color:var(--heading);font-family:var(--cond);font-weight:700;font-size:.82rem;letter-spacing:.05em;text-transform:uppercase;text-decoration:none;cursor:pointer}
.btn:hover{border-color:var(--amber);color:var(--amber)}
.btn.primary{background:var(--amber);border-color:var(--amber);color:#fff}
.btn.primary:hover{background:var(--amber-dk);color:#fff}

/* summary cards */
.cards{display:grid;grid-template-columns:2fr 1fr 1fr 1fr;gap:12px;margin-bottom:16px}
.card{background:#fff;border:1px solid var(--line);border-radius:12px;padding:14px 16px;box-shadow:0 1px 8px rgba(0,0,0,.04)}
.card .k{font-family:var(--cond);font-weight:700;font-size:.74rem;letter-spacing:.1em;text-transform:uppercase;color:var(--mist)}
.card .v{font-family:var(--cond);font-weight:800;font-size:1.6rem;color:var(--heading);line-height:1.15;margin-top:4px}
.card .s{font-size:.82rem;color:var(--mist);margin-top:2px}
.card.lead{border-top:3px solid var(--gold);display:flex;align-items:center;gap:14px}
.card.lead .plate{flex-shrink:0;min-width:54px;height:54px;border-radius:10px;background:var(--heading);color:#fff;font-family:var(--cond);font-weight:900;font-size:1.5rem;display:flex;align-items:center;justify-content:center;padding:0 8px}
.card .mono{font-family:var(--mono);font-weight:700}

/* board */
.board{background:#fff;border:1px solid var(--line);border-radius:12px;box-shadow:0 1px 8px rgba(0,0,0,.04);overflow:hidden}
.board-bar{display:flex;align-items:center;gap:16px;flex-wrap:wrap;padding:10px 14px;border-bottom:1px solid var(--line);font-size:.8rem;color:var(--mist)}
.key{display:flex;align-items:center;gap:6px}
.key b{width:12px;height:12px;border-radius:3px;display:inline-block}
.refresh{margin-left:auto;font-family:var(--mono);font-size:.78rem}
.scroll{overflow:auto;max-height:calc(100vh - 140px)}
table{border-collapse:separate;border-spacing:0;width:100%;min-width:max-content}
thead th{position:sticky;top:0;z-index:3;background:var(--surface2);color:var(--mist);font-family:var(--cond);font-weight:700;font-size:.75rem;letter-spacing:.07em;text-transform:uppercase;padding:10px 12px;border-bottom:2px solid var(--amber);text-align:center;white-space:nowrap}
thead th .nm{display:block;font-family:'Barlow',sans-serif;font-weight:500;text-transform:none;letter-spacing:0;font-size:.72rem;color:var(--mist);margin-top:2px;max-width:120px;overflow:hidden;text-overflow:ellipsis}
thead th .cd{color:var(--heading);font-size:.9rem;font-weight:800}
tbody td{padding:10px 12px;border-bottom:1px solid var(--line);text-align:center;vertical-align:middle;white-space:nowrap;background:#fff}
tbody tr:last-child td{border-bottom:none}
tbody tr:hover td{background:#FFFBF5}
.sticky{position:sticky;left:0;z-index:2;text-align:left;border-right:1px solid var(--line)}
thead th.sticky{z-index:4;text-align:left}
th.ovr,td.ovr{background:#FFFAF2;border-left:2px solid var(--amber);border-right:1px solid var(--line)}
thead th.ovr{background:#FDF2E2}
th.tc{border-left:1px dashed var(--line2)}

/* driver cell */
.drv{display:flex;align-items:center;gap:10px;min-width:230px}
.pos{width:32px;height:32px;border-radius:8px;flex-shrink:0;display:flex;align-items:center;justify-content:center;font-family:var(--cond);font-weight:800;font-size:1rem;background:var(--surface2);color:var(--mist);border:1px solid var(--line)}
.pos.p1{background:var(--gold);color:#fff;border:0}.pos.p2{background:var(--silver);color:#fff;border:0}.pos.p3{background:var(--bronze);color:#fff;border:0}
.num{flex-shrink:0;min-width:40px;padding:4px 6px;border-radius:6px;background:var(--heading);color:#fff;text-align:center;font-family:var(--cond);font-weight:800;font-size:.95rem}
.who b{display:block;font-weight:700;font-size:.92rem;color:var(--heading);line-height:1.15}
.who span{display:block;font-size:.76rem;color:var(--mist);margin-top:1px;max-width:220px;overflow:hidden;text-overflow:ellipsis}

/* times */
.t{font-family:var(--mono);font-weight:700;font-size:.95rem;color:var(--heading)}
.t.big{font-size:1.05rem}
.t.lead{color:var(--green)}
.sub{font-family:var(--mono);font-size:.7rem;color:var(--mist);margin-top:3px}
.chip{display:inline-block;padding:2px 7px;border-radius:20px;font-family:var(--cond);font-weight:700;font-size:.72rem;letter-spacing:.04em}
.chip.pen{background:var(--red-lt);color:var(--red)}
.chip.ok{background:var(--green-lt);color:var(--green)}
.chip.dnf{background:var(--red);color:#fff}
.chip.not{background:var(--blue-lt);color:var(--blue)}
.chip.rk{background:var(--surface2);color:var(--mist);border:1px solid var(--line);font-family:var(--mono);font-weight:700;font-size:.66rem;padding:1px 6px}
.chip.rk.r1{background:var(--green);color:#fff;border-color:var(--green)}
td.fast{background:var(--green-lt)!important}
td.fast .t{color:var(--green)}
td.notional .t{color:var(--blue)}
.none{color:#C2C6CC;font-family:var(--mono)}
.src{display:flex;flex-direction:column;align-items:center;gap:1px;margin-top:5px;padding-top:4px;border-top:1px dashed var(--line);font-family:var(--mono);font-size:.68rem;color:#9CA3AF}
.src span{white-space:nowrap}
.src span.on{color:var(--heading);font-weight:700}
.src i{width:12px;text-align:center;color:inherit;opacity:.8}
.src .warn{color:#B45309;background:#FEF3C7;border-radius:10px;padding:0 6px;font-weight:700}
.live-run{font-family:var(--mono);font-weight:700;color:var(--amber)}
.live-run::before{content:'';display:inline-block;width:7px;height:7px;border-radius:50%;background:var(--amber);margin-right:6px;vertical-align:middle;animation:blink 1s infinite}
.empty{text-align:center;padding:70px 20px;color:var(--mist)}
.empty i{font-size:2.6rem;color:var(--amber);opacity:.4;display:block;margin-bottom:12px}

@media(max-width:1000px){.cards{grid-template-columns:1fr 1fr}.card.lead{grid-column:1/-1}}
@media(max-width:700px){.topbar nav{display:none}.wrap{padding:14px 10px 30px}.title{font-size:1.5rem}.sel{min-width:0;width:100%}.actions{width:100%}.scroll{max-height:none}}
@media print{
  .topbar,.actions,.board-bar .refresh{display:none!important}
  body{background:#fff}.wrap{padding:0;max-width:none}
  .card,.board{box-shadow:none}
  .scroll{overflow:visible;max-height:none}
  thead th,.sticky{position:static}
}
</style>
</head>
<body>

<header class="topbar">
  <a href="index.php"><img class="logo" src="uploads/rallyhublogo.png" alt="Rally Hub"></a>
  <nav>
    <a href="index.php">Dashboard</a>
    <a href="events.php">Events</a>
    <a href="sections.php">Stages</a>
    <a href="time_controls.php">Time Controls</a>
    <a href="timing_board.php" class="active">Timing Board</a>
    <a href="results.php">Results</a>
    <?php if (in_array($_SESSION['role'] ?? '', ['admin','coc'], true)): ?><a href="control_centre.php">All Pages</a><?php endif; ?>
  </nav>
</header>

<main class="wrap">

  <div class="head">
    <div>
      <div class="eyebrow">Live Timing Board</div>
      <h1 class="title"><?= h($currentEvent['event_name'] ?? 'No event selected') ?></h1>
      <?php if ($currentEvent): ?>
      <div class="meta">
        <?php if ($isLive): ?><span class="status live">Live</span>
        <?php elseif (($currentEvent['status'] ?? '') === 'completed'): ?><span class="status final">Final</span>
        <?php else: ?><span class="status upcoming"><?= h(ucfirst($currentEvent['status'] ?? '')) ?></span><?php endif; ?>
        <?php if (!empty($currentEvent['event_date'])): ?><span><i class="fas fa-calendar"></i><?= date('j M Y', strtotime($currentEvent['event_date'])) ?></span><?php endif; ?>
        <?php if (!empty($currentEvent['location'])): ?><span><i class="fas fa-location-dot"></i><?= h($currentEvent['location']) ?></span><?php endif; ?>
        <span><i class="fas fa-flag-checkered"></i><?= count($stages) ?> stage<?= count($stages) == 1 ? '' : 's' ?></span>
      </div>
      <?php endif; ?>
    </div>
    <div class="actions">
      <select class="sel" onchange="location='timing_board.php?event_id='+this.value" aria-label="Event">
        <?php foreach ($events as $ev): ?>
        <option value="<?= (int)$ev['id'] ?>" <?= $ev['id'] == $eventId ? 'selected' : '' ?>><?= h($ev['event_name']) ?></option>
        <?php endforeach; ?>
      </select>
      <a href="tc_checkin.php?event_id=<?= (int)$eventId ?>" class="btn primary"><i class="fas fa-clock"></i> TC Check-in</a>
      <a href="fan_results.php?event_id=<?= (int)$eventId ?>" target="_blank" class="btn"><i class="fas fa-users"></i> Fan View</a>
      <button class="btn" onclick="window.print()"><i class="fas fa-print"></i> Print</button>
    </div>
  </div>

  <?php if (empty($stages)): ?>
  <div class="board"><div class="empty">
    <i class="fas fa-table"></i>
    <p style="font-weight:600;font-size:1rem;margin-bottom:8px;color:var(--heading)">No stages set up for this event yet</p>
    <a class="btn primary" href="add_section.php"><i class="fas fa-plus"></i> Add Stage</a>
    <a class="btn" href="time_controls.php?event_id=<?= (int)$eventId ?>">Time Controls</a>
  </div></div>
  <?php else: ?>

  <section class="cards">
    <div class="card lead">
      <?php if ($leader): ?>
      <div class="plate">#<?= h($leader['car_number']) ?></div>
      <div>
        <div class="k">Rally Leader</div>
        <div class="v"><?= h($leader['driver_name']) ?></div>
        <div class="s"><?= h(trim(($leader['co_driver'] ?? '') . (($leader['vehicle_name'] ?? '') ? ' · ' . $leader['vehicle_name'] : ''), ' ·')) ?></div>
      </div>
      <div style="margin-left:auto;text-align:right">
        <div class="k">Total</div>
        <div class="v mono" style="color:var(--green)"><?= fmtT($overallData[$leaderId]['total_secs']) ?></div>
      </div>
      <?php else: ?>
      <div><div class="k">Rally Leader</div><div class="v" style="color:var(--mist)">No times yet</div></div>
      <?php endif; ?>
    </div>
    <div class="card"><div class="k">Lead Margin</div><div class="v mono"><?= ($leaderId && $secondSecs) ? '+' . fmtT($secondSecs - $overallData[$leaderId]['total_secs']) : '—' ?></div><div class="s">to P2</div></div>
    <div class="card"><div class="k">Stages Run</div><div class="v"><?= $stagesDone ?> <span style="color:var(--mist);font-size:1.1rem">/ <?= count($stages) ?></span></div><div class="s"><?= $lastStage ? 'Latest: ' . h($lastStage['section_code'] ?: $lastStage['section_name']) : 'Not started' ?></div></div>
    <div class="card"><div class="k">Classified</div><div class="v"><?= $classified ?> <span style="color:var(--mist);font-size:1.1rem">/ <?= count($drivers) ?></span></div><div class="s">cars with a time</div></div>
  </section>

  <section class="board">
    <div class="board-bar">
      <span class="key"><b style="background:var(--green)"></b> Fastest on stage</span>
      <span class="key"><b style="background:var(--blue)"></b> Notional time</span>
      <span class="key"><b style="background:var(--red)"></b> Penalty / DNF</span>
      <span class="key"><b style="background:var(--amber)"></b> On stage now</span>
      <span class="key"><i class="fas fa-satellite-dish" style="color:var(--mist)"></i> Tracker (GPS)</span>
      <span class="key"><i class="fas fa-flag-checkered" style="color:var(--mist)"></i> Marshal app</span>
      <span class="key" style="color:var(--heading)"><b style="background:var(--heading)"></b> Bold = time used</span>
      <span class="refresh" id="refresh"><?= $isLive ? 'Updating…' : 'Updated ' . date('H:i') ?></span>
    </div>
    <div class="scroll">
    <table>
      <thead>
        <tr>
          <th class="sticky">Pos · Car · Crew</th>
          <th class="ovr">Total</th>
          <th class="ovr">Gap</th>
          <th class="ovr">Penalties</th>
          <?php foreach ($stages as $st): ?>
          <th><span class="cd"><?= h($st['section_code'] ?: 'SS') ?></span><span class="nm"><?= h($st['section_name']) ?><?= $st['distance_km'] ? ' · ' . number_format($st['distance_km'], 1) . ' km' : '' ?></span></th>
          <?php endforeach; ?>
          <?php foreach ($tcs as $tc): if (in_array($tc['tc_type'], ['ss_start','flying_finish'])) continue; ?>
          <th class="tc"><span class="cd"><?= h($tc['tc_code']) ?></span><span class="nm">TC<?= $tc['allocated_minutes'] ? ' · ' . (int)$tc['allocated_minutes'] . ' min' : '' ?></span></th>
          <?php endforeach; ?>
        </tr>
      </thead>
      <tbody>
      <?php
      $pos = 0; $prevSecs = null; $prevStages = null;
      $leaderStages = $leaderId ? $overallData[$leaderId]['stages_run'] : 0;
      foreach ($orderedIds as $did):
          $d = $driverById[$did] ?? null; if (!$d) continue;
          $ovr = $overallData[$did]; $ran = $ovr['stages_run'] > 0;
          if ($ran) $pos++;
          $pc = $ran && $pos <= 3 ? 'p' . $pos : '';
          $pen = $ovr['road_pen'] + $ovr['stage_pen'];
      ?>
        <tr>
          <td class="sticky">
            <div class="drv">
              <span class="pos <?= $pc ?>"><?= $ran ? $pos : '–' ?></span>
              <span class="num"><?= $d['car_number'] !== '' && $d['car_number'] !== null ? '#' . h($d['car_number']) : '—' ?></span>
              <span class="who">
                <b><?= h($d['driver_name']) ?></b>
                <span><?= h(trim(($d['co_driver'] ?? '') . (($d['team_name'] ?? '') ? ' · ' . $d['team_name'] : ''), ' ·')) ?></span>
              </span>
            </div>
          </td>
          <td class="ovr">
            <?php if ($ran): ?>
              <div class="t big <?= $pos === 1 ? 'lead' : '' ?>"><?= fmtT($ovr['total_secs']) ?></div>
              <div class="sub"><?= $ovr['stages_run'] ?>/<?= count($stages) ?> stages</div>
            <?php else: ?><span class="chip rk">DNS</span><?php endif; ?>
          </td>
          <td class="ovr">
            <?php $behind = $leaderStages - $ovr['stages_run']; ?>
            <?php if (!$ran): ?><span class="none">—</span>
            <?php elseif ($behind > 0): ?>
              <div class="t" style="font-size:.85rem;color:var(--mist)">−<?= $behind ?> stage<?= $behind == 1 ? '' : 's' ?></div>
            <?php else: ?>
              <div class="t" style="font-size:.85rem;color:<?= $pos === 1 ? 'var(--green)' : 'var(--heading)' ?>"><?= fmtGapT($ovr['total_secs'], $leaderSecs) ?></div>
              <?php if ($pos > 1 && $prevSecs && $prevStages === $ovr['stages_run']): ?><div class="sub">+<?= fmtT($ovr['total_secs'] - $prevSecs) ?> to P<?= $pos - 1 ?></div><?php endif; ?>
            <?php endif; ?>
          </td>
          <td class="ovr">
            <?php if (!$ran): ?><span class="none">—</span>
            <?php elseif ($pen > 0): ?><span class="chip pen">+<?= $pen ?>s</span>
            <?php else: ?><span class="chip ok">Clean</span><?php endif; ?>
          </td>
          <?php foreach ($stages as $st):
              $t  = $allTimes[$did][$st['id']] ?? null;
              $m  = $marshalTimes[$did][$st['id']] ?? null;
              $o  = officialTime($did, $st['id']);
              $rk = $stageRank[$st['id']][$did] ?? null;
              $gpsSecs = ($t && in_array($t['status'], ['completed','notional']) && $t['total_seconds'] > 0) ? (float)$t['total_seconds'] : null;
              $mSecs   = ($m && !(int)$m['is_dnf'] && (float)$m['elapsed_seconds'] > 0) ? (float)$m['elapsed_seconds'] : null;
              $diff    = ($gpsSecs !== null && $mSecs !== null) ? $gpsSecs - $mSecs : null;
              $cls = ($o && empty($o['dnf']) && $rk === 1) ? 'fast' : (($o && !empty($o['notional'])) ? 'notional' : '');
          ?>
          <td class="<?= $cls ?>">
            <?php if (!$o): ?>
              <span class="none" data-live="<?= (int)$did ?>_<?= (int)$st['id'] ?>">—</span>
            <?php elseif (!empty($o['dnf'])): ?>
              <span class="chip dnf">DNF</span>
            <?php else: ?>
              <div class="t"><?= fmtT($o['secs']) ?></div>
              <div class="sub">
                <?php if ($rk): ?><span class="chip rk <?= $rk === 1 ? 'r1' : '' ?>">P<?= $rk ?></span><?php endif; ?>
                <?php if (!empty($o['notional'])): ?> <span class="chip not">notional</span><?php endif; ?>
                <?php if ($o['pen'] > 0): ?> <span class="chip pen">+<?= (int)$o['pen'] ?>s</span><?php endif; ?>
              </div>
            <?php endif; ?>
            <?php if ($gpsSecs !== null || $mSecs !== null || ($m && (int)$m['is_dnf'])): ?>
            <div class="src">
              <span class="<?= $o && $o['src'] === 'gps' ? 'on' : '' ?>" title="Tracker (GPS) time"><i class="fas fa-satellite-dish"></i> <?= $gpsSecs !== null ? fmtT($gpsSecs) : ($t && $t['status'] === 'dnf' ? 'DNF' : '—') ?></span>
              <span class="<?= $o && $o['src'] === 'marshal' ? 'on' : '' ?>" title="Marshal app time"><i class="fas fa-flag-checkered"></i> <?= $mSecs !== null ? fmtTenths($mSecs) : ($m && (int)$m['is_dnf'] ? 'DNF' : '—') ?></span>
              <?php if ($diff !== null && abs($diff) > 2): ?><span class="warn" title="Tracker and marshal times differ">Δ <?= ($diff > 0 ? '+' : '−') . number_format(abs($diff), 1) ?>s</span><?php endif; ?>
            </div>
            <?php endif; ?>
          </td>
          <?php endforeach; ?>
          <?php foreach ($tcs as $tc): if (in_array($tc['tc_type'], ['ss_start','flying_finish'])) continue; $ci = $allCheckins[$did][$tc['id']] ?? null; ?>
          <td>
            <?php if (!$ci): ?><span class="none">—</span>
            <?php else: ?>
              <div class="t" style="font-size:.85rem"><?= date('H:i:s', strtotime($ci['actual_checkin'])) ?></div>
              <div class="sub">
                <?php if ($ci['road_section_seconds'] !== null): ?><?= fmtT($ci['road_section_seconds']) ?> road · <?php endif; ?><?= $ci['checkin_method'] === 'gps' ? 'GPS' : 'manual' ?>
              </div>
              <?php if (($ci['penalty_seconds'] ?? 0) > 0): ?><span class="chip pen">+<?= (int)$ci['penalty_seconds'] ?>s <?= ($ci['time_diff_seconds'] ?? 0) > 0 ? 'late' : 'early' ?></span>
              <?php elseif ($ci['road_section_seconds'] !== null): ?><span class="chip ok">on time</span><?php endif; ?>
            <?php endif; ?>
          </td>
          <?php endforeach; ?>
        </tr>
      <?php if ($ran) { $prevSecs = $ovr['total_secs']; $prevStages = $ovr['stages_run']; } endforeach; ?>
      </tbody>
    </table>
    </div>
  </section>
  <?php endif; ?>
</main>

<?php if ($isLive && !empty($stages)): ?>
<script>
// Cars currently on a stage: running clock in their empty cell.
function fmtSecs(s){var m=Math.floor(s/60);return m+':'+('0'+(s%60)).slice(-2);}
var clocks={};
function pollLive(){
  fetch('api_live_runs.php',{credentials:'same-origin'}).then(function(r){return r.json();}).then(function(data){
    document.querySelectorAll('[data-live]').forEach(function(el){
      var k=el.dataset.live, run=data[k];
      if(run!==undefined){ clocks[k]={e:(typeof run==='object'?run.elapsed:run),ts:Date.now(),st:(run&&run.start_time)||''}; }
      else if(clocks[k]){ delete clocks[k]; location.reload(); }   // finished: reload to show the time
    });
    paint();
  }).catch(function(){});
}
function paint(){
  for(var k in clocks){
    var el=document.querySelector('[data-live="'+k+'"]'); if(!el) continue;
    var c=clocks[k], e=c.e+Math.round((Date.now()-c.ts)/1000);
    el.className='live-run'; el.innerHTML=fmtSecs(e)+(c.st?'<div class="sub">start '+c.st+'</div>':'');
  }
}
pollLive(); setInterval(pollLive,5000); setInterval(paint,1000);

// Whole board refreshes every 30 s so new finish times appear.
var left=30, out=document.getElementById('refresh');
setInterval(function(){ left--; if(out) out.textContent='Refresh in '+left+'s'; if(left<=0){ sessionStorage.setItem('tbScroll',JSON.stringify([scrollX,scrollY,document.querySelector('.scroll').scrollLeft])); location.reload(); } },1000);
try{var sp=JSON.parse(sessionStorage.getItem('tbScroll')||'null'); if(sp){scrollTo(sp[0],sp[1]); document.querySelector('.scroll').scrollLeft=sp[2]; sessionStorage.removeItem('tbScroll');}}catch(e){}
</script>
<?php endif; ?>
</body>
</html>
