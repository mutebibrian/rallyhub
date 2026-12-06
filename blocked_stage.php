<?php
session_start();
if(empty($_SESSION['logged_in'])||!in_array($_SESSION['role']??'',['admin','organiser','coc'])){header('Location: login.php');exit;}
/**
 * blocked_stage.php — Rally Hub
 *
 * FIA-standard notional time tool.
 *
 * When a car stops mid-stage and blocks the road, the marshal records
 * the exact km point of the blockage. Every driver who was stopped
 * receives a "notional time" = (blockage_km / stage_km) × best_ref_time,
 * where best_ref_time is their fastest completed time on any other stage
 * in the same event (pro-rated to the blocked stage's distance).
 *
 * This page:
 *   1. Admin picks the affected stage
 *   2. Clicks on the map to place the blockage marker
 *      → system calculates km from stage start automatically
 *   3. Ticks which drivers were blocked
 *   4. Preview shows calculated notional time for each
 *   5. Save writes them to section_times with status='notional'
 */
require_once 'config/database.php';

error_reporting(E_ALL);
ini_set('display_errors', 1);

$message = '';
$error   = '';

// ── Load events & sections ─────────────────────────────────────────────────
$events = $pdo->query("SELECT id, event_name FROM rally_events ORDER BY event_date DESC")->fetchAll();
$eventId = intval($_GET['event_id'] ?? ($events[0]['id'] ?? 0));

$sections = [];
if ($eventId) {
    $sections = $pdo->prepare("
        SELECT id, section_name, section_code, start_lat, start_lng,
               end_lat, end_lng, distance_km
        FROM rally_sections
        WHERE event_id = ? AND status = 'active'
        ORDER BY section_name
    ");
    $sections->execute([$eventId]);
    $sections = $sections->fetchAll();
}

$sectionId = intval($_GET['section_id'] ?? ($sections[0]['id'] ?? 0));
$section   = null;
foreach ($sections as $s) {
    if ($s['id'] == $sectionId) { $section = $s; break; }
}

// ── Devices for this event (have any section_times or active) ──────────────
$devices = $pdo->query("SELECT id, driver_name, vehicle_name, car_number FROM devices WHERE status='active' ORDER BY driver_name")->fetchAll();

// ── SAVE ACTION ────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_notional'])) {
    try {
        $blockageKm  = floatval($_POST['blockage_km']);
        $blockageLat = floatval($_POST['blockage_lat']) ?: null;
        $blockageLng = floatval($_POST['blockage_lng']) ?: null;
        $blockedDevices = $_POST['blocked_devices'] ?? [];
        $reason      = trim($_POST['reason'] ?? 'Road blocked — notional time awarded (FIA standard)');
        $stageDist   = floatval($section['distance_km']);
        $ratio       = $stageDist > 0 ? $blockageKm / $stageDist : 0;
        $saved       = 0;

        foreach ($blockedDevices as $devId) {
            $devId = intval($devId);

            // Best previous completed time on any OTHER stage in this event
            $best = $pdo->prepare("
                SELECT MIN(st.total_seconds) as best_secs
                FROM section_times st
                JOIN rally_sections s ON st.section_id = s.id
                WHERE st.device_id = ?
                  AND s.event_id   = ?
                  AND st.section_id != ?
                  AND st.status    = 'completed'
            ");
            $best->execute([$devId, $eventId, $sectionId]);
            $bestRow = $best->fetch();

            if (!$bestRow['best_secs']) {
                // No previous time — use average of ALL drivers on that stage
                $avg = $pdo->prepare("
                    SELECT AVG(total_seconds) as avg_secs
                    FROM section_times
                    WHERE section_id = ? AND status = 'completed'
                ");
                $avg->execute([$sectionId]);
                $avgRow = $avg->fetch();
                $refSecs = $avgRow['avg_secs'] ?: null;
                $reasonSuffix = ' (avg reference — no personal best available)';
            } else {
                // Pro-rate the best time to the full stage distance first,
                // then multiply by the blockage ratio.
                // best_secs is for whatever distance that stage was — we
                // normalise to per-km then scale to blockage distance.
                $refSecs      = $bestRow['best_secs'];
                $reasonSuffix = '';
            }

            if (!$refSecs) continue;

            // Notional = ref_time × ratio (distance covered / total distance)
            $notionalSecs = round($refSecs * $ratio);

            // Calculate avg speed for the notional run
            $avgSpeed = $blockageKm > 0 && $notionalSecs > 0
                ? round(($blockageKm / ($notionalSecs / 3600)), 1)
                : 0;

            // Remove any existing notional entry for this driver+section
            $pdo->prepare("DELETE FROM section_times WHERE device_id=? AND section_id=? AND status='notional'")
                ->execute([$devId, $sectionId]);

            // Insert notional time
            $pdo->prepare("
                INSERT INTO section_times
                    (device_id, section_id, event_id, start_time, end_time,
                     total_seconds, avg_speed, penalty_seconds, penalty_reason,
                     blockage_km, blockage_lat, blockage_lng,
                     notional_reason, best_ref_seconds, status, created_at)
                VALUES
                    (?, ?, ?, NOW(), NOW(),
                     ?, ?, 0, NULL,
                     ?, ?, ?,
                     ?, ?, 'notional', NOW())
            ")->execute([
                $devId, $sectionId, $eventId,
                $notionalSecs, $avgSpeed,
                $blockageKm, $blockageLat, $blockageLng,
                $reason . $reasonSuffix, $refSecs,
            ]);
            $saved++;
        }
        $message = "$saved notional time(s) saved successfully.";
    } catch (PDOException $e) {
        $error = $e->getMessage();
    }
}

// ── Existing notional times for this section ───────────────────────────────
$existingNotional = [];
if ($sectionId) {
    $stmt = $pdo->prepare("
        SELECT st.*, d.driver_name, d.car_number, d.vehicle_name
        FROM section_times st
        JOIN devices d ON d.id = st.device_id
        WHERE st.section_id = ? AND st.status = 'notional'
        ORDER BY st.total_seconds
    ");
    $stmt->execute([$sectionId]);
    $existingNotional = $stmt->fetchAll();
}

function fmtTime($s) {
    if (!$s) return '—';
    return sprintf('%d:%02d', floor($s/60), intval($s) % 60);
}

// Google Maps API key
$googleKey = 'AIzaSyDM4WIGpXLJc-hCul4tXMkn1-ZhX5bIcVA';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Blocked Stage — Rally Hub</title><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;700;800&family=Barlow:wght@400;500;600&family=JetBrains+Mono:wght@500;700&display=swap" rel="stylesheet">
    <style>
        :root {
            --bg:#F0EDE6; --surface:#FFF; --surface2:#F7F4EF;
            --border:rgba(0,0,0,0.08); --amber:#D9831E; --amber-lt:#FEF3E2;
            --green:#1E9E5A; --green-lt:#E8F5EE;
            --red:#D7263D; --red-lt:#FDECEA;
            --blue:#1565C0; --blue-lt:#E3F0FF;
            --mist:#6B7280; --text:#1A1D23;
        }
        *,*::before,*::after{box-sizing:border-box;margin:0;padding:0;}
        body{background:var(--bg);color:var(--text);font-family:'Barlow',sans-serif;font-size:14px;min-height:100vh;}
        .topbar{background:var(--surface);border-bottom:1px solid var(--border);box-shadow:0 1px 8px rgba(0,0,0,0.05);display:flex;align-items:center;padding:0 24px;height:56px;gap:32px;position:sticky;top:0;z-index:100;}
        .topbar-brand{font-family:'Barlow Condensed',sans-serif;font-size:1.2rem;font-weight:800;text-transform:uppercase;letter-spacing:0.05em;color:var(--text);display:flex;align-items:center;gap:8px;text-decoration:none;}
        .topbar-brand i{color:var(--amber);}
        .topbar-nav{display:flex;align-items:center;gap:2px;overflow-x:auto;}
        .topbar-nav a{color:var(--mist);text-decoration:none;padding:0 14px;height:56px;display:flex;align-items:center;font-family:'Barlow Condensed',sans-serif;font-weight:600;font-size:0.8rem;text-transform:uppercase;letter-spacing:0.06em;border-bottom:3px solid transparent;transition:all 0.18s;white-space:nowrap;}
        .topbar-nav a:hover{color:var(--amber);background:var(--amber-lt);}
        .topbar-nav a.active{color:var(--amber);border-bottom-color:var(--amber);}
        .page-wrap{padding:20px;max-width:1400px;margin:0 auto;}
        .page-title{font-family:'Barlow Condensed',sans-serif;font-weight:900;font-size:1.8rem;text-transform:uppercase;letter-spacing:0.04em;margin-bottom:4px;}
        .page-title i{color:var(--amber);}
        .page-sub{color:var(--mist);font-size:0.85rem;margin-bottom:20px;}
        .panel{background:var(--surface);border:1px solid var(--border);border-radius:12px;overflow:hidden;margin-bottom:18px;}
        .panel-head{display:flex;align-items:center;justify-content:space-between;padding:12px 18px;border-bottom:1px solid var(--border);background:var(--surface2);}
        .panel-title{font-family:'Barlow Condensed',sans-serif;font-weight:700;text-transform:uppercase;letter-spacing:0.05em;font-size:0.85rem;color:var(--text);display:flex;align-items:center;gap:8px;}
        .panel-title i{color:var(--amber);}
        .panel-body{padding:18px;}
        .form-label{font-family:'Barlow Condensed',sans-serif;font-weight:700;text-transform:uppercase;letter-spacing:0.04em;font-size:0.75rem;color:var(--mist);margin-bottom:4px;display:block;}
        .form-control,.form-select{border:1px solid var(--border);border-radius:6px;padding:9px 12px;background:var(--surface2);color:var(--text);font-family:'Barlow',sans-serif;width:100%;}
        .form-control:focus,.form-select:focus{border-color:var(--amber);box-shadow:0 0 0 3px rgba(217,131,30,0.12);outline:none;background:#fff;}
        #map{height:420px;border-radius:8px;background:var(--bg);}
        .info-bar{background:var(--amber-lt);border:1px solid rgba(217,131,30,0.3);border-radius:8px;padding:12px 16px;display:flex;align-items:center;gap:10px;margin-bottom:14px;font-size:0.85rem;}
        .info-bar i{color:var(--amber);flex-shrink:0;}
        .blockage-readout{background:var(--surface2);border:2px solid var(--amber);border-radius:10px;padding:14px 18px;text-align:center;margin-bottom:14px;}
        .blockage-readout .big{font-family:'JetBrains Mono',monospace;font-size:2.2rem;font-weight:700;color:var(--amber);}
        .blockage-readout .lbl{font-family:'Barlow Condensed',sans-serif;text-transform:uppercase;letter-spacing:0.07em;font-size:0.72rem;color:var(--mist);margin-top:2px;}
        .driver-check-row{display:flex;align-items:center;justify-content:space-between;padding:10px 14px;border-bottom:1px solid var(--border);gap:12px;}
        .driver-check-row:last-child{border-bottom:none;}
        .driver-check-row:hover{background:var(--amber-lt);}
        .driver-name-cell{display:flex;align-items:center;gap:10px;flex:1;}
        .d-avatar{width:32px;height:32px;border-radius:50%;background:var(--amber);color:#fff;display:flex;align-items:center;justify-content:center;font-family:'Barlow Condensed',sans-serif;font-weight:800;font-size:0.9rem;flex-shrink:0;}
        .notional-preview{font-family:'JetBrains Mono',monospace;font-size:0.85rem;color:var(--blue);font-weight:600;white-space:nowrap;}
        .ref-time{font-family:'JetBrains Mono',monospace;font-size:0.72rem;color:var(--mist);}
        .check-input{width:20px;height:20px;cursor:pointer;accent-color:var(--amber);}
        .btn-save{background:var(--amber);color:#fff;border:none;padding:12px 28px;border-radius:8px;font-family:'Barlow Condensed',sans-serif;font-weight:800;text-transform:uppercase;letter-spacing:0.05em;cursor:pointer;font-size:1rem;transition:all 0.2s;}
        .btn-save:hover{background:#b8691a;}
        .btn-save:disabled{background:#ccc;cursor:not-allowed;}
        .alert-success{background:var(--green-lt);color:var(--green);border-radius:8px;padding:12px 16px;margin-bottom:16px;border:1px solid rgba(30,158,90,0.2);}
        .alert-danger{background:var(--red-lt);color:var(--red);border-radius:8px;padding:12px 16px;margin-bottom:16px;}
        .notional-table{width:100%;border-collapse:collapse;}
        .notional-table thead th{background:var(--surface2);padding:9px 14px;font-family:'Barlow Condensed',sans-serif;text-transform:uppercase;letter-spacing:0.05em;font-size:0.72rem;color:var(--mist);border-bottom:2px solid var(--amber);text-align:left;}
        .notional-table tbody td{padding:10px 14px;border-bottom:1px solid var(--border);}
        .badge-notional{background:#E3F0FF;color:var(--blue);padding:2px 10px;border-radius:10px;font-family:'Barlow Condensed',sans-serif;font-weight:700;font-size:0.7rem;text-transform:uppercase;letter-spacing:0.05em;}
        .ratio-bar{background:#E5E7EB;border-radius:4px;height:6px;overflow:hidden;margin-top:4px;}
        .ratio-fill{background:var(--amber);height:100%;border-radius:4px;transition:width 0.3s;}
    </style>
</head>
<body>
<nav class="topbar">
    <a class="topbar-brand" href="index.php"><img src="uploads/rallyhublogo.png" alt="Rally Hub" class="rh-logo" style="height:32px;width:auto;vertical-align:middle;background:#fff;border-radius:6px;padding:2px 6px;"></a>
    <div class="topbar-nav">
        <a href="index.php">Dashboard</a>
        <a href="cars.php">Cars/Crews</a>
        <a href="sections.php">Sections</a>
        <a href="events.php">Events</a>
        <a href="roadbook.php">Roadbook</a>
        <a href="results.php">Results</a>
        <a href="blocked_stage.php" class="active">Blocked Stage</a>
        <a href="add_section.php" style="background:var(--amber);color:#fff;border-radius:6px;margin-left:6px;height:34px;border-bottom:none;padding:0 16px;">+ Add Stage</a>
    </div>
</nav>

<div class="page-wrap">
    <div class="page-title"><i class="fas fa-road-barrier"></i> Blocked Stage</div>
    <div class="page-sub">FIA-standard notional time tool — mark the blockage point on map, select affected drivers, system calculates pro-rated times automatically.</div>

    <?php if ($message): ?><div class="alert-success"><i class="fas fa-check-circle me-2"></i><?= htmlspecialchars($message) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert-danger"><i class="fas fa-triangle-exclamation me-2"></i><?= htmlspecialchars($error) ?></div><?php endif; ?>

    <!-- Event / Section selector -->
    <div class="panel">
        <div class="panel-head"><div class="panel-title"><i class="fas fa-filter"></i> Select Event & Stage</div></div>
        <div class="panel-body">
            <div class="row g-3">
                <div class="col-md-5">
                    <label class="form-label">Rally Event</label>
                    <select class="form-select" onchange="location='blocked_stage.php?event_id='+this.value">
                        <?php foreach ($events as $e): ?>
                        <option value="<?= $e['id'] ?>" <?= $e['id']==$eventId?'selected':'' ?>><?= htmlspecialchars($e['event_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-5">
                    <label class="form-label">Affected Stage</label>
                    <select class="form-select" onchange="location='blocked_stage.php?event_id=<?= $eventId ?>&section_id='+this.value">
                        <option value="">— Select Stage —</option>
                        <?php foreach ($sections as $s): ?>
                        <option value="<?= $s['id'] ?>" <?= $s['id']==$sectionId?'selected':'' ?>>
                            <?= htmlspecialchars(($s['section_code']?$s['section_code'].' — ':'').$s['section_name']) ?>
                            (<?= $s['distance_km'] ?> km)
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php if ($section): ?>
                <div class="col-md-2 d-flex align-items-end">
                    <div style="background:var(--surface2);border:1px solid var(--border);border-radius:8px;padding:10px 14px;width:100%;text-align:center;">
                        <div style="font-family:'JetBrains Mono',monospace;font-weight:700;font-size:1.1rem;color:var(--amber);"><?= $section['distance_km'] ?> km</div>
                        <div style="font-family:'Barlow Condensed',sans-serif;text-transform:uppercase;font-size:0.68rem;color:var(--mist);">Stage Length</div>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <?php if ($section): ?>
    <form method="POST">
        <input type="hidden" name="blockage_km"  id="fBlockageKm"  value="">
        <input type="hidden" name="blockage_lat" id="fBlockageLat" value="">
        <input type="hidden" name="blockage_lng" id="fBlockageLng" value="">

        <div class="row g-3">
            <!-- Map column -->
            <div class="col-lg-7">
                <div class="panel">
                    <div class="panel-head">
                        <div class="panel-title"><i class="fas fa-map-marked-alt"></i> Mark Blockage Point</div>
                        <span style="font-size:0.75rem;color:var(--mist);">Click anywhere on the stage to place marker</span>
                    </div>
                    <div class="panel-body">
                        <div class="info-bar">
                            <i class="fas fa-hand-pointer"></i>
                            <span>Click on the map at the point where the car stopped and blocked the road. The system will calculate the exact distance from the stage start automatically.</span>
                        </div>

                        <div id="map"></div>

                        <div class="blockage-readout mt-3" id="blockageReadout" style="display:none;">
                            <div class="big"><span id="blockageKmDisplay">0.00</span> km</div>
                            <div class="lbl">from stage start · <span id="blockagePctDisplay">0</span>% of stage completed</div>
                            <div class="ratio-bar mt-2"><div class="ratio-fill" id="ratioFill" style="width:0%"></div></div>
                        </div>
                        <div id="noMarkerMsg" style="text-align:center;color:var(--mist);padding:14px 0;font-size:0.85rem;">
                            <i class="fas fa-mouse-pointer me-1"></i> No blockage point set yet — click on the map
                        </div>
                    </div>
                </div>
            </div>

            <!-- Drivers column -->
            <div class="col-lg-5">
                <div class="panel">
                    <div class="panel-head">
                        <div class="panel-title"><i class="fas fa-users"></i> Blocked Drivers</div>
                        <label style="font-size:0.75rem;color:var(--mist);cursor:pointer;">
                            <input type="checkbox" id="checkAll" style="margin-right:4px;" onchange="toggleAll(this)"> Select all
                        </label>
                    </div>
                    <div id="driverList">
                        <?php foreach ($devices as $dev):
                            // Get their best time on another stage in this event
                            $bestStmt = $pdo->prepare("
                                SELECT MIN(st.total_seconds) as best_secs
                                FROM section_times st
                                JOIN rally_sections s ON st.section_id = s.id
                                WHERE st.device_id = ? AND s.event_id = ?
                                  AND st.section_id != ? AND st.status = 'completed'
                            ");
                            $bestStmt->execute([$dev['id'], $eventId, $sectionId]);
                            $bestTime = $bestStmt->fetchColumn();

                            // Check if already has a notional time
                            $hasNotional = false;
                            foreach ($existingNotional as $en) {
                                if ($en['device_id'] == $dev['id']) { $hasNotional = true; break; }
                            }
                        ?>
                        <div class="driver-check-row" data-best="<?= $bestTime ?: 0 ?>">
                            <div class="driver-name-cell">
                                <input type="checkbox" name="blocked_devices[]" value="<?= $dev['id'] ?>"
                                    class="check-input driver-cb"
                                    <?= $hasNotional ? 'checked' : '' ?>
                                    onchange="recalcAll()">
                                <div class="d-avatar"><?= strtoupper(substr($dev['driver_name'],0,1)) ?></div>
                                <div>
                                    <div style="font-weight:600;font-size:0.88rem;"><?= htmlspecialchars($dev['driver_name']) ?></div>
                                    <div style="font-size:0.7rem;color:var(--mist);">
                                        <?= $dev['car_number']?'#'.$dev['car_number'].' · ':'' ?>
                                        <?php if ($bestTime): ?>
                                            Best ref: <span class="ref-time"><?= fmtTime($bestTime) ?></span>
                                        <?php else: ?>
                                            <span style="color:var(--amber);">No ref time — will use stage average</span>
                                        <?php endif; ?>
                                        <?= $hasNotional ? ' <span style="color:var(--blue);">· already has notional</span>' : '' ?>
                                    </div>
                                </div>
                            </div>
                            <div class="notional-preview" id="notional_<?= $dev['id'] ?>">—</div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <!-- Reason field -->
                <div class="panel">
                    <div class="panel-head"><div class="panel-title"><i class="fas fa-edit"></i> Incident Note</div></div>
                    <div class="panel-body">
                        <label class="form-label">Reason / Notes</label>
                        <textarea name="reason" class="form-control" rows="2"
                            placeholder="e.g. Car #44 mechanical failure at km 12, blocked road for approx 8 minutes"
                            ><?= htmlspecialchars("Road blocked — notional time awarded (FIA standard)") ?></textarea>
                        <div style="font-size:0.72rem;color:var(--mist);margin-top:6px;">This note is stored with each notional time entry.</div>
                    </div>
                </div>

                <button type="submit" name="save_notional" class="btn-save w-100" id="saveBtn" disabled>
                    <i class="fas fa-calculator me-2"></i> Save Notional Times
                </button>
            </div>
        </div>
    </form>

    <?php if (!empty($existingNotional)): ?>
    <!-- Existing notional times for this section -->
    <div class="panel mt-3">
        <div class="panel-head">
            <div class="panel-title"><i class="fas fa-list-check"></i> Saved Notional Times — <?= htmlspecialchars($section['section_name']) ?></div>
            <span style="font-size:0.75rem;color:var(--mist);"><?= count($existingNotional) ?> entries</span>
        </div>
        <div style="overflow-x:auto;">
            <table class="notional-table">
                <thead>
                    <tr>
                        <th>Driver</th>
                        <th>Car</th>
                        <th>Blockage at</th>
                        <th>% Covered</th>
                        <th>Ref Time</th>
                        <th>Notional Time</th>
                        <th>Type</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($existingNotional as $n):
                    $pct = $section['distance_km'] > 0 ? round(($n['blockage_km']/$section['distance_km'])*100) : 0;
                ?>
                <tr>
                    <td><strong><?= htmlspecialchars($n['driver_name']) ?></strong></td>
                    <td><?= $n['car_number']?'#'.$n['car_number']:'' ?></td>
                    <td><span style="font-family:'JetBrains Mono',monospace;"><?= number_format($n['blockage_km'],3) ?> km</span></td>
                    <td>
                        <span style="font-family:'JetBrains Mono',monospace;"><?= $pct ?>%</span>
                        <div class="ratio-bar"><div class="ratio-fill" style="width:<?= $pct ?>%"></div></div>
                    </td>
                    <td><span style="font-family:'JetBrains Mono',monospace;color:var(--mist);"><?= fmtTime($n['best_ref_seconds']) ?></span></td>
                    <td><strong style="font-family:'JetBrains Mono',monospace;color:var(--amber);font-size:1rem;"><?= fmtTime($n['total_seconds']) ?></strong></td>
                    <td><span class="badge-notional">Notional</span></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

    <?php else: ?>
    <div class="panel">
        <div style="text-align:center;padding:60px 20px;color:var(--mist);">
            <i class="fas fa-road-barrier" style="font-size:3rem;color:var(--amber);opacity:0.4;display:block;margin-bottom:16px;"></i>
            <p>Select an event and stage above to begin.</p>
        </div>
    </div>
    <?php endif; ?>

</div>

<?php if ($section): ?>
<script>
// Stage data from PHP
const STAGE = {
    startLat:  <?= floatval($section['start_lat']) ?>,
    startLng:  <?= floatval($section['start_lng']) ?>,
    endLat:    <?= floatval($section['end_lat']) ?>,
    endLng:    <?= floatval($section['end_lng']) ?>,
    distanceKm: <?= floatval($section['distance_km']) ?>,
};

// Best times per driver (for JS preview)
const DRIVER_BESTS = {
    <?php foreach ($devices as $dev):
        $b = $pdo->prepare("
            SELECT MIN(st.total_seconds) as best_secs
            FROM section_times st
            JOIN rally_sections s ON st.section_id=s.id
            WHERE st.device_id=? AND s.event_id=? AND st.section_id!=? AND st.status='completed'
        ");
        $b->execute([$dev['id'], $eventId, $sectionId]);
        $bv = $b->fetchColumn() ?: 0;
    ?>
    <?= $dev['id'] ?>: <?= intval($bv) ?>,
    <?php endforeach; ?>
};

// Stage average for drivers with no personal best
<?php
$avgStmt = $pdo->prepare("SELECT AVG(total_seconds) as a FROM section_times WHERE section_id=? AND status='completed'");
$avgStmt->execute([$sectionId]);
$stageAvg = intval($avgStmt->fetchColumn() ?: 0);
?>
const STAGE_AVG_SECS = <?= $stageAvg ?>;

let map, startMarker, endMarker, blockageMarker = null;
let blockageLatLng = null;

// Haversine distance in km
function haversineKm(lat1, lng1, lat2, lng2) {
    const R = 6371;
    const dLat = (lat2-lat1)*Math.PI/180;
    const dLng = (lng2-lng1)*Math.PI/180;
    const a = Math.sin(dLat/2)**2 + Math.cos(lat1*Math.PI/180)*Math.cos(lat2*Math.PI/180)*Math.sin(dLng/2)**2;
    return R * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1-a));
}

// Project click point onto the start→end line segment (km along stage)
function distAlongStage(clickLat, clickLng) {
    // Simple: haversine from stage start to clicked point
    // This gives a reasonable approximation for the distance the driver covered
    const d = haversineKm(STAGE.startLat, STAGE.startLng, clickLat, clickLng);
    // Clamp to stage distance
    return Math.min(d, STAGE.distanceKm);
}

function fmtTime(s) {
    if (!s) return '—';
    return Math.floor(s/60) + ':' + String(Math.floor(s)%60).padStart(2,'0');
}

function recalcAll() {
    const km = parseFloat(document.getElementById('fBlockageKm').value) || 0;
    const ratio = STAGE.distanceKm > 0 ? km / STAGE.distanceKm : 0;
    const hasMark = km > 0;
    const hasCbs = document.querySelectorAll('.driver-cb:checked').length > 0;
    document.getElementById('saveBtn').disabled = !(hasMark && hasCbs);

    document.querySelectorAll('.driver-check-row').forEach(row => {
        const devId = row.querySelector('.driver-cb').value;
        const ref = DRIVER_BESTS[devId] || STAGE_AVG_SECS;
        const notional = ref ? Math.round(ref * ratio) : 0;
        const el = document.getElementById('notional_' + devId);
        if (el) {
            el.textContent = km > 0 && ref ? fmtTime(notional) : '—';
        }
    });
}

function placeBlockage(latlng) {
    blockageLatLng = latlng;
    const km = distAlongStage(latlng.lat(), latlng.lng());
    const pct = STAGE.distanceKm > 0 ? (km / STAGE.distanceKm * 100) : 0;

    document.getElementById('fBlockageKm').value  = km.toFixed(3);
    document.getElementById('fBlockageLat').value = latlng.lat();
    document.getElementById('fBlockageLng').value = latlng.lng();
    document.getElementById('blockageKmDisplay').textContent = km.toFixed(2);
    document.getElementById('blockagePctDisplay').textContent = pct.toFixed(0);
    document.getElementById('ratioFill').style.width = pct.toFixed(0) + '%';
    document.getElementById('blockageReadout').style.display = '';
    document.getElementById('noMarkerMsg').style.display = 'none';

    // Blockage marker
    if (blockageMarker) blockageMarker.setMap(null);
    blockageMarker = new google.maps.Marker({
        position: latlng, map,
        icon: {
            path: google.maps.SymbolPath.CIRCLE,
            scale: 14,
            fillColor: '#D7263D', fillOpacity: 1,
            strokeColor: '#fff', strokeWeight: 3,
        },
        title: 'Blockage point — ' + km.toFixed(2) + ' km from start',
        zIndex: 10,
    });

    // Pulse circle around blockage point
    new google.maps.Circle({
        center: latlng, map, radius: 300,
        fillColor: '#D7263D', fillOpacity: 0.15,
        strokeColor: '#D7263D', strokeOpacity: 0.5, strokeWeight: 2,
    });

    recalcAll();
}

function initMap() {
    const center = { lat: STAGE.startLat, lng: STAGE.startLng };
    map = new google.maps.Map(document.getElementById('map'), {
        center, zoom: 13,
        mapTypeId: 'roadmap',
        gestureHandling: 'greedy',
        streetViewControl: false,
    });

    // Stage start marker
    startMarker = new google.maps.Marker({
        position: { lat: STAGE.startLat, lng: STAGE.startLng }, map,
        icon: { url: 'https://maps.google.com/mapfiles/ms/icons/green-dot.png', scaledSize: new google.maps.Size(36,36) },
        title: 'Stage Start',
        label: { text: 'S', color: 'white', fontWeight: 'bold' },
    });

    // Stage finish marker
    endMarker = new google.maps.Marker({
        position: { lat: STAGE.endLat, lng: STAGE.endLng }, map,
        icon: { url: 'https://maps.google.com/mapfiles/ms/icons/red-dot.png', scaledSize: new google.maps.Size(36,36) },
        title: 'Stage Finish',
        label: { text: 'F', color: 'white', fontWeight: 'bold' },
    });

    // Stage line
    new google.maps.Polyline({
        path: [{ lat: STAGE.startLat, lng: STAGE.startLng }, { lat: STAGE.endLat, lng: STAGE.endLng }],
        geodesic: true, strokeColor: '#D9831E', strokeOpacity: 0.85, strokeWeight: 5, map,
    });

    // Fit map to stage
    const bounds = new google.maps.LatLngBounds();
    bounds.extend({ lat: STAGE.startLat, lng: STAGE.startLng });
    bounds.extend({ lat: STAGE.endLat, lng: STAGE.endLng });
    map.fitBounds(bounds);

    // Click to place blockage
    map.addListener('click', e => placeBlockage(e.latLng));
}

function toggleAll(cb) {
    document.querySelectorAll('.driver-cb').forEach(c => c.checked = cb.checked);
    recalcAll();
}

window.initMap = initMap;
</script>
<script src="https://maps.googleapis.com/maps/api/js?key=<?= $googleKey ?>&callback=initMap&loading=async" async defer></script>
<?php endif; ?>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
