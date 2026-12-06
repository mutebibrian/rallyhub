<?php
require_once 'config/database.php';
session_start();
if(empty($_SESSION['logged_in'])||!in_array($_SESSION['role']??'',['admin','organiser','coc'])){header('Location: login.php');exit;}

$msg   = $_GET['msg'] ?? '';
$error = '';

// -- DELETE -----------------------------------------------------------------
if (isset($_GET['delete']) && intval($_GET['delete'])) {
    try {
        $pdo->prepare("DELETE FROM rally_events WHERE id = ?")->execute([intval($_GET['delete'])]);
        header('Location: events.php?msg=deleted'); exit;
    } catch (PDOException $e) { $error = $e->getMessage(); }
}

// -- SAVE (add / edit) -------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id          = intval($_POST['id'] ?? 0);
    $event_name  = trim($_POST['event_name'] ?? '');
    $event_date  = $_POST['event_date'] ?? '';
    $location    = trim($_POST['location'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $status      = $_POST['status'] ?? 'upcoming';

    if (empty($event_name)) {
        $error = 'Event name is required.';
    } else {
        try {
            // Ensure description column exists (self-healing)
            $cols = $pdo->query("DESCRIBE rally_events")->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('description', $cols)) {
                $pdo->exec("ALTER TABLE rally_events ADD COLUMN description TEXT NULL");
            }

            if ($id) {
                $pdo->prepare("UPDATE rally_events SET event_name=?,event_date=?,location=?,description=?,status=?,updated_at=NOW() WHERE id=?")
                    ->execute([$event_name,$event_date,$location,$description,$status,$id]);
            } else {
                $pdo->prepare("INSERT INTO rally_events (event_name,event_date,location,description,status,created_at) VALUES (?,?,?,?,?,NOW())")
                    ->execute([$event_name,$event_date,$location,$description,$status]);
            }
            header('Location: events.php?msg=saved'); exit;
        } catch (PDOException $e) { $error = $e->getMessage(); }
    }
}

// -- EDIT load ---------------------------------------------------------------
$editing = null;
if (isset($_GET['edit']) && intval($_GET['edit'])) {
    $editing = $pdo->prepare("SELECT * FROM rally_events WHERE id=?");
    $editing->execute([intval($_GET['edit'])]);
    $editing = $editing->fetch(PDO::FETCH_ASSOC);
}

// -- LIST --------------------------------------------------------------------
try {
    $events = $pdo->query("
        SELECT e.*,
               COUNT(DISTINCT s.id) as section_count
        FROM rally_events e
        LEFT JOIN rally_sections s ON s.event_id = e.id
        GROUP BY e.id
        ORDER BY e.event_date DESC
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $events = [];
    $error  = $e->getMessage();
}

$statusLabels = ['upcoming'=>'Upcoming','active'=>'Active','completed'=>'Completed','cancelled'=>'Cancelled'];
$statusColors = ['upcoming'=>'amber','active'=>'green','completed'=>'mist','cancelled'=>'red'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Events — Rally Hub</title><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;700;800;900&family=Barlow:wght@400;500;600&family=JetBrains+Mono:wght@500;700&display=swap" rel="stylesheet">
    <style>
        :root {
            --bg:#F0EDE6; --surface:#FFFFFF; --surface2:#F7F4EF;
            --border:rgba(0,0,0,0.08); --amber:#D9831E; --amber-lt:#FEF3E2;
            --green:#1E9E5A; --green-lt:#E8F5EE;
            --red:#D7263D; --red-lt:#FDECEA;
            --mist:#6B7280; --text:#1A1D23; --heading:#111318;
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
        .page-wrap{padding:24px;max-width:1200px;margin:0 auto;}
        .page-header{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;margin-bottom:22px;}
        .page-title{font-family:'Barlow Condensed',sans-serif;font-weight:900;font-size:1.8rem;text-transform:uppercase;letter-spacing:0.04em;color:var(--heading);}
        .page-title i{color:var(--amber);}
        .btn-primary-hub{background:var(--amber);color:#fff;border:none;padding:10px 20px;border-radius:8px;font-family:'Barlow Condensed',sans-serif;font-weight:700;text-transform:uppercase;letter-spacing:0.05em;cursor:pointer;display:inline-flex;align-items:center;gap:8px;text-decoration:none;transition:all 0.2s;font-size:0.85rem;}
        .btn-primary-hub:hover{background:#b8691a;color:#fff;}

        /* -- PANEL -- */
        .panel{background:var(--surface);border:1px solid var(--border);border-radius:12px;overflow:hidden;margin-bottom:20px;}
        .panel-head{display:flex;align-items:center;justify-content:space-between;padding:13px 18px;border-bottom:1px solid var(--border);background:var(--surface2);}
        .panel-title{font-family:'Barlow Condensed',sans-serif;font-weight:700;text-transform:uppercase;letter-spacing:0.05em;font-size:0.85rem;color:var(--heading);display:flex;align-items:center;gap:8px;}
        .panel-title i{color:var(--amber);}

        /* -- FORM -- */
        .form-wrap{padding:20px;}
        .form-label-hub{font-family:'Barlow Condensed',sans-serif;font-weight:700;text-transform:uppercase;letter-spacing:0.04em;font-size:0.75rem;color:var(--mist);margin-bottom:4px;display:block;}
        .form-control-hub,.form-select-hub{border:1px solid var(--border);border-radius:6px;padding:9px 12px;background:var(--surface2);color:var(--text);font-family:'Barlow',sans-serif;width:100%;transition:all 0.2s;}
        .form-control-hub:focus,.form-select-hub:focus{border-color:var(--amber);box-shadow:0 0 0 3px rgba(217,131,30,0.12);outline:none;background:#fff;}
        .btn-save-hub{background:var(--amber);color:#fff;border:none;padding:11px 28px;border-radius:8px;font-family:'Barlow Condensed',sans-serif;font-weight:800;text-transform:uppercase;letter-spacing:0.05em;cursor:pointer;transition:all 0.2s;}
        .btn-save-hub:hover{background:#b8691a;}
        .btn-cancel-hub{background:var(--surface2);color:var(--text);border:1px solid var(--border);padding:11px 18px;border-radius:8px;font-family:'Barlow Condensed',sans-serif;font-weight:700;text-transform:uppercase;letter-spacing:0.05em;text-decoration:none;display:inline-flex;align-items:center;}

        /* -- EVENTS GRID -- */
        .events-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(320px,1fr));gap:16px;padding:18px;}
        .event-card{background:var(--surface);border:1px solid var(--border);border-radius:10px;overflow:hidden;transition:box-shadow 0.2s,transform 0.2s;position:relative;}
        .event-card:hover{box-shadow:0 8px 24px rgba(0,0,0,0.1);transform:translateY(-2px);}
        .event-card-top{height:6px;background:var(--amber);}
        .event-card-top.green{background:var(--green);}
        .event-card-top.red{background:var(--red);}
        .event-card-top.mist{background:var(--mist);}
        .event-card-body{padding:16px;}
        .event-name{font-family:'Barlow Condensed',sans-serif;font-weight:800;font-size:1.1rem;text-transform:uppercase;letter-spacing:0.03em;margin-bottom:8px;line-height:1.2;}
        .event-meta{display:flex;flex-direction:column;gap:5px;margin-bottom:12px;}
        .event-meta-row{display:flex;align-items:center;gap:7px;font-size:0.8rem;color:var(--mist);}
        .event-meta-row i{color:var(--amber);width:14px;text-align:center;flex-shrink:0;}
        .status-pill{display:inline-block;padding:3px 10px;border-radius:20px;font-family:'Barlow Condensed',sans-serif;font-weight:700;text-transform:uppercase;letter-spacing:0.06em;font-size:0.7rem;}
        .status-amber{background:var(--amber-lt);color:var(--amber);}
        .status-green{background:var(--green-lt);color:var(--green);}
        .status-red{background:var(--red-lt);color:var(--red);}
        .status-mist{background:var(--surface2);color:var(--mist);}
        .event-stats{display:flex;gap:12px;padding:10px 0;border-top:1px solid var(--border);margin-top:10px;}
        .event-stat{flex:1;text-align:center;}
        .event-stat-val{font-family:'JetBrains Mono',monospace;font-weight:700;font-size:1.1rem;color:var(--amber);}
        .event-stat-lbl{font-family:'Barlow Condensed',sans-serif;text-transform:uppercase;letter-spacing:0.05em;font-size:0.65rem;color:var(--mist);}
        .event-actions{display:flex;gap:6px;padding:12px 16px;border-top:1px solid var(--border);background:var(--surface2);}
        .action-btn{display:inline-flex;align-items:center;gap:5px;padding:6px 12px;border-radius:6px;font-family:'Barlow Condensed',sans-serif;font-weight:700;text-transform:uppercase;letter-spacing:0.04em;font-size:0.72rem;text-decoration:none;border:none;cursor:pointer;transition:all 0.2s;}
        .action-edit{background:var(--surface);border:1px solid var(--border);color:var(--text);}
        .action-edit:hover{background:var(--amber-lt);color:var(--amber);}
        .action-sections{background:var(--green-lt);color:var(--green);border:1px solid rgba(30,158,90,0.2);}
        .action-sections:hover{background:#c5e8d4;}
        .action-roadbook{background:#E3F0FF;color:#1565C0;border:1px solid rgba(21,101,192,0.2);}
        .action-roadbook:hover{background:#c8dff7;}
        .action-del{background:var(--red-lt);color:var(--red);border:1px solid rgba(215,38,61,0.2);margin-left:auto;}
        .action-del:hover{background:#f8c4cb;}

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
        @media(max-width:768px){.topbar-nav{display:none;}.bottom-nav{display:flex;}.page-wrap{padding:14px 12px 70px;}.events-grid{grid-template-columns:1fr;padding:12px;}}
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
        <a href="events.php" class="active">Events</a>
        <a href="roadbook.php">Roadbook</a>
        <a href="results.php">Results</a>
        <a href="add_section.php" class="nav-cta"><i class="fas fa-plus"></i> Add Stage</a>
    </div>
</nav>

<div class="page-wrap">

    <!-- Page header -->
    <div class="page-header">
        <div class="page-title"><i class="fas fa-calendar-alt"></i> Rally Events</div>
        <a href="events.php?new=1" class="btn-primary-hub"><i class="fas fa-plus"></i> Add Event</a>
    </div>

    <!-- Feedback -->
    <?php if ($msg === 'saved'): ?>
    <div class="alert-success"><i class="fas fa-check-circle"></i> Event saved successfully.</div>
    <?php endif; ?>
    <?php if ($msg === 'deleted'): ?>
    <div class="alert-success"><i class="fas fa-trash"></i> Event deleted.</div>
    <?php endif; ?>
    <?php if ($error): ?>
    <div class="alert-danger"><i class="fas fa-triangle-exclamation"></i> <?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <!-- Add / Edit Form -->
    <?php if ($editing || isset($_GET['new'])): ?>
    <div class="panel">
        <div class="panel-head">
            <div class="panel-title">
                <i class="fas fa-<?= $editing ? 'edit' : 'plus-circle' ?>"></i>
                <?= $editing ? 'Edit Event' : 'New Rally Event' ?>
            </div>
        </div>
        <div class="form-wrap">
            <form method="POST">
                <input type="hidden" name="id" value="<?= $editing['id'] ?? 0 ?>">
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label-hub">Event Name *</label>
                        <input type="text" name="event_name" class="form-control-hub"
                            value="<?= htmlspecialchars($editing['event_name'] ?? '') ?>"
                            placeholder="e.g. KCB NRC Round 4 Soroti Rally" required>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label-hub">Date</label>
                        <input type="date" name="event_date" class="form-control-hub"
                            value="<?= htmlspecialchars($editing['event_date'] ?? '') ?>">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label-hub">Status</label>
                        <select name="status" class="form-select-hub">
                            <?php foreach ($statusLabels as $val => $lbl): ?>
                            <option value="<?= $val ?>" <?= ($editing['status']??'upcoming')===$val?'selected':'' ?>><?= $lbl ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label-hub">Location</label>
                        <input type="text" name="location" class="form-control-hub"
                            value="<?= htmlspecialchars($editing['location'] ?? '') ?>"
                            placeholder="e.g. Soroti, Eastern Uganda">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label-hub">Description / Notes</label>
                        <input type="text" name="description" class="form-control-hub"
                            value="<?= htmlspecialchars($editing['description'] ?? '') ?>"
                            placeholder="Route info, special notes…">
                    </div>
                </div>
                <div class="d-flex gap-3 align-items-center mt-4">
                    <button type="submit" class="btn-save-hub"><i class="fas fa-save me-2"></i> Save Event</button>
                    <a href="events.php" class="btn-cancel-hub"><i class="fas fa-times me-2"></i> Cancel</a>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <!-- Events grid -->
    <?php if (empty($events)): ?>
    <div class="panel">
        <div class="empty-state">
            <i class="fas fa-calendar-alt"></i>
            <p style="font-size:1.05rem;font-weight:600;">No events yet</p>
            <a href="events.php?new=1" class="btn-primary-hub" style="margin-top:14px;"><i class="fas fa-plus"></i> Add First Event</a>
        </div>
    </div>
    <?php else: ?>
    <div class="panel">
        <div class="panel-head">
            <div class="panel-title"><i class="fas fa-list"></i> All Events (<?= count($events) ?>)</div>
        </div>
        <div class="events-grid">
            <?php foreach ($events as $ev):
                $sc     = $statusColors[$ev['status']] ?? 'mist';
                $sl     = $statusLabels[$ev['status']] ?? ucfirst($ev['status']);
                $dateStr = $ev['event_date'] ? date('d M Y', strtotime($ev['event_date'])) : '—';
            ?>
            <div class="event-card">
                <div class="event-card-top <?= $sc ?>"></div>
                <div class="event-card-body">
                    <div class="event-name"><?= htmlspecialchars($ev['event_name']) ?></div>
                    <div class="event-meta">
                        <div class="event-meta-row"><i class="fas fa-calendar"></i><?= $dateStr ?></div>
                        <?php if ($ev['location']): ?>
                        <div class="event-meta-row"><i class="fas fa-map-marker-alt"></i><?= htmlspecialchars($ev['location']) ?></div>
                        <?php endif; ?>
                        <?php if ($ev['description']): ?>
                        <div class="event-meta-row"><i class="fas fa-info-circle"></i><?= htmlspecialchars(mb_strimwidth($ev['description'],0,60,'…')) ?></div>
                        <?php endif; ?>
                        <div class="event-meta-row" style="margin-top:2px;">
                            <span class="status-pill status-<?= $sc ?>"><?= $sl ?></span>
                        </div>
                    </div>
                    <div class="event-stats">
                        <div class="event-stat">
                            <div class="event-stat-val"><?= $ev['section_count'] ?></div>
                            <div class="event-stat-lbl">Stages</div>
                        </div>
                        <div class="event-stat">
                            <div class="event-stat-val"><?= $dateStr !== '—' ? date('Y', strtotime($ev['event_date'])) : '—' ?></div>
                            <div class="event-stat-lbl">Year</div>
                        </div>
                        <div class="event-stat">
                            <div class="event-stat-val"><?= strtoupper($ev['status'][0]) ?></div>
                            <div class="event-stat-lbl">Status</div>
                        </div>
                    </div>
                </div>
                <div class="event-actions">
                    <a href="events.php?edit=<?= $ev['id'] ?>" class="action-btn action-edit"><i class="fas fa-edit"></i> Edit</a>
                    <a href="sections.php?event_id=<?= $ev['id'] ?>" class="action-btn action-sections"><i class="fas fa-route"></i> Stages</a>
                    <a href="roadbook.php?section_id=0&event_id=<?= $ev['id'] ?>" class="action-btn action-roadbook"><i class="fas fa-book-open"></i> Roadbook</a>
                    <a href="results.php?event_id=<?= $ev['id'] ?>" class="action-btn action-roadbook" style="background:#F7F4EF;color:var(--amber);border-color:rgba(217,131,30,0.2);"><i class="fas fa-trophy"></i> Results</a>
                    <a href="events.php?delete=<?= $ev['id'] ?>" class="action-btn action-del"
                        onclick="return confirm('Delete <?= htmlspecialchars(addslashes($ev['event_name'])) ?>? This cannot be undone.')">
                        <i class="fas fa-trash"></i>
                    </a>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>

</div>

<!-- Mobile bottom nav -->
<nav class="bottom-nav">
    <a href="index.php"><i class="fas fa-gauge-high"></i>Home</a>
    <a href="cars.php"><i class="fas fa-car-side"></i>Cars</a>
    <a href="events.php" class="active"><i class="fas fa-calendar-alt"></i>Events</a>
    <a href="roadbook.php"><i class="fas fa-book-open"></i>Roadbook</a>
    <a href="results.php"><i class="fas fa-trophy"></i>Results</a>
</nav>

</body>
</html>