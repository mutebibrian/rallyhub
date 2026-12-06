<?php
session_start();
if(empty($_SESSION['logged_in'])||!in_array($_SESSION['role']??'',['admin','organiser','coc'])){header('Location: login.php');exit;}
require_once 'config/database.php';
if(session_status()===PHP_SESSION_NONE) session_start();

$success = '';
$error = '';

// Get event ID from URL
$id = isset($_GET['id']) ? intval($_GET['id']) : 0;

if (!$id) {
    header('Location: events.php');
    exit();
}

// Fetch existing event data
try {
    $stmt = $pdo->prepare("SELECT * FROM rally_events WHERE id = ?");
    $stmt->execute([$id]);
    $event = $stmt->fetch();

    if (!$event) {
        header('Location: events.php');
        exit();
    }
} catch (PDOException $e) {
    $error = "Database error: " . $e->getMessage();
}

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $event_name = trim($_POST['event_name']);
    $event_date = $_POST['event_date'];
    $location = trim($_POST['location']);
    $status = $_POST['status'];
    
    // Validate inputs
    if (empty($event_name)) {
        $error = "Event name is required";
    } elseif (empty($event_date)) {
        $error = "Event date is required";
    } else {
        try {
            $stmt = $pdo->prepare("
                UPDATE rally_events SET 
                    event_name = ?, 
                    event_date = ?, 
                    location = ?, 
                    status = ?,
                    updated_at = NOW()
                WHERE id = ?
            ");
            $stmt->execute([$event_name, $event_date, $location, $status, $id]);
            
            $success = "Event updated successfully!";
            
            // Refresh event data
            $stmt = $pdo->prepare("SELECT * FROM rally_events WHERE id = ?");
            $stmt->execute([$id]);
            $event = $stmt->fetch();
            
        } catch (PDOException $e) {
            $error = "Database error: " . $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=yes">
    <title>Edit Event - Rally Hub</title><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <style>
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
            background: rgba(255,255,255,0.98);
        }
        .card-header {
            background: linear-gradient(135deg, #ff6b00, #ff8c00);
            color: white;
            padding: 18px 24px;
            border: none;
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
        .form-label {
            font-weight: 600;
            margin-bottom: 8px;
        }
        .form-control, .form-select {
            border-radius: 10px;
            border: 1px solid #ddd;
            padding: 10px 15px;
        }
        .form-control:focus, .form-select:focus {
            border-color: #ff6b00;
            box-shadow: 0 0 0 0.2rem rgba(255,107,0,0.25);
        }
        .btn-primary {
            background: linear-gradient(135deg, #ff6b00, #ff8c00);
            border: none;
            padding: 10px 30px;
            border-radius: 10px;
            font-weight: 600;
        }
        .btn-primary:hover {
            transform: translateY(-2px);
            box-shadow: 0 5px 15px rgba(255,107,0,0.3);
        }
        .danger-zone {
            background: #fff5f5;
            border: 1px solid #ffcccc;
            border-radius: 12px;
            padding: 15px;
            margin-top: 20px;
        }
        @media (max-width: 768px) {
            body { padding: 10px; }
            .btn-back { margin-bottom: 15px; display: inline-block; }
        }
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
            <a class="nav-link" href="sections.php">Sections</a>
            <a class="nav-link" href="devices.php">Devices</a>
            <a class="nav-link active" href="events.php">Events</a>
            <a class="nav-link" href="results.php">Results</a>
        </div>
    </div>
</nav>

<div class="container">
    <div class="mb-3">
        <a href="events.php" class="btn-back">
            <i class="fas fa-arrow-left me-2"></i> Back to Events
        </a>
    </div>

    <div class="row justify-content-center">
        <div class="col-lg-8">
            <div class="card">
                <div class="card-header">
                    <h5 class="mb-0"><i class="fas fa-calendar-alt me-2"></i> Edit Rally Event</h5>
                </div>
                <div class="card-body p-4">
                    <?php if ($success): ?>
                        <div class="alert alert-success alert-dismissible fade show">
                            <i class="fas fa-check-circle me-2"></i> <?= $success ?>
                            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                        </div>
                    <?php endif; ?>
                    
                    <?php if ($error): ?>
                        <div class="alert alert-danger"><?= $error ?></div>
                    <?php endif; ?>
                    
                    <form method="POST">
                        <div class="mb-3">
                            <label class="form-label">Event Name <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <span class="input-group-text bg-light border-end-0">
                                    <i class="fas fa-flag-checkered text-primary"></i>
                                </span>
                                <input type="text" name="event_name" class="form-control border-start-0" 
                                       value="<?= htmlspecialchars($event['event_name']) ?>" required>
                            </div>
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label">Event Date <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <span class="input-group-text bg-light border-end-0">
                                    <i class="fas fa-calendar-alt text-primary"></i>
                                </span>
                                <input type="date" name="event_date" class="form-control border-start-0" 
                                       value="<?= $event['event_date'] ?>" required>
                            </div>
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label">Location</label>
                            <div class="input-group">
                                <span class="input-group-text bg-light border-end-0">
                                    <i class="fas fa-map-marker-alt text-danger"></i>
                                </span>
                                <input type="text" name="location" class="form-control border-start-0" 
                                       value="<?= htmlspecialchars($event['location'] ?? '') ?>">
                            </div>
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label">Status</label>
                            <div class="input-group">
                                <span class="input-group-text bg-light border-end-0">
                                    <i class="fas fa-info-circle text-primary"></i>
                                </span>
                                <select name="status" class="form-select border-start-0">
                                    <option value="upcoming" <?= ($event['status'] == 'upcoming') ? 'selected' : '' ?>>📅 Upcoming</option>
                                    <option value="active" <?= ($event['status'] == 'active') ? 'selected' : '' ?>>🟢 Active</option>
                                    <option value="completed" <?= ($event['status'] == 'completed') ? 'selected' : '' ?>>🏁 Completed</option>
                                </select>
                            </div>
                        </div>
                        
                        <div class="text-center">
                            <button type="submit" class="btn btn-primary px-5">
                                <i class="fas fa-save me-2"></i> Save Changes
                            </button>
                            <a href="events.php" class="btn btn-secondary ms-2">Cancel</a>
                        </div>
                    </form>
                    
                    <!-- Danger Zone -->
                    <div class="danger-zone mt-4">
                        <h6 class="text-danger"><i class="fas fa-exclamation-triangle"></i> Danger Zone</h6>
                        <p class="small mb-2">Deleting this event will also delete all associated sections and times.</p>
                        <button class="btn btn-outline-danger btn-sm" onclick="deleteEvent(<?= $id ?>)">
                            <i class="fas fa-trash"></i> Delete Event Permanently
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
function deleteEvent(id) {
    if (confirm('⚠️ WARNING: This will permanently delete this event and ALL associated sections and times!\n\nThis action cannot be undone.\n\nAre you absolutely sure?')) {
        window.location.href = 'events.php?delete=' + id;
    }
}
</script>
</body>
</html>