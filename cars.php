<?php
session_start();
if(empty($_SESSION['logged_in'])||!in_array($_SESSION['role']??'',['admin','organiser','coc'])){header('Location: login.php');exit;}
require_once 'config/database.php';
if(session_status()===PHP_SESSION_NONE) session_start();

// Handle delete
if (isset($_GET['delete']) && intval($_GET['delete'])) {
    try {
        $pdo->prepare("DELETE FROM cars WHERE id = ?")->execute([intval($_GET['delete'])]);
        header('Location: cars.php?msg=deleted'); exit;
    } catch (PDOException $e) {
        $error = $e->getMessage();
    }
}

$msg = $_GET['msg'] ?? '';

// Handle image upload
$imageField = '';
if (isset($_FILES['car_image']) && $_FILES['car_image']['error'] === UPLOAD_ERR_OK) {
    $ext = strtolower(pathinfo($_FILES['car_image']['name'], PATHINFO_EXTENSION));
    $allowed = ['jpg','jpeg','png','gif','webp','svg'];
    if (in_array($ext, $allowed)) {
        $fname = 'car_' . time() . '_' . mt_rand(1000,9999) . '.' . $ext;
        $dest  = __DIR__ . '/uploads/cars/' . $fname;
        if (move_uploaded_file($_FILES['car_image']['tmp_name'], $dest)) {
            $imageField = $fname;
        }
    }
}

// Handle save (add / edit)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_car'])) {
    $id       = intval($_POST['car_id'] ?? 0);
    $fields   = [
        'car_number'     => trim($_POST['car_number'] ?? ''),
        'driver_name'    => trim($_POST['driver_name'] ?? ''),
        'co_driver_name' => trim($_POST['co_driver_name'] ?? ''),
        'team_name'      => trim($_POST['team_name'] ?? ''),
        'car_make'       => trim($_POST['car_make'] ?? ''),
        'car_model'      => trim($_POST['car_model'] ?? ''),
        'class_category' => trim($_POST['class_category'] ?? ''),
        'nationality'    => trim($_POST['nationality'] ?? 'UG'),
        'seeding_number' => intval($_POST['seeding_number'] ?? 0) ?: null,
        'device_id'      => intval($_POST['device_id'] ?? 0) ?: null,
        'status'         => $_POST['status'] ?? 'active',
        'notes'          => trim($_POST['notes'] ?? ''),
    ];
    if ($imageField) $fields['car_image'] = $imageField;
    try {
        if ($id) {
            $sets = implode(', ', array_map(fn($k) => "$k=?", array_keys($fields)));
            $vals = array_values($fields);
            $vals[] = $id;
            $pdo->prepare("UPDATE cars SET $sets WHERE id=?")->execute($vals);
        } else {
            $keys = implode(', ', array_keys($fields));
            $phs  = implode(', ', array_fill(0, count($fields), '?'));
            $pdo->prepare("INSERT INTO cars ($keys) VALUES ($phs)")->execute(array_values($fields));
        }
        header('Location: cars.php?msg=saved'); exit;
    } catch (PDOException $e) {
        $error = $e->getMessage();
    }
}

// Fetch all cars
try {
    $cars = $pdo->query("
        SELECT c.*, d.vehicle_name as tracker_name
        FROM cars c
        LEFT JOIN devices d ON d.id = c.device_id
        ORDER BY c.car_number
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $cars = [];
    $error = $e->getMessage();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cars & Crews — Rally Hub</title><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;700;800&family=Barlow:wght@400;500;600&family=JetBrains+Mono:wght@500;600&display=swap" rel="stylesheet">
    <style>
        :root {
            --bg: #F4F1EA; --panel: #FFFFFF; --panel-2: #F7F3EC;
            --hairline: rgba(0,0,0,0.09); --amber: #D9831E;
            --green: #1E9E5A; --red: #D7263D; --mist: #6B7280; --text: #1F242B;
        }
        body { background-color: var(--bg); background-image: linear-gradient(rgba(0,0,0,0.025) 1px, transparent 1px), linear-gradient(90deg, rgba(0,0,0,0.025) 1px, transparent 1px); background-size: 28px 28px; font-family: 'Barlow', sans-serif; color: var(--text); min-height: 100vh; }
        .main-nav { background: var(--panel); border-bottom: 1px solid var(--hairline); box-shadow: 0 2px 12px rgba(0,0,0,0.06); padding: 12px 20px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; }
        .logo { font-family: 'Barlow Condensed', sans-serif; font-size: 1.3rem; font-weight: 800; text-transform: uppercase; color: var(--text); display: flex; align-items: center; gap: 8px; }
        .logo i { color: var(--amber); }
        .nav-links { display: flex; gap: 4px; flex-wrap: wrap; }
        .nav-links a { color: var(--mist); text-decoration: none; padding: 8px 14px; font-family: 'Barlow Condensed', sans-serif; font-weight: 600; text-transform: uppercase; letter-spacing: 0.06em; font-size: 0.82rem; border-bottom: 2px solid transparent; transition: all 0.2s; }
        .nav-links a:hover, .nav-links a.active { color: var(--amber); border-bottom-color: var(--amber); }
        .container-fluid { padding: 20px; }
        .page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; flex-wrap: wrap; gap: 12px; }
        .page-title { font-family: 'Barlow Condensed', sans-serif; font-size: 1.6rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.04em; }
        .page-title i { color: var(--amber); }
        .btn-add { background: var(--amber); color: #fff; border: none; padding: 10px 20px; border-radius: 8px; font-family: 'Barlow Condensed', sans-serif; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; text-decoration: none; display: inline-flex; align-items: center; gap: 8px; transition: all 0.2s; }
        .btn-add:hover { background: #b8691a; color: #fff; }
        .card { background: var(--panel); border: 1px solid var(--hairline); border-radius: 10px; box-shadow: 0 4px 16px rgba(0,0,0,0.07); overflow: hidden; }
        .card-header { background: var(--panel-2); border-bottom: 1px solid var(--hairline); padding: 12px 18px; font-family: 'Barlow Condensed', sans-serif; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; }
        .card-header i { color: var(--amber); }
        table { width: 100%; border-collapse: collapse; }
        thead th { background: var(--panel-2); color: var(--mist); font-family: 'Barlow Condensed', sans-serif; text-transform: uppercase; letter-spacing: 0.05em; font-size: 0.75rem; font-weight: 700; padding: 10px 14px; border-bottom: 2px solid var(--amber); text-align: left; }
        tbody td { padding: 12px 14px; border-bottom: 1px solid var(--hairline); vertical-align: middle; }
        tbody tr:hover td { background: rgba(217,131,30,0.04); }
        .car-number { font-family: 'JetBrains Mono', monospace; font-weight: 700; font-size: 1.1rem; color: var(--amber); }
        .class-badge { display: inline-block; background: var(--panel-2); border: 1px solid var(--hairline); border-radius: 20px; padding: 2px 10px; font-size: 0.75rem; font-family: 'Barlow Condensed', sans-serif; font-weight: 600; text-transform: uppercase; color: var(--mist); }
        .status-badge { display: inline-block; padding: 3px 10px; border-radius: 20px; font-size: 0.75rem; font-family: 'Barlow Condensed', sans-serif; font-weight: 600; text-transform: uppercase; }
        .status-active { background: #d4edda; color: var(--green); }
        .status-inactive { background: #f8f9fa; color: var(--mist); }
        .status-retired { background: #f8d7da; color: var(--red); }
        .action-btn { display: inline-flex; align-items: center; gap: 5px; padding: 5px 12px; border-radius: 6px; font-size: 0.8rem; font-weight: 600; text-decoration: none; transition: all 0.2s; border: none; cursor: pointer; }
        .btn-edit { background: var(--panel-2); color: var(--text); border: 1px solid var(--hairline); }
        .btn-edit:hover { background: #e8e3d5; color: var(--text); }
        .btn-roadbook { background: #e8f4ea; color: var(--green); border: 1px solid rgba(30,158,90,0.2); }
        .btn-roadbook:hover { background: #d0ecda; color: var(--green); }
        .btn-danger { background: #fde8e8; color: var(--red); border: 1px solid rgba(215,38,61,0.2); }
        .btn-danger:hover { background: #f8d0d0; color: var(--red); }
        .alert-success { background: #d4edda; color: #155724; border-radius: 8px; padding: 12px 16px; margin-bottom: 16px; border: 1px solid rgba(30,158,90,0.2); }
        .alert-danger { background: #fde8e8; color: var(--red); border-radius: 8px; padding: 12px 16px; margin-bottom: 16px; }
        .empty-state { text-align: center; padding: 60px 20px; color: var(--mist); }
        .empty-state i { font-size: 3rem; color: var(--amber); opacity: 0.5; margin-bottom: 16px; display: block; }
        .mono { font-family: 'JetBrains Mono', monospace; }
    
        .car-brand-icon { display:inline-block; width:22px; height:22px; vertical-align:middle; margin-right:6px; border-radius:50%; overflow:hidden; }
        .car-brand-icon svg { width:22px; height:22px; display:block; }
        .car-brand-inline { display:flex; align-items:center; gap:0; }
</style>
</head>
<body>
<nav class="main-nav">
    <div class="logo"><img src="uploads/rallyhublogo.png" alt="Rally Hub" class="rh-logo" style="height:32px;width:auto;vertical-align:middle;background:#fff;border-radius:6px;padding:2px 6px;"></div>
    <div class="nav-links"><a href="marshal_finish.php"><i class="fas fa-flag-checkered"></i> Marshal</a>
        <a href="index.php">Dashboard</a>
        <a href="cars.php" class="active">Cars/Crews</a>
        <a href="sections.php">Sections</a>
        <a href="events.php">Events</a>
        <a href="roadbook.php">Roadbook</a>
        <a href="results.php">Results</a>
        <a href="add_section.php">+ Add Stage</a>
    </div>
</nav>

<div class="container-fluid">
    <div class="page-header">
        <div class="page-title"><i class="fas fa-car-side"></i> Cars & Crews</div>
        <div style="display:flex;gap:8px;flex-wrap:wrap"><a href="whatsapp_numbers.php" class="btn-add" style="background:#1E9E5A"><i class="fab fa-whatsapp"></i> WhatsApp numbers</a><a href="add_car.php" class="btn-add"><i class="fas fa-plus"></i> Add Car/Crew</a></div>
    </div>

    <?php if ($msg === 'saved'): ?><div class="alert-success"><i class="fas fa-check-circle me-2"></i> Car saved successfully.</div><?php endif; ?>
    <?php if ($msg === 'deleted'): ?><div class="alert-success"><i class="fas fa-trash me-2"></i> Car removed.</div><?php endif; ?>
    <?php if (isset($error)): ?><div class="alert-danger"><i class="fas fa-exclamation-triangle me-2"></i> <?= htmlspecialchars($error) ?></div><?php endif; ?>

    <div class="card">
        <div class="card-header"><i class="fas fa-list me-2"></i> All Entries (<?= count($cars) ?>)</div>
        <?php if (empty($cars)): ?>
            <div class="empty-state">
                <i class="fas fa-car-side"></i>
                <p style="font-size:1.1rem; font-weight:600;">No cars registered yet</p>
                <a href="add_car.php" class="btn-add" style="display:inline-flex; margin-top:12px;"><i class="fas fa-plus"></i> Register First Car</a>
            </div>
        <?php else: ?>
        <div class="table-responsive">
            <table>
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Car</th>
                        <th>Driver</th>
                        <th>Co-Driver</th>
                        <th>Team</th>
                        <th>Class</th>
                        <th>Tracker</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($cars as $car): ?>
                    <tr>
                        <td><span class="car-number"><?= htmlspecialchars($car['car_number']) ?></span></td>
                        <td>
                            <span class="car-brand-inline"><?php
$_mk=htmlspecialchars($car['car_make']??'');
$_logos=['Subaru'=>'<svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="12" fill="#003DA5"/><circle cx="12" cy="6" r="2.5" fill="#fff"/><circle cx="7" cy="10" r="1.6" fill="#fff"/><circle cx="17" cy="10" r="1.6" fill="#fff"/><circle cx="7" cy="16" r="1.6" fill="#fff"/><circle cx="17" cy="16" r="1.6" fill="#fff"/><circle cx="12" cy="18" r="1.6" fill="#fff"/></svg>','Mitsubishi'=>'<svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="12" fill="#CC0000"/><polygon points="12,2 15,9 12,16 9,9" fill="#fff"/><polygon points="4,11 7,18 4,25 1,18" fill="#fff"/><polygon points="20,11 23,18 20,25 17,18" fill="#fff"/></svg>','Ford'=>'<svg viewBox="0 0 24 24"><ellipse cx="12" cy="12" rx="12" ry="12" fill="#003087"/><ellipse cx="12" cy="12" rx="9" ry="6" fill="none" stroke="#fff" stroke-width="1"/><text x="12" y="15" text-anchor="middle" font-family="Times New Roman,serif" font-style="italic" font-weight="bold" font-size="8" fill="#fff">Ford</text></svg>','Toyota'=>'<svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="12" fill="#CC0000"/><ellipse cx="12" cy="13" rx="3.5" ry="6" fill="none" stroke="#fff" stroke-width="1.5"/><ellipse cx="12" cy="13" rx="9" ry="4" fill="none" stroke="#fff" stroke-width="1.5"/><ellipse cx="12" cy="7" rx="3.5" ry="2" fill="none" stroke="#fff" stroke-width="1.5"/></svg>','Volkswagen'=>'<svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="12" fill="#003087"/><text x="12" y="16" text-anchor="middle" font-family="Arial" font-weight="bold" font-size="9" fill="#fff">VW</text></svg>','Hyundai'=>'<svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="12" fill="#002C5F"/><text x="12" y="17" text-anchor="middle" font-family="Arial" font-style="italic" font-weight="bold" font-size="13" fill="#fff">H</text></svg>','Nissan'=>'<svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="12" fill="#C3002F"/><rect x="2" y="10" width="20" height="5" fill="#fff"/><text x="12" y="14" text-anchor="middle" font-family="Arial" font-weight="bold" font-size="5" fill="#C3002F">NISSAN</text></svg>','Honda'=>'<svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="12" fill="#CC0000"/><text x="12" y="17" text-anchor="middle" font-family="Arial" font-weight="bold" font-size="14" fill="#fff">H</text></svg>'];
if(isset($_logos[$_mk])) echo '<span class="car-brand-icon" title="'.$_mk.'">'.$_logos[$_mk].'</span>';
?><strong><?= htmlspecialchars($car['car_make'] . ' ' . $car['car_model']) ?></strong></span>
                            <?php if ($car['engine_cc']): ?>
                                <br><small class="mono" style="color:var(--mist);"><?= $car['engine_cc'] ?>cc</small>
                            <?php endif; ?>
                        </td>
                        <td>
                            <strong><?= htmlspecialchars($car['driver_name']) ?></strong>
                            <?php if ($car['nationality']): ?>
                                <br><small style="color:var(--mist);"><?= htmlspecialchars($car['nationality']) ?></small>
                            <?php endif; ?>
                        </td>
                        <td><?= $car['co_driver_name'] ? htmlspecialchars($car['co_driver_name']) : '<span style="color:var(--mist)">—</span>' ?></td>
                        <td><?= htmlspecialchars($car['team_name'] ?? '—') ?></td>
                        <td><?= $car['class_category'] ? '<span class="class-badge">'.htmlspecialchars($car['class_category']).'</span>' : '—' ?></td>
                        <td><?= $car['tracker_name'] ? '<span style="color:var(--green);font-size:0.85rem;"><i class="fas fa-satellite-dish me-1"></i>'.htmlspecialchars($car['tracker_name']).'</span>' : '<span style="color:var(--mist);font-size:0.85rem;">None</span>' ?></td>
                        <td><span class="status-badge status-<?= $car['status'] ?>"><?= ucfirst($car['status']) ?></span></td>
                        <td style="white-space:nowrap;">
                            <a href="add_car.php?id=<?= $car['id'] ?>" class="action-btn btn-edit"><i class="fas fa-edit"></i> Edit</a>
                            <a href="cars.php?delete=<?= $car['id'] ?>" class="action-btn btn-danger" onclick="return confirm('Remove <?= htmlspecialchars(addslashes($car['driver_name'])) ?>?')"><i class="fas fa-trash"></i></a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
