<?php
/**
 * results_widget.php — Rally Hub
 * Embed this in index.php dashboard with:
 * <?php include 'results_widget.php'; ?>
 * Or access directly as a standalone page.
 */
if (!isset($pdo)) require_once 'config/database.php';

// Latest active or most recent event
$event = $pdo->query("
    SELECT * FROM rally_events
    ORDER BY FIELD(status,'active','upcoming','completed') ASC, event_date DESC
    LIMIT 1
")->fetch(PDO::FETCH_ASSOC);

$eventId = $event['id'] ?? 0;
$standings = [];
$fastest   = [];

if ($eventId) {
    // Overall standings
    $stmt = $pdo->prepare("
        SELECT d.driver_name, d.car_number, d.team_name,
               COUNT(st.id)          as stages,
               SUM(st.total_seconds) as total_secs,
               MIN(st.total_seconds) as best_stage
        FROM section_times st
        JOIN devices d ON d.id = st.device_id
        JOIN rally_sections s ON s.id = st.section_id
        WHERE (s.event_id=? OR st.event_id=?)
          AND st.status IN ('completed','notional')
        GROUP BY d.id, d.driver_name, d.car_number, d.team_name
        ORDER BY total_secs ASC
        LIMIT 10
    ");
    $stmt->execute([$eventId, $eventId]);
    $standings = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Stage fastest times
    $fastest = $pdo->prepare("
        SELECT s.section_name, s.section_code,
               (SELECT d.driver_name
                  FROM section_times st2
                  JOIN devices d ON d.id = st2.device_id
                 WHERE st2.section_id = s.id AND st2.status = 'completed'
                 ORDER BY st2.total_seconds ASC
                 LIMIT 1) AS driver_name,
               MIN(st.total_seconds) as best_secs
        FROM section_times st
        JOIN rally_sections s ON s.id = st.section_id
        WHERE s.event_id=? AND st.status='completed'
        GROUP BY s.id, s.section_name, s.section_code
        ORDER BY s.section_name
    ");
    $fastest->execute([$eventId]);
    $fastest = $fastest->fetchAll(PDO::FETCH_ASSOC);
}

function fmtT($s) {
    if (!$s) return '—';
    return sprintf('%d:%02d', floor($s/60), intval($s)%60);
}

$defined = defined('WIDGET_ONLY');
if (!$defined): ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Results — Rally Hub</title><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;700;800;900&family=Barlow:wght@400;500;600&family=JetBrains+Mono:wght@500;700&display=swap" rel="stylesheet">
    <style>
        :root{--bg:#F0EDE6;--surface:#FFF;--surface2:#F7F4EF;--border:rgba(0,0,0,0.08);--amber:#D9831E;--amber-lt:#FEF3E2;--green:#1E9E5A;--green-lt:#E8F5EE;--red:#D7263D;--mist:#6B7280;--text:#1A1D23;--heading:#111318;--gold:#C9A227;--silver:#8C9BA0;--bronze:#A0633A;}
        *{box-sizing:border-box;margin:0;padding:0;}
        body{background:var(--bg);color:var(--text);font-family:'Barlow',sans-serif;font-size:14px;}
        .topbar{background:var(--surface);border-bottom:1px solid var(--border);display:flex;align-items:center;padding:0 24px;height:56px;gap:24px;}
        .topbar-brand{font-family:'Barlow Condensed',sans-serif;font-size:1.2rem;font-weight:800;text-transform:uppercase;color:var(--heading);display:flex;align-items:center;gap:8px;text-decoration:none;}
        .topbar-brand i{color:var(--amber);}
        .topbar-nav{display:flex;align-items:center;gap:2px;}
        .topbar-nav a{color:var(--mist);text-decoration:none;padding:0 14px;height:56px;display:flex;align-items:center;font-family:'Barlow Condensed',sans-serif;font-weight:600;font-size:0.8rem;text-transform:uppercase;border-bottom:3px solid transparent;transition:all 0.18s;white-space:nowrap;}
        .topbar-nav a:hover{color:var(--amber);background:var(--amber-lt);}
        .topbar-nav a.active{color:var(--amber);border-bottom-color:var(--amber);}
        .page-wrap{padding:20px;max-width:1100px;margin:0 auto;}
    </style>
</head>
<body>
<nav class="topbar">
    <a class="topbar-brand" href="index.php"><img src="uploads/rallyhublogo.png" alt="Rally Hub" class="rh-logo" style="height:32px;width:auto;vertical-align:middle;background:#fff;border-radius:6px;padding:2px 6px;"></a>
    <div class="topbar-nav">
        <a href="index.php">Dashboard</a>
        <a href="events.php">Events</a>
        <a href="sections.php">Sections</a>
        <a href="roadbook_recorder.php">Record Logbook</a>
        <a href="results_widget.php" class="active">Results</a>
        <a href="fan_results.php?event_id=<?= $eventId ?>">Fan View</a>
    </div>
</nav>
<div class="page-wrap">
<?php endif; ?>

<style>
/* Results widget styles — safe to embed in dashboard */
.rw-wrap{display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-bottom:20px;}
@media(max-width:768px){.rw-wrap{grid-template-columns:1fr;}}
.rw-panel{background:var(--surface,#FFF);border:1px solid var(--border,rgba(0,0,0,0.08));border-radius:12px;overflow:hidden;}
.rw-head{display:flex;align-items:center;justify-content:space-between;padding:12px 16px;border-bottom:1px solid var(--border,rgba(0,0,0,0.08));background:var(--surface2,#F7F4EF);}
.rw-title{font-family:'Barlow Condensed',sans-serif;font-weight:700;text-transform:uppercase;letter-spacing:0.05em;font-size:0.85rem;color:var(--heading,#111318);display:flex;align-items:center;gap:8px;}
.rw-title i{color:var(--amber,#D9831E);}
.rw-event{font-size:0.72rem;color:var(--mist,#6B7280);}
.rw-link{font-family:'Barlow Condensed',sans-serif;font-weight:700;text-transform:uppercase;font-size:0.72rem;color:var(--amber,#D9831E);text-decoration:none;}
.rw-table{width:100%;border-collapse:collapse;}
.rw-table tbody tr{border-bottom:1px solid var(--border,rgba(0,0,0,0.08));transition:background 0.15s;}
.rw-table tbody tr:last-child{border-bottom:none;}
.rw-table tbody tr:hover{background:var(--amber-lt,#FEF3E2);}
.rw-table td{padding:10px 14px;vertical-align:middle;}
.pos-badge{width:28px;height:28px;border-radius:6px;display:inline-flex;align-items:center;justify-content:center;font-family:'JetBrains Mono',monospace;font-weight:700;font-size:0.8rem;background:var(--surface2,#F7F4EF);color:var(--mist,#6B7280);}
.pos-badge.gold{background:#C9A227;color:#fff;}
.pos-badge.silver{background:#8C9BA0;color:#fff;}
.pos-badge.bronze{background:#A0633A;color:#fff;}
.rw-driver{font-weight:700;font-size:0.88rem;}
.rw-team{font-size:0.7rem;color:var(--mist,#6B7280);margin-top:1px;}
.rw-car{display:inline-block;background:var(--heading,#111318);color:#fff;font-family:'JetBrains Mono',monospace;font-weight:700;font-size:0.68rem;padding:2px 6px;border-radius:4px;}
.rw-time{font-family:'JetBrains Mono',monospace;font-weight:700;font-size:0.95rem;color:var(--amber,#D9831E);}
.rw-time.leader{color:var(--green,#1E9E5A);}
.rw-stages{font-family:'JetBrains Mono',monospace;font-size:0.75rem;color:var(--mist,#6B7280);}
.rw-ss{font-family:'Barlow Condensed',sans-serif;font-weight:800;text-transform:uppercase;font-size:0.78rem;}
.rw-fastest{font-family:'JetBrains Mono',monospace;font-weight:700;font-size:0.9rem;color:var(--green,#1E9E5A);}
.rw-empty{text-align:center;padding:32px 16px;color:var(--mist,#6B7280);font-size:0.85rem;}
.rw-empty i{font-size:2rem;color:var(--amber,#D9831E);opacity:0.4;display:block;margin-bottom:10px;}
.rw-event-bar{background:var(--heading,#111318);padding:12px 16px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;margin-bottom:16px;border-radius:10px;}
.rw-event-name{font-family:'Barlow Condensed',sans-serif;font-weight:900;font-size:1.1rem;text-transform:uppercase;color:#fff;}
.rw-event-meta{font-size:0.75rem;color:rgba(255,255,255,0.5);}
.rw-share{background:var(--amber,#D9831E);color:#fff;padding:6px 14px;border-radius:6px;font-family:'Barlow Condensed',sans-serif;font-weight:700;text-transform:uppercase;font-size:0.75rem;text-decoration:none;}
</style>

<?php if ($event): ?>
<!-- Event bar -->
<div class="rw-event-bar">
    <div>
        <div class="rw-event-name"><?= htmlspecialchars($event['event_name']) ?></div>
        <div class="rw-event-meta">
            <?= $event['event_date'] ? date('d M Y', strtotime($event['event_date'])) : '' ?>
            <?= $event['location'] ? ' · '.htmlspecialchars($event['location']) : '' ?>
            · <?= ucfirst($event['status']) ?>
        </div>
    </div>
    <a href="fan_results.php?event_id=<?= $eventId ?>" class="rw-share" target="_blank">
        <i class="fas fa-share-alt"></i> Share Results
    </a>
</div>

<div class="rw-wrap">
    <!-- Overall Standings -->
    <div class="rw-panel">
        <div class="rw-head">
            <div class="rw-title"><i class="fas fa-trophy"></i> Overall Standings</div>
            <a href="results.php?event_id=<?= $eventId ?>" class="rw-link">Full results →</a>
        </div>
        <?php if (empty($standings)): ?>
        <div class="rw-empty"><i class="fas fa-stopwatch"></i>No times recorded yet</div>
        <?php else:
            $leaderSecs = floatval($standings[0]['total_secs']);
            $pos = 1;
        ?>
        <table class="rw-table">
            <tbody>
            <?php foreach ($standings as $s):
                $bc = $pos===1?'gold':($pos===2?'silver':($pos===3?'bronze':''));
                $gap = $pos===1 ? 'Leader' : '+'.fmtT($s['total_secs']-$leaderSecs);
            ?>
            <tr>
                <td><span class="pos-badge <?= $bc ?>"><?= $pos===1?'🥇':($pos===2?'🥈':($pos===3?'🥉':$pos)) ?></span></td>
                <td>
                    <div class="rw-driver"><?= htmlspecialchars($s['driver_name']) ?></div>
                    <div class="rw-team"><?= htmlspecialchars($s['team_name']??'') ?></div>
                </td>
                <td><?= $s['car_number']?'<span class="rw-car">#'.htmlspecialchars($s['car_number']).'</span>':'' ?></td>
                <td>
                    <div class="rw-time <?= $pos===1?'leader':'' ?>"><?= fmtT($s['total_secs']) ?></div>
                    <div class="rw-stages"><?= $pos===1 ? $gap : $gap ?></div>
                </td>
            </tr>
            <?php $pos++; endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>

    <!-- Stage Fastest Times -->
    <div class="rw-panel">
        <div class="rw-head">
            <div class="rw-title"><i class="fas fa-bolt"></i> Stage Fastest Times</div>
            <a href="timing_board.php?event_id=<?= $eventId ?>" class="rw-link">Timing board →</a>
        </div>
        <?php if (empty($fastest)): ?>
        <div class="rw-empty"><i class="fas fa-road"></i>No stage times yet</div>
        <?php else: ?>
        <table class="rw-table">
            <tbody>
            <?php foreach ($fastest as $f): ?>
            <tr>
                <td>
                    <?php if ($f['section_code']): ?>
                    <span style="background:var(--amber);color:#fff;font-family:'Barlow Condensed',sans-serif;font-weight:800;font-size:0.72rem;padding:2px 7px;border-radius:4px;"><?= htmlspecialchars($f['section_code']) ?></span>
                    <?php endif; ?>
                    <div class="rw-ss" style="margin-top:3px;"><?= htmlspecialchars($f['section_name']) ?></div>
                </td>
                <td>
                    <div class="rw-fastest">⚡ <?= fmtT($f['best_secs']) ?></div>
                    <div style="font-size:0.72rem;color:var(--mist);"><?= htmlspecialchars($f['driver_name']) ?></div>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
</div>

<?php else: ?>
<div style="text-align:center;padding:40px;color:var(--mist);">
    <i class="fas fa-calendar-alt" style="font-size:2rem;color:var(--amber);opacity:0.4;display:block;margin-bottom:12px;"></i>
    No events found. <a href="events.php" style="color:var(--amber);">Add an event</a>
</div>
<?php endif; ?>

<?php if (!$defined): ?>
</div>
</body>
</html>
<?php endif; ?>
