<?php
session_start();
if(empty($_SESSION['logged_in'])||!in_array($_SESSION['role']??'',['admin','organiser','coc'])){header('Location: login.php');exit;}
require_once 'config/database.php';
if(session_status()===PHP_SESSION_NONE) session_start();

$car = ['id'=>'','car_number'=>'','driver_name'=>'','co_driver_name'=>'','team_name'=>'Walts Rally Team','car_make'=>'','car_model'=>'','class_category'=>'','engine_cc'=>'','nationality'=>'','seeding_number'=>'','device_id'=>'','status'=>'active','notes'=>''];
$editing = false;
$error = '';

// Load for edit
if (isset($_GET['id']) && intval($_GET['id'])) {
    $row = $pdo->prepare("SELECT * FROM cars WHERE id = ?");
    $row->execute([intval($_GET['id'])]);
    $found = $row->fetch(PDO::FETCH_ASSOC);
    if ($found) { $car = $found; $editing = true; }
}

// Handle save
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $car = [
        'id'             => intval($_POST['id'] ?? 0),
        'car_number'     => trim($_POST['car_number']),
        'driver_name'    => trim($_POST['driver_name']),
        'co_driver_name' => trim($_POST['co_driver_name'] ?? ''),
        'team_name'      => trim($_POST['team_name'] ?? ''),
        'car_make'       => trim($_POST['car_make'] ?? ''),
        'car_model'      => trim($_POST['car_model'] ?? ''),
        'class_category' => trim($_POST['class_category'] ?? ''),
        'engine_cc'      => $_POST['engine_cc'] ? intval($_POST['engine_cc']) : null,
        'nationality'    => trim($_POST['nationality'] ?? ''),
        'seeding_number' => $_POST['seeding_number'] ? intval($_POST['seeding_number']) : null,
        'device_id'      => $_POST['device_id'] ? intval($_POST['device_id']) : null,
        'status'         => $_POST['status'] ?? 'active',
        'notes'          => trim($_POST['notes'] ?? ''),
    ];

    if (empty($car['car_number'])) $error = 'Car number is required.';
    if (empty($car['driver_name'])) $error = 'Driver name is required.';

    // handle image upload
    $imgVal = null;
    if (isset($_FILES['car_image']) && $_FILES['car_image']['error'] === UPLOAD_ERR_OK) {
        $ext = strtolower(pathinfo($_FILES['car_image']['name'], PATHINFO_EXTENSION));
        if (in_array($ext, ['jpg','jpeg','png','gif','webp','svg'])) {
            $fname = 'car_' . time() . '_' . mt_rand(1000,9999) . '.' . $ext;
            if (move_uploaded_file($_FILES['car_image']['tmp_name'], __DIR__.'/uploads/cars/'.$fname)) {
                $imgVal = $fname;
            }
        }
    }

    if (!$error) {
        try {
            if ($car['id']) {
                $pdo->prepare("UPDATE cars SET car_number=?,driver_name=?,co_driver_name=?,team_name=?,car_make=?,car_model=?,class_category=?,engine_cc=?,nationality=?,seeding_number=?,device_id=?,status=?,notes=?,updated_at=NOW(),car_image=COALESCE(NULLIF(?,''),car_image) WHERE id=?")
                    ->execute([$car['car_number'],$car['driver_name'],$car['co_driver_name'],$car['team_name'],$car['car_make'],$car['car_model'],$car['class_category'],$car['engine_cc'],$car['nationality'],$car['seeding_number'],$car['device_id'],$car['status'],$car['notes'],$imgVal??'',$car['id']]);
            } else {
                $pdo->prepare("INSERT INTO cars (car_number,driver_name,co_driver_name,team_name,car_make,car_model,class_category,engine_cc,nationality,seeding_number,device_id,status,notes,car_image) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
                    ->execute([$car['car_number'],$car['driver_name'],$car['co_driver_name'],$car['team_name'],$car['car_make'],$car['car_model'],$car['class_category'],$car['engine_cc'],$car['nationality'],$car['seeding_number'],$car['device_id'],$car['status'],$car['notes'],$imgVal]);
            }
            header('Location: cars.php?msg=saved'); exit;
        } catch (PDOException $e) {
            $error = $e->getMessage();
        }
    }
}

// Available devices for linking
$devices = $pdo->query("SELECT id, vehicle_name, driver_name, imei FROM devices WHERE status='active' ORDER BY vehicle_name")->fetchAll(PDO::FETCH_ASSOC);

$classes = ['RC1','RC2','RC3','RC4','RC5','NAT1','NAT2','NAT3','Club1','Club2'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $editing ? 'Edit' : 'Add' ?> Car — Rally Hub</title><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;700;800&family=Barlow:wght@400;500;600&family=JetBrains+Mono:wght@500&display=swap" rel="stylesheet">
    <style>
        :root { --bg:#F4F1EA; --panel:#FFFFFF; --panel-2:#F7F3EC; --hairline:rgba(0,0,0,0.09); --amber:#D9831E; --green:#1E9E5A; --red:#D7263D; --mist:#6B7280; --text:#1F242B; }
        body { background-color:var(--bg); background-image:linear-gradient(rgba(0,0,0,0.025) 1px,transparent 1px),linear-gradient(90deg,rgba(0,0,0,0.025) 1px,transparent 1px); background-size:28px 28px; font-family:'Barlow',sans-serif; color:var(--text); min-height:100vh; padding:0; }
        .main-nav { background:var(--panel); border-bottom:1px solid var(--hairline); box-shadow:0 2px 12px rgba(0,0,0,0.06); padding:12px 20px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; }
        .logo { font-family:'Barlow Condensed',sans-serif; font-size:1.3rem; font-weight:800; text-transform:uppercase; color:var(--text); display:flex; align-items:center; gap:8px; }
        .logo i { color:var(--amber); }
        .nav-links { display:flex; gap:4px; flex-wrap:wrap; }
        .nav-links a { color:var(--mist); text-decoration:none; padding:8px 14px; font-family:'Barlow Condensed',sans-serif; font-weight:600; text-transform:uppercase; letter-spacing:0.06em; font-size:0.82rem; border-bottom:2px solid transparent; transition:all 0.2s; }
        .nav-links a:hover,.nav-links a.active { color:var(--amber); border-bottom-color:var(--amber); }
        .container { padding:24px 20px; max-width:820px; }
        .page-title { font-family:'Barlow Condensed',sans-serif; font-size:1.6rem; font-weight:800; text-transform:uppercase; margin-bottom:20px; }
        .page-title i { color:var(--amber); }
        .card { background:var(--panel); border:1px solid var(--hairline); border-radius:10px; box-shadow:0 4px 16px rgba(0,0,0,0.07); overflow:hidden; margin-bottom:16px; }
        .card-header { background:var(--panel-2); border-bottom:1px solid var(--hairline); padding:12px 18px; font-family:'Barlow Condensed',sans-serif; font-weight:700; text-transform:uppercase; letter-spacing:0.04em; }
        .card-header i { color:var(--amber); }
        .card-body { padding:20px; }
        .form-label { font-family:'Barlow Condensed',sans-serif; font-weight:700; text-transform:uppercase; letter-spacing:0.04em; font-size:0.78rem; color:var(--mist); margin-bottom:4px; }
        .form-control,.form-select { border:1px solid var(--hairline); border-radius:6px; padding:10px 12px; background:var(--panel-2); color:var(--text); font-family:'Barlow',sans-serif; transition:all 0.2s; }
        .form-control:focus,.form-select:focus { border-color:var(--amber); box-shadow:0 0 0 3px rgba(217,131,30,0.12); outline:none; background:#fff; }
        .btn-save { background:var(--amber); color:#fff; border:none; padding:12px 28px; border-radius:8px; font-family:'Barlow Condensed',sans-serif; font-weight:700; text-transform:uppercase; letter-spacing:0.05em; cursor:pointer; transition:all 0.2s; }
        .btn-save:hover { background:#b8691a; }
        .btn-cancel { background:var(--panel-2); color:var(--text); border:1px solid var(--hairline); padding:12px 20px; border-radius:8px; font-family:'Barlow Condensed',sans-serif; font-weight:700; text-transform:uppercase; letter-spacing:0.05em; text-decoration:none; }
        .alert-danger { background:#fde8e8; color:var(--red); border-radius:8px; padding:12px 16px; margin-bottom:16px; }

        /* Brand logo pill */
        .make-logo-pill { display:inline-flex; align-items:center; gap:7px; background:var(--panel-2); border:1px solid var(--hairline); border-radius:20px; padding:4px 12px 4px 5px; margin-bottom:7px; }
        .make-logo-pill svg { width:26px; height:26px; border-radius:50%; }
        .make-logo-pill span { font-family:'Barlow Condensed',sans-serif; font-weight:700; font-size:0.95rem; letter-spacing:.03em; color:var(--text); }
    </style>
</head>
<body>
<nav class="main-nav">
    <div class="logo"><img src="uploads/rallyhublogo.png" alt="Rally Hub" class="rh-logo" style="height:32px;width:auto;vertical-align:middle;background:#fff;border-radius:6px;padding:2px 6px;"></div>
    <div class="nav-links">
        <a href="index.php">Dashboard</a>
        <a href="cars.php" class="active">Cars/Crews</a>
        <a href="sections.php">Sections</a>
        <a href="events.php">Events</a>
        <a href="roadbook.php">Roadbook</a>
        <a href="results.php">Results</a>
    </div>
</nav>

<div class="container">
    <div class="page-title"><i class="fas fa-car-side"></i> <?= $editing ? 'Edit Car/Crew' : 'Register Car/Crew' ?></div>

    <?php if ($error): ?><div class="alert-danger"><i class="fas fa-exclamation-triangle me-2"></i><?= htmlspecialchars($error) ?></div><?php endif; ?>

    <form method="POST" enctype="multipart/form-data">
        <input type="hidden" name="id" value="<?= $car['id'] ?>">

        <div class="card">
            <div class="card-header"><i class="fas fa-id-card me-2"></i> Car Details</div>
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-md-3">
                        <label class="form-label">Car Number *</label>
                        <input type="text" name="car_number" class="form-control" value="<?= htmlspecialchars($car['car_number']) ?>" placeholder="e.g. 44" required>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">Class / Category</label>
                        <select name="class_category" class="form-select">
                            <option value="">— Select —</option>
                            <?php foreach ($classes as $cls): ?>
                            <option value="<?= $cls ?>" <?= $car['class_category']==$cls?'selected':'' ?>><?= $cls ?></option>
                            <?php endforeach; ?>
                            <option value="Other" <?= $car['class_category']=='Other'?'selected':'' ?>>Other</option>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">Make</label>
                        <div id="makeLogo" class="make-logo-pill" style="display:none">
                            <span id="makeLogoSvg"></span>
                            <span id="makeBrandName"></span>
                        </div>
                        <select name="car_make" id="carMakeSelect" class="form-select" onchange="updateMakeLogo(this.value)">
                            <option value="">— Select Make —</option>
                            <?php
                            $makes=['Subaru','Mitsubishi','Ford','Toyota','Volkswagen','Hyundai','Nissan','Honda','Peugeot','Renault'];
                            foreach($makes as $m) echo '<option value="'.htmlspecialchars($m).'"'.($car['car_make']==$m?' selected':'').'>'.htmlspecialchars($m).'</option>';
                            if($car['car_make']&&!in_array($car['car_make'],$makes)&&$car['car_make']!='')
                                echo '<option value="'.htmlspecialchars($car['car_make']).'" selected>'.htmlspecialchars($car['car_make']).'</option>';
                            echo '<option value="Other"'.($car['car_make']=='Other'?' selected':'').'>Other</option>';
                            ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">Model</label>
                        <input type="text" name="car_model" class="form-control" value="<?= htmlspecialchars($car['car_model']) ?>" placeholder="e.g. Impreza WRC">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">Engine (cc)</label>
                        <input type="number" name="engine_cc" class="form-control" value="<?= htmlspecialchars($car['engine_cc']) ?>" placeholder="e.g. 2000">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">Status</label>
                        <select name="status" class="form-select">
                            <option value="active" <?= $car['status']=='active'?'selected':'' ?>>Active</option>
                            <option value="inactive" <?= $car['status']=='inactive'?'selected':'' ?>>Inactive</option>
                            <option value="retired" <?= $car['status']=='retired'?'selected':'' ?>>Retired</option>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">Seeding #</label>
                        <input type="number" name="seeding_number" class="form-control" value="<?= htmlspecialchars($car['seeding_number']) ?>">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">GPS Tracker</label>
                        <select name="device_id" class="form-select">
                            <option value="">— None —</option>
                            <?php foreach ($devices as $dev): ?>
                            <option value="<?= $dev['id'] ?>" <?= $car['device_id']==$dev['id']?'selected':'' ?>><?= htmlspecialchars($dev['vehicle_name'] ?: $dev['driver_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><i class="fas fa-users me-2"></i> Crew</div>
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="form-label">Driver Name *</label>
                        <input type="text" name="driver_name" class="form-control" value="<?= htmlspecialchars($car['driver_name']) ?>" required>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Co-Driver</label>
                        <input type="text" name="co_driver_name" class="form-control" value="<?= htmlspecialchars($car['co_driver_name']) ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Nationality</label>
                        <input type="text" name="nationality" class="form-control" value="<?= htmlspecialchars($car['nationality']) ?>" placeholder="e.g. Ugandan">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Team Name</label>
                        <input type="text" name="team_name" class="form-control" value="<?= htmlspecialchars($car['team_name']) ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Notes</label>
                        <input type="text" name="notes" class="form-control" value="<?= htmlspecialchars($car['notes']) ?>" placeholder="Any additional notes...">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Car Logo / Image</label>
                        <?php if (!empty($car['car_image'])): ?><div style="margin-bottom:8px"><img src="uploads/cars/<?= htmlspecialchars($car['car_image']) ?>" style="height:48px;border-radius:6px;border:1px solid #ccc;"></div><?php endif; ?>
                        <input type="file" name="car_image" class="form-control" accept="image/*">
                        <small style="color:var(--mist);font-size:.72rem">JPG, PNG, SVG, WebP — replaces existing logo</small>
                    </div>
                </div>
            </div>
        </div>

        <div class="d-flex gap-3 align-items-center">
            <button type="submit" class="btn-save"><i class="fas fa-save me-2"></i> Save Car/Crew</button>
            <a href="cars.php" class="btn-cancel">Cancel</a>
        </div>
    </form>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
const BL = {
  'Subaru': '<svg viewBox="0 0 52 32" xmlns="http://www.w3.org/2000/svg"><ellipse cx="26" cy="16" rx="25" ry="15" fill="#003DA5" stroke="#6688AA" stroke-width="1.5"/><path d="M16,16 L17,12 L16,8 L20,9 L24,8 L23,12 L24,16 L20,15 Z" fill="#cce0f5"/><path d="M27,11 L27.6,9 L27,7 L29,7.6 L31,7 L30.4,9 L31,11 L29,10.4 Z" fill="#cce0f5"/><path d="M31,15 L31.6,13 L31,11 L33,11.6 L35,11 L34.4,13 L35,15 L33,14.4 Z" fill="#cce0f5"/><path d="M31,20 L31.6,18 L31,16 L33,16.6 L35,16 L34.4,18 L35,20 L33,19.4 Z" fill="#cce0f5"/><path d="M27,23 L27.6,21 L27,19 L29,19.6 L31,19 L30.4,21 L31,23 L29,22.4 Z" fill="#cce0f5"/><path d="M23,21 L23.6,19 L23,17 L25,17.6 L27,17 L26.4,19 L27,21 L25,20.4 Z" fill="#cce0f5"/></svg>',
  'Mitsubishi': '<svg viewBox="0 0 42 38" xmlns="http://www.w3.org/2000/svg"><polygon points="21,1 29,13 21,21 13,13" fill="#FF0000"/><polygon points="4,35 13,23 21,21 9,32" fill="#FF0000"/><polygon points="38,35 29,23 21,21 33,32" fill="#FF0000"/></svg>',
  'Skoda': '<svg viewBox="0 0 36 36" xmlns="http://www.w3.org/2000/svg"><circle cx="18" cy="18" r="16" fill="#1A5C38"/><path d="M27,18 L19.5,10 L21,14.5 C19,14 15,13.5 11,16 L13,18 L11,20 C15,22.5 19,22 21,21.5 L19.5,26 Z" fill="white"/></svg>',
  'Ford': '<svg viewBox="0 0 48 28" xmlns="http://www.w3.org/2000/svg"><ellipse cx="24" cy="14" rx="23" ry="13" fill="#003087"/><ellipse cx="24" cy="14" rx="18" ry="9.5" fill="none" stroke="white" stroke-width="1.8"/><text x="24" y="18" text-anchor="middle" font-family="Times New Roman,serif" font-style="italic" font-weight="bold" font-size="13" fill="white">Ford</text></svg>',
  'Toyota': '<svg viewBox="0 0 44 28" xmlns="http://www.w3.org/2000/svg"><ellipse cx="22" cy="14" rx="21" ry="13" fill="#CC0000"/><ellipse cx="22" cy="16" rx="7" ry="10" fill="none" stroke="white" stroke-width="2.2"/><ellipse cx="22" cy="16" rx="16" ry="7" fill="none" stroke="white" stroke-width="2.2"/><ellipse cx="22" cy="8" rx="6.5" ry="3" fill="none" stroke="white" stroke-width="2.2"/></svg>',
  'Volkswagen': '<svg viewBox="0 0 36 36" xmlns="http://www.w3.org/2000/svg"><circle cx="18" cy="18" r="17" fill="#003087"/><circle cx="18" cy="18" r="13" fill="none" stroke="white" stroke-width="1.5"/><text x="14" y="20" font-family="Arial,sans-serif" font-weight="bold" font-size="7" fill="white">V</text><text x="20" y="20" font-family="Arial,sans-serif" font-weight="bold" font-size="7" fill="white">W</text></svg>',
  'Hyundai': '<svg viewBox="0 0 36 36" xmlns="http://www.w3.org/2000/svg"><ellipse cx="18" cy="18" rx="17" ry="17" fill="#002C5F"/><text x="18" y="25" text-anchor="middle" font-family="Arial,sans-serif" font-weight="bold" font-style="italic" font-size="22" fill="white">H</text></svg>',
  'Nissan': '<svg viewBox="0 0 44 28" xmlns="http://www.w3.org/2000/svg"><ellipse cx="22" cy="14" rx="21" ry="13" fill="#C3002F"/><rect x="2" y="11" width="40" height="7" fill="white"/><ellipse cx="22" cy="14" rx="13" ry="7" fill="none" stroke="#C3002F" stroke-width="2.5"/><text x="22" y="16.5" text-anchor="middle" font-family="Arial,sans-serif" font-weight="bold" font-size="5.5" fill="#C3002F" letter-spacing="0.8">NISSAN</text></svg>',
  'Honda': '<svg viewBox="0 0 36 36" xmlns="http://www.w3.org/2000/svg"><circle cx="18" cy="18" r="17" fill="#CC0000"/><text x="18" y="25" text-anchor="middle" font-family="Arial,sans-serif" font-weight="bold" font-size="21" fill="white">H</text></svg>',
  'Peugeot': '<svg viewBox="0 0 36 36" xmlns="http://www.w3.org/2000/svg"><circle cx="18" cy="18" r="17" fill="#1A1A1A"/><polygon points="18,5 22,11 20,15 24,15 20,20 22,27 18,31 14,27 16,20 12,15 16,15 14,11" fill="white"/></svg>',
  'Renault': '<svg viewBox="0 0 36 36" xmlns="http://www.w3.org/2000/svg"><circle cx="18" cy="18" r="17" fill="#EFDF00"/><polygon points="18,5 24,12 21,15 26,18 21,21 24,24 18,31 12,24 15,21 10,18 15,15 12,12" fill="#1A1A1A"/></svg>',
  'Other': '<svg viewBox="0 0 36 36" xmlns="http://www.w3.org/2000/svg"><circle cx="18" cy="18" r="17" fill="#6B7280"/><text x="18" y="22" text-anchor="middle" font-family="Arial,sans-serif" font-size="10" font-weight="bold" fill="white">CAR</text></svg>'
};
function updateMakeLogo(m) {
  const wrap=document.getElementById('makeLogo'),
        svgEl=document.getElementById('makeLogoSvg'),
        nmEl=document.getElementById('makeBrandName');
  if(!m||!BL[m]){wrap.style.display='none';return;}
  svgEl.innerHTML=BL[m]; nmEl.textContent=m; wrap.style.display='inline-flex';
}
document.addEventListener('DOMContentLoaded',()=>{
  const s=document.getElementById('carMakeSelect');
  if(s&&s.value) updateMakeLogo(s.value);
});
</script>
</body>
</html>
