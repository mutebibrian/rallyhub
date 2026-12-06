<?php
require_once 'config/database.php';
session_start();
if(empty($_SESSION['logged_in'])||!in_array($_SESSION['role']??'',['admin','organiser','coc'])){header('Location: login.php');exit;}

$msg   = $_GET['msg'] ?? '';
$error = '';

// -- DELETE -----------------------------------------------------------------
if (isset($_GET['delete']) && intval($_GET['delete'])) {
    try {
        $pdo->prepare("DELETE FROM rally_sections WHERE id=?")->execute([intval($_GET['delete'])]);
        header('Location: sections.php?msg=deleted'); exit;
    } catch (PDOException $e) { $error = $e->getMessage(); }
}

// -- FILTERS -----------------------------------------------------------------
$eventId = intval($_GET['event_id'] ?? 0);
$search  = trim($_GET['q'] ?? '');

// -- EVENTS for dropdown -----------------------------------------------------
$events = $pdo->query("SELECT id, event_name FROM rally_events ORDER BY event_date DESC")->fetchAll();

// -- SECTIONS query ---------------------------------------------------------
$where  = ['1=1'];
$params = [];
if ($eventId) { $where[] = 's.event_id = ?'; $params[] = $eventId; }
if ($search)  { $where[] = 's.section_name LIKE ?'; $params[] = "%$search%"; }
$whereStr = implode(' AND ', $where);

try {
    $stmt = $pdo->prepare("
        SELECT s.*,
               e.event_name,
               e.event_date,
               COUNT(DISTINCT st.id)   as runs_count,
               MIN(st.total_seconds)   as fastest_time,
               COUNT(DISTINCT rb.id)   as roadbook_count
        FROM rally_sections s
        LEFT JOIN rally_events e  ON e.id  = s.event_id
        LEFT JOIN section_times st ON st.section_id = s.id AND st.status IN ('completed','notional')
        LEFT JOIN roadbook_entries rb ON rb.section_id = s.id
        WHERE $whereStr
        GROUP BY s.id
        ORDER BY e.event_date DESC, s.section_name ASC
    ");
    $stmt->execute($params);
    $sections = $stmt->fetchAll();
} catch (PDOException $e) {
    $sections = [];
    $error = $e->getMessage();
}

// -- Stats strip ------------------------------------------------------------
$totalSections  = count($sections);
$activeSections = count(array_filter($sections, fn($s) => $s['status'] === 'active'));
$totalKm        = array_sum(array_column($sections, 'distance_km'));
$surfaces       = array_count_values(array_column($sections, 'surface'));
arsort($surfaces);
$topSurface     = array_key_first($surfaces) ?? '—';

function fmtTime($s) {
    if (!$s) return '—';
    return sprintf('%d:%02d', floor($s/60), intval($s)%60);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Stages — Rally Hub</title><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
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
            --mist:#6B7280;--text:#1A1D23;--heading:#111318;
        }
        *,*::before,*::after{box-sizing:border-box;margin:0;padding:0;}
        body{background:var(--bg);color:var(--text);font-family:'Barlow',sans-serif;font-size:14px;min-height:100vh;}

        /* -- NAV -- */
        .topbar{background:var(--surface);border-bottom:1px solid var(--border);box-shadow:0 1px 8px rgba(0,0,0,0.05);display:flex;align-items:center;padding:0 24px;height:56px;gap:32px;position:sticky;top:0;z-index:100;}
        .topbar-brand{font-family:'Barlow Condensed',sans-serif;font-size:1.2rem;font-weight:800;text-transform:uppercase;letter-spacing:0.05em;color:var(--heading);display:flex;align-items:center;gap:8px;text-decoration:none;}
        .topbar-brand i{color:var(--amber);}
        .topbar-nav{display:flex;align-items:center;gap:2px;overflow-x:auto;flex:1;}
        .topbar-nav a{color:var(--mist);text-decoration:none;padding:0 14px;height:56px;display:flex;align-items:center;font-family:'Barlow Condensed',sans-serif;font-weight:600;font-size:0.8rem;text-transform:uppercase;letter-spacing:0.06em;border-bottom:3px solid transparent;transition:all 0.18s;white-space:nowrap;}
        .topbar-nav a:hover{color:var(--amber);background:var(--amber-lt);}
        .topbar-nav a.active{color:var(--amber);border-bottom-color:var(--amber);}
        .topbar-nav a.nav-cta{background:var(--amber);color:#fff;border-radius:6px;margin-left:6px;height:34px;border-bottom:none;padding:0 16px;}
        .topbar-nav a.nav-cta:hover{background:#b8691a;}

        /* -- LAYOUT -- */
        .page-wrap{padding:24px;max-width:1300px;margin:0 auto;}
        .page-header{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;margin-bottom:20px;}
        .page-title{font-family:'Barlow Condensed',sans-serif;font-weight:900;font-size:1.8rem;text-transform:uppercase;letter-spacing:0.04em;color:var(--heading);}
        .page-title i{color:var(--amber);}
        .btn-primary-hub{background:var(--amber);color:#fff;border:none;padding:10px 20px;border-radius:8px;font-family:'Barlow Condensed',sans-serif;font-weight:700;text-transform:uppercase;letter-spacing:0.05em;cursor:pointer;display:inline-flex;align-items:center;gap:8px;text-decoration:none;transition:all 0.2s;font-size:0.85rem;}
        .btn-primary-hub:hover{background:#b8691a;color:#fff;}

        /* -- STAT STRIP -- */
        .stat-strip{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;margin-bottom:20px;}
        @media(max-width:700px){.stat-strip{grid-template-columns:repeat(2,1fr);}}
        .stat-chip{background:var(--surface);border:1px solid var(--border);border-radius:10px;padding:14px 16px;display:flex;align-items:center;gap:12px;}
        .stat-chip-icon{width:38px;height:38px;border-radius:8px;background:var(--amber-lt);color:var(--amber);display:flex;align-items:center;justify-content:center;font-size:1rem;flex-shrink:0;}
        .stat-chip-icon.green{background:var(--green-lt);color:var(--green);}
        .stat-chip-icon.blue{background:var(--blue-lt);color:var(--blue);}
        .stat-chip-val{font-family:'JetBrains Mono',monospace;font-weight:700;font-size:1.4rem;color:var(--heading);}
        .stat-chip-lbl{font-family:'Barlow Condensed',sans-serif;text-transform:uppercase;letter-spacing:0.06em;font-size:0.68rem;color:var(--mist);}

        /* -- PANEL -- */
        .panel{background:var(--surface);border:1px solid var(--border);border-radius:12px;overflow:hidden;margin-bottom:20px;}
        .panel-head{display:flex;align-items:center;justify-content:space-between;padding:12px 18px;border-bottom:1px solid var(--border);background:var(--surface2);flex-wrap:wrap;gap:10px;}
        .panel-title{font-family:'Barlow Condensed',sans-serif;font-weight:700;text-transform:uppercase;letter-spacing:0.05em;font-size:0.85rem;color:var(--heading);display:flex;align-items:center;gap:8px;}
        .panel-title i{color:var(--amber);}

        /* -- FILTER BAR -- */
        .filter-bar{display:flex;align-items:center;gap:10px;flex-wrap:wrap;}
        .filter-bar select,.filter-bar input{border:1px solid var(--border);border-radius:6px;padding:7px 12px;background:var(--surface);color:var(--text);font-family:'Barlow',sans-serif;font-size:0.82rem;}
        .filter-bar select:focus,.filter-bar input:focus{outline:none;border-color:var(--amber);}
        .filter-bar input{min-width:180px;}
        .filter-btn{background:var(--amber);color:#fff;border:none;padding:7px 16px;border-radius:6px;font-family:'Barlow Condensed',sans-serif;font-weight:700;text-transform:uppercase;font-size:0.8rem;cursor:pointer;}

        /* -- TABLE -- */
        .sections-table{width:100%;border-collapse:collapse;}
        .sections-table thead th{background:var(--surface2);padding:10px 16px;font-family:'Barlow Condensed',sans-serif;text-transform:uppercase;letter-spacing:0.06em;font-size:0.72rem;color:var(--mist);font-weight:700;border-bottom:2px solid var(--amber);text-align:left;white-space:nowrap;}
        .sections-table tbody tr{border-bottom:1px solid var(--border);transition:background 0.15s;}
        .sections-table tbody tr:last-child{border-bottom:none;}
        .sections-table tbody tr:hover{background:var(--amber-lt);}
        .sections-table td{padding:12px 16px;vertical-align:middle;}

        /* -- CELLS -- */
        .stage-code{display:inline-block;background:var(--amber);color:#fff;font-family:'Barlow Condensed',sans-serif;font-weight:800;font-size:0.75rem;padding:3px 8px;border-radius:5px;letter-spacing:0.06em;}
        .stage-name{font-weight:600;font-size:0.92rem;margin-top:2px;}
        .stage-event{font-size:0.72rem;color:var(--mist);margin-top:2px;}
        .dist-val{font-family:'JetBrains Mono',monospace;font-weight:700;color:var(--amber);}
        .dist-lbl{font-size:0.68rem;color:var(--mist);}
        .surface-pill{display:inline-block;padding:2px 8px;border-radius:10px;font-family:'Barlow Condensed',sans-serif;font-weight:600;text-transform:uppercase;font-size:0.68rem;letter-spacing:0.05em;}
        .surface-tarmac{background:#E3F0FF;color:var(--blue);}
        .surface-gravel{background:#FEF3E2;color:var(--amber);}
        .surface-sand{background:#FFF8E1;color:#F57F17;}
        .surface-mixed{background:var(--surface2);color:var(--mist);}
        .difficulty-pill{display:inline-block;padding:2px 8px;border-radius:10px;font-family:'Barlow Condensed',sans-serif;font-weight:700;text-transform:uppercase;font-size:0.68rem;}
        .diff-easy{background:var(--green-lt);color:var(--green);}
        .diff-medium{background:var(--amber-lt);color:var(--amber);}
        .diff-hard{background:#FDECEA;color:var(--red);}
        .diff-extreme{background:var(--red);color:#fff;}
        .status-pill{display:inline-block;padding:2px 8px;border-radius:10px;font-family:'Barlow Condensed',sans-serif;font-weight:700;text-transform:uppercase;font-size:0.68rem;}
        .status-active{background:var(--green-lt);color:var(--green);}
        .status-completed{background:var(--surface2);color:var(--mist);}
        .status-cancelled{background:var(--red-lt);color:var(--red);}
        .fastest-time{font-family:'JetBrains Mono',monospace;font-size:0.85rem;font-weight:700;color:var(--green);}
        .no-time{color:var(--mist);font-size:0.8rem;}
        .rb-count{display:inline-flex;align-items:center;gap:4px;font-size:0.75rem;color:var(--blue);font-family:'JetBrains Mono',monospace;font-weight:600;}
        .action-btn{display:inline-flex;align-items:center;gap:4px;padding:5px 10px;border-radius:6px;font-family:'Barlow Condensed',sans-serif;font-weight:700;text-transform:uppercase;font-size:0.7rem;text-decoration:none;border:none;cursor:pointer;transition:all 0.15s;white-space:nowrap;}
        .action-edit{background:var(--surface2);color:var(--text);border:1px solid var(--border);}
        .action-edit:hover{background:var(--amber-lt);color:var(--amber);}
        .action-rb{background:var(--blue-lt);color:var(--blue);border:1px solid rgba(21,101,192,0.2);}
        .action-rb:hover{background:#c8dff7;}
        .action-map{background:var(--green-lt);color:var(--green);border:1px solid rgba(30,158,90,0.2);}
        .action-map:hover{background:#c5e8d4;}
        .action-del{background:var(--red-lt);color:var(--red);border:1px solid rgba(215,38,61,0.2);}
        .action-del:hover{background:#f8c4cb;}
        .actions-cell{display:flex;gap:5px;flex-wrap:wrap;}

        /* -- ALERTS -- */
        .alert-success{background:var(--green-lt);color:var(--green);border-radius:8px;padding:12px 16px;margin-bottom:18px;border:1px solid rgba(30,158,90,0.2);display:flex;align-items:center;gap:8px;}
        .alert-danger{background:var(--red-lt);color:var(--red);border-radius:8px;padding:12px 16px;margin-bottom:18px;display:flex;align-items:center;gap:8px;}

        /* -- EMPTY -- */
        .empty-state{text-align:center;padding:60px 20px;color:var(--mist);}
        .empty-state i{font-size:3rem;color:var(--amber);opacity:0.4;display:block;margin-bottom:14px;}

        /* -- MOBILE -- */
        .bottom-nav{position:fixed;bottom:0;left:0;right:0;background:var(--surface);border-top:1px solid var(--border);display:none;justify-content:space-around;padding:8px 4px;z-index:200;}
        .bottom-nav a{display:flex;flex-direction:column;align-items:center;gap:3px;color:var(--mist);text-decoration:none;font-size:9px;font-family:'Barlow Condensed',sans-serif;font-weight:600;text-transform:uppercase;flex:1;padding:4px 0;}
        .bottom-nav a i{font-size:18px;}
        .bottom-nav a.active{color:var(--amber);}
        @media(max-width:768px){
            .topbar-nav{display:none;}.bottom-nav{display:flex;}
            .page-wrap{padding:14px 12px 70px;}
            .sections-table thead{display:none;}
            .sections-table tbody tr{display:block;margin-bottom:12px;border:1px solid var(--border);border-radius:10px;overflow:hidden;}
            .sections-table td{display:flex;justify-content:space-between;align-items:center;padding:10px 14px;border-bottom:1px solid var(--border);}
            .sections-table td:last-child{border-bottom:none;}
            .sections-table td::before{content:attr(data-label);font-family:'Barlow Condensed',sans-serif;font-weight:700;text-transform:uppercase;font-size:0.7rem;color:var(--mist);flex-shrink:0;margin-right:10px;}
        }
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
        <a href="sections.php" class="active">Sections</a>
        <a href="events.php">Events</a>
        <a href="roadbook.php">Roadbook</a>
        <a href="results.php">Results</a>
        <a href="add_section.php" class="nav-cta"><i class="fas fa-plus"></i> Add Stage</a>
    </div>
</nav>

<div class="page-wrap">

    <!-- Header -->
    <div class="page-header">
        <div class="page-title"><i class="fas fa-route"></i> Rally Stages</div>
        <a href="add_section.php" class="btn-primary-hub"><i class="fas fa-plus"></i> Add Stage</a>
    </div>

    <!-- Feedback -->
    <?php if ($msg === 'deleted'): ?>
    <div class="alert-success"><i class="fas fa-trash"></i> Stage deleted.</div>
    <?php endif; ?>
    <?php if ($error): ?>
    <div class="alert-danger"><i class="fas fa-triangle-exclamation"></i> <?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <!-- Stat strip -->
    <div class="stat-strip">
        <div class="stat-chip">
            <div class="stat-chip-icon"><i class="fas fa-route"></i></div>
            <div><div class="stat-chip-val"><?= $totalSections ?></div><div class="stat-chip-lbl">Total Stages</div></div>
        </div>
        <div class="stat-chip">
            <div class="stat-chip-icon green"><i class="fas fa-circle-check"></i></div>
            <div><div class="stat-chip-val"><?= $activeSections ?></div><div class="stat-chip-lbl">Active</div></div>
        </div>
        <div class="stat-chip">
            <div class="stat-chip-icon"><i class="fas fa-road"></i></div>
            <div><div class="stat-chip-val"><?= number_format($totalKm, 1) ?></div><div class="stat-chip-lbl">Total km</div></div>
        </div>
        <div class="stat-chip">
            <div class="stat-chip-icon blue"><i class="fas fa-layer-group"></i></div>
            <div><div class="stat-chip-val"><?= ucfirst($topSurface) ?></div><div class="stat-chip-lbl">Top Surface</div></div>
        </div>
    </div>

    <!-- Sections table -->
    <div class="panel">
        <div class="panel-head">
            <div class="panel-title"><i class="fas fa-list"></i> All Stages (<?= $totalSections ?>)</div>
            <!-- Filter bar -->
            <form method="GET" class="filter-bar">
                <select name="event_id" onchange="this.form.submit()">
                    <option value="">All Events</option>
                    <?php foreach ($events as $ev): ?>
                    <option value="<?= $ev['id'] ?>" <?= $ev['id']==$eventId?'selected':'' ?>><?= htmlspecialchars($ev['event_name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <input type="text" name="q" value="<?= htmlspecialchars($search) ?>" placeholder="Search stages…">
                <button type="submit" class="filter-btn"><i class="fas fa-search"></i></button>
                <?php if ($eventId || $search): ?>
                <a href="sections.php" style="color:var(--mist);font-size:0.8rem;text-decoration:none;">Clear</a>
                <?php endif; ?>
            </form>
        </div>

        <?php if (empty($sections)): ?>
        <div class="empty-state">
            <i class="fas fa-route"></i>
            <p style="font-size:1.05rem;font-weight:600;">No stages found</p>
            <a href="add_section.php" class="btn-primary-hub" style="margin-top:14px;"><i class="fas fa-plus"></i> Add First Stage</a>
        </div>
        <?php else: ?>
        <div style="overflow-x:auto;">
            <table class="sections-table">
                <thead>
                    <tr>
                        <th>Stage</th>
                        <th>Event</th>
                        <th>Distance</th>
                        <th>Surface</th>
                        <th>Difficulty</th>
                        <th>Fastest</th>
                        <th>Roadbook</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($sections as $s): ?>
                <tr>
                    <td data-label="Stage">
                        <?php if ($s['section_code']): ?><span class="stage-code"><?= htmlspecialchars($s['section_code']) ?></span><?php endif; ?>
                        <div class="stage-name"><?= htmlspecialchars($s['section_name']) ?></div>
                    </td>
                    <td data-label="Event">
                        <div style="font-size:0.82rem;font-weight:600;"><?= htmlspecialchars($s['event_name'] ?? '—') ?></div>
                        <?php if ($s['event_date']): ?><div class="stage-event"><?= date('d M Y', strtotime($s['event_date'])) ?></div><?php endif; ?>
                    </td>
                    <td data-label="Distance">
                        <div class="dist-val"><?= number_format($s['distance_km'],2) ?></div>
                        <div class="dist-lbl">km</div>
                    </td>
                    <td data-label="Surface">
                        <span class="surface-pill surface-<?= $s['surface'] ?? 'mixed' ?>">
                            <?= ucfirst($s['surface'] ?? '—') ?>
                        </span>
                    </td>
                    <td data-label="Difficulty">
                        <span class="difficulty-pill diff-<?= $s['difficulty'] ?? 'medium' ?>">
                            <?= ucfirst($s['difficulty'] ?? '—') ?>
                        </span>
                    </td>
                    <td data-label="Fastest">
                        <?php if ($s['fastest_time']): ?>
                            <span class="fastest-time"><?= fmtTime($s['fastest_time']) ?></span>
                            <div style="font-size:0.68rem;color:var(--mist);"><?= $s['runs_count'] ?> run<?= $s['runs_count']!=1?'s':'' ?></div>
                        <?php else: ?>
                            <span class="no-time">No runs yet</span>
                        <?php endif; ?>
                    </td>
                    <td data-label="Roadbook">
                        <?php if ($s['roadbook_count'] > 0): ?>
                            <a href="roadbook.php?section_id=<?= $s['id'] ?>" class="rb-count">
                                <i class="fas fa-book-open"></i> <?= $s['roadbook_count'] ?> entries
                            </a>
                        <?php else: ?>
                            <a href="roadbook.php?section_id=<?= $s['id'] ?>" style="color:var(--mist);font-size:0.75rem;text-decoration:none;">
                                <i class="fas fa-plus" style="font-size:0.65rem;"></i> Add
                            </a>
                        <?php endif; ?>
                    </td>
                    <td data-label="Status">
                        <span class="status-pill status-<?= $s['status'] ?>">
                            <?= ucfirst($s['status']) ?>
                        </span>
                    </td>
                    <td data-label="Actions">
                        <div class="actions-cell">
                            <a href="add_section.php?id=<?= $s['id'] ?>" class="action-btn action-edit"><i class="fas fa-edit"></i> Edit</a>
                            <a href="roadbook.php?section_id=<?= $s['id'] ?>" class="action-btn action-rb"><i class="fas fa-book-open"></i></a>
                            <a href="index.php?section_id=<?= $s['id'] ?>" class="action-btn action-map"><i class="fas fa-map-marked-alt"></i></a>
                            <a href="sections.php?delete=<?= $s['id'] ?>" class="action-btn action-del"
                                onclick="return confirm('Delete <?= htmlspecialchars(addslashes($s['section_name'])) ?>?')">
                                <i class="fas fa-trash"></i>
                            </a>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>

</div>

<!-- Mobile bottom nav -->
<nav class="bottom-nav">
    <a href="index.php"><i class="fas fa-gauge-high"></i>Home</a>
    <a href="cars.php"><i class="fas fa-car-side"></i>Cars</a>
    <a href="sections.php" class="active"><i class="fas fa-route"></i>Stages</a>
    <a href="roadbook.php"><i class="fas fa-book-open"></i>Roadbook</a>
    <a href="add_section.php"><i class="fas fa-circle-plus"></i>Add</a>
</nav>

</body>
</html>