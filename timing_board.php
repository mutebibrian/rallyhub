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
        $t = $allTimes[$did][$st['id']] ?? null;
        if ($t && in_array($t['status'], ['completed','notional'])) {
            $stageSecs += intval($t['total_seconds']);
            $stagePen  += intval($t['penalty_seconds']);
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

// Sort — drivers with times first, then by total
uasort($overallData, function($a,$b){
    if ($a['stages_run'] > 0 && $b['stages_run'] === 0) return -1;
    if ($a['stages_run'] === 0 && $b['stages_run'] > 0) return 1;
    return $a['total_secs'] - $b['total_secs'];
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

function fmtT($s) { if (!$s || intval($s)<=0) return '--'; $m=floor($s/60); $ss=intval($s)%60; return sprintf('%d:%02d',$m,$ss); }
function fmtGapT($s,$l) { if (!$s||!$l) return ''; $d=$s-$l; if($d<=0)return'Leader'; return'+'.fmtT($d); }
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Timing Board — Rally Hub</title><link rel="icon" type="image/png" href="favicon.png">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;700;800;900&family=Barlow:wght@400;500;600&family=JetBrains+Mono:wght@500;700&display=swap" rel="stylesheet">
<style>
:root{
    --bg:#F0EDE6;--surface:#FFF;--surface2:#F7F4EF;
    --border:rgba(0,0,0,0.08);--amber:#D9831E;--amber-lt:#FEF3E2;
    --green:#1E9E5A;--green-lt:#E8F5EE;
    --red:#D7263D;--red-lt:#FDECEA;
    --blue:#1565C0;--blue-lt:#E3F0FF;
    --gold:#C9A227;--silver:#8C9BA0;--bronze:#A0633A;
    --mist:#6B7280;--text:#1A1D23;--heading:#111318;
}
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0;}
body{background:var(--bg);color:#111318;font-family:'Barlow',sans-serif;font-size:13px;min-height:100vh;}

/* TOPBAR */
.topbar{background:var(--heading);display:flex;align-items:center;padding:0 20px;height:54px;gap:20px;position:sticky;top:0;z-index:100;}
.topbar-brand{font-family:'Barlow Condensed',sans-serif;font-size:1.15rem;font-weight:800;text-transform:uppercase;letter-spacing:0.06em;color:#fff;display:flex;align-items:center;gap:8px;text-decoration:none;}
.topbar-brand i{color:var(--amber);}
.topbar-nav{display:flex;align-items:center;gap:1px;flex:1;overflow-x:auto;}
.topbar-nav a{color:rgba(255,255,255,0.45);text-decoration:none;padding:0 12px;height:54px;display:flex;align-items:center;font-family:'Barlow Condensed',sans-serif;font-weight:600;font-size:0.77rem;text-transform:uppercase;letter-spacing:0.06em;transition:all 0.15s;white-space:nowrap;border-bottom:3px solid transparent;}
.topbar-nav a:hover{color:#fff;background:rgba(255,255,255,0.07);}
.topbar-nav a.active{color:var(--amber);border-bottom-color:var(--amber);}
.topbar-nav a.btn-cta{background:var(--amber);color:#fff;border-radius:6px;height:32px;border-bottom:none;margin-left:6px;padding:0 14px;}
.topbar-nav a.btn-cta:hover{background:#b8691a;}
.live-chip{display:inline-flex;align-items:center;gap:6px;background:var(--red);color:#fff;padding:4px 12px;border-radius:20px;font-family:'Barlow Condensed',sans-serif;font-weight:700;text-transform:uppercase;font-size:0.7rem;flex-shrink:0;}
.live-dot{width:7px;height:7px;border-radius:50%;background:#fff;animation:blink 1s infinite;}
@keyframes blink{0%,100%{opacity:1}50%{opacity:0.3}}

/* WRAP */
.wrap{padding:16px;max-width:100%;}

/* TOOLBAR */
.toolbar{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;margin-bottom:14px;}
.toolbar-left{display:flex;align-items:center;gap:10px;flex-wrap:wrap;}
.page-title{font-family:'Barlow Condensed',sans-serif;font-weight:900;font-size:1.6rem;text-transform:uppercase;color:var(--heading);}
.page-title i{color:var(--amber);}
.event-sel{background:var(--surface);border:1px solid var(--border);border-radius:6px;padding:7px 12px;color:#111318;font-family:'Barlow',sans-serif;font-size:0.85rem;outline:none;}
.event-sel:focus{border-color:var(--amber);}
.btn-act{display:inline-flex;align-items:center;gap:6px;padding:8px 14px;border-radius:7px;font-family:'Barlow Condensed',sans-serif;font-weight:700;text-transform:uppercase;font-size:0.77rem;cursor:pointer;border:1px solid var(--border);background:var(--surface);color:#111318;text-decoration:none;transition:all 0.15s;}
.btn-act:hover{background:var(--amber);color:#fff;border-color:var(--amber);}
.btn-act.primary{background:var(--amber);color:#fff;border-color:var(--amber);}
.btn-act.primary:hover{background:#b8691a;}

/* LEGEND */
.legend{display:flex;gap:14px;flex-wrap:wrap;background:var(--surface);border:1px solid var(--border);border-radius:8px;padding:9px 14px;margin-bottom:12px;font-size:0.72rem;align-items:center;}
.leg-item{display:flex;align-items:center;gap:5px;color:var(--mist);}
.leg-dot{width:10px;height:10px;border-radius:2px;flex-shrink:0;}
.refresh-cd{margin-left:auto;font-family:'JetBrains Mono',monospace;font-size:0.72rem;color:var(--mist);}

/* TIMING TABLE WRAPPER */
.timing-wrap{overflow-x:auto;border-radius:10px;box-shadow:0 2px 12px rgba(0,0,0,0.07);}
.timing-table{border-collapse:collapse;min-width:100%;background:var(--surface);}

/* HEADER ROWS */
.timing-table th{
    background:var(--heading);
    color:rgba(255,255,255,0.65);
    font-family:'Barlow Condensed',sans-serif;
    text-transform:uppercase;letter-spacing:0.07em;font-size:0.67rem;
    padding:9px 12px;text-align:center;
    border-right:1px solid rgba(255,255,255,0.07);
    white-space:nowrap;
    position:sticky;top:54px;z-index:5;
}
.timing-table th.col-driver{text-align:left;min-width:180px;position:sticky;left:0;z-index:6;background:var(--heading);}
.timing-table th.col-overall{background:#1a1f2a;border-left:2px solid var(--amber);}
.timing-table th.col-stage{background:#111620;min-width:90px;text-align:center;}
.timing-table th.col-tc{background:#0f1318;border-left:1px dashed rgba(255,255,255,0.1);}

.timing-table th.sub{
    background:#0d1018;
    font-size:0.6rem;color:rgba(255,255,255,0.3);
    padding:3px 12px;top:calc(54px + 38px);
}
.timing-table th.sub.col-driver{position:sticky;left:0;z-index:6;background:#0d1018;}
.timing-table th.sub.col-overall{background:#141824;}
.timing-table th.sub.col-stage{background:#0d1115;}
.timing-table th.sub.col-tc{background:#0b0f13;}

/* BODY ROWS */
.timing-table tbody tr{border-bottom:1px solid var(--border);transition:background 0.12s;}
.timing-table tbody tr:last-child{border-bottom:none;}
.timing-table tbody tr:hover td{background:var(--amber-lt)!important;}
.timing-table td{text-align:center;padding:10px 12px;text-align:center;vertical-align:middle;border-right:1px solid var(--border);white-space:nowrap;}
.timing-table td.col-driver{text-align:left;position:sticky;left:0;z-index:2;background:var(--surface);width:200px;min-width:160px;max-width:200px;}
.timing-table tbody tr:nth-child(even) td.col-driver{background:var(--surface2);}
.timing-table td.col-overall{background:#FEFAF4;border-left:2px solid var(--amber);}

/* POSITION HIGHLIGHTS */
.timing-table tbody tr.pos-1 td.col-driver{background:linear-gradient(90deg,rgba(201,162,39,0.14),var(--surface))!important;}
.timing-table tbody tr.pos-2 td.col-driver{background:linear-gradient(90deg,rgba(140,155,160,0.1),var(--surface))!important;}
.timing-table tbody tr.pos-3 td.col-driver{background:linear-gradient(90deg,rgba(160,99,58,0.1),var(--surface))!important;}

/* DRIVER CELL */
.driver-cell{display:flex;align-items:center;gap:8px;}
.pos-badge{width:28px;height:28px;border-radius:6px;display:inline-flex;align-items:center;justify-content:center;font-family:'JetBrains Mono',monospace;font-weight:700;font-size:0.78rem;background:var(--surface2);color:var(--mist);flex-shrink:0;}
.pos-badge.gold{background:var(--gold);color:#fff;}
.pos-badge.silver{background:var(--silver);color:#fff;}
.pos-badge.bronze{background:var(--bronze);color:#fff;}
.car-badge{background:var(--heading);color:#fff;font-family:'JetBrains Mono',monospace;font-weight:700;font-size:0.68rem;padding:2px 6px;border-radius:4px;flex-shrink:0;}
.driver-name{font-weight:700;font-size:0.86rem;line-height:1.1;color:#111318;}
.driver-sub{font-size:0.65rem;color:var(--mist);margin-top:1px;}

/* TIME CELLS */
.t-main{font-family:'JetBrains Mono',monospace;font-weight:700;font-size:1.05rem;color:var(--amber);}
.t-main.fastest{color:var(--green);}
.t-main.notional{color:var(--blue);}
.t-main.leader{color:var(--green);}
.t-main.dnf{color:var(--red);font-weight:400;}
.t-main.empty{color:var(--mist);font-weight:400;font-size:0.72rem;}
.t-sub{font-family:'JetBrains Mono',monospace;font-size:0.62rem;margin-top:2px;}
.t-sub.pen{color:var(--red);}
.t-sub.ok{color:var(--green);}
.t-sub.gap{color:var(--mist);}
.t-sub.note{color:var(--blue);}

/* OVERALL CELL */
.ovr-time{font-family:'JetBrains Mono',monospace;font-weight:700;font-size:1rem;color:var(--amber);}.timing-table tbody tr.pos-1 td .ovr-time{color:var(--green)!important;}
.ovr-time.leader{color:var(--green);}
.ovr-pen{font-family:'JetBrains Mono',monospace;font-size:0.68rem;color:var(--red);margin-top:2px;}
.ovr-ok{font-size:0.68rem;color:var(--green);margin-top:2px;}

/* TC CELL */
.tc-time{font-family:'JetBrains Mono',monospace;font-weight:700;font-size:0.8rem;}
.tc-road{font-family:'JetBrains Mono',monospace;font-size:0.62rem;color:var(--mist);margin-top:1px;}
.tc-pen{font-size:0.62rem;color:var(--red);margin-top:1px;}
.tc-ok{font-size:0.62rem;color:var(--green);margin-top:1px;}
.tc-src{font-size:0.58rem;color:var(--mist);}

/* EMPTY STATE */
.empty{text-align:center;padding:60px 20px;color:var(--mist);}
.empty i{font-size:3rem;color:var(--amber);opacity:0.35;display:block;margin-bottom:14px;}

/* MOBILE */
@media(max-width:768px){
    .topbar-nav{display:none;}
    .wrap{padding:10px;}
    .timing-table th{font-size:0.6rem;padding:7px 8px;}
    .timing-table td{text-align:center;padding:8px;font-size:0.82rem;}
}

/* PRINT */
@media print{
    .topbar,.toolbar .btn-act,.legend{display:none!important;}
    .timing-table th{position:static!important;}
    .timing-table td.col-driver{position:static!important;}
    body{background:#fff;}
}

/* ===== HARDCODED OVERRIDE — bypass CSS variable resolution ===== */
.driver-name { color: #111318 !important; font-weight: 700 !important; }
.t-main { color: #D9831E !important; }
.t-main.fastest { color: #1E9E5A !important; }
.t-main.leader { color: #1E9E5A !important; }
.t-main.empty { color: #6B7280 !important; }
.t-main.notional { color: #1565C0 !important; }
.t-main.dnf { color: #D7263D !important; }
.ovr-time { color: #D9831E !important; }
.ovr-time.leader { color: #1E9E5A !important; }
.timing-table tbody tr.pos-1 td .ovr-time { color: #1E9E5A !important; }
.timing-table tbody tr.pos-1 td .t-main { color: #D9831E !important; }
.timing-table tbody tr.pos-1 td .t-main.fastest { color: #1E9E5A !important; }
</style>

<style id="ov">
.driver-name{color:#111318!important;font-weight:700!important;font-size:0.88rem!important;line-height:1.2!important;}
.t-main{color:#B86F00!important;font-size:1rem!important;font-weight:700!important;}
.t-main.fastest{color:#1E9E5A!important;}
.t-main.leader{color:#1E9E5A!important;}
.t-main.empty{color:#9CA3AF!important;font-size:0.75rem!important;font-weight:400!important;}
.t-main.dnf{color:#D7263D!important;}
.t-main.notional{color:#1565C0!important;}
.ovr-time{color:#B86F00!important;font-size:0.95rem!important;}
.ovr-time.leader{color:#1E9E5A!important;}
tr.pos-1 .ovr-time{color:#1E9E5A!important;}
tr.pos-1 .t-main{color:#B86F00!important;}
tr.pos-1 .t-main.fastest{color:#1E9E5A!important;}
</style>
</head>
<body>

<!-- TOPBAR -->
<nav class="topbar">
    <a class="topbar-brand" href="index.php"><img src="uploads/rallyhublogo.png" alt="Rally Hub" class="rh-logo" style="height:32px;width:auto;vertical-align:middle;background:#fff;border-radius:6px;padding:2px 6px;"></a>
    <div class="topbar-nav">
        <a href="index.php">Dashboard</a>
        <a href="events.php">Events</a>
        <a href="sections.php">Sections</a>
        <a href="time_controls.php">Time Controls</a>
        <a href="timing_board.php" class="active">Timing Board</a>
        <a href="tc_checkin.php">TC Check-in</a>
        <a href="blocked_stage.php">Blocked Stage</a>
        <a href="results.php">Results</a>
        <a href="fan_results.php?event_id=<?= $eventId ?>" target="_blank">Fan View</a>
        <a href="add_section.php" class="btn-cta"><i class="fas fa-plus"></i> Add Stage</a>
    </div>
    <?php if ($isLive): ?>
    <span class="live-chip"><span class="live-dot"></span> Live</span>
    <?php endif; ?>
</nav>

<div class="wrap">

    <!-- TOOLBAR -->
    <div class="toolbar">
        <div class="toolbar-left">
            <div class="page-title"><i class="fas fa-table"></i> Timing Board</div>
            <select class="event-sel" onchange="location='timing_board.php?event_id='+this.value">
                <?php foreach ($events as $ev): ?>
                <option value="<?= $ev['id'] ?>" <?= $ev['id']==$eventId?'selected':'' ?>><?= htmlspecialchars($ev['event_name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <a href="tc_checkin.php?event_id=<?= $eventId ?>" class="btn-act primary"><i class="fas fa-clock"></i> TC Check-in</a>
            <a href="blocked_stage.php?event_id=<?= $eventId ?>" class="btn-act"><i class="fas fa-road-barrier"></i> Blocked Stage</a>
            <a href="fan_results.php?event_id=<?= $eventId ?>" target="_blank" class="btn-act"><i class="fas fa-users"></i> Fan View</a>
            <button class="btn-act" onclick="window.print()"><i class="fas fa-print"></i> Print</button>
        </div>
    </div>

    <!-- LEGEND -->
    <div class="legend">
        <div class="leg-item"><div class="leg-dot" style="background:var(--green);"></div> Fastest stage time</div>
        <div class="leg-item"><div class="leg-dot" style="background:var(--amber);"></div> Completed</div>
        <div class="leg-item"><div class="leg-dot" style="background:var(--blue);"></div> Notional (pro-rated)</div>
        <div class="leg-item"><div class="leg-dot" style="background:var(--red);"></div> DNF / Penalty</div>
        <div class="leg-item"><div class="leg-dot" style="background:var(--mist);"></div> No time yet</div>
        <?php if (!empty($tcs)): ?>
        <div class="leg-item"><div class="leg-dot" style="background:#1565C0;"></div> TC Check-in</div>
        <?php endif; ?>
        <div class="refresh-cd" id="refreshCd">
            <?= $isLive ? 'Auto-refresh in <span id="secs">15</span>s' : 'Final results · '.date('d M Y') ?>
        </div>
    </div>

    <?php if (empty($stages)): ?>
    <div style="background:var(--surface);border:1px solid var(--border);border-radius:10px;">
        <div class="empty">
            <i class="fas fa-table"></i>
            <p style="font-size:1rem;font-weight:600;margin-bottom:8px;">No stages set up for this event</p>
            <a href="add_section.php" style="color:var(--amber);">Add Stages</a> ·
            <a href="time_controls.php?event_id=<?= $eventId ?>" style="color:var(--amber);margin-left:6px;">Add Time Controls</a>
        </div>
    </div>
    <?php else: ?>

    <!-- TIMING TABLE -->
    <div class="timing-wrap">
        <table class="timing-table">
            <thead>
                <!-- Row 1: column group headers -->
                <tr>
                    <th class="col-driver">Driver</th>
                    <th class="col-overall" colspan="3">Overall</th>
                    <?php foreach ($stages as $st): ?>
                    <th class="col-stage">
                        <?= htmlspecialchars($st['section_code'] ?: 'SS') ?><br>
                        <span style="font-weight:400;font-size:0.6rem;opacity:0.55;"><?= number_format($st['distance_km'],1) ?>km</span>
                    </th>
                    <?php endforeach; ?>
                    <?php foreach ($tcs as $tc):
                        if (in_array($tc['tc_type'],['ss_start','flying_finish'])) continue;
                    ?>
                    <th class="col-tc">
                        <?= htmlspecialchars($tc['tc_code']) ?><br>
                        <span style="font-weight:400;font-size:0.6rem;opacity:0.5;"><?= $tc['allocated_minutes'] ? $tc['allocated_minutes'].'min' : '' ?></span>
                    </th>
                    <?php endforeach; ?>
                </tr>
                <!-- Row 2: sub-labels -->
                <tr>
                    <th class="sub col-driver">Car · Team</th>
                    <th class="sub col-overall">Stage time</th>
                    <th class="sub col-overall">Penalties</th>
                    <th class="sub col-overall">Total</th>
                    <?php foreach ($stages as $st): ?>
                    <th class="sub col-stage"><?= ucfirst($st['surface'] ?? '') ?></th>
                    <?php endforeach; ?>
                    <?php foreach ($tcs as $tc):
                        if (in_array($tc['tc_type'],['ss_start','flying_finish'])) continue;
                    ?>
                    <th class="sub col-tc">check-in · road time</th>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
            <?php
            $pos = 1;
            foreach ($orderedIds as $did):
                $d   = $driverById[$did] ?? null;
                if (!$d) continue;
                $ovr = $overallData[$did];
                $posClass  = $pos===1?'pos-1':($pos===2?'pos-2':($pos===3?'pos-3':''));
                $badgeClass= $pos===1?'gold':($pos===2?'silver':($pos===3?'bronze':''));
                $med = $pos===1?'🥇':($pos===2?'🥈':($pos===3?'🥉':$pos));
                $totalPen  = $ovr['road_pen'] + $ovr['stage_pen'];
            ?>
            <tr class="<?= $posClass ?>">

                <!-- Driver cell -->
                <td class="col-driver">
                    <div class="driver-cell">
                        <span class="pos-badge <?= $badgeClass ?>"><?= $ovr['stages_run']>0 ? $med : '—' ?></span>
                        <?php if ($d['car_number']): ?><span class="car-badge">#<?= htmlspecialchars($d['car_number']) ?></span><?php endif; ?>
                        <div>
                            <div class="driver-name" style="color:#1A1D23;font-weight:700;"><?= htmlspecialchars($d['driver_name']) ?></div>
                            <div class="driver-sub"><?= htmlspecialchars($d['team_name'] ?? '') ?></div>
                        </div>
                    </div>
                </td>

                <!-- Overall: stage time -->
                <td class="col-overall">
                    <?php if ($ovr['stages_run'] > 0): ?>
                    <div class="ovr-time <?= $pos===1?'leader':'' ?>"><?= fmtT($ovr['stage_secs']) ?></div>
                    <div class="t-sub gap"><?= $ovr['stages_run'] ?> stage<?= $ovr['stages_run']!=1?'s':'' ?></div>
                    <?php else: ?><span class="t-main empty">DNS</span><?php endif; ?>
                </td>

                <!-- Overall: penalties -->
                <td class="col-overall">
                    <?php if ($totalPen > 0): ?>
                    <div class="ovr-pen">+<?= $totalPen ?>s</div>
                    <?php else: ?>
                    <div class="ovr-ok">✓ Clean</div>
                    <?php endif; ?>
                </td>

                <!-- Overall: total -->
                <td class="col-overall">
                    <?php if ($ovr['stages_run'] > 0): ?>
                    <div class="ovr-time <?= $pos===1?'leader':'' ?>"><?= fmtT($ovr['total_secs']) ?></div>
                    <div class="t-sub gap"><?= fmtGapT($ovr['total_secs'], $leaderSecs) ?></div>
                    <?php else: ?><span class="t-main empty">—</span><?php endif; ?>
                </td>

                <!-- Stage time cells -->
                <?php foreach ($stages as $st):
                    $t = $allTimes[$did][$st['id']] ?? null;
                    $isFastest = $t && $t['status']==='completed' && floatval($t['total_seconds']) === floatval($fastestPerStage[$st['id']] ?? null);
                ?>
                <td>
                    <?php if (!$t): ?>
                        <span class="t-main empty" data-live="<?= $did ?>_<?= $st['id'] ?>">—</span>
                    <?php elseif ($t['status'] === 'dnf'): ?>
                        <span class="t-main dnf">DNF</span>
                    <?php else: ?>
                        <div class="t-main <?= $isFastest?'fastest':($t['status']==='notional'?'notional':'') ?>">
                            <?= fmtT($t['total_seconds']) ?>
                        </div>
                        <?php if ($t['status']==='notional'): ?>
                            <div class="t-sub note">notional</div>
                        <?php elseif ($t['penalty_seconds'] > 0): ?>
                            <div class="t-sub pen">+<?= $t['penalty_seconds'] ?>s pen</div>
                        <?php elseif ($isFastest): ?>
                            <div class="t-sub ok">⚡ fastest</div>
                        <?php endif; ?>
                        <?php if (!empty($t['start_time'])): ?>
                            <div class="t-sub" style="color:#6B7280;font-size:0.6rem;margin-top:2px;">▶ <?= date('H:i:s', strtotime($t['start_time'])) ?></div>
                        <?php endif; ?>
                    <?php endif; ?>
                </td>
                <?php endforeach; ?>

                <!-- TC check-in cells -->
                <?php foreach ($tcs as $tc):
                    if (in_array($tc['tc_type'],['ss_start','flying_finish'])) continue;
                    $ci = $allCheckins[$did][$tc['id']] ?? null;
                ?>
                <td>
                    <?php if (!$ci): ?>
                        <span class="t-main empty">—</span>
                    <?php else: ?>
                        <div class="tc-time"><?= date('H:i:s', strtotime($ci['actual_checkin'])) ?></div>
                        <?php if ($ci['road_section_seconds'] !== null): ?>
                        <div class="tc-road"><?= fmtT($ci['road_section_seconds']) ?> road</div>
                        <?php if (($ci['time_diff_seconds'] ?? 0) > 0): ?>
                            <div class="tc-pen">+<?= $ci['penalty_seconds'] ?>s late</div>
                        <?php elseif (($ci['time_diff_seconds'] ?? 0) < -30): ?>
                            <div class="tc-pen">+<?= $ci['penalty_seconds'] ?>s early</div>
                        <?php else: ?>
                            <div class="tc-ok">✓ on time</div>
                        <?php endif; ?>
                        <?php endif; ?>
                        <div class="tc-src"><?= $ci['checkin_method']==='gps'?'GPS':'manual' ?></div>
                    <?php endif; ?>
                </td>
                <?php endforeach; ?>

            </tr>
            <?php $pos++; endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>

</div>

<?php if ($isLive): ?>
<script>
function fmtSecs(s){var m=Math.floor(s/60),ss=('0'+(s%60)).slice(-2);return m+':'+ss;}
var _liveClocks={};

function pollLive(){
  fetch('api_live_runs.php').then(function(r){return r.json();}).then(function(data){
    document.querySelectorAll('[data-live]').forEach(function(el){
      var key=el.dataset.live;
      if(data[key]!==undefined){
        var run=data[key];
        var elapsed=(typeof run==='object')?run.elapsed:run;
        var startLabel=(typeof run==='object'&&run.start_time)?run.start_time:'';
        _liveClocks[key]={elapsed:elapsed,ts:Date.now(),startLabel:startLabel};
        renderLiveCell(el,elapsed,startLabel);
      } else if(el.innerHTML.indexOf('\u25ba')===0||el.innerHTML.indexOf('▶')>=0){
        location.reload();
      }
    });
  }).catch(function(){});
}

function renderLiveCell(el,elapsed,startLabel){
  var html='<div style="font-family:\'JetBrains Mono\',monospace;font-weight:700;font-size:0.9rem;color:#e67e22;">▶ '+fmtSecs(elapsed)+'</div>';
  if(startLabel){html+='<div style="font-size:0.62rem;color:#6B7280;margin-top:2px;">Start '+startLabel+'</div>';}
  el.innerHTML=html;
}

setInterval(function(){
  document.querySelectorAll('[data-live]').forEach(function(el){
    var key=el.dataset.live;
    if(_liveClocks[key]){
      var c=_liveClocks[key];
      var extra=Math.round((Date.now()-c.ts)/1000);
      renderLiveCell(el,c.elapsed+extra,c.startLabel);
    }
  });
},1000);

pollLive();
setInterval(pollLive,5000);
</script>
<?php endif; ?>


<style id="fix-override">
.driver-name,tr td .driver-name{color:#111318!important;font-weight:700!important;font-size:0.87rem!important;}
.t-main{color:#D9831E!important;}
.t-main.fastest{color:#1E9E5A!important;}
.t-main.leader{color:#1E9E5A!important;}
.t-main.empty{color:#9CA3AF!important;font-weight:400!important;font-size:0.75rem!important;}
.t-main.dnf{color:#D7263D!important;}
.t-main.notional{color:#1565C0!important;}
.ovr-time{color:#D9831E!important;}
.ovr-time.leader{color:#1E9E5A!important;}
tr.pos-1 .ovr-time{color:#1E9E5A!important;}
tr.pos-1 .t-main{color:#D9831E!important;}
tr.pos-1 .t-main.fastest{color:#1E9E5A!important;}
</style>
</body>
</html>
