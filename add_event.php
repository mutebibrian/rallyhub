<?php
session_start();
if(empty($_SESSION['logged_in'])||!in_array($_SESSION['role']??'',['admin','organiser','coc'])){header('Location: login.php');exit;}
// TEMPORARY DEBUG — remove these two lines once "can't add event" is solved.
// They turn any hidden PHP error into visible text instead of a blank page.
error_reporting(E_ALL);
ini_set('display_errors', 1);

require_once 'config/database.php';
if(session_status()===PHP_SESSION_NONE) session_start();

$success = '';
$error = '';

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $event_name = trim($_POST['event_name']);
    $event_date = $_POST['event_date'];
    $location = trim($_POST['location']);
    $description = trim($_POST['description']);
    $status = $_POST['status'];
    
    // Validate inputs
    if (empty($event_name)) {
        $error = "Event name is required";
    } elseif (empty($event_date)) {
        $error = "Event date is required";
    } else {
        try {
            // FIX: your rally_events table didn't have a description column,
            // even though this form (and the INSERT below) has always
            // expected one — that's exactly what threw "Unknown column
            // 'description'". Same self-healing pattern already used in
            // add_section.php for route_waypoints: check, then add it if
            // it's missing, so this can't silently break again.
            $columns = $pdo->query("DESCRIBE rally_events")->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('description', $columns)) {
                $pdo->exec("ALTER TABLE rally_events ADD COLUMN description TEXT NULL");
            }

            $stmt = $pdo->prepare("
                INSERT INTO rally_events (event_name, event_date, location, description, status) 
                VALUES (?, ?, ?, ?, ?)
            ");
            $stmt->execute([$event_name, $event_date, $location, $description, $status]);
            $success = "Event added successfully!";
            
            // Clear form after successful submission
            if (!isset($_POST['add_another'])) {
                echo '<meta http-equiv="refresh" content="2;url=events.php">';
            } else {
                // Clear form values for next entry
                echo '<script>
                    document.getElementById("eventForm").reset();
                </script>';
            }
            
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
    <title>Add Event - Rally Hub</title><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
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
        
        .navbar-brand i {
            margin-right: 8px;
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
        }
        
        .card-header {
            background: linear-gradient(135deg, #ff6b00, #ff8c00);
            color: white;
            padding: 18px 24px;
            border: none;
        }
        
        .card-header h5 {
            margin: 0;
            font-weight: 700;
            display: flex;
            align-items: center;
            gap: 10px;
        }
        
        .form-label {
            font-weight: 600;
            color: #333;
            margin-bottom: 8px;
        }
        
        .form-control, .form-select {
            border-radius: 10px;
            border: 1px solid #ddd;
            padding: 10px 15px;
            transition: all 0.3s;
        }
        
        .form-control:focus, .form-select:focus {
            border-color: #ff6b00;
            box-shadow: 0 0 0 0.2rem rgba(255,107,0,0.25);
        }
        
        textarea.form-control {
            resize: vertical;
            min-height: 100px;
        }
        
        .btn-primary {
            background: linear-gradient(135deg, #ff6b00, #ff8c00);
            border: none;
            padding: 10px 30px;
            border-radius: 10px;
            font-weight: 600;
            transition: all 0.3s;
        }
        
        .btn-primary:hover {
            transform: translateY(-2px);
            box-shadow: 0 5px 15px rgba(255,107,0,0.3);
        }
        
        .btn-secondary {
            background: #6c757d;
            border: none;
            padding: 10px 25px;
            border-radius: 10px;
        }
        
        .btn-outline-primary {
            border-color: #ff6b00;
            color: #ff6b00;
        }
        
        .btn-outline-primary:hover {
            background: linear-gradient(135deg, #ff6b00, #ff8c00);
            border-color: transparent;
            color: white;
        }
        
        .alert {
            border-radius: 12px;
            border: none;
        }
        
        .alert-success {
            background: linear-gradient(135deg, #d4edda, #c3e6cb);
            color: #155724;
        }
        
        .required-field::after {
            content: '*';
            color: #dc3545;
            margin-left: 4px;
        }
        
        @media (max-width: 768px) {
            body { padding: 10px; }
            .navbar { padding: 10px 15px; }
            .navbar-brand { font-size: 1rem; }
            .card-header { padding: 15px 20px; }
            .btn-primary, .btn-secondary { width: 100%; margin-bottom: 10px; }
        }
    </style>
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;700;800;900&family=Barlow:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="assets/rh-light.css">
</head>
<body>

<nav class="navbar navbar-expand-lg">
    <div class="container-fluid">
        <a class="navbar-brand" href="index.php"><img src="uploads/rallyhublogo.png" alt="Rally Hub" class="rh-logo" style="height:32px;width:auto;vertical-align:middle;background:#fff;border-radius:6px;padding:2px 6px;">
        </a>
        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav">
            <span class="navbar-toggler-icon"></span>
        </button>
        <div class="collapse navbar-collapse" id="navbarNav">
            <div class="navbar-nav ms-auto">
                <a class="nav-link" href="index.php"><i class="fas fa-tachometer-alt"></i> Dashboard</a>
                <a class="nav-link" href="sections.php"><i class="fas fa-road"></i> Sections</a>
                <a class="nav-link" href="devices.php"><i class="fas fa-microchip"></i> Devices</a>
                <a class="nav-link active" href="events.php"><i class="fas fa-calendar-alt"></i> Events</a>
                <a class="nav-link" href="results.php"><i class="fas fa-chart-line"></i> Results</a>
            </div>
        </div>
    </div>
</nav>

<div class="container">
    <div class="row justify-content-center">
        <div class="col-lg-8">
            <div class="card">
                <div class="card-header">
                    <h5>
                        <i class="fas fa-plus-circle me-2"></i> 
                        Add New Rally Event
                    </h5>
                </div>
                <div class="card-body p-4">
                    <?php if ($success): ?>
                        <div class="alert alert-success alert-dismissible fade show">
                            <i class="fas fa-check-circle me-2"></i> <?= $success ?>
                            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                        </div>
                    <?php endif; ?>
                    
                    <?php if ($error): ?>
                        <div class="alert alert-danger alert-dismissible fade show">
                            <i class="fas fa-exclamation-triangle me-2"></i> <?= $error ?>
                            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                        </div>
                    <?php endif; ?>
                    
                    <form method="POST" id="eventForm">
                        <div class="row">
                            <div class="col-md-12 mb-3">
                                <label class="form-label required-field">Event Name</label>
                                <div class="input-group">
                                    <span class="input-group-text bg-light border-end-0">
                                        <i class="fas fa-flag-checkered text-primary"></i>
                                    </span>
                                    <input type="text" name="event_name" class="form-control border-start-0" 
                                           placeholder="e.g., Uganda Rally Championship 2026" required>
                                </div>
                                <small class="text-muted">The official name of the rally event</small>
                            </div>
                            
                            <div class="col-md-6 mb-3">
                                <label class="form-label required-field">Event Date</label>
                                <div class="input-group">
                                    <span class="input-group-text bg-light border-end-0">
                                        <i class="fas fa-calendar-alt text-primary"></i>
                                    </span>
                                    <input type="date" name="event_date" class="form-control border-start-0" required>
                                </div>
                            </div>
                            
                            <div class="col-md-6 mb-3">
                                <label class="form-label">Status</label>
                                <div class="input-group">
                                    <span class="input-group-text bg-light border-end-0">
                                        <i class="fas fa-info-circle text-primary"></i>
                                    </span>
                                    <select name="status" class="form-select border-start-0">
                                        <option value="upcoming">Upcoming</option>
                                        <option value="active">Active</option>
                                        <option value="completed">Completed</option>
                                    </select>
                                </div>
                            </div>
                            
                            <div class="col-md-12 mb-3">
                                <label class="form-label">Location</label>
                                <div class="input-group">
                                    <span class="input-group-text bg-light border-end-0">
                                        <i class="fas fa-map-marker-alt text-danger"></i>
                                    </span>
                                    <input type="text" name="location" class="form-control border-start-0" 
                                           placeholder="e.g., Kampala, Uganda">
                                </div>
                                <small class="text-muted">Where the event takes place</small>
                            </div>
                            
                            <div class="col-md-12 mb-4">
                                <label class="form-label">Description</label>
                                <div class="input-group">
                                    <span class="input-group-text bg-light align-items-start border-end-0" style="padding-top: 12px;">
                                        <i class="fas fa-file-alt text-primary"></i>
                                    </span>
                                    <textarea name="description" class="form-control border-start-0" 
                                              placeholder="Event description, route information, special notes..."></textarea>
                                </div>
                                <small class="text-muted">Additional details about the event</small>
                            </div>
                        </div>
                        
                        <div class="text-center pt-3">
                            <button type="submit" name="submit" class="btn btn-primary px-5">
                                <i class="fas fa-save me-2"></i> Save Event
                            </button>
                            <button type="submit" name="add_another" value="1" class="btn btn-outline-primary px-4 ms-2">
                                <i class="fas fa-plus-circle me-2"></i> Save & Add Another
                            </button>
                            <a href="events.php" class="btn btn-secondary ms-2">
                                <i class="fas fa-times me-2"></i> Cancel
                            </a>
                        </div>
                    </form>
                </div>
            </div>
            
            <!-- Info Card -->
            <div class="card mt-3">
                <div class="card-body p-3">
                    <div class="d-flex align-items-center">
                        <div class="me-3">
                            <i class="fas fa-lightbulb text-warning fa-2x"></i>
                        </div>
                        <div>
                            <strong>Pro Tip:</strong> After creating an event, you can add sections (stages) to it from the 
                            <a href="sections.php" class="text-primary">Sections page</a>.
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
// Set default date to today
document.addEventListener('DOMContentLoaded', function() {
    const today = new Date().toISOString().split('T')[0];
    const dateInput = document.querySelector('input[type="date"]');
    if (dateInput && !dateInput.value) {
        dateInput.value = today;
    }
});
</script>
</body>
</html>