<?php
session_start();
if(empty($_SESSION['logged_in'])||!in_array($_SESSION['role']??'',['admin','organiser','coc'])){header('Location: login.php');exit;}
require_once 'config/database.php';
if(session_status()===PHP_SESSION_NONE) session_start();

$success = '';
$error = '';

// Get section ID from URL
$id = isset($_GET['id']) ? intval($_GET['id']) : 0;

if (!$id) {
    header('Location: sections.php');
    exit();
}

// Fetch existing section data
try {
    $stmt = $pdo->prepare("SELECT * FROM rally_sections WHERE id = ?");
    $stmt->execute([$id]);
    $section = $stmt->fetch();

    if (!$section) {
        header('Location: sections.php');
        exit();
    }
    
    // Get events for dropdown
    $events = $pdo->query("SELECT id, event_name FROM rally_events ORDER BY event_date DESC")->fetchAll();
    
    // Get all devices for driver management
    $devices = $pdo->query("SELECT id, driver_name, vehicle_name, car_number FROM devices WHERE status = 'active' ORDER BY driver_name")->fetchAll();
    
    // Parse route waypoints if they exist
    $routePoints = [];
    if (!empty($section['route_waypoints'])) {
        $routePoints = json_decode($section['route_waypoints'], true);
    }
    
} catch (PDOException $e) {
    $error = "Database error: " . $e->getMessage();
}

// Handle driver edit submission (AJAX)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'edit_driver') {
    header('Content-Type: application/json');
    try {
        $driver_id = intval($_POST['driver_id']);
        $driver_name = trim($_POST['driver_name']);
        $vehicle_name = trim($_POST['vehicle_name']);
        $car_number = trim($_POST['car_number']);
        
        $update = $pdo->prepare("UPDATE devices SET driver_name = ?, vehicle_name = ?, car_number = ? WHERE id = ?");
        $update->execute([$driver_name, $vehicle_name, $car_number, $driver_id]);
        
        echo json_encode(['success' => true, 'message' => 'Driver updated successfully']);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// Handle form submission for section update
if ($_SERVER['REQUEST_METHOD'] == 'POST' && !isset($_POST['action'])) {
    $event_id = $_POST['event_id'] ? intval($_POST['event_id']) : null;
    $section_name = trim($_POST['section_name']);
    $section_code = trim($_POST['section_code']);
    
    $start_lat = $_POST['start_lat'] ?: null;
    $start_lng = $_POST['start_lng'] ?: null;
    $end_lat = $_POST['end_lat'] ?: null;
    $end_lng = $_POST['end_lng'] ?: null;
    
    $distance_km = floatval($_POST['distance_km']) ?: 0;
    $start_radius = intval($_POST['start_radius']) ?: 30;
    $end_radius = intval($_POST['end_radius']) ?: 30;
    $expected_time_min = $_POST['expected_time_min'] ?: null;
    $difficulty = $_POST['difficulty'];
    $surface = $_POST['surface'];
    $status = $_POST['status'];
    $notes = trim($_POST['notes']);
    
    $route_waypoints = isset($_POST['route_waypoints']) ? $_POST['route_waypoints'] : '';
    
    $errors = [];
    if (empty($section_name)) $errors[] = "Section name is required";
    if (!$start_lat || !$start_lng) $errors[] = "Start zone coordinates are required";
    if (!$end_lat || !$end_lng) $errors[] = "Finish zone coordinates are required";
    if ($distance_km <= 0) $errors[] = "Official stage distance is required";
    
    if (empty($errors)) {
        try {
            $stmt = $pdo->prepare("
                UPDATE rally_sections SET 
                    event_id = ?,
                    section_name = ?,
                    section_code = ?,
                    start_lat = ?,
                    start_lng = ?,
                    end_lat = ?,
                    end_lng = ?,
                    distance_km = ?,
                    start_radius = ?,
                    end_radius = ?,
                    expected_time_min = ?,
                    difficulty = ?,
                    surface = ?,
                    status = ?,
                    notes = ?,
                    route_waypoints = ?,
                    updated_at = NOW()
                WHERE id = ?
            ");
            
            $stmt->execute([
                $event_id, $section_name, $section_code,
                $start_lat, $start_lng, $end_lat, $end_lng,
                $distance_km, $start_radius, $end_radius,
                $expected_time_min, $difficulty, $surface, $status, $notes,
                $route_waypoints, $id
            ]);
            
            $success = "Section updated successfully!";
            
            // Refresh section data
            $stmt = $pdo->prepare("SELECT * FROM rally_sections WHERE id = ?");
            $stmt->execute([$id]);
            $section = $stmt->fetch();
            
            if (!empty($section['route_waypoints'])) {
                $routePoints = json_decode($section['route_waypoints'], true);
            } else {
                $routePoints = [];
            }
            
        } catch (PDOException $e) {
            $error = "Database error: " . $e->getMessage();
        }
    } else {
        $error = implode("<br>", $errors);
    }
}

$defaultLat = $section['start_lat'] ?? 0.3479;
$defaultLng = $section['start_lng'] ?? 32.6488;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=yes">
    <title>Edit Section - Rally Hub</title><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.7.1/dist/leaflet.css" />
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <style>
        * { box-sizing: border-box; }
        body {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            min-height: 100vh;
            padding: 20px;
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
        }
        .navbar {
            background: rgba(255,255,255,0.95);
            backdrop-filter: blur(10px);
            border-radius: 15px;
            margin-bottom: 25px;
            padding: 12px 24px;
            box-shadow: 0 4px 15px rgba(0,0,0,0.1);
        }
        .navbar-brand {
            font-weight: 800;
            font-size: 1.4rem;
            color: #ff6b00 !important;
        }
        .nav-link {
            font-weight: 500;
            margin: 0 5px;
            border-radius: 10px;
            transition: all 0.3s;
        }
        .nav-link:hover, .nav-link.active {
            background: linear-gradient(135deg, #ff6b00, #ff8c00);
            color: white !important;
        }
        .card {
            border: none;
            border-radius: 20px;
            box-shadow: 0 10px 40px rgba(0,0,0,0.15);
            overflow: hidden;
            background: rgba(255,255,255,0.98);
            margin-bottom: 20px;
        }
        .card-header {
            background: linear-gradient(135deg, #ff6b00, #ff8c00);
            color: white;
            padding: 15px 20px;
            border: none;
            font-weight: 600;
        }
        .btn-back {
            background: rgba(255,255,255,0.2);
            border: 1px solid rgba(255,255,255,0.3);
            color: white;
            border-radius: 10px;
            padding: 8px 18px;
            transition: all 0.3s;
            text-decoration: none;
        }
        .btn-back:hover {
            background: white;
            color: #ff6b00;
        }
        #map {
            height: 450px;
            border-radius: 15px;
            margin-bottom: 15px;
            background: #e9ecef;
        }
        .zone-card {
            background: #f8f9fa;
            border-radius: 12px;
            padding: 15px;
            margin-bottom: 15px;
            border-left: 4px solid;
        }
        .zone-start { border-left-color: #28a745; }
        .zone-finish { border-left-color: #dc3545; }
        .radius-slider { width: 100%; margin: 10px 0; }
        .radius-value {
            display: inline-block;
            background: #ff6b00;
            color: white;
            padding: 2px 10px;
            border-radius: 20px;
            font-size: 12px;
        }
        .coordinate-box {
            background: #e9ecef;
            padding: 8px 12px;
            border-radius: 8px;
            font-family: monospace;
            font-size: 12px;
        }
        .btn-zone {
            background: linear-gradient(135deg, #ff6b00, #ff8c00);
            color: white;
            border: none;
            padding: 8px 16px;
            border-radius: 10px;
            margin: 5px;
            transition: all 0.2s;
        }
        .btn-zone-start { background: linear-gradient(135deg, #28a745, #20c997); }
        .btn-zone-finish { background: linear-gradient(135deg, #dc3545, #c82333); }
        .btn-zone-draw { background: linear-gradient(135deg, #17a2b8, #0dcaf0); }
        .help-text { font-size: 11px; color: #6c757d; margin-top: 5px; }
        .manual-input-group {
            display: flex;
            gap: 10px;
            margin-top: 8px;
        }
        .manual-input-group input {
            flex: 1;
            padding: 6px;
            border: 1px solid #ddd;
            border-radius: 6px;
            font-family: monospace;
        }
        .method-selector {
            display: flex;
            gap: 5px;
            margin-bottom: 10px;
        }
        .method-btn {
            flex: 1;
            padding: 6px;
            background: white;
            border: 1px solid #ddd;
            border-radius: 8px;
            cursor: pointer;
            text-align: center;
            font-size: 12px;
            transition: all 0.2s;
        }
        .method-btn.active {
            background: #ff6b00;
            color: white;
            border-color: #ff6b00;
        }
        .route-points-counter {
            background: #ff6b00;
            color: white;
            padding: 4px 10px;
            border-radius: 20px;
            font-size: 11px;
            display: inline-block;
        }
        .btn-action {
            padding: 6px 12px;
            margin: 0 3px;
            border-radius: 8px;
            transition: all 0.2s;
        }
        .btn-action:hover {
            transform: translateY(-2px);
        }
        .danger-zone {
            background: #fff5f5;
            border: 1px solid #ffcccc;
            border-radius: 12px;
            padding: 15px;
            margin-top: 20px;
        }
        .driver-avatar {
            width: 32px;
            height: 32px;
            background: linear-gradient(135deg, #ff6b00, #ff8c00);
            border-radius: 50%;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-weight: bold;
            margin-right: 8px;
        }
        @media (max-width: 768px) { #map { height: 350px; } }
    </style>
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;700;800;900&family=Barlow:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="assets/rh-light.css">
</head>
<body>

<nav class="navbar navbar-expand-lg">
    <div class="container-fluid">
        <a class="navbar-brand" href="index.php"><img src="uploads/rallyhublogo.png" alt="Rally Hub" class="rh-logo" style="height:32px;width:auto;vertical-align:middle;background:#fff;border-radius:6px;padding:2px 6px;"></a>
        <div class="navbar-nav ms-auto">
            <a class="nav-link" href="index.php">Dashboard</a>
            <a class="nav-link active" href="sections.php">Sections</a>
            <a class="nav-link" href="devices.php">Devices</a>
            <a class="nav-link" href="events.php">Events</a>
            <a class="nav-link" href="results.php">Results</a>
        </div>
    </div>
</nav>

<div class="container">
    <!-- Back Button -->
    <div class="mb-3">
        <a href="sections.php" class="btn-back">
            <i class="fas fa-arrow-left me-2"></i> Back to Sections
        </a>
    </div>

    <div class="row">
        <div class="col-lg-7">
            <div class="card">
                <div class="card-header">
                    <i class="fas fa-map-marked-alt me-2"></i> Edit Stage Route
                    <span class="badge bg-light text-dark ms-2">Drag markers or draw route</span>
                </div>
                <div class="card-body p-3">
                    <div id="map"></div>
                    <div class="d-flex justify-content-center gap-2 mt-3 flex-wrap">
                        <button class="btn-zone btn-zone-start" onclick="setStartMode()"><i class="fas fa-flag"></i> Move START</button>
                        <button class="btn-zone btn-zone-finish" onclick="setFinishMode()"><i class="fas fa-flag-checkered"></i> Move FINISH</button>
                        <button class="btn-zone btn-zone-draw" onclick="toggleDrawMode()"><i class="fas fa-draw-polygon"></i> Draw Route</button>
                        <button class="btn-zone" onclick="finishDrawing()"><i class="fas fa-check"></i> Finish Route</button>
                        <button class="btn-zone" onclick="clearRoute()"><i class="fas fa-trash"></i> Clear Route</button>
                    </div>
                    <div class="help-text text-center mt-2" id="modeHelp">
                        <i class="fas fa-info-circle"></i> 
                        <span id="instructionText">Drag markers to adjust, or click "Draw Route" to trace the actual road</span>
                    </div>
                </div>
            </div>
        </div>
        
        <div class="col-lg-5">
            <!-- Stage Configuration Card -->
            <div class="card">
                <div class="card-header"><i class="fas fa-edit me-2"></i> Edit Stage Configuration</div>
                <div class="card-body">
                    <?php if ($success): ?>
                        <div class="alert alert-success alert-dismissible fade show">
                            <i class="fas fa-check-circle me-2"></i> <?= $success ?>
                            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                        </div>
                    <?php endif; ?>
                    
                    <?php if ($error): ?>
                        <div class="alert alert-danger"><?= $error ?></div>
                    <?php endif; ?>
                    
                    <form method="POST" id="sectionForm">
                        <!-- Event Selection -->
                        <div class="mb-3">
                            <label class="form-label">Rally Event</label>
                            <select name="event_id" class="form-control">
                                <option value="">-- Select Event --</option>
                                <?php foreach ($events as $event): ?>
                                    <option value="<?= $event['id'] ?>" <?= ($section['event_id'] == $event['id']) ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($event['event_name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        
                        <div class="row">
                            <div class="col-md-8 mb-3">
                                <label class="form-label">Stage Name <span class="text-danger">*</span></label>
                                <input type="text" name="section_name" class="form-control" value="<?= htmlspecialchars($section['section_name']) ?>" required>
                            </div>
                            <div class="col-md-4 mb-3">
                                <label class="form-label">Stage Code</label>
                                <input type="text" name="section_code" class="form-control" value="<?= htmlspecialchars($section['section_code'] ?? '') ?>">
                            </div>
                        </div>
                        
                        <!-- START ZONE -->
                        <div class="zone-card zone-start">
                            <h6><i class="fas fa-flag text-success"></i> START ZONE</h6>
                            
                            <div class="method-selector" id="startMethodSelector">
                                <div class="method-btn active" onclick="setStartMethod('map')">📍 Pin on Map</div>
                                <div class="method-btn" onclick="setStartMethod('manual')">⌨️ Manual Entry</div>
                            </div>
                            
                            <div id="startMapMode">
                                <div class="coordinate-box mb-2">
                                    <span id="startDisplay"><?= $section['start_lat'] ? round($section['start_lat'], 6) . ', ' . round($section['start_lng'], 6) : 'Not set' ?></span>
                                </div>
                            </div>
                            
                            <div id="startManualMode" style="display: none;">
                                <div class="manual-input-group">
                                    <input type="text" id="manual_start_lat" class="form-control" placeholder="Latitude" value="<?= $section['start_lat'] ?>">
                                    <input type="text" id="manual_start_lng" class="form-control" placeholder="Longitude" value="<?= $section['start_lng'] ?>">
                                </div>
                                <button type="button" class="btn btn-sm btn-success mt-2 w-100" onclick="applyManualStart()">
                                    <i class="fas fa-check"></i> Apply Start Coordinates
                                </button>
                            </div>
                            
                            <input type="hidden" name="start_lat" id="start_lat" value="<?= $section['start_lat'] ?>">
                            <input type="hidden" name="start_lng" id="start_lng" value="<?= $section['start_lng'] ?>">
                            
                            <div class="mt-2">
                                <label class="form-label small">Start Zone Radius (meters)</label>
                                <input type="range" name="start_radius" id="start_radius" class="radius-slider" min="10" max="100" value="<?= $section['start_radius'] ?? 30 ?>">
                                <div class="d-flex justify-content-between">
                                    <span>10m</span><span class="radius-value" id="start_radius_val"><?= $section['start_radius'] ?? 30 ?>m</span><span>100m</span>
                                </div>
                            </div>
                        </div>
                        
                        <!-- FINISH ZONE -->
                        <div class="zone-card zone-finish">
                            <h6><i class="fas fa-flag-checkered text-danger"></i> FINISH ZONE</h6>
                            
                            <div class="method-selector" id="finishMethodSelector">
                                <div class="method-btn active" onclick="setFinishMethod('map')">📍 Pin on Map</div>
                                <div class="method-btn" onclick="setFinishMethod('manual')">⌨️ Manual Entry</div>
                            </div>
                            
                            <div id="finishMapMode">
                                <div class="coordinate-box mb-2">
                                    <span id="finishDisplay"><?= $section['end_lat'] ? round($section['end_lat'], 6) . ', ' . round($section['end_lng'], 6) : 'Not set' ?></span>
                                </div>
                            </div>
                            
                            <div id="finishManualMode" style="display: none;">
                                <div class="manual-input-group">
                                    <input type="text" id="manual_finish_lat" class="form-control" placeholder="Latitude" value="<?= $section['end_lat'] ?>">
                                    <input type="text" id="manual_finish_lng" class="form-control" placeholder="Longitude" value="<?= $section['end_lng'] ?>">
                                </div>
                                <button type="button" class="btn btn-sm btn-success mt-2 w-100" onclick="applyManualFinish()">
                                    <i class="fas fa-check"></i> Apply Finish Coordinates
                                </button>
                            </div>
                            
                            <input type="hidden" name="end_lat" id="end_lat" value="<?= $section['end_lat'] ?>">
                            <input type="hidden" name="end_lng" id="end_lng" value="<?= $section['end_lng'] ?>">
                            
                            <div class="mt-2">
                                <label class="form-label small">Finish Zone Radius (meters)</label>
                                <input type="range" name="end_radius" id="end_radius" class="radius-slider" min="10" max="100" value="<?= $section['end_radius'] ?? 30 ?>">
                                <div class="d-flex justify-content-between">
                                    <span>10m</span><span class="radius-value" id="end_radius_val"><?= $section['end_radius'] ?? 30 ?>m</span><span>100m</span>
                                </div>
                            </div>
                        </div>
                        
                        <!-- ROUTE INFORMATION -->
                        <div class="card bg-light mb-3">
                            <div class="card-body p-3">
                                <h6><i class="fas fa-road text-primary"></i> Route Information</h6>
                                
                                <div class="mb-3">
                                    <label class="form-label">Route Waypoints <span class="route-points-counter" id="waypointCount"><?= count($routePoints) ?> points</span></label>
                                    <div class="help-text">Click "Draw Route" then click along the actual road to trace the path</div>
                                    <input type="hidden" name="route_waypoints" id="route_waypoints" value='<?= htmlspecialchars($section['route_waypoints'] ?? '') ?>'>
                                </div>
                                
                                <div class="mb-3">
                                    <label class="form-label">Official Stage Distance (km) <span class="text-danger">*</span></label>
                                    <input type="number" name="distance_km" id="distance_km" class="form-control" step="0.01" value="<?= $section['distance_km'] ?>" required>
                                    <div class="help-text">Enter the official stage distance from organizers</div>
                                </div>
                                
                                <div class="row">
                                    <div class="col-md-6 mb-2">
                                        <label class="form-label small">Expected Time (min)</label>
                                        <input type="number" name="expected_time_min" class="form-control" step="0.1" value="<?= $section['expected_time_min'] ?>">
                                    </div>
                                    <div class="col-md-6 mb-2">
                                        <label class="form-label small">Difficulty</label>
                                        <select name="difficulty" class="form-control">
                                            <option value="easy" <?= $section['difficulty'] == 'easy' ? 'selected' : '' ?>>Easy</option>
                                            <option value="medium" <?= $section['difficulty'] == 'medium' ? 'selected' : '' ?>>Medium</option>
                                            <option value="hard" <?= $section['difficulty'] == 'hard' ? 'selected' : '' ?>>Hard</option>
                                            <option value="extreme" <?= $section['difficulty'] == 'extreme' ? 'selected' : '' ?>>Extreme</option>
                                        </select>
                                    </div>
                                </div>
                                
                                <div class="row">
                                    <div class="col-md-6 mb-2">
                                        <label class="form-label small">Surface</label>
                                        <select name="surface" class="form-control">
                                            <option value="tarmac" <?= $section['surface'] == 'tarmac' ? 'selected' : '' ?>>Tarmac</option>
                                            <option value="gravel" <?= $section['surface'] == 'gravel' ? 'selected' : '' ?>>Gravel</option>
                                            <option value="sand" <?= $section['surface'] == 'sand' ? 'selected' : '' ?>>Sand</option>
                                            <option value="mixed" <?= $section['surface'] == 'mixed' ? 'selected' : '' ?>>Mixed</option>
                                        </select>
                                    </div>
                                    <div class="col-md-6 mb-2">
                                        <label class="form-label small">Status</label>
                                        <select name="status" class="form-control">
                                            <option value="active" <?= $section['status'] == 'active' ? 'selected' : '' ?>>Active</option>
                                            <option value="completed" <?= $section['status'] == 'completed' ? 'selected' : '' ?>>Completed</option>
                                            <option value="cancelled" <?= $section['status'] == 'cancelled' ? 'selected' : '' ?>>Cancelled</option>
                                        </select>
                                    </div>
                                </div>
                                
                                <div class="mb-2">
                                    <label class="form-label small">Notes</label>
                                    <textarea name="notes" class="form-control" rows="2"><?= htmlspecialchars($section['notes'] ?? '') ?></textarea>
                                </div>
                            </div>
                        </div>
                        
                        <div class="text-center">
                            <button type="submit" name="submit" class="btn btn-primary px-4"><i class="fas fa-save me-2"></i> Save Changes</button>
                            <a href="sections.php" class="btn btn-secondary">Cancel</a>
                        </div>
                    </form>
                    
                    <!-- Danger Zone -->
                    <div class="danger-zone">
                        <h6 class="text-danger"><i class="fas fa-exclamation-triangle"></i> Danger Zone</h6>
                        <p class="small mb-2">Deleting this section will permanently remove it and all associated times.</p>
                        <button class="btn btn-danger btn-sm" onclick="deleteSection(<?= $id ?>)">
                            <i class="fas fa-trash"></i> Delete Section Permanently
                        </button>
                    </div>
                </div>
            </div>

            <!-- Driver Management Card (NEW) -->
            <div class="card mt-3">
                <div class="card-header">
                    <i class="fas fa-users me-2"></i> Driver Management
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover mb-0">
                            <thead class="table-light">
                                <tr><th>Driver</th><th>Vehicle</th><th>Car #</th><th>Action</th></tr>
                            </thead>
                            <tbody>
                                <?php foreach ($devices as $d): ?>
                                <tr>
                                    <td><div class="driver-avatar"><?= strtoupper(substr($d['driver_name'], 0, 1)) ?></div> <?= htmlspecialchars($d['driver_name']) ?></td>
                                    <td><?= htmlspecialchars($d['vehicle_name']) ?></td>
                                    <td><span class="badge bg-dark">#<?= htmlspecialchars($d['car_number'] ?: '44') ?></span></td>
                                    <td><button class="btn btn-sm btn-primary" onclick="editDriver(<?= $d['id'] ?>, '<?= addslashes($d['driver_name']) ?>', '<?= addslashes($d['vehicle_name']) ?>', '<?= addslashes($d['car_number']) ?>')"><i class="fas fa-edit"></i> Edit</button></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Modal for Editing Driver -->
<div class="modal fade" id="editDriverModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title"><i class="fas fa-user-edit"></i> Edit Driver</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <form id="editDriverForm">
                    <input type="hidden" name="driver_id" id="edit_driver_id">
                    <div class="mb-3">
                        <label class="form-label">Driver Name</label>
                        <input type="text" name="driver_name" id="edit_driver_name" class="form-control" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Vehicle Name</label>
                        <input type="text" name="vehicle_name" id="edit_vehicle_name" class="form-control" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Car Number</label>
                        <input type="text" name="car_number" id="edit_car_number" class="form-control" placeholder="e.g., 44">
                    </div>
                </form>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" onclick="submitEditDriver()"><i class="fas fa-save"></i> Save Changes</button>
            </div>
        </div>
    </div>
</div>

<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://unpkg.com/leaflet@1.7.1/dist/leaflet.js"></script>

<script>
let map, startMarker, finishMarker, routeLine = null, routePoints = [];
let startMethod = 'map';
let finishMethod = 'map';
let isDrawingRoute = false;

const startIcon = L.divIcon({ html: '<div style="background:#28a745;width:36px;height:36px;border-radius:50%;display:flex;align-items:center;justify-content:center;border:3px solid white;"><i class="fas fa-flag" style="color:white;font-size:16px;"></i></div>', iconSize: [36,36] });
const finishIcon = L.divIcon({ html: '<div style="background:#dc3545;width:36px;height:36px;border-radius:50%;display:flex;align-items:center;justify-content:center;border:3px solid white;"><i class="fas fa-flag-checkered" style="color:white;font-size:16px;"></i></div>', iconSize: [36,36] });

<?php if (!empty($routePoints)): ?>
routePoints = <?= json_encode($routePoints) ?>;
<?php endif; ?>

function initMap() {
    const startLat = <?= $section['start_lat'] ?? $defaultLat ?>;
    const startLng = <?= $section['start_lng'] ?? $defaultLng ?>;
    const endLat = <?= $section['end_lat'] ?? $defaultLat ?>;
    const endLng = <?= $section['end_lng'] ?? $defaultLng ?>;
    
    map = L.map('map').setView([startLat, startLng], 13);
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { attribution: '© OpenStreetMap' }).addTo(map);
    
    map.on('click', function(e) {
        if (isDrawingRoute) addRoutePoint(e.latlng);
    });
    
    if (startLat && startLng) {
        startMarker = L.marker([startLat, startLng], {icon: startIcon, draggable: true}).addTo(map);
        startMarker.on('dragend', function(e) { updateStartPosition(e.target.getLatLng()); });
    }
    if (endLat && endLng) {
        finishMarker = L.marker([endLat, endLng], {icon: finishIcon, draggable: true}).addTo(map);
        finishMarker.on('dragend', function(e) { updateFinishPosition(e.target.getLatLng()); });
    }
    updateRouteDisplay();
    updateStartRadius();
    updateFinishRadius();
    
    document.getElementById('start_radius').addEventListener('input', function() {
        document.getElementById('start_radius_val').innerText = this.value + 'm';
        updateStartRadius();
    });
    document.getElementById('end_radius').addEventListener('input', function() {
        document.getElementById('end_radius_val').innerText = this.value + 'm';
        updateFinishRadius();
    });
}

function editDriver(id, name, vehicle, carNumber) {
    $('#edit_driver_id').val(id);
    $('#edit_driver_name').val(name);
    $('#edit_vehicle_name').val(vehicle);
    $('#edit_car_number').val(carNumber);
    $('#editDriverModal').modal('show');
}

function submitEditDriver() {
    const driverId = $('#edit_driver_id').val();
    const driverName = $('#edit_driver_name').val();
    const vehicleName = $('#edit_vehicle_name').val();
    const carNumber = $('#edit_car_number').val();
    if (!driverName || !vehicleName) {
        alert('Driver name and vehicle are required');
        return;
    }
    const data = {
        action: 'edit_driver',
        driver_id: driverId,
        driver_name: driverName,
        vehicle_name: vehicleName,
        car_number: carNumber
    };
    $.post(window.location.href, data, function(res) {
        if (res.success) {
            alert(res.message);
            location.reload();
        } else {
            alert('Error: ' + res.error);
        }
    }, 'json').fail(function() {
        alert('Server error. Please try again.');
    });
}

// (All other existing JavaScript functions for map, route, etc., remain the same)
function setStartMethod(method) {
    startMethod = method;
    const btns = document.querySelectorAll('#startMethodSelector .method-btn');
    btns.forEach(btn => btn.classList.remove('active'));
    if (method === 'map') {
        btns[0].classList.add('active');
        document.getElementById('startMapMode').style.display = 'block';
        document.getElementById('startManualMode').style.display = 'none';
    } else {
        btns[1].classList.add('active');
        document.getElementById('startMapMode').style.display = 'none';
        document.getElementById('startManualMode').style.display = 'block';
    }
}

function setFinishMethod(method) {
    finishMethod = method;
    const btns = document.querySelectorAll('#finishMethodSelector .method-btn');
    btns.forEach(btn => btn.classList.remove('active'));
    if (method === 'map') {
        btns[0].classList.add('active');
        document.getElementById('finishMapMode').style.display = 'block';
        document.getElementById('finishManualMode').style.display = 'none';
    } else {
        btns[1].classList.add('active');
        document.getElementById('finishMapMode').style.display = 'none';
        document.getElementById('finishManualMode').style.display = 'block';
    }
}

function setStartMode() {
    document.getElementById('instructionText').innerHTML = '🟢 Click and drag the START marker to move it';
}

function setFinishMode() {
    document.getElementById('instructionText').innerHTML = '🏁 Click and drag the FINISH marker to move it';
}

function toggleDrawMode() {
    if (!startMarker || !finishMarker) {
        alert('Please set START and FINISH points first');
        return;
    }
    isDrawingRoute = true;
    document.getElementById('instructionText').innerHTML = '✏️ Click along the road to trace the actual route. Click "Finish Route" when done.';
}

function addRoutePoint(latlng) {
    routePoints.push(latlng);
    updateRouteDisplay();
    document.getElementById('instructionText').innerHTML = `📍 Route point ${routePoints.length} added. Continue clicking.`;
}

function finishDrawing() {
    isDrawingRoute = false;
    document.getElementById('instructionText').innerHTML = '✅ Route drawing complete. Save the changes when ready.';
    alert(`Route saved with ${routePoints.length} points!`);
}

function updateRouteDisplay() {
    if (routeLine) map.removeLayer(routeLine);
    let allPoints = [];
    if (startMarker) allPoints.push(startMarker.getLatLng());
    allPoints.push(...routePoints);
    if (finishMarker) allPoints.push(finishMarker.getLatLng());
    if (allPoints.length >= 2) {
        routeLine = L.polyline(allPoints, { color: '#ff6b00', weight: 5, opacity: 0.9 }).addTo(map);
        const pointsForSave = routePoints.map(p => ({lat: p.lat, lng: p.lng}));
        document.getElementById('route_waypoints').value = JSON.stringify(pointsForSave);
        document.getElementById('waypointCount').innerHTML = routePoints.length + ' points';
    }
}

function applyManualStart() {
    const lat = parseFloat(document.getElementById('manual_start_lat').value);
    const lng = parseFloat(document.getElementById('manual_start_lng').value);
    if (isNaN(lat) || isNaN(lng)) { alert('Please enter valid coordinates'); return; }
    const latlng = {lat: lat, lng: lng};
    if (startMarker) map.removeLayer(startMarker);
    startMarker = L.marker(latlng, {icon: startIcon, draggable: true}).addTo(map);
    document.getElementById('start_lat').value = lat;
    document.getElementById('start_lng').value = lng;
    document.getElementById('startDisplay').innerHTML = lat.toFixed(6) + ', ' + lng.toFixed(6);
    startMarker.on('dragend', function(e) { updateStartPosition(e.target.getLatLng()); });
    updateStartRadius();
    updateRouteDisplay();
    alert('Start coordinates applied');
}

function applyManualFinish() {
    const lat = parseFloat(document.getElementById('manual_finish_lat').value);
    const lng = parseFloat(document.getElementById('manual_finish_lng').value);
    if (isNaN(lat) || isNaN(lng)) { alert('Please enter valid coordinates'); return; }
    const latlng = {lat: lat, lng: lng};
    if (finishMarker) map.removeLayer(finishMarker);
    finishMarker = L.marker(latlng, {icon: finishIcon, draggable: true}).addTo(map);
    document.getElementById('end_lat').value = lat;
    document.getElementById('end_lng').value = lng;
    document.getElementById('finishDisplay').innerHTML = lat.toFixed(6) + ', ' + lng.toFixed(6);
    finishMarker.on('dragend', function(e) { updateFinishPosition(e.target.getLatLng()); });
    updateFinishRadius();
    updateRouteDisplay();
    alert('Finish coordinates applied');
}

function updateStartPosition(pos) {
    document.getElementById('start_lat').value = pos.lat;
    document.getElementById('start_lng').value = pos.lng;
    document.getElementById('startDisplay').innerHTML = pos.lat.toFixed(6) + ', ' + pos.lng.toFixed(6);
    updateStartRadius();
    updateRouteDisplay();
}

function updateFinishPosition(pos) {
    document.getElementById('end_lat').value = pos.lat;
    document.getElementById('end_lng').value = pos.lng;
    document.getElementById('finishDisplay').innerHTML = pos.lat.toFixed(6) + ', ' + pos.lng.toFixed(6);
    updateFinishRadius();
    updateRouteDisplay();
}

function updateStartRadius() {
    if (startMarker && window.startCircle) map.removeLayer(window.startCircle);
    if (startMarker) {
        window.startCircle = L.circle(startMarker.getLatLng(), { color: '#28a745', fillColor: '#28a745', fillOpacity: 0.15, radius: parseInt(document.getElementById('start_radius').value), weight: 2 }).addTo(map);
    }
}

function updateFinishRadius() {
    if (finishMarker && window.finishCircle) map.removeLayer(window.finishCircle);
    if (finishMarker) {
        window.finishCircle = L.circle(finishMarker.getLatLng(), { color: '#dc3545', fillColor: '#dc3545', fillOpacity: 0.15, radius: parseInt(document.getElementById('end_radius').value), weight: 2 }).addTo(map);
    }
}

function clearRoute() {
    routePoints = [];
    updateRouteDisplay();
    document.getElementById('waypointCount').innerHTML = '0 points';
    document.getElementById('route_waypoints').value = '';
    alert('Route cleared');
}

function deleteSection(id) {
    if (confirm('⚠️ WARNING: This will permanently delete this section and ALL associated times!\n\nThis action cannot be undone.\n\nAre you absolutely sure?')) {
        window.location.href = 'sections.php?delete=' + id;
    }
}

window.initMap = initMap;
window.setStartMethod = setStartMethod;
window.setFinishMethod = setFinishMethod;
window.setStartMode = setStartMode;
window.setFinishMode = setFinishMode;
window.toggleDrawMode = toggleDrawMode;
window.finishDrawing = finishDrawing;
window.applyManualStart = applyManualStart;
window.applyManualFinish = applyManualFinish;
window.clearRoute = clearRoute;
window.deleteSection = deleteSection;
window.editDriver = editDriver;
window.submitEditDriver = submitEditDriver;

document.addEventListener('DOMContentLoaded', function() { initMap(); });
</script>
</body>
</html>