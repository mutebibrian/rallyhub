<?php
session_start();
if (empty($_SESSION['logged_in'])) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/rh_db.php';
$db = rh_new_pdo(
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

// Shared with the FIA Race Control panel
require_once __DIR__ . '/race_control_schema.php';
rc_ensure_red_flags($db);

$role = $_SESSION['role'] ?? 'viewer';
$canEdit = in_array($role, ['admin', 'organiser', 'marshal', 'coc']);

$msg = '';

// Handle POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $canEdit) {
    $action = $_POST['action'] ?? '';

    if ($action === 'add') {
        $stmt = $db->prepare("INSERT INTO red_flags (car_number, stage_name, incident_time, location, description, severity, reported_by) VALUES (?,?,?,?,?,?,?)");
        $stmt->execute([
            trim($_POST['car_number']),
            trim($_POST['stage_name']),
            $_POST['incident_time'],
            trim($_POST['location'] ?? ''),
            trim($_POST['description'] ?? ''),
            $_POST['severity'],
            $_SESSION['username'] ?? 'Official'
        ]);
        // If logged from an alert, acknowledge it
        if (!empty($_POST['alert_id'])) {
            $db->prepare("UPDATE alerts SET is_acknowledged=1, acknowledged_by=?, acknowledged_at=NOW() WHERE id=?")
               ->execute([$_SESSION['username'] ?? 'Official', $_POST['alert_id']]);
        }
        $msg = 'success:Red flag incident logged.';
    } elseif ($action === 'ack_only' && isset($_POST['alert_id'])) {
        $db->prepare("UPDATE alerts SET is_acknowledged=1, acknowledged_by=?, acknowledged_at=NOW() WHERE id=?")
           ->execute([$_SESSION['username'] ?? 'Official', $_POST['alert_id']]);
        $msg = 'success:Alert dismissed.';
    } elseif ($action === 'clear' && isset($_POST['id'])) {
        $stmt = $db->prepare("UPDATE red_flags SET status='cleared', cleared_at=NOW() WHERE id=?");
        $stmt->execute([$_POST['id']]);
        $msg = 'success:Incident marked as cleared.';
    } elseif ($action === 'delete' && in_array($role, ['admin', 'coc']) && isset($_POST['id'])) {
        $stmt = $db->prepare("DELETE FROM red_flags WHERE id=?");
        $stmt->execute([$_POST['id']]);
        $msg = 'success:Incident deleted.';
    }
}

// Fetch unacknowledged SOS/crash/panic alerts from devices
$sosAlerts = $db->query("
    SELECT a.*, d.car_number, d.driver_name, d.co_driver, d.vehicle_name
    FROM alerts a
    LEFT JOIN devices d ON a.device_id = d.id
    WHERE a.alert_type IN ('sos','panic','crash','impact')
    AND a.is_acknowledged = 0
    ORDER BY a.created_at DESC
")->fetchAll(PDO::FETCH_ASSOC);

// Fetch all incidents
$incidents = $db->query("SELECT * FROM red_flags ORDER BY status ASC, incident_time DESC")->fetchAll(PDO::FETCH_ASSOC);
$activeCount = count(array_filter($incidents, fn($i) => $i['status'] === 'active'));

// Fetch stages and cars for dropdowns
$stages = $db->query("SELECT DISTINCT section_name FROM rally_sections ORDER BY section_name")->fetchAll(PDO::FETCH_COLUMN);
$cars   = $db->query("SELECT car_number, driver_name FROM cars ORDER BY CAST(car_number AS UNSIGNED)")->fetchAll(PDO::FETCH_ASSOC);

[$msgType, $msgText] = $msg ? explode(':', $msg, 2) : ['', ''];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Red Flags – Rally Hub</title><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@400;600;700;800&family=JetBrains+Mono:wght@400;600&display=swap" rel="stylesheet">
<style>
:root {
    --bg: #F0EDE6;
    --surface: #ffffff;
    --surface2: #F7F4EF;
    --border: rgba(0,0,0,.10);
    --gold: #D9831E;
    --amber: #b86000;
    --red: #c62828;
    --red-dim: #fdecea;
    --yellow: #f9a825;
    --yellow-dim: #fffde7;
    --blue: #1565c0;
    --green: #2e7d32;
    --fg: #1a1a1a;
    --fg2: #666;
    --radius: 8px;
}
* { box-sizing: border-box; margin: 0; padding: 0; }
body { background: var(--bg); color: var(--fg); font-family: 'Barlow Condensed', sans-serif; min-height: 100vh; }

/* NAV */
.nav { display: flex; align-items: center; gap: 0; background: #fff; border-bottom: 1px solid var(--border); box-shadow: 0 1px 8px rgba(0,0,0,.05); padding: 0 16px; height: 52px; overflow-x: auto; box-shadow: 0 1px 4px rgba(0,0,0,.08); }
.nav-brand { font-size: 1.3rem; font-weight: 800; color: var(--gold); letter-spacing: 1px; white-space: nowrap; margin-right: 20px; }
.nav a { color: var(--fg2); text-decoration: none; font-size: 0.9rem; font-weight: 600; padding: 6px 12px; border-radius: 4px; white-space: nowrap; transition: color .2s; }
.nav a:hover, .nav a.active { color: var(--fg); background: #FEF3E2; color: var(--gold); }
.nav a.red-link { color: var(--red); }

/* PAGE */
.page { max-width: 1100px; margin: 0 auto; padding: 24px 16px 80px; }
.page-header { display: flex; align-items: center; gap: 12px; margin-bottom: 24px; }
.page-header h1 { font-size: 2rem; font-weight: 800; letter-spacing: 1px; }
.badge-count { background: var(--red); color: #fff; font-size: 0.8rem; font-weight: 700; padding: 2px 8px; border-radius: 999px; }

/* ALERT */
.alert { padding: 10px 16px; border-radius: var(--radius); margin-bottom: 20px; font-weight: 600; }
.alert.success { background: rgba(67,160,71,.2); border: 1px solid var(--green); color: #81c784; }
.alert.error   { background: rgba(229,57,53,.2); border: 1px solid var(--red); color: #ef9a9a; }

/* ACTIVE FLAGS */
.active-banner { background: var(--red-dim); border: 2px solid var(--red); border-radius: var(--radius); padding: 16px 20px; margin-bottom: 24px; display: flex; align-items: center; gap: 12px; }
.active-banner .pulse { width: 14px; height: 14px; border-radius: 50%; background: var(--red); animation: pulse 1s infinite; }
@keyframes pulse { 0%,100%{opacity:1;transform:scale(1)} 50%{opacity:.5;transform:scale(1.3)} }
.active-banner strong { color: var(--red); font-size: 1.1rem; }

/* GRID */
.grid { display: grid; grid-template-columns: 1fr 1fr; gap: 24px; margin-bottom: 32px; }
@media(max-width:700px){ .grid { grid-template-columns: 1fr; } }

/* CARD */
.card { background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius); padding: 20px; }
.card h2 { font-size: 1.1rem; font-weight: 700; color: var(--gold); margin-bottom: 16px; display: flex; align-items: center; gap: 8px; }

/* FORM */
.form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
@media(max-width:500px){ .form-row { grid-template-columns: 1fr; } }
.form-group { display: flex; flex-direction: column; gap: 4px; margin-bottom: 12px; }
.form-group label { font-size: 0.8rem; color: var(--fg2); font-weight: 600; text-transform: uppercase; letter-spacing: .5px; }
.form-group input, .form-group select, .form-group textarea {
    background: var(--surface2); border: 1px solid var(--border); border-radius: 4px;
    color: var(--fg); padding: 8px 10px; font-family: inherit; font-size: 1rem; width: 100%;
}
.form-group input:focus, .form-group select:focus, .form-group textarea:focus {
    outline: none; border-color: var(--gold);
}
.form-group textarea { resize: vertical; min-height: 70px; }
.severity-row { display: grid; grid-template-columns: repeat(3,1fr); gap: 8px; }
.sev-btn { background: var(--surface2); border: 2px solid var(--border); border-radius: 6px; padding: 8px; text-align: center; cursor: pointer; font-family: inherit; font-size: 0.85rem; font-weight: 700; color: var(--fg2); transition: all .2s; }
.sev-btn:hover { border-color: var(--fg2); color: var(--fg); }
input[name=severity]:checked + .sev-btn { color: #fff; }
input[name=severity][value=red]:checked + .sev-btn { background: var(--red); border-color: var(--red); }
input[name=severity][value=yellow]:checked + .sev-btn { background: #9a7700; border-color: var(--yellow); color: var(--yellow); }
input[name=severity][value=safety_car]:checked + .sev-btn { background: #0d4a8a; border-color: var(--blue); color: #90caf9; }
.radio-wrap { display: contents; }

.btn { display: inline-flex; align-items: center; gap: 6px; padding: 10px 18px; border: none; border-radius: 6px; font-family: inherit; font-size: 1rem; font-weight: 700; cursor: pointer; transition: opacity .2s; }
.btn:hover { opacity: .85; }
.btn-red { background: var(--red); color: #fff; }
.btn-green { background: var(--green); color: #fff; }
.btn-ghost { background: var(--surface2); color: var(--fg); border: 1px solid var(--border); }
.btn-sm { padding: 5px 12px; font-size: 0.85rem; }

/* TABLE */
.table-wrap { overflow-x: auto; }
table { width: 100%; border-collapse: collapse; font-size: 0.95rem; }
th { background: var(--surface2); color: var(--fg2); font-size: 0.75rem; text-transform: uppercase; letter-spacing: .5px; padding: 8px 12px; text-align: left; border-bottom: 1px solid var(--border); }
td { padding: 10px 12px; border-bottom: 1px solid var(--border); vertical-align: top; }
tr:last-child td { border-bottom: none; }
tr.active-row { background: rgba(229,57,53,.06); }
tr.cleared-row { opacity: .55; }

.sev-tag { display: inline-flex; align-items: center; gap: 4px; font-size: 0.75rem; font-weight: 700; padding: 2px 8px; border-radius: 999px; text-transform: uppercase; letter-spacing: .5px; }
.sev-red { background: rgba(229,57,53,.2); color: #ef9a9a; border: 1px solid var(--red); }
.sev-yellow { background: rgba(253,216,53,.15); color: var(--yellow); border: 1px solid #9a7700; }
.sev-safety { background: rgba(30,136,229,.2); color: #90caf9; border: 1px solid var(--blue); }
.status-active { color: var(--red); font-weight: 700; }
.status-cleared { color: var(--green); font-weight: 700; }
.car-num { font-family: 'JetBrains Mono', monospace; font-weight: 600; color: var(--gold); }
.actions { display: flex; gap: 6px; flex-wrap: wrap; }

/* MOBILE BOTTOM NAV */
.mobile-nav { display: none; position: fixed; bottom: 0; left: 0; right: 0; background: #111; border-top: 2px solid var(--gold); padding: 6px 0; z-index: 100; }
.mobile-nav { background: #fff; border-top: 2px solid var(--gold); }
.mobile-nav a { display: flex; flex-direction: column; align-items: center; gap: 2px; color: var(--fg2); text-decoration: none; font-size: 0.6rem; font-weight: 600; flex: 1; padding: 4px 0; }
.mobile-nav a i { font-size: 1.1rem; }
.mobile-nav a.active, .mobile-nav a:hover { color: var(--gold); }
@media(max-width:700px){ .mobile-nav { display: flex; } }
</style>
</head>
<body>

<nav class="nav">
    <div class="nav-brand"><img src="uploads/rallyhublogo.png" alt="Rally Hub" class="rh-logo" style="height:32px;width:auto;vertical-align:middle;background:#fff;border-radius:6px;padding:2px 6px;"></div>
    <a href="index.php">Dashboard</a>
    <a href="sections.php">Stages</a>
    <a href="results_entry.php">Results</a>
    <a href="compensation.php" style="color:var(--amber)"><i class="fas fa-clock-rotate-left"></i> Comp</a>
    <a href="red_flag.php" class="active red-link"><i class="fas fa-flag"></i> Red Flags</a>
    <a href="time_controls.php">TC</a>
    <a href="login.php?logout=1" style="margin-left:auto"><i class="fas fa-sign-out-alt"></i></a>
</nav>

<div class="page">
    <div class="page-header">
        <i class="fas fa-flag" style="color:var(--red);font-size:1.8rem"></i>
        <h1>Red Flag Incidents</h1>
        <?php if ($activeCount > 0): ?>
        <span class="badge-count"><?= $activeCount ?> ACTIVE</span>
        <?php endif; ?>
    </div>

    <?php if ($msgText): ?>
    <div class="alert <?= $msgType ?>"><?= htmlspecialchars($msgText) ?></div>
    <?php endif; ?>

    <?php if ($activeCount > 0): ?>
    <div class="active-banner">
        <div class="pulse"></div>
        <strong>⚠ <?= $activeCount ?> ACTIVE RED FLAG<?= $activeCount > 1 ? 'S' : '' ?> IN PROGRESS</strong>
        <span style="color:var(--fg2);font-size:.9rem">— Stage control must be notified</span>
    </div>
    <?php endif; ?>

    <?php if (!empty($sosAlerts)): ?>
    <div style="margin-bottom:24px">
        <h2 style="color:var(--red);font-size:1.1rem;font-weight:700;margin-bottom:12px;display:flex;align-items:center;gap:8px">
            <i class="fas fa-satellite-dish"></i> LIVE SOS / CRASH ALERTS
            <span class="badge-count"><?= count($sosAlerts) ?></span>
        </h2>
        <?php foreach ($sosAlerts as $sos): ?>
        <div style="background:var(--red-dim);border:2px solid var(--red);border-radius:var(--radius);padding:14px 18px;margin-bottom:10px;display:flex;align-items:center;gap:16px;flex-wrap:wrap">
            <div style="flex:1;min-width:200px">
                <div style="display:flex;align-items:center;gap:10px;margin-bottom:4px">
                    <span style="background:var(--red);color:#fff;font-size:.75rem;font-weight:800;padding:2px 8px;border-radius:4px;text-transform:uppercase"><?= strtoupper($sos['alert_type']) ?></span>
                    <span class="car-num">#<?= htmlspecialchars($sos['car_number'] ?? '?') ?></span>
                    <span style="color:var(--fg)"><?= htmlspecialchars($sos['driver_name'] ?? 'Unknown') ?></span>
                </div>
                <div style="font-size:.85rem;color:var(--fg2)">
                    <?php if ($sos['latitude']): ?>
                    📍 <?= $sos['latitude'] ?>, <?= $sos['longitude'] ?>
                    <?php if ($sos['speed'] !== null): ?> · <?= $sos['speed'] ?> km/h<?php endif; ?>
                    <?php endif; ?>
                    · <?= date('H:i:s', strtotime($sos['created_at'])) ?>
                </div>
            </div>
            <?php if ($canEdit): ?>
            <form method="POST">
                <input type="hidden" name="action" value="add">
                <input type="hidden" name="alert_id" value="<?= $sos['id'] ?>">
                <input type="hidden" name="car_number" value="<?= htmlspecialchars($sos['car_number'] ?? '') ?>">
                <input type="hidden" name="stage_name" value="Active Stage">
                <input type="hidden" name="incident_time" value="<?= date('Y-m-d\TH:i', strtotime($sos['created_at'])) ?>">
                <input type="hidden" name="location" value="<?= $sos['latitude'] ? $sos['latitude'].','.$sos['longitude'] : '' ?>">
                <input type="hidden" name="description" value="<?= htmlspecialchars(strtoupper($sos['alert_type']).' alert from device') ?>">
                <input type="hidden" name="severity" value="red">
                <button type="submit" class="btn btn-red btn-sm">
                    <i class="fas fa-flag"></i> Log as Red Flag
                </button>
            </form>
            <?php endif; ?>
            <?php if ($canEdit): ?>
            <form method="POST">
                <input type="hidden" name="action" value="ack_only">
                <input type="hidden" name="alert_id" value="<?= $sos['id'] ?>">
                <button type="submit" class="btn btn-ghost btn-sm">Dismiss</button>
            </form>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <div class="grid">
        <?php if ($canEdit): ?>
        <!-- LOG INCIDENT FORM -->
        <div class="card">
            <h2><i class="fas fa-plus-circle"></i> Log New Incident</h2>
            <form method="POST">
                <input type="hidden" name="action" value="add">

                <div class="form-row">
                    <div class="form-group">
                        <label>Car Number *</label>
                        <select name="car_number" required>
                            <option value="">— Select Car —</option>
                            <?php foreach ($cars as $c): ?>
                            <option value="<?= htmlspecialchars($c['car_number']) ?>">
                                #<?= htmlspecialchars($c['car_number']) ?> – <?= htmlspecialchars($c['driver_name']) ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Stage *</label>
                        <select name="stage_name" required>
                            <option value="">— Select Stage —</option>
                            <?php foreach ($stages as $s): ?>
                            <option value="<?= htmlspecialchars($s) ?>"><?= htmlspecialchars($s) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label>Incident Time *</label>
                        <input type="datetime-local" name="incident_time" value="<?= date('Y-m-d\TH:i') ?>" required>
                    </div>
                    <div class="form-group">
                        <label>Location / KM</label>
                        <input type="text" name="location" placeholder="e.g. KM 14.2 near river">
                    </div>
                </div>

                <div class="form-group">
                    <label>Severity *</label>
                    <div class="severity-row">
                        <label class="radio-wrap">
                            <input type="radio" name="severity" value="red" checked style="display:none">
                            <div class="sev-btn">🚩 Red Flag</div>
                        </label>
                        <label class="radio-wrap">
                            <input type="radio" name="severity" value="yellow" style="display:none">
                            <div class="sev-btn">🟡 Yellow</div>
                        </label>
                        <label class="radio-wrap">
                            <input type="radio" name="severity" value="safety_car" style="display:none">
                            <div class="sev-btn">🚗 Safety Car</div>
                        </label>
                    </div>
                </div>

                <div class="form-group">
                    <label>Description</label>
                    <textarea name="description" placeholder="What happened? Vehicle off road, accident, obstruction..."></textarea>
                </div>

                <button type="submit" class="btn btn-red" style="width:100%">
                    <i class="fas fa-flag"></i> Log Incident
                </button>
            </form>
        </div>
        <?php endif; ?>

        <!-- STATS CARD -->
        <div class="card">
            <h2><i class="fas fa-chart-bar"></i> Today's Summary</h2>
            <?php
            $total   = count($incidents);
            $cleared = count(array_filter($incidents, fn($i) => $i['status'] === 'cleared'));
            $reds    = count(array_filter($incidents, fn($i) => $i['severity'] === 'red'));
            $yellows = count(array_filter($incidents, fn($i) => $i['severity'] === 'yellow'));
            $safety  = count(array_filter($incidents, fn($i) => $i['severity'] === 'safety_car'));
            ?>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:16px">
                <div style="background:var(--red-dim);border:1px solid var(--red);border-radius:6px;padding:14px;text-align:center">
                    <div style="font-size:2rem;font-weight:800;color:var(--red)"><?= $activeCount ?></div>
                    <div style="font-size:.8rem;color:var(--fg2);text-transform:uppercase">Active</div>
                </div>
                <div style="background:rgba(67,160,71,.1);border:1px solid var(--green);border-radius:6px;padding:14px;text-align:center">
                    <div style="font-size:2rem;font-weight:800;color:var(--green)"><?= $cleared ?></div>
                    <div style="font-size:.8rem;color:var(--fg2);text-transform:uppercase">Cleared</div>
                </div>
            </div>
            <div style="display:flex;flex-direction:column;gap:8px">
                <div style="display:flex;justify-content:space-between;padding:6px 0;border-bottom:1px solid var(--border)">
                    <span style="color:var(--fg2)">🚩 Red Flag</span><strong style="color:var(--red)"><?= $reds ?></strong>
                </div>
                <div style="display:flex;justify-content:space-between;padding:6px 0;border-bottom:1px solid var(--border)">
                    <span style="color:var(--fg2)">🟡 Yellow Flag</span><strong style="color:var(--yellow)"><?= $yellows ?></strong>
                </div>
                <div style="display:flex;justify-content:space-between;padding:6px 0">
                    <span style="color:var(--fg2)">🚗 Safety Car</span><strong style="color:#90caf9"><?= $safety ?></strong>
                </div>
            </div>
            <?php if ($total === 0): ?>
            <div style="text-align:center;color:var(--fg2);margin-top:20px;font-size:.9rem">
                <i class="fas fa-check-circle" style="color:var(--green);font-size:1.5rem;display:block;margin-bottom:8px"></i>
                No incidents logged yet
            </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- INCIDENTS TABLE -->
    <div class="card">
        <h2><i class="fas fa-list"></i> All Incidents</h2>
        <?php if (empty($incidents)): ?>
        <p style="color:var(--fg2);text-align:center;padding:32px 0">No incidents recorded for this event.</p>
        <?php else: ?>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Car</th>
                        <th>Stage</th>
                        <th>Time</th>
                        <th>Location</th>
                        <th>Severity</th>
                        <th>Description</th>
                        <th>Status</th>
                        <th>By</th>
                        <?php if ($canEdit): ?><th>Actions</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($incidents as $inc): ?>
                <tr class="<?= $inc['status'] === 'active' ? 'active-row' : 'cleared-row' ?>">
                    <td style="color:var(--fg2);font-size:.85rem"><?= $inc['id'] ?></td>
                    <td><span class="car-num"><?= $inc['car_number'] === 'ALL' ? 'All cars' : '#' . htmlspecialchars($inc['car_number']) ?></span></td>
                    <td><?= htmlspecialchars($inc['stage_name']) ?></td>
                    <td style="font-family:'JetBrains Mono',monospace;font-size:.85rem;white-space:nowrap">
                        <?= date('H:i', strtotime($inc['incident_time'])) ?>
                    </td>
                    <td style="font-size:.85rem;color:var(--fg2)"><?= htmlspecialchars($inc['location'] ?? '—') ?></td>
                    <td>
                        <?php if ($inc['severity'] === 'red'): ?>
                            <span class="sev-tag sev-red">🚩 Red</span>
                        <?php elseif ($inc['severity'] === 'yellow'): ?>
                            <span class="sev-tag sev-yellow">🟡 Yellow</span>
                        <?php else: ?>
                            <span class="sev-tag sev-safety">🚗 Safety Car</span>
                        <?php endif; ?>
                    </td>
                    <td style="font-size:.85rem;max-width:200px"><?= htmlspecialchars($inc['description'] ?? '') ?></td>
                    <td>
                        <?php if ($inc['status'] === 'active'): ?>
                            <span class="status-active">● ACTIVE</span>
                        <?php else: ?>
                            <span class="status-cleared">✓ Cleared</span>
                            <?php if ($inc['cleared_at']): ?>
                            <div style="font-size:.75rem;color:var(--fg2)"><?= date('H:i', strtotime($inc['cleared_at'])) ?></div>
                            <?php endif; ?>
                        <?php endif; ?>
                    </td>
                    <td style="font-size:.8rem;color:var(--fg2)"><?= htmlspecialchars($inc['reported_by'] ?? '') ?></td>
                    <?php if ($canEdit): ?>
                    <td>
                        <div class="actions">
                            <?php if ($inc['status'] === 'active'): ?>
                            <form method="POST" style="display:inline">
                                <input type="hidden" name="action" value="clear">
                                <input type="hidden" name="id" value="<?= $inc['id'] ?>">
                                <button type="submit" class="btn btn-green btn-sm">✓ Clear</button>
                            </form>
                            <?php endif; ?>
                            <?php if (in_array($role, ['admin', 'coc'])): ?>
                            <form method="POST" style="display:inline" onsubmit="return confirm('Delete this incident?')">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?= $inc['id'] ?>">
                                <button type="submit" class="btn btn-ghost btn-sm">🗑</button>
                            </form>
                            <?php endif; ?>
                        </div>
                    </td>
                    <?php endif; ?>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
</div>

<nav class="mobile-nav">
    <a href="index.php"><i class="fas fa-home"></i>Home</a>
    <a href="sections.php"><i class="fas fa-road"></i>Stages</a>
    <a href="results_entry.php"><i class="fas fa-stopwatch"></i>Results</a>
    <a href="compensation.php"><i class="fas fa-clock-rotate-left"></i>Comp</a>
    <a href="red_flag.php" class="active"><i class="fas fa-flag" style="color:var(--red)"></i>Red Flags</a>
</nav>

<script>
// Severity radio button visual toggle
document.querySelectorAll('input[name=severity]').forEach(r => {
    r.addEventListener('change', () => {
        document.querySelectorAll('input[name=severity]').forEach(x => {
            x.nextElementSibling.style.fontWeight = x.checked ? '800' : '';
        });
    });
});
</script>
</body>
</html>
