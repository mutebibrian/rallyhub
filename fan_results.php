<?php
/**
 * fan_results.php — Rally Hub
 * Public fan-facing results page. No admin controls.
 * Share this URL with fans: yoursite.com/fan_results.php?event_id=X
 * Auto-refreshes every 30 seconds to stay live during the event.
 */
require_once 'config/database.php';

// ── Event selector ─────────────────────────────────────────────────────────
$events = $pdo->query("SELECT id, event_name, event_date, location, status FROM rally_events ORDER BY event_date DESC")->fetchAll();
$eventId = intval($_GET['event_id'] ?? 0);
if (!$eventId && !empty($events)) $eventId = $events[0]['id'];

$currentEvent = null;
foreach ($events as $e) { if ($e['id'] == $eventId) { $currentEvent = $e; break; } }

// ── Overall standings ──────────────────────────────────────────────────────
$standings = [];
if ($eventId) {
    $stmt = $pdo->prepare("
        SELECT d.id as driver_id, d.driver_name, d.co_driver, d.car_number,
               d.vehicle_name, d.team_name,
               COUNT(st.id)                      as sections_done,
               SUM(st.total_seconds)             as total_seconds,
               ROUND(AVG(st.avg_speed),1)        as avg_speed,
               SUM(st.penalty_seconds)           as total_penalties,
               SUM(CASE WHEN st.status='notional' THEN 1 ELSE 0 END) as notional_count
        FROM section_times st
        JOIN devices d ON st.device_id = d.id
        JOIN rally_sections s ON st.section_id = s.id
        WHERE (s.event_id=? OR st.event_id=?) AND st.status IN ('completed','notional') AND COALESCE(s.status,'') <> 'cancelled'
        GROUP BY d.id
        ORDER BY total_seconds ASC
    ");
    $stmt->execute([$eventId, $eventId]);
    $standings = $stmt->fetchAll();
}

// ── All sections with results ──────────────────────────────────────────────
$sections = [];
if ($eventId) {
    $sStmt = $pdo->prepare("
        SELECT s.id, s.section_name, s.section_code, s.distance_km, s.surface, s.difficulty
        FROM rally_sections s
        WHERE s.event_id = ? AND COALESCE(s.status,'') <> 'cancelled'
        ORDER BY s.section_name
    ");
    $sStmt->execute([$eventId]);
    $sections = $sStmt->fetchAll();

    foreach ($sections as &$sec) {
        $tStmt = $pdo->prepare("
            SELECT st.*, d.driver_name, d.co_driver, d.car_number, d.vehicle_name, d.team_name
            FROM section_times st
            JOIN devices d ON st.device_id = d.id
            WHERE st.section_id = ?
            ORDER BY st.total_seconds ASC
        ");
        $tStmt->execute([$sec['id']]);
        $sec['times'] = $tStmt->fetchAll();
        $sec['fastest'] = count($sec['times']) ? floatval($sec['times'][0]['total_seconds']) : null;
    }
    unset($sec);
}

// ── Stats ──────────────────────────────────────────────────────────────────
$totalStages     = count($sections);
$completedStages = count(array_filter($sections, fn($s) => count($s['times']) > 0));

function fmtShort($s) {
    if (!$s) return '—';
    return sprintf('%d:%02d', floor($s/60), intval($s)%60);
}
function fmtGap($secs, $leader) {
    if (!$secs || !$leader) return '—';
    $diff = $secs - $leader;
    if ($diff <= 0) return 'Leader';
    return '+' . fmtShort($diff);
}

$isLive = $currentEvent && $currentEvent['status'] === 'active';
$shareUrl = (isset($_SERVER['HTTPS']) ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'] . $_SERVER['PHP_SELF'] . '?event_id=' . $eventId;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta property="og:title" content="<?= htmlspecialchars($currentEvent['event_name'] ?? 'Rally Results') ?> — Rally Hub">
    <meta property="og:description" content="Live rally results <?= $currentEvent ? '· ' . htmlspecialchars($currentEvent['location'] ?? '') : '' ?>">
    <title><?= htmlspecialchars($currentEvent['event_name'] ?? 'Results') ?> — Rally Hub</title><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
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
        body{background:var(--bg);color:var(--text);font-family:'Barlow',sans-serif;font-size:14px;min-height:100vh;}

        /* ── TOP BAR ── */
        .topbar{background:var(--heading);display:flex;align-items:center;justify-content:space-between;padding:0 20px;height:52px;gap:16px;}
        .topbar-brand{font-family:'Barlow Condensed',sans-serif;font-size:1.1rem;font-weight:800;text-transform:uppercase;letter-spacing:0.06em;color:#fff;display:flex;align-items:center;gap:8px;text-decoration:none;}
        .topbar-brand i{color:var(--amber);}
        .live-chip{display:inline-flex;align-items:center;gap:6px;background:var(--red);color:#fff;padding:4px 12px;border-radius:20px;font-family:'Barlow Condensed',sans-serif;font-weight:700;text-transform:uppercase;letter-spacing:0.06em;font-size:0.72rem;}
        .live-dot{width:7px;height:7px;border-radius:50%;background:#fff;animation:blink 1s infinite;}
        @keyframes blink{0%,100%{opacity:1}50%{opacity:0.3}}
        .event-picker-top select{background:rgba(255,255,255,0.1);border:1px solid rgba(255,255,255,0.2);color:#fff;padding:5px 10px;border-radius:6px;font-family:'Barlow',sans-serif;font-size:0.82rem;outline:none;cursor:pointer;}
        .event-picker-top select option{background:var(--heading);color:#fff;}

        /* ── HERO ── */
        .hero{background:linear-gradient(135deg,var(--heading) 0%,#2d3340 100%);padding:28px 20px 24px;text-align:center;border-bottom:4px solid var(--amber);}
        .hero-event{font-family:'Barlow Condensed',sans-serif;font-weight:900;font-size:clamp(1.4rem,4vw,2.2rem);text-transform:uppercase;letter-spacing:0.04em;color:#fff;line-height:1.1;margin-bottom:6px;}
        .hero-meta{display:flex;align-items:center;justify-content:center;gap:16px;flex-wrap:wrap;color:rgba(255,255,255,0.6);font-size:0.82rem;margin-bottom:16px;}
        .hero-meta i{color:var(--amber);}
        .hero-stats{display:flex;justify-content:center;gap:24px;flex-wrap:wrap;}
        .hero-stat{text-align:center;}
        .hero-stat-val{font-family:'JetBrains Mono',monospace;font-weight:700;font-size:1.6rem;color:var(--amber);}
        .hero-stat-lbl{font-family:'Barlow Condensed',sans-serif;text-transform:uppercase;letter-spacing:0.07em;font-size:0.65rem;color:rgba(255,255,255,0.5);}

        /* ── PAGE WRAP ── */
        .wrap{padding:20px;max-width:960px;margin:0 auto;}

        /* ── PANEL ── */
        .panel{background:var(--surface);border:1px solid var(--border);border-radius:12px;overflow:hidden;margin-bottom:20px;box-shadow:0 2px 12px rgba(0,0,0,0.06);}
        .panel-head{padding:13px 18px;border-bottom:1px solid var(--border);background:var(--surface2);display:flex;align-items:center;justify-content:space-between;}
        .panel-title{font-family:'Barlow Condensed',sans-serif;font-weight:800;text-transform:uppercase;letter-spacing:0.05em;font-size:0.9rem;color:var(--heading);display:flex;align-items:center;gap:8px;}
        .panel-title i{color:var(--amber);}

        /* ── OVERALL STANDINGS ── */
        .standings-table{width:100%;border-collapse:collapse;}
        .standings-table thead th{background:var(--heading);color:rgba(255,255,255,0.7);font-family:'Barlow Condensed',sans-serif;text-transform:uppercase;letter-spacing:0.07em;font-size:0.7rem;padding:10px 16px;text-align:left;border-bottom:3px solid var(--amber);}
        .standings-table tbody tr{border-bottom:1px solid var(--border);transition:background 0.15s;}
        .standings-table tbody tr:last-child{border-bottom:none;}
        .standings-table tbody tr:hover{background:var(--amber-lt);}
        .standings-table td{padding:12px 16px;vertical-align:middle;}
        .standings-table tbody tr.pos-1{background:linear-gradient(90deg,rgba(201,162,39,0.1) 0%,transparent 60%);}
        .standings-table tbody tr.pos-2{background:linear-gradient(90deg,rgba(140,155,160,0.08) 0%,transparent 60%);}
        .standings-table tbody tr.pos-3{background:linear-gradient(90deg,rgba(160,99,58,0.08) 0%,transparent 60%);}
        .pos-badge{width:30px;height:30px;border-radius:7px;display:inline-flex;align-items:center;justify-content:center;font-family:'JetBrains Mono',monospace;font-weight:700;font-size:0.85rem;background:var(--surface2);color:var(--mist);}
        .pos-badge.gold{background:var(--gold);color:#fff;}
        .pos-badge.silver{background:var(--silver);color:#fff;}
        .pos-badge.bronze{background:var(--bronze);color:#fff;}
        .driver-cell{display:flex;align-items:center;gap:10px;}
        .d-av{width:34px;height:34px;border-radius:50%;background:var(--amber);color:#fff;display:flex;align-items:center;justify-content:center;font-family:'Barlow Condensed',sans-serif;font-weight:800;font-size:0.95rem;flex-shrink:0;}
        .d-name{font-weight:700;font-size:0.9rem;}
        .d-sub{font-size:0.7rem;color:var(--mist);margin-top:1px;}
        .car-num{display:inline-block;background:var(--heading);color:#fff;font-family:'JetBrains Mono',monospace;font-weight:700;font-size:0.72rem;padding:2px 7px;border-radius:4px;}
        .time-main{font-family:'JetBrains Mono',monospace;font-weight:700;font-size:1rem;color:var(--amber);}
        .time-main.leader{color:var(--green);}
        .gap-txt{font-family:'JetBrains Mono',monospace;font-size:0.75rem;color:var(--mist);margin-top:2px;}
        .notional-tag{background:var(--blue-lt);color:var(--blue);font-family:'Barlow Condensed',sans-serif;font-weight:700;text-transform:uppercase;font-size:0.62rem;padding:1px 5px;border-radius:3px;margin-left:4px;}

        /* ── SECTION RESULTS ── */
        .section-block{margin-bottom:16px;}
        .section-header{background:var(--heading);color:#fff;padding:12px 18px;display:flex;align-items:center;gap:12px;border-radius:10px 10px 0 0;}
        .section-header.no-times{border-radius:10px;cursor:default;}
        .sec-code{background:var(--amber);color:#fff;font-family:'Barlow Condensed',sans-serif;font-weight:800;font-size:0.78rem;padding:3px 9px;border-radius:5px;letter-spacing:0.06em;flex-shrink:0;}
        .sec-name{font-family:'Barlow Condensed',sans-serif;font-weight:700;font-size:1rem;text-transform:uppercase;letter-spacing:0.04em;flex:1;}
        .sec-meta{display:flex;gap:12px;font-size:0.72rem;color:rgba(255,255,255,0.55);flex-wrap:wrap;}
        .sec-meta span{display:flex;align-items:center;gap:4px;}
        .sec-meta i{color:var(--amber);}
        .no-times-msg{background:var(--surface2);padding:14px 18px;text-align:center;color:var(--mist);font-size:0.82rem;border-radius:0 0 10px 10px;border:1px solid var(--border);border-top:none;}

        .sec-table{width:100%;border-collapse:collapse;}
        .sec-table thead th{background:var(--surface2);padding:8px 16px;font-family:'Barlow Condensed',sans-serif;text-transform:uppercase;letter-spacing:0.06em;font-size:0.7rem;color:var(--mist);border-bottom:2px solid var(--amber);text-align:left;}
        .sec-table tbody tr{border-bottom:1px solid var(--border);}
        .sec-table tbody tr:last-child{border-bottom:none;}
        .sec-table tbody tr:hover{background:var(--amber-lt);}
        .sec-table td{padding:10px 16px;vertical-align:middle;}
        .sec-table tbody tr:first-child td{background:rgba(30,158,90,0.04);}
        .rank-num{font-family:'JetBrains Mono',monospace;font-weight:700;color:var(--mist);font-size:0.85rem;}
        .best-tag{background:var(--green);color:#fff;font-family:'Barlow Condensed',sans-serif;font-weight:700;text-transform:uppercase;font-size:0.6rem;letter-spacing:0.07em;padding:1px 6px;border-radius:3px;margin-left:5px;}
        .pen-tag{color:var(--red);font-family:'JetBrains Mono',monospace;font-size:0.72rem;margin-left:4px;}
        .status-pill{display:inline-block;padding:2px 8px;border-radius:10px;font-family:'Barlow Condensed',sans-serif;font-weight:700;text-transform:uppercase;font-size:0.66rem;letter-spacing:0.04em;}
        .sp-completed{background:var(--green-lt);color:var(--green);}
        .sp-notional{background:var(--blue-lt);color:var(--blue);}
        .sp-dnf{background:var(--red-lt);color:var(--red);}

        /* ── SHARE / REFRESH BAR ── */
        .action-bar{background:var(--surface);border:1px solid var(--border);border-radius:10px;padding:12px 16px;display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:20px;}
        .action-bar-label{font-family:'Barlow Condensed',sans-serif;font-weight:700;text-transform:uppercase;letter-spacing:0.05em;font-size:0.75rem;color:var(--mist);white-space:nowrap;}
        .share-url{flex:1;min-width:180px;padding:7px 10px;border:1px solid var(--border);border-radius:6px;background:var(--surface2);font-family:'JetBrains Mono',monospace;font-size:0.72rem;color:var(--mist);outline:none;cursor:pointer;}
        .share-btn{display:inline-flex;align-items:center;gap:6px;padding:7px 14px;border-radius:6px;font-family:'Barlow Condensed',sans-serif;font-weight:700;text-transform:uppercase;font-size:0.78rem;cursor:pointer;border:1px solid var(--border);background:var(--surface2);color:var(--text);text-decoration:none;transition:all 0.15s;white-space:nowrap;}
        .share-btn:hover,.share-btn.primary{background:var(--amber);color:#fff;border-color:var(--amber);}
        .share-btn.print:hover{background:var(--heading);color:#fff;border-color:var(--heading);}

        /* ── EMPTY ── */
        .empty{text-align:center;padding:50px 20px;color:var(--mist);}
        .empty i{font-size:3rem;color:var(--amber);opacity:0.35;display:block;margin-bottom:14px;}

        /* ── REFRESH NOTICE ── */
        .refresh-notice{text-align:center;font-size:0.72rem;color:var(--mist);padding:8px;border-top:1px solid var(--border);background:var(--surface2);}
        .refresh-notice span{font-family:'JetBrains Mono',monospace;font-weight:700;color:var(--amber);}

        /* ── PRINT ── */
        @media print{
            .topbar,.action-bar,.refresh-notice{display:none!important;}
            .hero{background:#fff!important;color:var(--heading)!important;border:2px solid var(--heading);}
            .hero-event,.hero-meta,.hero-stat-lbl{color:var(--heading)!important;}
            .hero-stat-val{color:var(--amber)!important;}
            .section-header{background:var(--heading)!important;-webkit-print-color-adjust:exact;print-color-adjust:exact;}
            body{background:#fff;}
        }

        /* ── MOBILE ── */
        @media(max-width:680px){
            .standings-table thead th:nth-child(3),
            .standings-table tbody td:nth-child(3),
            .standings-table thead th:nth-child(7),
            .standings-table tbody td:nth-child(7){display:none;}
            .sec-table thead th:nth-child(5),
            .sec-table tbody td:nth-child(5){display:none;}
            .wrap{padding:12px;}
            .hero{padding:20px 14px 18px;}
            .hero-stats{gap:14px;}
        }
    </style>
</head>
<body>

<!-- Top bar -->
<nav class="topbar">
    <a class="topbar-brand" href="fan_results.php"><img src="uploads/rallyhublogo.png" alt="Rally Hub" class="rh-logo" style="height:32px;width:auto;vertical-align:middle;background:#fff;border-radius:6px;padding:2px 6px;"></a>
    <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
        <?php if ($isLive): ?>
        <span class="live-chip"><span class="live-dot"></span> Live</span>
        <?php endif; ?>
        <div class="event-picker-top">
            <select onchange="location='fan_results.php?event_id='+this.value">
                <?php foreach ($events as $e): ?>
                <option value="<?= $e['id'] ?>" <?= $e['id']==$eventId?'selected':'' ?>><?= htmlspecialchars($e['event_name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    </div>
</nav>

<!-- Hero -->
<?php if ($currentEvent): ?>
<div class="hero">
    <div class="hero-event"><?= htmlspecialchars($currentEvent['event_name']) ?></div>
    <div class="hero-meta">
        <?php if ($currentEvent['event_date']): ?>
        <span><i class="fas fa-calendar"></i> <?= date('d M Y', strtotime($currentEvent['event_date'])) ?></span>
        <?php endif; ?>
        <?php if ($currentEvent['location']): ?>
        <span><i class="fas fa-map-marker-alt"></i> <?= htmlspecialchars($currentEvent['location']) ?></span>
        <?php endif; ?>
        <span><i class="fas fa-circle" style="color:<?= $isLive?'#3DDC84':'rgba(255,255,255,0.3)' ?>;font-size:0.5rem;"></i> <?= ucfirst($currentEvent['status']) ?></span>
    </div>
    <div class="hero-stats">
        <div class="hero-stat"><div class="hero-stat-val"><?= count($standings) ?></div><div class="hero-stat-lbl">Drivers</div></div>
        <div class="hero-stat"><div class="hero-stat-val"><?= $completedStages ?>/<?= $totalStages ?></div><div class="hero-stat-lbl">Stages done</div></div>
        <?php if (!empty($standings)): ?>
        <div class="hero-stat"><div class="hero-stat-val"><?= fmtShort($standings[0]['total_seconds']) ?></div><div class="hero-stat-lbl">Leader time</div></div>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<div class="wrap">

    <!-- Share bar -->
    <div class="action-bar">
        <span class="action-bar-label"><i class="fas fa-share-alt" style="color:var(--amber);margin-right:5px;"></i> Share with fans</span>
        <input type="text" class="share-url" id="shareUrl" value="<?= htmlspecialchars($shareUrl) ?>" readonly onclick="this.select()">
        <button class="share-btn primary" onclick="copyLink()"><i class="fas fa-copy"></i> Copy</button>
        <a class="share-btn print" href="javascript:window.print()"><i class="fas fa-print"></i> Print</a>
    </div>

    <?php if (empty($standings) && empty($sections)): ?>
    <div class="panel"><div class="empty"><i class="fas fa-stopwatch"></i><p>No results yet.<br>Results will appear here as stages are completed.</p></div></div>
    <?php else: ?>

    <!-- ── OVERALL STANDINGS ── -->
    <?php if (!empty($standings)): ?>
    <div class="panel">
        <div class="panel-head">
            <div class="panel-title"><i class="fas fa-trophy"></i> Overall Driver Standings</div>
            <span style="font-size:0.72rem;color:var(--mist);">Total accumulated time</span>
        </div>
        <?php $leaderTime = floatval($standings[0]['total_seconds']); $pos=1; ?>
        <div style="overflow-x:auto;">
            <table class="standings-table">
                <thead>
                    <tr>
                        <th style="width:44px;">Pos</th>
                        <th>Driver</th>
                        <th>Car</th>
                        <th>Stages</th>
                        <th>Total Time</th>
                        <th>Gap</th>
                        <th>Avg Speed</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($standings as $s):
                    $pc  = $pos===1?'pos-1':($pos===2?'pos-2':($pos===3?'pos-3':''));
                    $bc  = $pos===1?'gold':($pos===2?'silver':($pos===3?'bronze':''));
                    $med = $pos===1?'🥇':($pos===2?'🥈':($pos===3?'🥉':$pos));
                ?>
                <tr class="<?= $pc ?>">
                    <td><span class="pos-badge <?= $bc ?>"><?= $med ?></span></td>
                    <td>
                        <div class="driver-cell">
                            <div class="d-av"><?= strtoupper(substr($s['driver_name'],0,1)) ?></div>
                            <div>
                                <div class="d-name"><?= htmlspecialchars($s['driver_name']) ?></div>
                                <div class="d-sub">
                                    <?= $s['co_driver']?htmlspecialchars($s['co_driver']).' · ':'' ?>
                                    <?= htmlspecialchars($s['team_name']??'') ?>
                                    <?= $s['notional_count']>0?'<span class="notional-tag">'.intval($s['notional_count']).' notional</span>':'' ?>
                                </div>
                            </div>
                        </div>
                    </td>
                    <td><?= $s['car_number']?'<span class="car-num">#'.htmlspecialchars($s['car_number']).'</span>':'—' ?></td>
                    <td style="font-family:'JetBrains Mono',monospace;font-weight:600;"><?= $s['sections_done'] ?></td>
                    <td>
                        <div class="time-main <?= $pos===1?'leader':'' ?>"><?= fmtShort($s['total_seconds']) ?></div>
                    </td>
                    <td><div class="gap-txt"><?= fmtGap($s['total_seconds'], $leaderTime) ?></div></td>
                    <td style="font-family:'JetBrains Mono',monospace;font-size:0.82rem;"><?= $s['avg_speed'] ?> <small style="color:var(--mist);">km/h</small></td>
                </tr>
                <?php $pos++; endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

    <!-- ── SECTION-BY-SECTION RESULTS ── -->
    <div style="font-family:'Barlow Condensed',sans-serif;font-weight:800;text-transform:uppercase;letter-spacing:0.06em;font-size:0.85rem;color:var(--mist);margin-bottom:12px;padding-left:2px;">
        <i class="fas fa-list-ol" style="color:var(--amber);margin-right:6px;"></i> Stage by Stage Results
    </div>

    <?php foreach ($sections as $sec):
        $hasTimes = !empty($sec['times']);
    ?>
    <div class="section-block">
        <div class="section-header <?= !$hasTimes?'no-times':'' ?>">
            <?php if ($sec['section_code']): ?>
            <span class="sec-code"><?= htmlspecialchars($sec['section_code']) ?></span>
            <?php endif; ?>
            <span class="sec-name"><?= htmlspecialchars($sec['section_name']) ?></span>
            <div class="sec-meta">
                <?php if ($sec['distance_km']): ?>
                <span><i class="fas fa-road"></i> <?= number_format($sec['distance_km'],1) ?> km</span>
                <?php endif; ?>
                <?php if ($sec['surface']): ?>
                <span><i class="fas fa-layer-group"></i> <?= ucfirst($sec['surface']) ?></span>
                <?php endif; ?>
                <?php if ($sec['difficulty']): ?>
                <span><i class="fas fa-gauge"></i> <?= ucfirst($sec['difficulty']) ?></span>
                <?php endif; ?>
                <span><i class="fas fa-users"></i> <?= count($sec['times']) ?> driver<?= count($sec['times'])!=1?'s':'' ?></span>
            </div>
        </div>

        <?php if (!$hasTimes): ?>
        <div class="no-times-msg"><i class="fas fa-clock" style="color:var(--amber);margin-right:6px;"></i>No times recorded yet for this stage</div>
        <?php else: ?>
        <div style="border:1px solid var(--border);border-top:none;border-radius:0 0 10px 10px;overflow:hidden;">
            <table class="sec-table">
                <thead>
                    <tr>
                        <th style="width:40px;">Pos</th>
                        <th>Driver</th>
                        <th>Car</th>
                        <th>Time</th>
                        <th>Speed</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                <?php
                $spos = 1;
                $secFastest = $sec['fastest'];
                foreach ($sec['times'] as $t):
                    $isBest = floatval($t['total_seconds']) === floatval($secFastest) && $t['status']==='completed';
                ?>
                <tr>
                    <td><span class="rank-num"><?= $spos ?></span></td>
                    <td>
                        <div class="driver-cell">
                            <div class="d-av" style="width:28px;height:28px;font-size:0.78rem;flex-shrink:0;"><?= strtoupper(substr($t['driver_name'],0,1)) ?></div>
                            <div>
                                <div style="font-weight:600;font-size:0.88rem;"><?= htmlspecialchars($t['driver_name']) ?></div>
                                <?php if ($t['co_driver']): ?><div style="font-size:0.7rem;color:var(--mist);"><?= htmlspecialchars($t['co_driver']) ?></div><?php endif; ?>
                            </div>
                        </div>
                    </td>
                    <td><?= $t['car_number']?'<span class="car-num">#'.htmlspecialchars($t['car_number']).'</span>':'—' ?></td>
                    <td>
                        <span style="font-family:'JetBrains Mono',monospace;font-weight:700;font-size:0.95rem;color:<?= $isBest?'var(--green)':'var(--amber)' ?>;">
                            <?= fmtShort($t['total_seconds']) ?>
                        </span>
                        <?php if ($isBest): ?><span class="best-tag">Best</span><?php endif; ?>
                        <?php if ($t['penalty_seconds']>0): ?><span class="pen-tag">+<?= $t['penalty_seconds'] ?>s pen</span><?php endif; ?>
                    </td>
                    <td style="font-family:'JetBrains Mono',monospace;font-size:0.8rem;"><?= round($t['avg_speed'],1) ?> <small style="color:var(--mist);">km/h</small></td>
                    <td><span class="status-pill sp-<?= $t['status'] ?>"><?= ucfirst(str_replace('_',' ',$t['status'])) ?></span></td>
                </tr>
                <?php $spos++; endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
    <?php endforeach; ?>

    <?php endif; ?>

    <!-- Refresh notice -->
    <div class="refresh-notice">
        <?php if ($isLive): ?>
        <i class="fas fa-rotate" style="color:var(--amber);margin-right:4px;"></i>
        Page refreshes automatically every <span>30 seconds</span> · Last updated <?= date('H:i:s') ?>
        <?php else: ?>
        <i class="fas fa-check-circle" style="color:var(--green);margin-right:4px;"></i>
        Final results · <?= date('d M Y H:i', strtotime($currentEvent['event_date'] ?? 'now')) ?>
        <?php endif; ?>
    </div>

</div>

<script>
function copyLink() {
    const input = document.getElementById('shareUrl');
    input.select();
    navigator.clipboard.writeText(input.value).then(() => {
        const btn = event.target.closest('button');
        const orig = btn.innerHTML;
        btn.innerHTML = '<i class="fas fa-check"></i> Copied!';
        btn.style.background = 'var(--green)';
        btn.style.borderColor = 'var(--green)';
        setTimeout(() => { btn.innerHTML = orig; btn.style.background=''; btn.style.borderColor=''; }, 2000);
    });
}

<?php if ($isLive): ?>
// Auto-refresh every 30 seconds when event is live
let countdown = 30;
setInterval(() => {
    countdown--;
    if (countdown <= 0) location.reload();
}, 1000);
<?php endif; ?>
</script>

</body>
</html>
