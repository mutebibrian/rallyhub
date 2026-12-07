<?php
session_start();
if(empty($_SESSION['logged_in'])||!in_array($_SESSION['role']??'',['admin','coc'])){header('Location: login.php');exit;}
require_once 'config/database.php';
if(session_status()===PHP_SESSION_NONE) session_start();

$msg   = $_GET['msg'] ?? '';
$error = '';

// -- DELETE -----------------------------------------------------------------
if (isset($_GET['delete']) && intval($_GET['delete'])) {
    try {
        $pdo->prepare("DELETE FROM devices WHERE id=?")->execute([intval($_GET['delete'])]);
        header('Location: devices.php?msg=deleted'); exit;
    } catch (PDOException $e) { $error = $e->getMessage(); }
}

// -- SAVE -------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id           = intval($_POST['id'] ?? 0);
    $imei         = trim($_POST['imei'] ?? '');
    $driver_name  = trim($_POST['driver_name'] ?? '');
    $vehicle_name = trim($_POST['vehicle_name'] ?? '');
    $car_number   = trim($_POST['car_number'] ?? '');
    $team_name    = trim($_POST['team_name'] ?? '');
    $status       = $_POST['status'] ?? 'active';

    if (empty($imei)) {
        $error = 'IMEI is required.';
    } elseif (empty($driver_name)) {
        $error = 'Driver name is required.';
    } else {
        try {
            if ($id) {
                $pdo->prepare("UPDATE devices SET imei=?,driver_name=?,vehicle_name=?,car_number=?,team_name=?,status=? WHERE id=?")
                    ->execute([$imei,$driver_name,$vehicle_name,$car_number,$team_name,$status,$id]);
            } else {
                $pdo->prepare("INSERT INTO devices (imei,driver_name,vehicle_name,car_number,team_name,status,created_at) VALUES (?,?,?,?,?,?,NOW())")
                    ->execute([$imei,$driver_name,$vehicle_name,$car_number,$team_name,$status]);
            }
            // a real tracker now has this car number: switch off the car's "no tracker" record (tools/setup_jinja_rally.php)
            if ($car_number !== '' && $status === 'active' && strpos($imei, 'NOTRACKER-') !== 0)
                $pdo->prepare("UPDATE devices SET status='inactive' WHERE imei=? AND car_number=?")->execute(['NOTRACKER-' . $car_number, $car_number]);
            header('Location: devices.php?msg=saved'); exit;
        } catch (PDOException $e) { $error = $e->getMessage(); }
    }
}

// -- EDIT load ---------------------------------------------------------------
$editing = null;
if (isset($_GET['edit']) && intval($_GET['edit'])) {
    $editing = $pdo->prepare("SELECT * FROM devices WHERE id=?");
    $editing->execute([intval($_GET['edit'])]);
    $editing = $editing->fetch(PDO::FETCH_ASSOC);
}

// -- LIST with latest GPS ---------------------------------------------------
try {
    $devices = $pdo->query("
        SELECT d.*,
               g.latitude, g.longitude, g.speed, g.angle, g.satellites,
               g.created_at as last_gps,
               TIMESTAMPDIFF(MINUTE, g.created_at, NOW()) as mins_ago
        FROM devices d
        LEFT JOIN gps_data g ON g.id = (
            SELECT id FROM gps_data
            WHERE device_id = d.id
            ORDER BY created_at DESC LIMIT 1
        )
        ORDER BY d.status ASC, d.driver_name ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $devices = [];
    $error   = $e->getMessage();
}

$onlineCount  = count(array_filter($devices, fn($d) => $d['latitude'] && $d['mins_ago'] !== null && $d['mins_ago'] <= 5));
$offlineCount = count($devices) - $onlineCount;

function fmtMins($m) {
    if ($m === null) return 'Never';
    if ($m < 1)     return 'Just now';
    if ($m < 60)    return $m . 'm ago';
    if ($m < 1440)  return round($m/60) . 'h ago';
    return round($m/1440) . 'd ago';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Devices — Rally Hub</title><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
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
        .page-wrap{padding:24px;max-width:1200px;margin:0 auto;}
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
        .stat-chip-icon.red{background:var(--red-lt);color:var(--red);}
        .stat-chip-val{font-family:'JetBrains Mono',monospace;font-weight:700;font-size:1.4rem;color:var(--heading);}
        .stat-chip-lbl{font-family:'Barlow Condensed',sans-serif;text-transform:uppercase;letter-spacing:0.06em;font-size:0.68rem;color:var(--mist);}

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
        .imei-input{font-family:'JetBrains Mono',monospace;}
        .btn-save-hub{background:var(--amber);color:#fff;border:none;padding:11px 28px;border-radius:8px;font-family:'Barlow Condensed',sans-serif;font-weight:800;text-transform:uppercase;letter-spacing:0.05em;cursor:pointer;transition:all 0.2s;}
        .btn-save-hub:hover{background:#b8691a;}
        .btn-cancel-hub{background:var(--surface2);color:var(--text);border:1px solid var(--border);padding:11px 18px;border-radius:8px;font-family:'Barlow Condensed',sans-serif;font-weight:700;text-transform:uppercase;letter-spacing:0.05em;text-decoration:none;display:inline-flex;align-items:center;gap:6px;}

        /* -- DEVICE CARDS -- */
        .devices-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(300px,1fr));gap:14px;padding:16px;}
        .device-card{background:var(--surface);border:1px solid var(--border);border-radius:10px;overflow:hidden;transition:box-shadow 0.2s,transform 0.2s;}
        .device-card:hover{box-shadow:0 6px 20px rgba(0,0,0,0.08);transform:translateY(-2px);}
        .device-card-header{padding:14px 16px;display:flex;align-items:center;gap:12px;border-bottom:1px solid var(--border);}
        .device-avatar{width:44px;height:44px;border-radius:50%;background:var(--amber);color:#fff;display:flex;align-items:center;justify-content:center;font-family:'Barlow Condensed',sans-serif;font-weight:800;font-size:1.1rem;flex-shrink:0;}
        .device-avatar.offline{background:var(--mist);}
        .device-driver{font-weight:700;font-size:0.95rem;line-height:1.2;}
        .device-vehicle{font-size:0.75rem;color:var(--mist);margin-top:2px;}
        .online-badge{margin-left:auto;flex-shrink:0;display:inline-flex;align-items:center;gap:5px;padding:3px 10px;border-radius:20px;font-family:'Barlow Condensed',sans-serif;font-weight:700;text-transform:uppercase;font-size:0.68rem;}
        .online-badge.online{background:var(--green-lt);color:var(--green);}
        .online-badge.offline{background:var(--surface2);color:var(--mist);}
        .online-dot{width:6px;height:6px;border-radius:50%;background:currentColor;animation:pulse 2s infinite;}
        @keyframes pulse{0%,100%{opacity:1}50%{opacity:0.4}}
        .device-body{padding:12px 16px;}
        .device-row{display:flex;align-items:center;gap:8px;padding:5px 0;border-bottom:1px solid var(--border);font-size:0.8rem;}
        .device-row:last-child{border-bottom:none;}
        .device-row i{color:var(--amber);width:14px;text-align:center;flex-shrink:0;font-size:0.75rem;}
        .device-row-label{color:var(--mist);flex-shrink:0;min-width:70px;}
        .device-row-val{font-family:'JetBrains Mono',monospace;font-size:0.75rem;color:var(--text);}
        .car-badge{display:inline-block;background:var(--text);color:#fff;font-family:'JetBrains Mono',monospace;font-weight:700;font-size:0.72rem;padding:2px 8px;border-radius:4px;}
        .status-pill{display:inline-block;padding:2px 8px;border-radius:10px;font-family:'Barlow Condensed',sans-serif;font-weight:700;text-transform:uppercase;font-size:0.68rem;}
        .status-active{background:var(--green-lt);color:var(--green);}
        .status-inactive{background:var(--surface2);color:var(--mist);}
        .device-actions{display:flex;gap:6px;padding:10px 16px;border-top:1px solid var(--border);background:var(--surface2);}
        .action-btn{display:inline-flex;align-items:center;gap:4px;padding:6px 12px;border-radius:6px;font-family:'Barlow Condensed',sans-serif;font-weight:700;text-transform:uppercase;font-size:0.72rem;text-decoration:none;border:none;cursor:pointer;transition:all 0.15s;}
        .action-edit{background:var(--surface);color:var(--text);border:1px solid var(--border);}
        .action-edit:hover{background:var(--amber-lt);color:var(--amber);}
        .action-map{background:var(--green-lt);color:var(--green);border:1px solid rgba(30,158,90,0.2);}
        .action-map:hover{background:#c5e8d4;}
        .action-del{background:var(--red-lt);color:var(--red);border:1px solid rgba(215,38,61,0.2);margin-left:auto;}
        .action-del:hover{background:#f8c4cb;}

        /* -- ALERTS -- */
        .alert-success{background:var(--green-lt);color:var(--green);border-radius:8px;padding:12px 16px;margin-bottom:18px;border:1px solid rgba(30,158,90,0.2);display:flex;align-items:center;gap:8px;}
        .alert-danger{background:var(--red-lt);color:var(--red);border-radius:8px;padding:12px 16px;margin-bottom:18px;display:flex;align-items:center;gap:8px;}

        /* -- EMPTY -- */
        .empty-state{text-align:center;padding:60px 20px;color:var(--mist);}
        .empty-state i{font-size:3rem;color:var(--amber);opacity:0.4;display:block;margin-bottom:14px;}

        /* -- MOBILE NAV -- */
        .bottom-nav{position:fixed;bottom:0;left:0;right:0;background:var(--surface);border-top:1px solid var(--border);display:none;justify-content:space-around;padding:8px 4px;z-index:200;}
        .bottom-nav a{display:flex;flex-direction:column;align-items:center;gap:3px;color:var(--mist);text-decoration:none;font-size:9px;font-family:'Barlow Condensed',sans-serif;font-weight:600;text-transform:uppercase;flex:1;padding:4px 0;}
        .bottom-nav a i{font-size:18px;}
        .bottom-nav a.active{color:var(--amber);}
        @media(max-width:768px){.topbar-nav{display:none;}.bottom-nav{display:flex;}.page-wrap{padding:14px 12px 70px;}.devices-grid{grid-template-columns:1fr;padding:10px;}}
    </style>
</head>
<body>

<!-- TOP BAR -->
<nav class="topbar">
    <a class="topbar-brand" href="index.php"><img src="uploads/rallyhublogo.png" alt="Rally Hub" class="rh-logo" style="height:32px;width:auto;vertical-align:middle;background:#fff;border-radius:6px;padding:2px 6px;"></a>
    <div class="topbar-nav">
        <a href="index.php">Dashboard</a>
        <a href="cars.php">Cars/Crews</a>
        <a href="devices.php" class="active">Devices</a>
        <a href="sections.php">Sections</a>
        <a href="events.php">Events</a>
        <a href="roadbook.php">Roadbook</a>
        <a href="results.php">Results</a>
        <a href="add_section.php" class="nav-cta"><i class="fas fa-plus"></i> Add Stage</a>
    </div>
</nav>

<div class="page-wrap">

    <!-- Header -->
    <div class="page-header">
        <div class="page-title"><i class="fas fa-satellite-dish"></i> GPS Devices</div>
        <a href="devices.php?new=1" class="btn-primary-hub"><i class="fas fa-plus"></i> Add Device</a>
    </div>

    <!-- Feedback -->
    <?php if ($msg === 'saved'): ?>
    <div class="alert-success"><i class="fas fa-check-circle"></i> Device saved successfully.</div>
    <?php endif; ?>
    <?php if ($msg === 'deleted'): ?>
    <div class="alert-success"><i class="fas fa-trash"></i> Device deleted.</div>
    <?php endif; ?>
    <?php if ($error): ?>
    <div class="alert-danger"><i class="fas fa-triangle-exclamation"></i> <?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <!-- Stat strip -->
    <div class="stat-strip">
        <div class="stat-chip">
            <div class="stat-chip-icon"><i class="fas fa-microchip"></i></div>
            <div><div class="stat-chip-val"><?= count($devices) ?></div><div class="stat-chip-lbl">Total Devices</div></div>
        </div>
        <div class="stat-chip">
            <div class="stat-chip-icon green"><i class="fas fa-signal"></i></div>
            <div><div class="stat-chip-val"><?= $onlineCount ?></div><div class="stat-chip-lbl">Online Now</div></div>
        </div>
        <div class="stat-chip">
            <div class="stat-chip-icon red"><i class="fas fa-circle-xmark"></i></div>
            <div><div class="stat-chip-val"><?= $offlineCount ?></div><div class="stat-chip-lbl">Offline</div></div>
        </div>
        <div class="stat-chip">
            <div class="stat-chip-icon"><i class="fas fa-location-dot"></i></div>
            <div><div class="stat-chip-val">5000</div><div class="stat-chip-lbl">TCP Port</div></div>
        </div>
    </div>

    <!-- Add / Edit Form -->
    <?php if ($editing || isset($_GET['new'])): ?>
    <div class="panel">
        <div class="panel-head">
            <div class="panel-title">
                <i class="fas fa-<?= $editing ? 'edit' : 'plus-circle' ?>"></i>
                <?= $editing ? 'Edit Device' : 'Register New Device' ?>
            </div>
        </div>
        <div class="form-wrap">
            <form method="POST">
                <input type="hidden" name="id" value="<?= $editing['id'] ?? 0 ?>">
                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="form-label-hub">IMEI Number *</label>
                        <input type="text" name="imei" class="form-control-hub imei-input"
                            value="<?= htmlspecialchars($editing['imei'] ?? '') ?>"
                            placeholder="e.g. 357073292133846" maxlength="20" required>
                        <div style="font-size:0.7rem;color:var(--mist);margin-top:4px;">Found on the FMB920 device label</div>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label-hub">Driver Name *</label>
                        <input type="text" name="driver_name" class="form-control-hub"
                            value="<?= htmlspecialchars($editing['driver_name'] ?? '') ?>"
                            placeholder="e.g. Walter Kibande" required>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label-hub">Vehicle Name</label>
                        <input type="text" name="vehicle_name" class="form-control-hub"
                            value="<?= htmlspecialchars($editing['vehicle_name'] ?? '') ?>"
                            placeholder="e.g. Subaru Impreza WRC">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label-hub">Car Number</label>
                        <input type="text" name="car_number" class="form-control-hub"
                            value="<?= htmlspecialchars($editing['car_number'] ?? '') ?>"
                            placeholder="e.g. 44">
                    </div>
                    <div class="col-md-5">
                        <label class="form-label-hub">Team Name</label>
                        <input type="text" name="team_name" class="form-control-hub"
                            value="<?= htmlspecialchars($editing['team_name'] ?? '') ?>"
                            placeholder="e.g. Rally Hub">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label-hub">Status</label>
                        <select name="status" class="form-select-hub">
                            <option value="active"   <?= ($editing['status']??'active')==='active'  ?'selected':'' ?>>Active</option>
                            <option value="inactive" <?= ($editing['status']??'')==='inactive'?'selected':'' ?>>Inactive</option>
                        </select>
                    </div>
                </div>
                <div class="d-flex gap-3 align-items-center mt-4">
                    <button type="submit" class="btn-save-hub"><i class="fas fa-save me-2"></i> Save Device</button>
                    <a href="devices.php" class="btn-cancel-hub"><i class="fas fa-times"></i> Cancel</a>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <!-- Devices grid -->
    <?php if (empty($devices)): ?>
    <div class="panel">
        <div class="empty-state">
            <i class="fas fa-satellite-dish"></i>
            <p style="font-size:1.05rem;font-weight:600;">No devices registered yet</p>
            <a href="devices.php?new=1" class="btn-primary-hub" style="margin-top:14px;"><i class="fas fa-plus"></i> Add First Device</a>
        </div>
    </div>
    <?php else: ?>
    <div class="panel">
        <div class="panel-head">
            <div class="panel-title"><i class="fas fa-list"></i> All Devices (<?= count($devices) ?>)</div>
            <div style="display:flex;align-items:center;gap:8px;font-size:0.75rem;color:var(--mist);">
                <span style="background:var(--green-lt);color:var(--green);padding:2px 8px;border-radius:10px;font-weight:600;"><?= $onlineCount ?> online</span>
                <span style="background:var(--surface2);color:var(--mist);padding:2px 8px;border-radius:10px;font-weight:600;"><?= $offlineCount ?> offline</span>
            </div>
        </div>
        <div class="devices-grid">
            <?php foreach ($devices as $d):
                $isOnline = $d['latitude'] && $d['mins_ago'] !== null && $d['mins_ago'] <= 5;
                $initial  = strtoupper(substr($d['driver_name'], 0, 1));
            ?>
            <div class="device-card">
                <!-- Card header -->
                <div class="device-card-header">
                    <div class="device-avatar <?= $isOnline ? '' : 'offline' ?>"><?= $initial ?></div>
                    <div>
                        <div class="device-driver"><?= htmlspecialchars($d['driver_name']) ?></div>
                        <div class="device-vehicle"><?= htmlspecialchars($d['vehicle_name'] ?: '—') ?></div>
                    </div>
                    <span class="online-badge <?= $isOnline ? 'online' : 'offline' ?>">
                        <span class="online-dot"></span>
                        <?= $isOnline ? 'Online' : 'Offline' ?>
                    </span>
                </div>

                <!-- Device details -->
                <div class="device-body">
                    <?php if ($d['car_number']): ?>
                    <div class="device-row">
                        <i class="fas fa-hashtag"></i>
                        <span class="device-row-label">Car #</span>
                        <span class="car-badge">#<?= htmlspecialchars($d['car_number']) ?></span>
                    </div>
                    <?php endif; ?>
                    <?php if ($d['team_name']): ?>
                    <div class="device-row">
                        <i class="fas fa-users"></i>
                        <span class="device-row-label">Team</span>
                        <span><?= htmlspecialchars($d['team_name']) ?></span>
                    </div>
                    <?php endif; ?>
                    <div class="device-row">
                        <i class="fas fa-microchip"></i>
                        <span class="device-row-label">IMEI</span>
                        <span class="device-row-val"><?= htmlspecialchars($d['imei']) ?></span>
                    </div>
                    <?php if ($d['latitude'] && $d['longitude']): ?>
                    <div class="device-row">
                        <i class="fas fa-location-dot"></i>
                        <span class="device-row-label">Position</span>
                        <span class="device-row-val"><?= number_format($d['latitude'],5) ?>, <?= number_format($d['longitude'],5) ?></span>
                    </div>
                    <div class="device-row">
                        <i class="fas fa-tachometer-alt"></i>
                        <span class="device-row-label">Speed</span>
                        <span class="device-row-val"><?= round($d['speed'] ?? 0) ?> km/h</span>
                    </div>
                    <?php endif; ?>
                    <div class="device-row">
                        <i class="fas fa-clock"></i>
                        <span class="device-row-label">Last seen</span>
                        <span style="font-size:0.8rem;color:<?= $isOnline?'var(--green)':'var(--mist)' ?>;"><?= fmtMins($d['mins_ago']) ?></span>
                    </div>
                    <?php if ($d['satellites']): ?>
                    <div class="device-row">
                        <i class="fas fa-satellite"></i>
                        <span class="device-row-label">Satellites</span>
                        <span class="device-row-val"><?= $d['satellites'] ?></span>
                    </div>
                    <?php endif; ?>
                    <div class="device-row">
                        <i class="fas fa-circle-dot"></i>
                        <span class="device-row-label">Status</span>
                        <span class="status-pill status-<?= $d['status'] ?>"><?= ucfirst($d['status']) ?></span>
                    </div>
                </div>

                <!-- Actions -->
                <div class="device-actions">
                    <a href="devices.php?edit=<?= $d['id'] ?>" class="action-btn action-edit"><i class="fas fa-edit"></i> Edit</a>
                    <?php if ($d['latitude'] && $d['longitude']): ?>
                    <a href="index.php" class="action-btn action-map"><i class="fas fa-map-marked-alt"></i> Track</a>
                    <?php endif; ?>
                    <a href="devices.php?delete=<?= $d['id'] ?>"
                        class="action-btn action-del"
                        onclick="return confirm('Remove <?= htmlspecialchars(addslashes($d['driver_name'])) ?>?')">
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
    <a href="devices.php" class="active"><i class="fas fa-satellite-dish"></i>Devices</a>
    <a href="sections.php"><i class="fas fa-route"></i>Stages</a>
    <a href="results.php"><i class="fas fa-trophy"></i>Results</a>
</nav>

<!-- Auto-refresh every 30s to keep online/offline status current -->
<script>setTimeout(() => location.reload(), 30000);</script>

</body>
</html>