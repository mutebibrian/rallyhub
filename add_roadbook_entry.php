<?php
require_once __DIR__ . '/rh_guard.php'; rh_require_staff([], ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST');
require_once 'config/database.php';
if (session_status() === PHP_SESSION_NONE) session_start();

$sectionId = intval($_GET['section_id'] ?? 0);
if (!$sectionId) { header('Location: roadbook.php'); exit; }

$section = $pdo->prepare("SELECT s.*, e.event_name FROM rally_sections s LEFT JOIN rally_events e ON e.id=s.event_id WHERE s.id=?");
$section->execute([$sectionId]);
$section = $section->fetch(PDO::FETCH_ASSOC);
if (!$section) { header('Location: roadbook.php'); exit; }

// Get next entry number & suggested distances
$lastEntry = $pdo->prepare("SELECT MAX(entry_number) as max_num, MAX(cumulative_distance) as max_cum FROM roadbook_entries WHERE section_id=?");
$lastEntry->execute([$sectionId]);
$lastEntry = $lastEntry->fetch(PDO::FETCH_ASSOC);
$nextNum = ($lastEntry['max_num'] ?? 0) + 1;
$lastCum = floatval($lastEntry['max_cum'] ?? 0);

$entry = ['id'=>'','entry_number'=>$nextNum,'cumulative_distance'=>$lastCum,'partial_distance'=>0,'tulip_type'=>'straight','instruction'=>'','hazard_level'=>'none','note'=>''];
$editing = false;
$error = '';

if (isset($_GET['id']) && intval($_GET['id'])) {
    $stmt = $pdo->prepare("SELECT * FROM roadbook_entries WHERE id=? AND section_id=?");
    $stmt->execute([intval($_GET['id']), $sectionId]);
    $found = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($found) { $entry = $found; $editing = true; }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $entry = [
        'id'                   => intval($_POST['id'] ?? 0),
        'section_id'           => $sectionId,
        'entry_number'         => intval($_POST['entry_number']),
        'cumulative_distance'  => floatval($_POST['cumulative_distance']),
        'partial_distance'     => floatval($_POST['partial_distance']),
        'tulip_type'           => $_POST['tulip_type'] ?? 'straight',
        'instruction'          => trim($_POST['instruction'] ?? ''),
        'hazard_level'         => $_POST['hazard_level'] ?? 'none',
        'note'                 => trim($_POST['note'] ?? ''),
    ];

    if ($entry['entry_number'] <= 0) $error = 'Entry number is required.';

    if (!$error) {
        try {
            if ($entry['id']) {
                $pdo->prepare("UPDATE roadbook_entries SET entry_number=?,cumulative_distance=?,partial_distance=?,tulip_type=?,instruction=?,hazard_level=?,note=?,updated_at=NOW() WHERE id=?")
                    ->execute([$entry['entry_number'],$entry['cumulative_distance'],$entry['partial_distance'],$entry['tulip_type'],$entry['instruction'],$entry['hazard_level'],$entry['note'],$entry['id']]);
            } else {
                $pdo->prepare("INSERT INTO roadbook_entries (section_id,entry_number,cumulative_distance,partial_distance,tulip_type,instruction,hazard_level,note) VALUES (?,?,?,?,?,?,?,?)")
                    ->execute([$sectionId,$entry['entry_number'],$entry['cumulative_distance'],$entry['partial_distance'],$entry['tulip_type'],$entry['instruction'],$entry['hazard_level'],$entry['note']]);
            }
            $addAnother = isset($_POST['add_another']);
            header('Location: '.($addAnother?"add_roadbook_entry.php?section_id=$sectionId&msg=saved":"roadbook.php?section_id=$sectionId&msg=saved")); exit;
        } catch (PDOException $e) { $error = $e->getMessage(); }
    }
}

$tulipTypes = [
    'Direction' => [
        'straight'   => 'Straight',
        'l-slight'   => 'Slight Left',
        'l-easy'     => 'Easy Left',
        'l-medium'   => 'Medium Left',
        'l-sharp'    => 'Sharp Left',
        'l-hairpin'  => 'Hairpin Left',
        'r-slight'   => 'Slight Right',
        'r-easy'     => 'Easy Right',
        'r-medium'   => 'Medium Right',
        'r-sharp'    => 'Sharp Right',
        'r-hairpin'  => 'Hairpin Right',
    ],
    'Junctions' => [
        'crossroads' => 'Crossroads',
        't-junction' => 'T-Junction',
    ],
    'Warnings' => [
        'caution'    => 'Caution',
        'stop'       => 'STOP',
    ],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $editing?'Edit':'Add' ?> Roadbook Entry — Rally Hub</title><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;700;800&family=Barlow:wght@400;500;600&family=JetBrains+Mono:wght@500;700&display=swap" rel="stylesheet">
    <style>
        :root { --bg:#F4F1EA; --panel:#FFFFFF; --panel-2:#F7F3EC; --hairline:rgba(0,0,0,0.09); --amber:#D9831E; --green:#1E9E5A; --red:#D7263D; --mist:#6B7280; --text:#1F242B; }
        body { background-color:var(--bg); background-image:linear-gradient(rgba(0,0,0,0.025) 1px,transparent 1px),linear-gradient(90deg,rgba(0,0,0,0.025) 1px,transparent 1px); background-size:28px 28px; font-family:'Barlow',sans-serif; color:var(--text); min-height:100vh; }
        .main-nav { background:var(--panel); border-bottom:1px solid var(--hairline); box-shadow:0 2px 12px rgba(0,0,0,0.06); padding:12px 20px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; }
        .logo { font-family:'Barlow Condensed',sans-serif; font-size:1.3rem; font-weight:800; text-transform:uppercase; color:var(--text); display:flex; align-items:center; gap:8px; }
        .logo i { color:var(--amber); }
        .nav-links { display:flex; gap:4px; flex-wrap:wrap; }
        .nav-links a { color:var(--mist); text-decoration:none; padding:8px 14px; font-family:'Barlow Condensed',sans-serif; font-weight:600; text-transform:uppercase; letter-spacing:0.06em; font-size:0.82rem; border-bottom:2px solid transparent; transition:all 0.2s; }
        .nav-links a:hover,.nav-links a.active { color:var(--amber); border-bottom-color:var(--amber); }
        .container { padding:24px 20px; max-width:900px; }
        .page-title { font-family:'Barlow Condensed',sans-serif; font-size:1.5rem; font-weight:800; text-transform:uppercase; margin-bottom:4px; }
        .page-title i { color:var(--amber); }
        .stage-subtitle { color:var(--mist); font-size:0.9rem; margin-bottom:20px; }
        .card { background:var(--panel); border:1px solid var(--hairline); border-radius:10px; box-shadow:0 4px 16px rgba(0,0,0,0.07); overflow:hidden; margin-bottom:16px; }
        .card-header { background:var(--panel-2); border-bottom:1px solid var(--hairline); padding:12px 18px; font-family:'Barlow Condensed',sans-serif; font-weight:700; text-transform:uppercase; letter-spacing:0.04em; }
        .card-header i { color:var(--amber); }
        .card-body { padding:20px; }
        .form-label { font-family:'Barlow Condensed',sans-serif; font-weight:700; text-transform:uppercase; letter-spacing:0.04em; font-size:0.78rem; color:var(--mist); margin-bottom:4px; }
        .form-control,.form-select { border:1px solid var(--hairline); border-radius:6px; padding:10px 12px; background:var(--panel-2); color:var(--text); font-family:'Barlow',sans-serif; }
        .form-control:focus,.form-select:focus { border-color:var(--amber); box-shadow:0 0 0 3px rgba(217,131,30,0.12); outline:none; background:#fff; }
        .mono-input { font-family:'JetBrains Mono',monospace; }
        .btn-save { background:var(--amber); color:#fff; border:none; padding:11px 24px; border-radius:8px; font-family:'Barlow Condensed',sans-serif; font-weight:700; text-transform:uppercase; letter-spacing:0.05em; cursor:pointer; transition:all 0.2s; }
        .btn-save:hover { background:#b8691a; }
        .btn-next { background:var(--green); color:#fff; border:none; padding:11px 24px; border-radius:8px; font-family:'Barlow Condensed',sans-serif; font-weight:700; text-transform:uppercase; letter-spacing:0.05em; cursor:pointer; transition:all 0.2s; }
        .btn-next:hover { background:#167a46; }
        .btn-cancel { background:var(--panel-2); color:var(--text); border:1px solid var(--hairline); padding:11px 18px; border-radius:8px; font-family:'Barlow Condensed',sans-serif; font-weight:700; text-transform:uppercase; letter-spacing:0.05em; text-decoration:none; }
        .alert-danger { background:#fde8e8; color:var(--red); border-radius:8px; padding:12px 16px; margin-bottom:16px; }
        .alert-success { background:#d4edda; color:#155724; border-radius:8px; padding:12px 16px; margin-bottom:16px; }

        /* Tulip picker */
        .tulip-grid { display:flex; flex-wrap:wrap; gap:10px; }
        .tulip-item { position:relative; cursor:pointer; }
        .tulip-item input { position:absolute; opacity:0; width:0; height:0; }
        .tulip-item label { display:flex; flex-direction:column; align-items:center; gap:4px; padding:8px 10px; border:2px solid var(--hairline); border-radius:8px; cursor:pointer; background:var(--panel-2); transition:all 0.2s; font-family:'Barlow Condensed',sans-serif; font-size:0.7rem; font-weight:600; text-transform:uppercase; color:var(--mist); text-align:center; }
        .tulip-item input:checked + label { border-color:var(--amber); background:#FEF3E2; color:var(--amber); }
        .tulip-item label:hover { border-color:var(--amber); background:#FEF3E2; }
        .group-title { font-family:'Barlow Condensed',sans-serif; font-weight:700; text-transform:uppercase; font-size:0.78rem; color:var(--mist); letter-spacing:0.05em; margin:10px 0 6px; width:100%; }
    </style>
</head>
<body>
<nav class="main-nav">
    <div class="logo"><img src="uploads/rallyhublogo.png" alt="Rally Hub" class="rh-logo" style="height:32px;width:auto;vertical-align:middle;background:#fff;border-radius:6px;padding:2px 6px;"></div>
    <div class="nav-links">
        <a href="index.php">Dashboard</a>
        <a href="cars.php">Cars/Crews</a>
        <a href="sections.php">Sections</a>
        <a href="events.php">Events</a>
        <a href="roadbook.php?section_id=<?= $sectionId ?>" class="active">Roadbook</a>
        <a href="results.php">Results</a>
    </div>
</nav>

<div class="container">
    <div class="page-title"><i class="fas fa-book-open"></i> <?= $editing?'Edit':'Add' ?> Roadbook Entry</div>
    <div class="stage-subtitle"><i class="fas fa-road me-1"></i> <?= htmlspecialchars($section['section_code'].' — '.$section['section_name'].' ('.$section['event_name'].')') ?></div>

    <?php if ($error): ?><div class="alert-danger"><i class="fas fa-exclamation-triangle me-2"></i><?= htmlspecialchars($error) ?></div><?php endif; ?>
    <?php if (isset($_GET['msg'])&&$_GET['msg']==='saved'): ?><div class="alert-success"><i class="fas fa-check-circle me-2"></i> Saved! Add next entry below.</div><?php endif; ?>

    <form method="POST">
        <input type="hidden" name="id" value="<?= $entry['id'] ?>">

        <div class="row g-3 mb-2">
            <div class="col-md-2">
                <label class="form-label">Entry #</label>
                <input type="number" name="entry_number" class="form-control mono-input" value="<?= $entry['entry_number'] ?>" required>
            </div>
            <div class="col-md-3">
                <label class="form-label">Total Distance (km)</label>
                <input type="number" name="cumulative_distance" id="cumDist" class="form-control mono-input" step="0.001" value="<?= $entry['cumulative_distance'] ?>" oninput="calcPartial()">
            </div>
            <div class="col-md-3">
                <label class="form-label">Partial (km) — auto</label>
                <input type="number" name="partial_distance" id="partDist" class="form-control mono-input" step="0.001" value="<?= $entry['partial_distance'] ?>">
            </div>
            <div class="col-md-4">
                <label class="form-label">Hazard Level</label>
                <select name="hazard_level" class="form-select">
                    <option value="none" <?= $entry['hazard_level']==='none'?'selected':'' ?>>None</option>
                    <option value="caution" <?= $entry['hazard_level']==='caution'?'selected':'' ?>>⚠ Caution</option>
                    <option value="danger" <?= $entry['hazard_level']==='danger'?'selected':'' ?>>🔴 Danger</option>
                    <option value="extreme" <?= $entry['hazard_level']==='extreme'?'selected':'' ?>>💀 Extreme</option>
                </select>
            </div>
        </div>

        <div class="row g-3 mb-3">
            <div class="col-md-6">
                <label class="form-label">Instruction / Direction Note</label>
                <input type="text" name="instruction" class="form-control" value="<?= htmlspecialchars($entry['instruction']) ?>" placeholder="e.g. Turn left after bridge, road narrows">
            </div>
            <div class="col-md-6">
                <label class="form-label">Additional Note</label>
                <input type="text" name="note" class="form-control" value="<?= htmlspecialchars($entry['note']) ?>" placeholder="e.g. Soft verge on right, loose gravel">
            </div>
        </div>

        <div class="card">
            <div class="card-header"><i class="fas fa-arrows-alt me-2"></i> Select Tulip Symbol</div>
            <div class="card-body">
                <div class="tulip-grid">
                    <?php foreach ($tulipTypes as $groupName => $types): ?>
                    <div class="group-title"><?= $groupName ?></div>
                    <?php foreach ($types as $typeKey => $typeLabel): ?>
                    <div class="tulip-item">
                        <input type="radio" name="tulip_type" id="tulip_<?= $typeKey ?>" value="<?= $typeKey ?>" <?= $entry['tulip_type']===$typeKey?'checked':'' ?>>
                        <label for="tulip_<?= $typeKey ?>">
                            <?php
                            // Inline the SVG helper
                            $t = $typeKey; $size = 58; $cx = $cy = $size/2; $r = $size*0.35; $color='#D9831E'; $bg='#FDF8F0';
                            echo "<svg width='$size' height='$size' viewBox='0 0 $size $size' xmlns='http://www.w3.org/2000/svg'><circle cx='$cx' cy='$cy' r='".($size/2-2)."' fill='$bg' stroke='$color' stroke-width='2'/>";
                            switch ($t) {
                                case 'straight': echo "<line x1='$cx' y1='".($size*0.8)."' x2='$cx' y2='".($size*0.15)."' stroke='$color' stroke-width='4' stroke-linecap='round'/><polygon points='$cx,".($size*0.1)." ".($cx-6).",".($size*0.25)." ".($cx+6).",".($size*0.25)."' fill='$color'/>"; break;
                                case 'l-slight': case 'r-slight': $dir=str_starts_with($t,'l')?-1:1; echo "<path d='M $cx ".($size*0.82)." Q ".($cx+$dir*$size*0.22)." ".($size*0.5)." ".($cx+$dir*$size*0.3)." ".($size*0.18)."' stroke='$color' stroke-width='4' fill='none' stroke-linecap='round'/><circle cx='".($cx+$dir*$size*0.3)."' cy='".($size*0.18)."' r='4' fill='$color'/>"; break;
                                case 'l-easy': case 'r-easy': $dir=str_starts_with($t,'l')?-1:1; echo "<path d='M $cx ".($size*0.82)." Q ".($cx+$dir*$size*0.3)." ".($size*0.6)." ".($cx+$dir*$size*0.35)." ".($size*0.2)."' stroke='$color' stroke-width='4' fill='none' stroke-linecap='round'/><circle cx='".($cx+$dir*$size*0.35)."' cy='".($size*0.2)."' r='4' fill='$color'/>"; break;
                                case 'l-medium': case 'r-medium': $dir=str_starts_with($t,'l')?-1:1; echo "<path d='M $cx ".($size*0.82)." L $cx ".($size*0.5)." L ".($cx+$dir*$size*0.35)." ".($size*0.5)."' stroke='$color' stroke-width='4' fill='none' stroke-linecap='round' stroke-linejoin='round'/><circle cx='".($cx+$dir*$size*0.35)."' cy='".($size*0.5)."' r='4' fill='$color'/>"; break;
                                case 'l-sharp': case 'r-sharp': $dir=str_starts_with($t,'l')?-1:1; echo "<path d='M $cx ".($size*0.82)." L $cx ".($size*0.42)." L ".($cx+$dir*$size*0.32)." ".($size*0.22)."' stroke='$color' stroke-width='4' fill='none' stroke-linecap='round' stroke-linejoin='round'/><circle cx='".($cx+$dir*$size*0.32)."' cy='".($size*0.22)."' r='4' fill='$color'/>"; break;
                                case 'l-hairpin': case 'r-hairpin': $dir=str_starts_with($t,'l')?-1:1; echo "<path d='M $cx ".($size*0.82)." L $cx ".($size*0.32)." A ".($size*0.15)." ".($size*0.15)." 0 1 ".($dir==1?1:0)." ".($cx+$dir*$size*0.3)." ".($size*0.32)." L ".($cx+$dir*$size*0.3)." ".($size*0.82)."' stroke='$color' stroke-width='4' fill='none' stroke-linecap='round'/>"; break;
                                case 'crossroads': echo "<line x1='".($size*0.15)."' y1='$cy' x2='".($size*0.85)."' y2='$cy' stroke='$color' stroke-width='3' stroke-linecap='round'/><line x1='$cx' y1='".($size*0.85)."' x2='$cx' y2='".($size*0.15)."' stroke='$color' stroke-width='4' stroke-linecap='round'/><polygon points='$cx,".($size*0.1)." ".($cx-5).",".($size*0.24)." ".($cx+5).",".($size*0.24)."' fill='$color'/>"; break;
                                case 't-junction': echo "<line x1='".($size*0.15)."' y1='$cy' x2='".($size*0.85)."' y2='$cy' stroke='$color' stroke-width='3' stroke-linecap='round'/><line x1='$cx' y1='".($size*0.82)."' x2='$cx' y2='$cy' stroke='$color' stroke-width='4' stroke-linecap='round'/>"; break;
                                case 'caution': echo "<polygon points='$cx,".($size*0.15)." ".($size*0.85).",".($size*0.82)." ".($size*0.15).",".($size*0.82)."' fill='none' stroke='#E65C00' stroke-width='3'/><text x='$cx' y='".($size*0.62)."' text-anchor='middle' font-size='".($size*0.35)."' font-weight='bold' fill='#E65C00'>!</text>"; break;
                                case 'stop': echo "<rect x='".($size*0.15)."' y='".($size*0.3)."' width='".($size*0.7)."' height='".($size*0.4)."' rx='4' fill='#D7263D'/><text x='$cx' y='".($cy+5)."' text-anchor='middle' font-size='".($size*0.2)."' font-weight='bold' fill='white'>STOP</text>"; break;
                            }
                            echo "</svg>";
                            ?>
                            <?= $typeLabel ?>
                        </label>
                    </div>
                    <?php endforeach; ?>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <div class="d-flex gap-3 align-items-center flex-wrap">
            <button type="submit" class="btn-save"><i class="fas fa-save me-2"></i> Save Entry</button>
            <?php if (!$editing): ?>
            <button type="submit" name="add_another" value="1" class="btn-next"><i class="fas fa-forward me-2"></i> Save & Add Next</button>
            <?php endif; ?>
            <a href="roadbook.php?section_id=<?= $sectionId ?>" class="btn-cancel">Back to Roadbook</a>
        </div>
    </form>
</div>
<script>
const lastCum = <?= $lastCum ?>;
function calcPartial() {
    const cum = parseFloat(document.getElementById('cumDist').value) || 0;
    const partial = Math.max(0, cum - lastCum).toFixed(3);
    document.getElementById('partDist').value = partial;
}
</script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
