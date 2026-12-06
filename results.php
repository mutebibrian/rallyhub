<?php
function carLogo($make,$size=22){
  $w=$size; $h=$size;
  $logos=[
    'Subaru'     =>'<svg viewBox="0 0 52 32" style="width:'.($w+6).'px;height:'.($h-4).'px;vertical-align:middle;margin-right:5px"><ellipse cx="26" cy="16" rx="25" ry="15" fill="#003DA5" stroke="#6688AA" stroke-width="1.5"/><path d="M16,16 L17,12 L16,8 L20,9 L24,8 L23,12 L24,16 L20,15 Z" fill="#cce0f5"/><path d="M27,11 L27.6,9 L27,7 L29,7.6 L31,7 L30.4,9 L31,11 L29,10.4 Z" fill="#cce0f5"/><path d="M31,15 L31.6,13 L31,11 L33,11.6 L35,11 L34.4,13 L35,15 L33,14.4 Z" fill="#cce0f5"/><path d="M31,20 L31.6,18 L31,16 L33,16.6 L35,16 L34.4,18 L35,20 L33,19.4 Z" fill="#cce0f5"/><path d="M27,23 L27.6,21 L27,19 L29,19.6 L31,19 L30.4,21 L31,23 L29,22.4 Z" fill="#cce0f5"/><path d="M23,21 L23.6,19 L23,17 L25,17.6 L27,17 L26.4,19 L27,21 L25,20.4 Z" fill="#cce0f5"/></svg>',
    'Mitsubishi' =>'<svg viewBox="0 0 42 38" style="width:'.$w.'px;height:'.$h.'px;vertical-align:middle;margin-right:5px"><polygon points="21,1 29,13 21,21 13,13" fill="#FF0000"/><polygon points="4,35 13,23 21,21 9,32" fill="#FF0000"/><polygon points="38,35 29,23 21,21 33,32" fill="#FF0000"/></svg>',
    'Skoda'      =>'<svg viewBox="0 0 36 36" style="width:'.$w.'px;height:'.$h.'px;vertical-align:middle;margin-right:5px"><circle cx="18" cy="18" r="16" fill="#1A5C38"/><path d="M27,18 L19.5,10 L21,14.5 C19,14 15,13.5 11,16 L13,18 L11,20 C15,22.5 19,22 21,21.5 L19.5,26 Z" fill="white"/></svg>',
    'Ford'       =>'<svg viewBox="0 0 48 28" style="width:'.($w+6).'px;height:'.($h-4).'px;vertical-align:middle;margin-right:5px"><ellipse cx="24" cy="14" rx="23" ry="13" fill="#003087"/><ellipse cx="24" cy="14" rx="18" ry="9.5" fill="none" stroke="white" stroke-width="1.8"/><text x="24" y="18" text-anchor="middle" font-family="Times New Roman,serif" font-style="italic" font-weight="bold" font-size="13" fill="white">Ford</text></svg>',
    'Toyota'     =>'<svg viewBox="0 0 44 28" style="width:'.($w+4).'px;height:'.($h-4).'px;vertical-align:middle;margin-right:5px"><ellipse cx="22" cy="14" rx="21" ry="13" fill="#CC0000"/><ellipse cx="22" cy="16" rx="7" ry="10" fill="none" stroke="white" stroke-width="2.2"/><ellipse cx="22" cy="16" rx="16" ry="7" fill="none" stroke="white" stroke-width="2.2"/><ellipse cx="22" cy="8" rx="6.5" ry="3" fill="none" stroke="white" stroke-width="2.2"/></svg>',
    'Volkswagen' =>'<svg viewBox="0 0 36 36" style="width:'.$w.'px;height:'.$h.'px;vertical-align:middle;margin-right:5px"><circle cx="18" cy="18" r="17" fill="#003087"/><circle cx="18" cy="18" r="13" fill="none" stroke="white" stroke-width="1.5"/><text x="14" y="20" font-family="Arial,sans-serif" font-weight="bold" font-size="7" fill="white">V</text><text x="20" y="20" font-family="Arial,sans-serif" font-weight="bold" font-size="7" fill="white">W</text></svg>',
    'Hyundai'    =>'<svg viewBox="0 0 36 36" style="width:'.$w.'px;height:'.$h.'px;vertical-align:middle;margin-right:5px"><ellipse cx="18" cy="18" rx="17" ry="17" fill="#002C5F"/><text x="18" y="25" text-anchor="middle" font-family="Arial,sans-serif" font-weight="bold" font-style="italic" font-size="22" fill="white">H</text></svg>',
    'Nissan'     =>'<svg viewBox="0 0 44 28" style="width:'.($w+4).'px;height:'.($h-4).'px;vertical-align:middle;margin-right:5px"><ellipse cx="22" cy="14" rx="21" ry="13" fill="#C3002F"/><rect x="2" y="11" width="40" height="7" fill="white"/><ellipse cx="22" cy="14" rx="13" ry="7" fill="none" stroke="#C3002F" stroke-width="2.5"/><text x="22" y="16.5" text-anchor="middle" font-family="Arial,sans-serif" font-weight="bold" font-size="5.5" fill="#C3002F" letter-spacing="0.8">NISSAN</text></svg>',
    'Honda'      =>'<svg viewBox="0 0 36 36" style="width:'.$w.'px;height:'.$h.'px;vertical-align:middle;margin-right:5px"><circle cx="18" cy="18" r="17" fill="#CC0000"/><text x="18" y="25" text-anchor="middle" font-family="Arial,sans-serif" font-weight="bold" font-size="21" fill="white">H</text></svg>',
  ];
  // extract make from "Make Model" string
  $mk = strtok(trim($make),' ');
  foreach($logos as $k=>$v){ if(stripos($mk,$k)===0) return $v; }
  return '';
}

require_once 'config/database.php';
session_start();
if(empty($_SESSION['logged_in'])){header('Location: login.php');exit;}

$events = $pdo->query("SELECT id, event_name, event_date, location, status FROM rally_events ORDER BY event_date DESC")->fetchAll();

$eventId = isset($_GET['event_id']) ? intval($_GET['event_id']) : 0;
if (!$eventId && !empty($events)) $eventId = $events[0]['id'];

// Current event info
$currentEvent = null;
foreach ($events as $e) { if ($e['id'] == $eventId) { $currentEvent = $e; break; } }

// Overall standings — total time per driver for this event
$standings = [];
if ($eventId) {
    $stmt = $pdo->prepare("
        SELECT
            d.id as driver_id, d.driver_name, d.co_driver, d.car_number, d.vehicle_name, d.team_name,
            COUNT(st.id)                         as sections_done,
            SUM(st.total_seconds)                as total_seconds,
            MIN(st.total_seconds)                as best_section,
            ROUND(AVG(st.avg_speed), 1)          as avg_speed,
            ROUND(MAX(st.max_speed), 1)          as top_speed,
            SUM(st.penalty_seconds)              as total_penalties,
                SUM(CASE WHEN st.status='notional' THEN 1 ELSE 0 END) as notional_count
        FROM section_times st
        JOIN devices d ON st.device_id = d.id
        JOIN rally_sections s ON st.section_id = s.id
        WHERE (s.event_id = ? OR st.event_id = ?) AND st.status IN ('completed','notional')
        GROUP BY d.id
        ORDER BY total_seconds ASC
    ");
    $stmt->execute([$eventId, $eventId]);
    $standings = $stmt->fetchAll();
}

// Section-by-section results
$sectionResults = [];
if ($eventId) {
    $stmt = $pdo->prepare("
        SELECT st.*, d.driver_name, d.co_driver, d.car_number, d.vehicle_name, d.team_name,
               s.section_name, s.section_code, s.distance_km, s.surface
        FROM section_times st
        JOIN devices d ON st.device_id = d.id
        JOIN rally_sections s ON st.section_id = s.id
        WHERE (s.event_id = ? OR st.event_id = ?)
        ORDER BY s.section_name, st.total_seconds ASC
    ");
    $stmt->execute([$eventId, $eventId]);
    $sectionResults = $stmt->fetchAll();
}

// Group by section
$bySection = [];
foreach ($sectionResults as $r) {
    $bySection[$r['section_name']][] = $r;
}

// Stats
$totalRuns      = count($sectionResults);
$completedRuns  = count(array_filter($sectionResults, fn($r) => $r['status'] === 'completed'));
$dnfRuns        = count(array_filter($sectionResults, fn($r) => $r['status'] === 'dnf'));
$fastestOverall = $totalRuns ? min(array_column($sectionResults, 'total_seconds')) : null;

function fmt($s) {
    if (!$s) return '—';
    return sprintf('%d:%05.2f', floor($s/60), fmod($s, 60));
}
function fmtShort($s) {
    if (!$s) return '—';
    return sprintf('%d:%02d', floor($s/60), intval($s)%60);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Results — Rally Hub</title><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@500;600;700;800;900&family=Barlow:wght@400;500;600&family=JetBrains+Mono:wght@500;600;700&display=swap" rel="stylesheet">
    <style>
        :root {
            --bg:       #F0EDE6;
            --surface:  #FFFFFF;
            --surface2: #F7F4EF;
            --border:   rgba(0,0,0,0.08);
            --amber:    #D9831E;
            --amber-lt: #FEF3E2;
            --green:    #1E9E5A;
            --green-lt: #E8F5EE;
            --red:      #D7263D;
            --red-lt:   #FDECEA;
            --mist:     #6B7280;
            --text:     #1A1D23;
            --heading:  #111318;
            --gold:     #C9A227;
            --silver:   #8C9BA0;
            --bronze:   #A0633A;
        }
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
        body { background: var(--bg); color: var(--text); font-family: 'Barlow', sans-serif; font-size: 14px; min-height: 100vh; }

        /* ── TOP BAR ── */
        .topbar {
            background: var(--surface); border-bottom: 1px solid var(--border);
            box-shadow: 0 1px 8px rgba(0,0,0,0.05);
            display: flex; align-items: center; padding: 0 24px; height: 56px; gap: 32px;
            position: sticky; top: 0; z-index: 100;
        }
        .topbar-brand {
            font-family: 'Barlow Condensed', sans-serif; font-size: 1.2rem; font-weight: 800;
            text-transform: uppercase; letter-spacing: 0.05em; color: var(--heading);
            display: flex; align-items: center; gap: 8px; text-decoration: none; white-space: nowrap;
        }
        .topbar-brand i { color: var(--amber); }
        .topbar-nav { display: flex; align-items: center; gap: 2px; overflow-x: auto; }
        .topbar-nav a {
            color: var(--mist); text-decoration: none; padding: 0 14px; height: 56px;
            display: flex; align-items: center;
            font-family: 'Barlow Condensed', sans-serif; font-weight: 600; font-size: 0.8rem;
            text-transform: uppercase; letter-spacing: 0.06em;
            border-bottom: 3px solid transparent; transition: all 0.18s; white-space: nowrap;
        }
        .topbar-nav a:hover { color: var(--amber); background: var(--amber-lt); }
        .topbar-nav a.active { color: var(--amber); border-bottom-color: var(--amber); }
        .topbar-nav a.nav-cta {
            background: var(--amber); color: #fff; border-radius: 6px; margin-left: 6px;
            height: 34px; border-bottom: none; padding: 0 16px;
        }
        .topbar-nav a.nav-cta:hover { background: #b8691a; }

        /* ── LAYOUT ── */
        .page-wrap { padding: 24px 24px 60px; max-width: 1200px; margin: 0 auto; }

        /* ── PAGE HEADER ── */
        .page-header {
            display: flex; justify-content: space-between; align-items: flex-start;
            flex-wrap: wrap; gap: 16px; margin-bottom: 20px;
        }
        .page-title {
            font-family: 'Barlow Condensed', sans-serif; font-weight: 900;
            font-size: 2rem; text-transform: uppercase; letter-spacing: 0.04em; color: var(--heading);
            line-height: 1;
        }
        .page-title span { color: var(--amber); }
        .page-subtitle { color: var(--mist); font-size: 0.85rem; margin-top: 4px; }
        .event-picker {
            display: flex; align-items: center; gap: 10px;
            background: var(--surface); border: 1px solid var(--border);
            border-radius: 8px; padding: 8px 14px;
        }
        .event-picker label { font-family: 'Barlow Condensed', sans-serif; font-weight: 700; text-transform: uppercase; font-size: 0.72rem; color: var(--mist); white-space: nowrap; }
        .event-picker select { border: none; background: transparent; color: var(--text); font-family: 'Barlow', sans-serif; font-size: 0.9rem; outline: none; min-width: 200px; }

        /* ── STAT STRIP ── */
        .stat-strip { display: grid; grid-template-columns: repeat(4,1fr); gap: 12px; margin-bottom: 24px; }
        @media(max-width:700px) { .stat-strip { grid-template-columns: repeat(2,1fr); } }
        .stat-chip {
            background: var(--surface); border: 1px solid var(--border); border-radius: 10px;
            padding: 14px 16px; display: flex; align-items: center; gap: 12px;
        }
        .stat-chip-icon {
            width: 40px; height: 40px; border-radius: 8px;
            background: var(--amber-lt); color: var(--amber);
            display: flex; align-items: center; justify-content: center; font-size: 1.1rem; flex-shrink: 0;
        }
        .stat-chip-icon.green { background: var(--green-lt); color: var(--green); }
        .stat-chip-icon.red   { background: var(--red-lt);   color: var(--red);   }
        .stat-chip-val { font-family: 'JetBrains Mono', monospace; font-weight: 700; font-size: 1.5rem; color: var(--heading); }
        .stat-chip-lbl { font-family: 'Barlow Condensed', sans-serif; text-transform: uppercase; letter-spacing: 0.06em; font-size: 0.68rem; color: var(--mist); }

        /* ── PANELS ── */
        .panel { background: var(--surface); border: 1px solid var(--border); border-radius: 12px; overflow: hidden; margin-bottom: 20px; }
        .panel-head {
            display: flex; align-items: center; justify-content: space-between;
            padding: 14px 18px; border-bottom: 1px solid var(--border); background: var(--surface2);
        }
        .panel-title {
            font-family: 'Barlow Condensed', sans-serif; font-weight: 700; text-transform: uppercase;
            letter-spacing: 0.05em; font-size: 0.85rem; color: var(--heading);
            display: flex; align-items: center; gap: 8px;
        }
        .panel-title i { color: var(--amber); }
        .panel-body { padding: 0; }

        /* ── OVERALL STANDINGS ── */
        .standings-table { width: 100%; border-collapse: collapse; }
        .standings-table thead th {
            background: var(--surface2); padding: 10px 16px;
            font-family: 'Barlow Condensed', sans-serif; text-transform: uppercase;
            letter-spacing: 0.06em; font-size: 0.72rem; color: var(--mist); font-weight: 700;
            border-bottom: 2px solid var(--amber); text-align: left;
        }
        .standings-table tbody tr { border-bottom: 1px solid var(--border); transition: background 0.15s; }
        .standings-table tbody tr:last-child { border-bottom: none; }
        .standings-table tbody tr:hover { background: var(--amber-lt); }
        .standings-table td { padding: 13px 16px; vertical-align: middle; }

        /* top-3 hero rows */
        .standings-table tbody tr.pos-1 { background: linear-gradient(90deg, rgba(201,162,39,0.08) 0%, transparent 60%); }
        .standings-table tbody tr.pos-2 { background: linear-gradient(90deg, rgba(140,155,160,0.07) 0%, transparent 60%); }
        .standings-table tbody tr.pos-3 { background: linear-gradient(90deg, rgba(160,99,58,0.07) 0%, transparent 60%); }

        .pos-badge {
            width: 32px; height: 32px; border-radius: 8px;
            display: inline-flex; align-items: center; justify-content: center;
            font-family: 'JetBrains Mono', monospace; font-weight: 700; font-size: 0.9rem;
            background: var(--surface2); color: var(--mist);
        }
        .pos-badge.gold   { background: var(--gold);   color: #fff; }
        .pos-badge.silver { background: var(--silver);  color: #fff; }
        .pos-badge.bronze { background: var(--bronze); color: #fff; }

        .driver-cell { display: flex; align-items: center; gap: 10px; }
        .driver-avatar {
            width: 36px; height: 36px; border-radius: 50%;
            background: var(--amber); color: #fff;
            display: flex; align-items: center; justify-content: center;
            font-family: 'Barlow Condensed', sans-serif; font-weight: 800; font-size: 1rem;
            flex-shrink: 0;
        }
        .driver-name { font-weight: 600; font-size: 0.92rem; }
        .driver-sub  { font-size: 0.72rem; color: var(--mist); margin-top: 1px; }
        .car-num {
            display: inline-block; background: var(--text); color: #fff;
            font-family: 'JetBrains Mono', monospace; font-weight: 700; font-size: 0.75rem;
            padding: 2px 8px; border-radius: 5px;
        }
        .time-main {
            font-family: 'JetBrains Mono', monospace; font-weight: 700;
            font-size: 1.05rem; color: var(--amber);
        }
        .time-main.leader { color: var(--green); }
        .gap-time { font-family: 'JetBrains Mono', monospace; font-size: 0.78rem; color: var(--mist); margin-top: 2px; }
        .penalty-val { color: var(--red); font-family: 'JetBrains Mono', monospace; font-size: 0.82rem; }

        /* ── SECTION RESULTS ACCORDION ── */
        .section-block { border-bottom: 1px solid var(--border); }
        .section-block:last-child { border-bottom: none; }
        .section-toggle {
            width: 100%; background: none; border: none; text-align: left;
            padding: 13px 18px; display: flex; align-items: center; gap: 12px;
            cursor: pointer; transition: background 0.15s;
        }
        .section-toggle:hover { background: var(--amber-lt); }
        .section-code {
            font-family: 'Barlow Condensed', sans-serif; font-weight: 800; font-size: 0.82rem;
            text-transform: uppercase; letter-spacing: 0.06em; color: var(--amber);
            background: var(--amber-lt); padding: 3px 10px; border-radius: 6px; white-space: nowrap;
        }
        .section-name { font-weight: 600; font-size: 0.9rem; flex: 1; }
        .section-meta { font-size: 0.72rem; color: var(--mist); white-space: nowrap; }
        .section-chevron { color: var(--mist); font-size: 0.7rem; transition: transform 0.2s; }
        .section-toggle.open .section-chevron { transform: rotate(180deg); }

        .section-rows { display: none; }
        .section-rows.open { display: block; }
        .section-rows table { width: 100%; border-collapse: collapse; }
        .section-rows thead th {
            background: #FAFAF8; padding: 8px 18px 8px 18px;
            font-family: 'Barlow Condensed', sans-serif; text-transform: uppercase;
            letter-spacing: 0.05em; font-size: 0.7rem; color: var(--mist); font-weight: 700;
            border-bottom: 1px solid var(--border); text-align: left;
        }
        .section-rows tbody td { padding: 10px 18px; border-bottom: 1px solid var(--border); }
        .section-rows tbody tr:last-child td { border-bottom: none; }
        .section-rows tbody tr:hover td { background: var(--amber-lt); }

        .rank-num { font-family: 'JetBrains Mono', monospace; font-weight: 700; color: var(--mist); font-size: 0.85rem; }
        .fastest-tag {
            background: var(--green); color: #fff;
            font-family: 'Barlow Condensed', sans-serif; font-weight: 700;
            text-transform: uppercase; font-size: 0.62rem; letter-spacing: 0.08em;
            padding: 1px 6px; border-radius: 4px; margin-left: 6px; vertical-align: middle;
        }
        .status-pill {
            display: inline-block; padding: 2px 10px; border-radius: 10px;
            font-family: 'Barlow Condensed', sans-serif; font-weight: 700;
            text-transform: uppercase; font-size: 0.68rem; letter-spacing: 0.05em;
        }
        .status-completed { background: var(--green-lt); color: var(--green); }
        .status-dnf        { background: var(--red-lt);   color: var(--red);   }
        .status-penalty    { background: #FFF3CD;          color: #856404;      }
        .status-in_progress{ background: var(--amber-lt); color: var(--amber); }
        .status-notional   { background: #E3F0FF;          color: #1565C0;      }

        /* ── SHARE BAR ── */
        .share-bar {
            background: var(--surface); border: 1px solid var(--border); border-radius: 10px;
            padding: 14px 18px; display: flex; align-items: center; gap: 14px;
            flex-wrap: wrap; margin-bottom: 20px;
        }
        .share-bar-label { font-family: 'Barlow Condensed', sans-serif; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; font-size: 0.78rem; color: var(--mist); white-space: nowrap; }
        .share-btn {
            display: inline-flex; align-items: center; gap: 6px;
            padding: 7px 16px; border-radius: 7px; font-size: 0.8rem; font-weight: 600;
            cursor: pointer; border: 1px solid var(--border); background: var(--surface2);
            color: var(--text); text-decoration: none; transition: all 0.15s;
        }
        .share-btn:hover { background: var(--amber); color: #fff; border-color: var(--amber); }
        .share-btn.primary { background: var(--amber); color: #fff; border-color: var(--amber); }
        .share-btn.primary:hover { background: #b8691a; }
        .share-url {
            flex: 1; min-width: 200px; padding: 7px 12px;
            border: 1px solid var(--border); border-radius: 7px;
            background: var(--surface2); font-family: 'JetBrains Mono', monospace;
            font-size: 0.75rem; color: var(--mist); outline: none;
        }

        /* ── EMPTY STATE ── */
        .empty { text-align: center; padding: 48px 20px; color: var(--mist); }
        .empty i { font-size: 2.5rem; color: var(--amber); opacity: 0.4; margin-bottom: 12px; display: block; }
        .empty p { font-size: 0.95rem; }

        /* ── PRINT ── */
        @media print {
            .topbar, .share-bar, .no-print { display: none !important; }
            body { background: #fff; }
            .panel { box-shadow: none; border: 1px solid #ccc; }
            .page-wrap { padding: 10px; }
        }

        /* ── MOBILE NAV ── */
        .bottom-nav {
            position: fixed; bottom: 0; left: 0; right: 0;
            background: var(--surface); border-top: 1px solid var(--border);
            display: none; justify-content: space-around; padding: 8px 4px; z-index: 200;
        }
        .bottom-nav a { display: flex; flex-direction: column; align-items: center; gap: 3px; color: var(--mist); text-decoration: none; font-size: 9px; font-family: 'Barlow Condensed', sans-serif; font-weight: 600; text-transform: uppercase; flex: 1; padding: 4px 0; }
        .bottom-nav a i { font-size: 18px; }
        .bottom-nav a.active { color: var(--amber); }
        @media(max-width:768px) { .topbar-nav { display: none; } .bottom-nav { display: flex; } .page-wrap { padding: 14px 12px 70px; } }
    </style>
</head>
<body>

<!-- TOP BAR -->
<nav class="topbar">
    <a class="topbar-brand" href="index.php"><img src="uploads/rallyhublogo.png" alt="Rally Hub" class="rh-logo" style="height:32px;width:auto;vertical-align:middle;background:#fff;border-radius:6px;padding:2px 6px;"></a>
    <div class="topbar-nav">
        <a href="index.php">Dashboard</a>
        <a href="cars.php">Cars/Crews</a>
        <a href="devices.php">Devices</a>
        <a href="sections.php">Sections</a>
        <a href="events.php">Events</a>
        <a href="roadbook.php">Roadbook</a>
        <a href="results.php" class="active">Results</a>
        <a href="add_section.php" class="nav-cta"><i class="fas fa-plus"></i> Add Stage</a>
    </div>
</nav>

<div class="page-wrap">

    <!-- Page header -->
    <div class="page-header">
        <div>
            <div class="page-title"><i class="fas fa-trophy" style="color:var(--amber);font-size:1.4rem;vertical-align:middle;margin-right:8px;"></i>Live <span>Results</span></div>
            <?php if ($currentEvent): ?>
            <div class="page-subtitle">
                <i class="fas fa-map-marker-alt" style="color:var(--amber);"></i>
                <?= htmlspecialchars($currentEvent['event_name']) ?>
                <?php if ($currentEvent['location']): ?> · <?= htmlspecialchars($currentEvent['location']) ?><?php endif; ?>
                <?php if ($currentEvent['event_date']): ?> · <?= date('d M Y', strtotime($currentEvent['event_date'])) ?><?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
        <div class="event-picker">
            <label><i class="fas fa-calendar-alt" style="color:var(--amber);margin-right:6px;"></i>Event</label>
            <select onchange="location='results.php?event_id='+this.value">
                <?php foreach ($events as $e): ?>
                <option value="<?= $e['id'] ?>" <?= $e['id']==$eventId?'selected':'' ?>>
                    <?= htmlspecialchars($e['event_name']) ?>
                </option>
                <?php endforeach; ?>
            </select>
        </div>
    </div>

    <!-- Share bar -->
    <?php
    $shareUrl = (isset($_SERVER['HTTPS']) ? 'https' : 'http').'://'.$_SERVER['HTTP_HOST'].$_SERVER['PHP_SELF'].'?event_id='.$eventId;
    ?>
    <div class="share-bar no-print">
        <span class="share-bar-label"><i class="fas fa-share-alt" style="color:var(--amber);margin-right:6px;"></i>Share with fans</span>
        <input type="text" class="share-url" id="shareUrl" value="<?= htmlspecialchars($shareUrl) ?>" readonly onclick="this.select()">
        <button class="share-btn primary" onclick="copyLink()"><i class="fas fa-copy"></i> Copy Link</button>
        <button class="share-btn" onclick="window.print()"><i class="fas fa-print"></i> Print</button>
        <a class="share-btn" href="results.php?event_id=<?= $eventId ?>" target="_blank"><i class="fas fa-external-link-alt"></i> Open</a>
    </div>

    <!-- Stat strip -->
    <div class="stat-strip">
        <div class="stat-chip">
            <div class="stat-chip-icon"><i class="fas fa-users"></i></div>
            <div><div class="stat-chip-val"><?= count($standings) ?></div><div class="stat-chip-lbl">Drivers</div></div>
        </div>
        <div class="stat-chip">
            <div class="stat-chip-icon green"><i class="fas fa-check-circle"></i></div>
            <div><div class="stat-chip-val"><?= $completedRuns ?></div><div class="stat-chip-lbl">Completed</div></div>
        </div>
        <div class="stat-chip">
            <div class="stat-chip-icon red"><i class="fas fa-triangle-exclamation"></i></div>
            <div><div class="stat-chip-val"><?= $dnfRuns ?></div><div class="stat-chip-lbl">DNF</div></div>
        </div>
        <div class="stat-chip">
            <div class="stat-chip-icon"><i class="fas fa-route"></i></div>
            <div><div class="stat-chip-val"><?= count($bySection) ?></div><div class="stat-chip-lbl">Stages</div></div>
        </div>
    </div>

    <?php if (empty($standings) && empty($sectionResults)): ?>
    <div class="panel"><div class="empty"><i class="fas fa-stopwatch"></i><p>No results yet for this event.<br>Results will appear here as stages are completed.</p></div></div>

    <?php else: ?>

    <?php if (!empty($standings)): ?>
    <!-- Overall standings -->
    <div class="panel">
        <div class="panel-head">
            <div class="panel-title"><i class="fas fa-trophy"></i> Overall Driver Standings</div>
            <span style="font-size:0.75rem;color:var(--mist);">Total accumulated time · lowest wins</span>
        </div>
        <div class="panel-body">
            <?php
            $leaderTime = floatval($standings[0]['total_seconds']);
            $pos = 1;
            ?>
            <table class="standings-table">
                <thead>
                    <tr>
                        <th style="width:50px;">POS</th>
                        <th>Driver / Co-Driver</th>
                        <th>Car</th>
                        <th>Stages</th>
                        <th>Total Time</th>
                        <th>Gap</th>
                        <th>Avg Speed</th>
                        <th>Penalties</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($standings as $s):
                    $posClass = $pos === 1 ? 'pos-1' : ($pos === 2 ? 'pos-2' : ($pos === 3 ? 'pos-3' : ''));
                    $badgeClass = $pos === 1 ? 'gold' : ($pos === 2 ? 'silver' : ($pos === 3 ? 'bronze' : ''));
                    $gap = floatval($s['total_seconds']) - $leaderTime;
                    $gapStr = $pos === 1 ? 'Leader' : '+'.fmtShort($gap);
                    $initial = strtoupper(substr($s['driver_name'], 0, 1));
                ?>
                <tr class="<?= $posClass ?>">
                    <td><span class="pos-badge <?= $badgeClass ?>"><?= $pos === 1 ? '🥇' : ($pos === 2 ? '🥈' : ($pos === 3 ? '🥉' : $pos)) ?></span></td>
                    <td>
                        <div class="driver-cell">
                            <div class="driver-avatar"><?= $initial ?></div>
                            <div>
                                <div class="driver-name"><?= htmlspecialchars($s['driver_name']) ?></div>
                                <?php if ($s['co_driver']): ?><div class="driver-sub">Co: <?= htmlspecialchars($s['co_driver']) ?></div><?php endif; ?>
                                <?php if ($s['team_name']): ?><div class="driver-sub" style="color:var(--amber);"><?= htmlspecialchars($s['team_name']) ?></div><?php endif; ?>
                                <?php if ($s['notional_count'] > 0): ?><div class="driver-sub" style="color:#1565C0;"><i class="fas fa-calculator" style="font-size:0.65rem;"></i> <?= $s['notional_count'] ?> notional time<?= $s['notional_count']>1?'s':'' ?></div><?php endif; ?>
                            </div>
                        </div>
                    </td>
                    <td>
                        <?php if ($s['car_number']): ?><span class="car-num">#<?= htmlspecialchars($s['car_number']) ?></span><br><?php endif; ?>
                        <span style="display:inline-flex;align-items:center;font-size:0.78rem;color:var(--mist);"><?= carLogo($s['vehicle_name'] ?? '') ?><?= htmlspecialchars($s['vehicle_name'] ?? '') ?></span>
                    </td>
                    <td style="font-family:'JetBrains Mono',monospace;font-weight:600;"><?= $s['sections_done'] ?></td>
                    <td>
                        <div class="time-main <?= $pos===1?'leader':'' ?>"><?= fmtShort($s['total_seconds']) ?></div>
                    </td>
                    <td><div class="gap-time"><?= $gapStr ?></div></td>
                    <td style="font-family:'JetBrains Mono',monospace;font-size:0.85rem;"><?= $s['avg_speed'] ?> <span style="color:var(--mist);font-size:0.7rem;">km/h</span></td>
                    <td><?php if ($s['total_penalties'] > 0): ?><span class="penalty-val">+<?= $s['total_penalties'] ?>s</span><?php else: ?>—<?php endif; ?></td>
                </tr>
                <?php $pos++; endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

    <?php if (!empty($bySection)): ?>
    <!-- Section-by-section results -->
    <div class="panel">
        <div class="panel-head">
            <div class="panel-title"><i class="fas fa-list-ol"></i> Stage by Stage Results</div>
            <span style="font-size:0.75rem;color:var(--mist);" class="no-print">Click a stage to expand</span>
        </div>
        <div class="panel-body">
            <?php foreach ($bySection as $sectionName => $times):
                $first = $times[0];
                $fastestInSection = min(array_column($times, 'total_seconds'));
                $code = $first['section_code'] ?: '';
                $dist = $first['distance_km'] ? number_format($first['distance_km'],1).' km' : '';
                $surface = $first['surface'] ?? '';
            ?>
            <div class="section-block">
                <button class="section-toggle" onclick="toggleSection(this)">
                    <?php if ($code): ?><span class="section-code"><?= htmlspecialchars($code) ?></span><?php endif; ?>
                    <span class="section-name"><?= htmlspecialchars($sectionName) ?></span>
                    <span class="section-meta">
                        <?= $dist ?><?= $dist && $surface ? ' · ' : '' ?><?= ucfirst($surface) ?>
                        &nbsp;·&nbsp; <?= count($times) ?> driver<?= count($times)!==1?'s':'' ?>
                    </span>
                    <i class="fas fa-chevron-down section-chevron"></i>
                </button>
                <div class="section-rows">
                    <table>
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
                        foreach ($times as $t):
                            $isFastest = (floatval($t['total_seconds']) === floatval($fastestInSection)) && $t['status']==='completed';
                        ?>
                        <tr>
                            <td><span class="rank-num"><?= $spos ?></span></td>
                            <td>
                                <div class="driver-cell">
                                    <div class="driver-avatar" style="width:28px;height:28px;font-size:0.75rem;"><?= strtoupper(substr($t['driver_name'],0,1)) ?></div>
                                    <div>
                                        <div style="font-weight:600;font-size:0.88rem;"><?= htmlspecialchars($t['driver_name']) ?></div>
                                        <?php if ($t['co_driver']): ?><div style="font-size:0.7rem;color:var(--mist);"><?= htmlspecialchars($t['co_driver']) ?></div><?php endif; ?>
                                    </div>
                                </div>
                            </td>
                            <td><?php if ($t['car_number']): ?><span class="car-num">#<?= htmlspecialchars($t['car_number']) ?></span><?php else: ?>—<?php endif; ?></td>
                            <td>
                                <span style="font-family:'JetBrains Mono',monospace;font-weight:700;color:<?= $isFastest?'var(--green)':'var(--amber)' ?>;">
                                    <?= fmtShort($t['total_seconds']) ?>
                                </span>
                                <?php if ($isFastest): ?><span class="fastest-tag">Best</span><?php endif; ?>
                                <?php if ($t['penalty_seconds'] > 0): ?><span class="penalty-val" style="font-size:0.72rem;margin-left:4px;">+<?= $t['penalty_seconds'] ?>s pen</span><?php endif; ?>
                            </td>
                            <td style="font-family:'JetBrains Mono',monospace;font-size:0.82rem;"><?= round($t['avg_speed'],1) ?> <span style="color:var(--mist);font-size:0.7rem;">km/h</span></td>
                            <td><span class="status-pill status-<?= $t['status'] ?>"><?= ucfirst(str_replace('_',' ',$t['status'])) ?></span></td>
                        </tr>
                        <?php $spos++; endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>

    <?php endif; ?>

</div>

<!-- Mobile bottom nav -->
<nav class="bottom-nav">
    <a href="index.php"><i class="fas fa-gauge-high"></i>Home</a>
    <a href="cars.php"><i class="fas fa-car-side"></i>Cars</a>
    <a href="sections.php"><i class="fas fa-route"></i>Stages</a>
    <a href="roadbook.php"><i class="fas fa-book-open"></i>Roadbook</a>
    <a href="results.php" class="active"><i class="fas fa-trophy"></i>Results</a>
</nav>

<script>
function toggleSection(btn) {
    btn.classList.toggle('open');
    const rows = btn.nextElementSibling;
    rows.classList.toggle('open');
}

// Auto-open first section
document.addEventListener('DOMContentLoaded', () => {
    const first = document.querySelector('.section-toggle');
    if (first) first.click();
});

function copyLink() {
    const input = document.getElementById('shareUrl');
    input.select();
    navigator.clipboard.writeText(input.value).then(() => {
        const btn = event.target.closest('button');
        const orig = btn.innerHTML;
        btn.innerHTML = '<i class="fas fa-check"></i> Copied!';
        btn.style.background = 'var(--green)';
        setTimeout(() => { btn.innerHTML = orig; btn.style.background = ''; }, 2000);
    });
}
</script>
</body>
</html>
