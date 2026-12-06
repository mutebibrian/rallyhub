<?php
/**
 * results_entry.php — Rally branding (name, venue, dates, logos), driver details and manual stage times.
 *
 * Logos: three slots shown on the public results header —
 *   left  = rally / organiser logo   (rally_logo_<event>.<ext>,  rally_branding.logo_path)
 *   club  = organising club logo     (club_logo_<event>.<ext>,   rally_branding.club_logo_path)
 *   right = championship badge       (champ_logo_<event>.<ext>,  rally_branding.championship_logo_path)
 * Only real PNG / JPEG / WebP / GIF images up to 5 MB are accepted; the file name and extension
 * are set by the server from the image's actual type (never from the uploaded name).
 */
require_once 'config/database.php';
if (session_status() === PHP_SESSION_NONE) session_start();
if (empty($_SESSION['logged_in']) || !in_array($_SESSION['role'] ?? '', ['admin', 'organiser', 'coc'], true)) { header('Location: login.php'); exit; }
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
$CSRF = $_SESSION['csrf'];
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

/** Logos are shown at most ~80 px tall: keep them at 400 px tall (sharp on phones), so the results page loads fast. Needs PHP GD; otherwise the file is kept as uploaded. */
function rh_shrink_logo(string $path, int $maxH = 400): void {
    if (!function_exists('imagecreatetruecolor')) return;
    $info = @getimagesize($path); if (!$info || $info[1] <= $maxH) return;
    [$w, $hgt, $type] = $info;
    $src = match ($type) { IMAGETYPE_PNG => @imagecreatefrompng($path), IMAGETYPE_JPEG => @imagecreatefromjpeg($path),
                           IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false, default => false };   // GIF kept (may be animated)
    if (!$src) return;
    $nw = max(1, (int)round($w * $maxH / $hgt));
    $dst = imagecreatetruecolor($nw, $maxH);
    imagealphablending($dst, false); imagesavealpha($dst, true);
    imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $maxH, $w, $hgt);
    $tmp = $path . '.tmp';
    $ok = match ($type) { IMAGETYPE_PNG => imagepng($dst, $tmp, 9), IMAGETYPE_JPEG => imagejpeg($dst, $tmp, 88), IMAGETYPE_WEBP => imagewebp($dst, $tmp, 88), default => false };
    if ($ok && filesize($tmp) < filesize($path)) rename($tmp, $path); else @unlink($tmp);
}

// Branding table: make sure the columns used here exist
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS rally_branding (event_id INT PRIMARY KEY, championship_name VARCHAR(150) NULL, venue VARCHAR(150) NULL, date_range VARCHAR(100) NULL,
        primary_color VARCHAR(10) NULL, secondary_color VARCHAR(10) NULL, logo_path VARCHAR(150) NULL, championship_logo_path VARCHAR(150) NULL)");
    $have = $pdo->query("SHOW COLUMNS FROM rally_branding")->fetchAll(PDO::FETCH_COLUMN);
    foreach (['logo_path', 'championship_logo_path', 'club_logo_path'] as $c) if (!in_array($c, $have, true)) $pdo->exec("ALTER TABLE rally_branding ADD COLUMN `$c` VARCHAR(150) NULL");
} catch (Throwable $e) { error_log('[results_entry] branding schema: ' . $e->getMessage()); }
// Co-driver nationality (for the co-driver's flag on the results)
try {
    $carCols = $pdo->query("SHOW COLUMNS FROM cars")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('co_driver_nationality', $carCols, true)) $pdo->exec("ALTER TABLE cars ADD COLUMN co_driver_nationality VARCHAR(3) NULL");
} catch (Throwable $e) { error_log('[results_entry] cars schema: ' . $e->getMessage()); }

$SLOTS = [
    'left'  => ['col' => 'logo_path',              'prefix' => 'rally_logo_', 'title' => 'Rally logo',          'where' => 'Left of the header', 'hint' => 'Organiser / rally logo (e.g. FMU)'],
    'club'  => ['col' => 'club_logo_path',         'prefix' => 'club_logo_',  'title' => 'Organising club',     'where' => 'Next to the rally logo', 'hint' => 'Club running the rally (e.g. MOSAC)'],
    'right' => ['col' => 'championship_logo_path', 'prefix' => 'champ_logo_', 'title' => 'Championship badge',  'where' => 'Right of the header', 'hint' => 'Event badge (e.g. KCB NRC Round 8)'],
];
$UP = __DIR__ . '/uploads/';
$msg = ''; $msgOk = true;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $ajax = !empty($_POST['ajax']);
    if (!hash_equals($CSRF, (string)($_POST['csrf'] ?? ''))) { $msg = 'Form expired — reload the page and try again.'; $msgOk = false; }
    elseif ($action === 'update_driver') {
        // The entry list (cars) is what the results show; a tracker for the same car number is kept in step
        $car = trim((string)($_POST['car_number'] ?? ''));
        $nat = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', (string)($_POST['nationality'] ?? '')), 0, 3));
        $conat = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', (string)($_POST['co_nationality'] ?? '')), 0, 3));
        $co = trim((string)($_POST['co_driver'] ?? '')); $cls = trim((string)($_POST['class'] ?? '')); $model = trim((string)($_POST['car_model'] ?? ''));
        if ($car !== '') {
            $u = $pdo->prepare("UPDATE cars SET co_driver_name=?, class_category=?, car_model=?, nationality=?, co_driver_nationality=? WHERE car_number=? AND status='active'");
            $u->execute([$co, $cls, $model, $nat ?: null, $conat ?: null, $car]);
            if (!$u->rowCount()) {   // not in the entry list: a tracker only
                $pdo->prepare("UPDATE devices SET co_driver=?, class=?, car_model=?, nationality=? WHERE car_number=? AND status='active'")->execute([$co, $cls, $model, $nat, $car]);
            } else {
                $pdo->prepare("UPDATE devices SET co_driver=?, class=?, nationality=? WHERE car_number=? AND status='active'")->execute([$co, $cls, $nat, $car]);
            }
            $msg = 'Crew #' . $car . ' updated.';
        }
    } elseif ($action === 'save_time') {
        $total = (int)($_POST['minutes'] ?? 0) * 60 + (float)($_POST['seconds'] ?? 0);
        $status = in_array($_POST['status'] ?? '', ['classified', 'dnf', 'dns', 'dsq', 'notional'], true) ? $_POST['status'] : 'classified';
        $pdo->prepare("INSERT INTO results_manual (event_id,section_id,device_id,time_seconds,penalty_seconds,status,entered_by) VALUES (?,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE time_seconds=VALUES(time_seconds), penalty_seconds=VALUES(penalty_seconds), status=VALUES(status), entered_by=VALUES(entered_by)")
            ->execute([(int)$_POST['event_id'], (int)$_POST['section_id'], (int)$_POST['device_id'], $total, (int)($_POST['penalty'] ?? 0), $status, $_SESSION['name'] ?? 'admin']);
        $msg = 'Time saved.';
    } elseif ($action === 'save_branding') {
        $col = fn($v, $d) => preg_match('/^#[0-9a-fA-F]{6}$/', (string)$v) ? $v : $d;
        $pdo->prepare("INSERT INTO rally_branding (event_id,championship_name,venue,date_range,primary_color,secondary_color) VALUES (?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE championship_name=VALUES(championship_name), venue=VALUES(venue), date_range=VALUES(date_range), primary_color=VALUES(primary_color), secondary_color=VALUES(secondary_color)")
            ->execute([(int)$_POST['event_id'], trim((string)$_POST['championship_name']), trim((string)$_POST['venue']), trim((string)$_POST['date_range']), $col($_POST['primary_color'] ?? '', '#D9831E'), $col($_POST['secondary_color'] ?? '', '#1565C0')]);
        $msg = 'Rally details saved.';
    } elseif ($action === 'upload_logo' || $action === 'remove_logo') {
        $eid = (int)($_POST['event_id'] ?? 0);
        $slot = $SLOTS[(string)($_POST['slot'] ?? '')] ?? null;
        if (!$eid || !$slot) { $msg = 'Pick an event and a logo.'; $msgOk = false; }
        else {
            $old = glob($UP . $slot['prefix'] . $eid . '.*') ?: [];
            if ($action === 'remove_logo') {
                foreach ($old as $f) @unlink($f);
                $pdo->prepare("INSERT INTO rally_branding (event_id, `{$slot['col']}`) VALUES (?, NULL) ON DUPLICATE KEY UPDATE `{$slot['col']}` = NULL")->execute([$eid]);
                $msg = $slot['title'] . ' removed.';
            } else {
                $f = $_FILES['file'] ?? null;
                $types = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_WEBP => 'webp', IMAGETYPE_GIF => 'gif'];
                $info = ($f && $f['error'] === UPLOAD_ERR_OK && is_uploaded_file($f['tmp_name'])) ? @getimagesize($f['tmp_name']) : false;
                if (!$f || $f['error'] === UPLOAD_ERR_NO_FILE) { $msg = 'Choose an image first.'; $msgOk = false; }
                elseif (in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $f['size'] > 5 * 1024 * 1024) { $msg = 'That image is too big (5 MB at most).'; $msgOk = false; }
                elseif (!$info || !isset($types[$info[2]])) { $msg = 'That file is not a PNG, JPG, WebP or GIF image.'; $msgOk = false; }
                else {
                    if (!is_dir($UP)) mkdir($UP, 0755, true);
                    $name = $slot['prefix'] . $eid . '.' . $types[$info[2]];
                    foreach ($old as $o) if (basename($o) !== $name) @unlink($o);   // one file per slot
                    if (!move_uploaded_file($f['tmp_name'], $UP . $name)) { $msg = 'Could not save the file on the server (check the uploads folder can be written to).'; $msgOk = false; }
                    else {
                        @chmod($UP . $name, 0644);
                        rh_shrink_logo($UP . $name);   // a 2000-pixel poster would make the results page slow to load
                        $pdo->prepare("INSERT INTO rally_branding (event_id, `{$slot['col']}`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `{$slot['col']}` = VALUES(`{$slot['col']}`)")->execute([$eid, $name]);
                        $msg = $slot['title'] . ' uploaded.';
                    }
                }
            }
        }
    }
    if ($ajax) { header('Content-Type: application/json'); echo json_encode(['ok' => $msgOk, 'msg' => $msg]); exit; }
    $_SESSION['re_msg'] = [$msg, $msgOk];
    $eidBack = (int)($_POST['event_id'] ?? 0);
    header('Location: results_entry.php' . ($eidBack ? '?event_id=' . $eidBack : '') . (($_POST['anchor'] ?? '') === 'branding' ? '#branding' : ''));
    exit;
}
if (isset($_SESSION['re_msg'])) { [$msg, $msgOk] = $_SESSION['re_msg']; unset($_SESSION['re_msg']); }

$events = $pdo->query("SELECT id, event_name, event_date, location, status FROM rally_events ORDER BY event_date DESC, id DESC")->fetchAll(PDO::FETCH_ASSOC);
$eid = (int)($_GET['event_id'] ?? 0);
if (!$eid) { foreach ($events as $e) if (($e['status'] ?? '') === 'active') { $eid = (int)$e['id']; break; } }
if (!$eid && $events) $eid = (int)$events[0]['id'];
$event = []; foreach ($events as $e) if ((int)$e['id'] === $eid) $event = $e;
$sections = $pdo->prepare("SELECT * FROM rally_sections WHERE event_id=? AND COALESCE(status,'') <> 'cancelled' ORDER BY day_number, sort_order, section_code");
try { $sections->execute([$eid]); $sections = $sections->fetchAll(PDO::FETCH_ASSOC); }
catch (Throwable $e) { $sections = $pdo->prepare("SELECT * FROM rally_sections WHERE event_id=? ORDER BY day_number, section_code"); $sections->execute([$eid]); $sections = $sections->fetchAll(PDO::FETCH_ASSOC); }
$devices = $pdo->query("SELECT * FROM devices WHERE status='active' ORDER BY CAST(car_number AS UNSIGNED), car_number")->fetchAll(PDO::FETCH_ASSOC);
// Crews to edit: the entry list (every entered car), plus any tracker whose car is not in it
$crews = [];
try {
    foreach ($pdo->query("SELECT car_number, driver_name, co_driver_name AS co_driver, class_category AS class, car_make, car_model, nationality, co_driver_nationality AS co_nationality, seeding_number FROM cars WHERE status='active' ORDER BY COALESCE(NULLIF(seeding_number,0),9999), CAST(car_number AS UNSIGNED)")->fetchAll(PDO::FETCH_ASSOC) as $c) $crews[(string)$c['car_number']] = $c;
} catch (Throwable $e) { error_log('[results_entry] crews: ' . $e->getMessage()); }
foreach ($devices as $d) if (!isset($crews[(string)$d['car_number']])) $crews[(string)$d['car_number']] = ['car_number' => $d['car_number'], 'driver_name' => $d['driver_name'], 'co_driver' => $d['co_driver'] ?? '', 'class' => $d['class'] ?? '', 'car_make' => '', 'car_model' => $d['car_model'] ?? $d['vehicle_name'] ?? '', 'nationality' => $d['nationality'] ?? '', 'co_nationality' => ''];
$brand = $pdo->prepare("SELECT * FROM rally_branding WHERE event_id=?"); $brand->execute([$eid]); $brand = $brand->fetch(PDO::FETCH_ASSOC) ?: [];
$existing = [];
if ($sections) {
    $sids = array_column($sections, 'id'); $in = implode(',', array_fill(0, count($sids), '?'));
    try { $res = $pdo->prepare("SELECT * FROM results_manual WHERE event_id=? AND section_id IN ($in)"); $res->execute(array_merge([$eid], $sids));
          foreach ($res->fetchAll(PDO::FETCH_ASSOC) as $r) $existing[$r['section_id']][$r['device_id']] = $r; } catch (Throwable $e) {}
}
// Current logo of each slot (what the public page shows), with a version so a new upload shows at once
$logo = [];
foreach ($SLOTS as $k => $s) {
    $cands = array_merge([$brand[$s['col']] ?? ''], array_map(fn($x) => $s['prefix'] . $eid . '.' . $x, ['png', 'jpg', 'jpeg', 'webp', 'gif']));
    if ($k === 'club' && stripos((string)($event['event_name'] ?? ''), 'MOSAC') !== false) $cands[] = 'club_logo_mosac.png';
    $logo[$k] = null;
    foreach ($cands as $c) if ($c && preg_match('/^[A-Za-z0-9._-]+$/', $c) && is_file($UP . $c)) { $logo[$k] = 'uploads/' . rawurlencode($c) . '?v=' . filemtime($UP . $c); $logo[$k . '_own'] = $c !== 'club_logo_mosac.png'; break; }
}
$champName = $brand['championship_name'] ?? 'Uganda National Rally Championship';
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>Results Entry — Rally Hub</title><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@700;800;900&family=Barlow:wght@400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
<style>
:root{--amber:#D9831E;--green:#1E9E5A;--red:#D7263D;--blue:#1565C0;--bg:#F0EDE6;--surface:#fff;--dark:#111318;--mist:#6B7280;--border:rgba(0,0,0,0.1);}
*{box-sizing:border-box;margin:0;padding:0;}
body{background:var(--bg);font-family:Barlow,sans-serif;color:var(--dark);}
.topbar{background:var(--dark);display:flex;align-items:center;padding:0 20px;height:52px;gap:16px;overflow-x:auto}
.tnav a{color:rgba(255,255,255,0.6);text-decoration:none;padding:0 10px;font-family:"Barlow Condensed",sans-serif;font-weight:700;font-size:0.8rem;text-transform:uppercase;white-space:nowrap}
.tnav a:hover{color:#fff;}
.main{max-width:1200px;margin:0 auto;padding:20px 16px;}
.card{background:var(--surface);border-radius:12px;padding:20px;margin-bottom:20px;box-shadow:0 2px 8px rgba(0,0,0,0.06);}
.card-title{font-family:"Barlow Condensed",sans-serif;font-weight:800;text-transform:uppercase;font-size:1rem;margin-bottom:4px;}
.card-title i{color:var(--amber);margin-right:6px;}
.card-sub{color:var(--mist);font-size:.85rem;margin-bottom:16px}
.form-row{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:10px;margin-bottom:12px;}
.fg label{display:block;font-family:"Barlow Condensed",sans-serif;font-weight:700;text-transform:uppercase;font-size:0.7rem;color:var(--mist);margin-bottom:4px;}
.fg input,.fg select{width:100%;border:1px solid var(--border);border-radius:6px;padding:8px 10px;font-family:Barlow,sans-serif;font-size:0.9rem;background:#fafaf8;}
.fg input[type=color]{height:38px;padding:3px}
.btn{padding:8px 16px;border-radius:6px;border:none;font-family:"Barlow Condensed",sans-serif;font-weight:800;text-transform:uppercase;cursor:pointer;font-size:0.82rem;text-decoration:none;display:inline-flex;align-items:center;gap:6px}
.btn-amber{background:var(--amber);color:#fff;}.btn-green{background:var(--green);color:#fff;}.btn-blue{background:var(--blue);color:#fff;}
.btn-ghost{background:none;border:1px solid var(--border);color:var(--mist)}
.msg{padding:10px 16px;border-radius:8px;margin-bottom:16px;font-weight:600;font-size:0.9rem;border:1px solid}
.msg.ok{background:#e8f5ee;border-color:#1E9E5A;color:#16794a}.msg.err{background:#fdecee;border-color:var(--red);color:var(--red)}
.ev-sel{display:flex;align-items:center;gap:12px;margin-bottom:20px;flex-wrap:wrap;}
.ev-sel select{border:1px solid var(--border);border-radius:6px;padding:8px 12px;font-family:Barlow,sans-serif;font-size:0.9rem;max-width:100%}
/* header preview: same layout as the public page */
.preview{border:1px solid var(--border);border-radius:10px;overflow:hidden;margin-bottom:18px}
.preview .pl{font-family:"Barlow Condensed",sans-serif;font-weight:700;font-size:.68rem;text-transform:uppercase;letter-spacing:.06em;color:var(--mist);background:#f7f4ef;padding:5px 12px}
.ph{display:flex;align-items:center;justify-content:space-between;gap:14px;padding:12px 16px;background:#fff;border-bottom:3px solid #6CB33F;flex-wrap:wrap}
.ph .l{display:flex;align-items:center;gap:10px}.ph img{height:52px;object-fit:contain;display:block}
.ph .l img+img{height:44px;padding-left:10px;border-left:1px solid #ddd}
.ph .c{text-align:center;flex:1;min-width:180px}
.ph .cn{font-family:"Barlow Condensed",sans-serif;font-weight:700;font-size:11px;text-transform:uppercase;letter-spacing:2px;color:#3b7d1e}
.ph .en{font-family:"Barlow Condensed",sans-serif;font-weight:900;font-size:22px;text-transform:uppercase;line-height:1.1}
.ph .es{font-size:12px;color:var(--mist)}
.ph .empty{width:52px;height:52px;border:1px dashed #ccc;border-radius:6px;display:flex;align-items:center;justify-content:center;color:#bbb;font-size:.7rem}
/* logo slots */
.slots{display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:14px}
.slot{border:2px dashed #d6d0c4;border-radius:12px;padding:14px;text-align:center;background:#fcfbf8;transition:border-color .15s,background .15s;position:relative}
.slot.drag{border-color:var(--green);background:#eef8f2}
.slot h4{font-family:"Barlow Condensed",sans-serif;font-weight:800;text-transform:uppercase;font-size:.9rem}
.slot .where{font-size:.75rem;color:var(--mist);margin-bottom:10px}
.slot .img{height:110px;display:flex;align-items:center;justify-content:center;margin-bottom:10px;background:#fff;border-radius:8px;border:1px solid #eee}
.slot .img img{max-height:96px;max-width:90%;object-fit:contain}
.slot .img .none{color:#b9b2a5;font-size:.8rem}
.slot .acts{display:flex;gap:8px;justify-content:center;flex-wrap:wrap}
.slot input[type=file]{display:none}
.slot .busy{position:absolute;inset:0;background:rgba(255,255,255,.8);display:none;align-items:center;justify-content:center;border-radius:10px;font-weight:600;color:var(--green)}
.slot.loading .busy{display:flex}
.slot .note{font-size:.72rem;color:var(--mist);margin-top:8px}
.dtable{width:100%;border-collapse:collapse;}
.dtable th{background:#f7f4ef;padding:8px 10px;font-family:"Barlow Condensed",sans-serif;font-weight:700;text-transform:uppercase;font-size:0.68rem;color:var(--mist);text-align:left;border-bottom:2px solid var(--border);}
.dtable td{padding:7px 10px;border-bottom:1px solid var(--border);font-size:0.83rem;vertical-align:middle;}
.dtable input,.dtable select{border:1px solid var(--border);border-radius:5px;padding:5px;font-size:.82rem}
.sec-card{background:var(--surface);border:1px solid var(--border);border-radius:10px;overflow:hidden;margin-bottom:16px;box-shadow:0 1px 4px rgba(0,0,0,0.05);}
.sec-hdr{background:var(--dark);color:#fff;padding:9px 16px;display:flex;align-items:center;justify-content:space-between;}
.sec-code{font-family:"Barlow Condensed",sans-serif;font-weight:900;font-size:1.1rem;color:var(--amber);margin-right:8px;}
.sec-name{font-family:"Barlow Condensed",sans-serif;font-weight:700;font-size:0.88rem;}
.ti{display:flex;align-items:center;gap:4px;}.ti input{width:58px;text-align:center}
.saved{font-family:"Barlow Condensed",sans-serif;font-weight:800;color:var(--green);font-size:0.95rem;margin-left:6px;}
details>summary{cursor:pointer;list-style:none}details>summary::-webkit-details-marker{display:none}
</style>
</head>
<body>
<nav class="topbar">
<a href="index.php"><img src="uploads/rallyhublogo.png" alt="Rally Hub" style="height:32px;width:auto;vertical-align:middle;background:#fff;border-radius:6px;padding:2px 6px;"></a>
<div class="tnav"><a href="index.php">Dashboard</a><a href="results_entry.php">Results Entry</a><a href="admin_results.php?event_id=<?= $eid ?>">Results &amp; Penalties</a><a href="results_public.php?event_id=<?= $eid ?>" target="_blank">Public View</a></div>
</nav>
<div class="main">
<?php if ($msg): ?><div class="msg <?= $msgOk ? 'ok' : 'err' ?>" id="msg"><i class="fas <?= $msgOk ? 'fa-check-circle' : 'fa-exclamation-circle' ?>"></i> <?= h($msg) ?></div><?php else: ?><div class="msg ok" id="msg" style="display:none"></div><?php endif; ?>
<div class="ev-sel">
<form method="GET" style="display:flex;align-items:center;gap:8px">
<span style="font-family:'Barlow Condensed',sans-serif;font-weight:700;font-size:0.8rem;text-transform:uppercase;color:var(--mist)">Event:</span>
<select name="event_id" onchange="this.form.submit()">
<?php foreach ($events as $ev): ?><option value="<?= (int)$ev['id'] ?>" <?= (int)$ev['id'] === $eid ? 'selected' : '' ?>><?= h($ev['event_name']) ?></option><?php endforeach; ?>
</select>
</form>
<a href="results_public.php?event_id=<?= $eid ?>" class="btn btn-blue" target="_blank"><i class="fas fa-eye"></i> View public results</a>
</div>

<div class="card" id="branding">
<div class="card-title"><i class="fas fa-image"></i>Logos on the results page</div>
<div class="card-sub">Click a box (or drag an image onto it) — it uploads straight away and is resized automatically so the results page stays fast. PNG with a transparent background looks best; JPG, WebP and GIF also work (5 MB at most).</div>

<div class="preview">
  <div class="pl">Preview — how the public results header looks</div>
  <div class="ph">
    <div class="l">
      <?php if ($logo['left']): ?><img src="<?= h($logo['left']) ?>" alt=""><?php else: ?><div class="empty">Rally</div><?php endif; ?>
      <?php if ($logo['club']): ?><img src="<?= h($logo['club']) ?>" alt=""><?php endif; ?>
    </div>
    <div class="c"><div class="cn"><?= h($champName) ?></div><div class="en"><?= h($event['event_name'] ?? '') ?></div><div class="es"><?= h(($brand['venue'] ?? '') ?: ($event['location'] ?? '')) ?><?= ' · ' . h(!empty($brand['date_range']) ? $brand['date_range'] : (!empty($event['event_date']) ? date('d M Y', strtotime($event['event_date'])) : '')) ?></div></div>
    <div><?php if ($logo['right']): ?><img src="<?= h($logo['right']) ?>" alt=""><?php else: ?><div class="empty">Badge</div><?php endif; ?></div>
  </div>
</div>

<div class="slots">
<?php foreach ($SLOTS as $k => $s): ?>
  <form class="slot" method="POST" enctype="multipart/form-data" data-slot="<?= $k ?>">
    <input type="hidden" name="csrf" value="<?= $CSRF ?>"><input type="hidden" name="action" value="upload_logo"><input type="hidden" name="event_id" value="<?= $eid ?>">
    <input type="hidden" name="slot" value="<?= $k ?>"><input type="hidden" name="anchor" value="branding">
    <h4><?= h($s['title']) ?></h4>
    <div class="where"><?= h($s['where']) ?> · <?= h($s['hint']) ?></div>
    <div class="img"><?php if ($logo[$k]): ?><img src="<?= h($logo[$k]) ?>" alt=""><?php else: ?><span class="none"><i class="fas fa-cloud-upload-alt" style="font-size:1.6rem;display:block;margin-bottom:4px"></i>No logo yet</span><?php endif; ?></div>
    <input type="file" name="file" accept="image/png,image/jpeg,image/webp,image/gif">
    <div class="acts">
      <button type="button" class="btn btn-green pick"><i class="fas fa-upload"></i> <?= $logo[$k] ? 'Replace' : 'Choose image' ?></button>
      <?php if ($logo[$k] && !empty($logo[$k . '_own'])): ?><button type="button" class="btn btn-ghost remove"><i class="fas fa-trash"></i> Remove</button><?php endif; ?>
    </div>
    <?php if ($k === 'club' && $logo['club'] && empty($logo['club_own'])): ?><div class="note">Showing the built-in MOSAC logo. Upload to use another club's logo.</div><?php endif; ?>
    <div class="busy"><i class="fas fa-spinner fa-spin"></i>&nbsp; Uploading…</div>
  </form>
<?php endforeach; ?>
</div>

<details style="margin-top:18px" <?= empty($brand) ? 'open' : '' ?>>
<summary class="btn btn-ghost"><i class="fas fa-pen"></i> Championship name, venue, dates &amp; colours</summary>
<form method="POST" style="margin-top:12px">
<input type="hidden" name="csrf" value="<?= $CSRF ?>"><input type="hidden" name="action" value="save_branding"><input type="hidden" name="event_id" value="<?= $eid ?>"><input type="hidden" name="anchor" value="branding">
<div class="form-row">
<div class="fg"><label>Championship name</label><input type="text" name="championship_name" value="<?= h($champName) ?>"></div>
<div class="fg"><label>Venue</label><input type="text" name="venue" value="<?= h($brand['venue'] ?? ($event['location'] ?? '')) ?>"></div>
<div class="fg"><label>Dates shown</label><input type="text" name="date_range" placeholder="11–12 December 2026" value="<?= h($brand['date_range'] ?? '') ?>"></div>
<div class="fg"><label>Primary colour</label><input type="color" name="primary_color" value="<?= h($brand['primary_color'] ?? '#D9831E') ?>"></div>
<div class="fg"><label>Secondary colour</label><input type="color" name="secondary_color" value="<?= h($brand['secondary_color'] ?? '#1565C0') ?>"></div>
</div>
<button type="submit" class="btn btn-amber"><i class="fas fa-save"></i> Save</button>
</form>
</details>
</div>

<div class="card">
<div class="card-title"><i class="fas fa-users"></i>Driver classes &amp; info</div>
<div class="card-sub">Every crew in the entry list. Nationality is a 2-letter country code (UG, KE, RW, TZ, GB, DE…) and sets the flag shown on the results.</div>
<div style="overflow-x:auto">
<table class="dtable">
<thead><tr><th>#</th><th>Driver</th><th>Nat.</th><th>Co-driver</th><th>Co-driver nat.</th><th>Class</th><th>Car model</th><th></th></tr></thead>
<tbody>
<?php foreach ($crews as $d): ?>
<tr><form method="POST">
<input type="hidden" name="csrf" value="<?= $CSRF ?>"><input type="hidden" name="action" value="update_driver"><input type="hidden" name="car_number" value="<?= h($d['car_number']) ?>"><input type="hidden" name="event_id" value="<?= $eid ?>">
<td><strong><?= h($d['car_number']) ?></strong></td>
<td><?= h($d['driver_name']) ?></td>
<td><input type="text" name="nationality" value="<?= h(($d['nationality'] ?? '') ?: 'UG') ?>" maxlength="3" style="width:46px;text-transform:uppercase" aria-label="Driver nationality"></td>
<td><input type="text" name="co_driver" value="<?= h($d['co_driver'] ?? '') ?>" style="width:150px" aria-label="Co-driver"></td>
<td><input type="text" name="co_nationality" value="<?= h($d['co_nationality'] ?? '') ?>" maxlength="3" placeholder="<?= h(($d['nationality'] ?? '') ?: 'UG') ?>" style="width:46px;text-transform:uppercase" aria-label="Co-driver nationality" title="Empty = same as the driver"></td>
<td><input type="text" name="class" value="<?= h($d['class'] ?? '') ?>" list="classList" style="width:70px" aria-label="Class"></td>
<td><?php if (!empty($d['car_make'])): ?><span style="font-size:.78rem;color:#6b7280"><?= h($d['car_make']) ?></span> <?php endif; ?><input type="text" name="car_model" value="<?= h($d['car_model'] ?? '') ?>" style="width:140px" aria-label="Car model"></td>
<td><button type="submit" class="btn btn-amber" style="padding:4px 10px;font-size:0.72rem">Save</button></td>
</form></tr>
<?php endforeach; ?>
</tbody>
</table>
<datalist id="classList"><?php foreach (['SPV', 'N', '2WD', 'RC2', 'RC4', '4WD', 'S', 'CRC'] as $c): ?><option value="<?= $c ?>"><?php endforeach; ?></datalist>
</div>
</div>

<div class="card-title" style="font-size:1.05rem;margin-bottom:12px"><i class="fas fa-stopwatch"></i> Stage time entry (manual)</div>
<?php foreach ($sections as $sec): ?>
<details class="sec-card">
<summary class="sec-hdr">
<div><span class="sec-code"><?= h($sec['section_code'] ?? 'SS') ?></span><span class="sec-name"><?= h($sec['section_name']) ?></span></div>
<div style="font-size:0.78rem;opacity:0.7">Leg <?= (int)($sec['day_number'] ?? 1) ?> &middot; <?= number_format((float)$sec['distance_km'], 2) ?> km &middot; <?= count($existing[$sec['id']] ?? []) ?> times <i class="fas fa-chevron-down" style="margin-left:6px"></i></div>
</summary>
<div style="overflow-x:auto">
<table class="dtable">
<thead><tr><th>#</th><th>Driver</th><th>Class</th><th>Time (MM : SS.s)</th><th>Penalty (s)</th><th>Status</th><th>Save</th></tr></thead>
<tbody>
<?php foreach ($devices as $d): $r = $existing[$sec['id']][$d['id']] ?? null; $sm = $r ? floor($r['time_seconds'] / 60) : 0; $ss = $r ? fmod($r['time_seconds'], 60) : 0; ?>
<tr><form method="POST">
<input type="hidden" name="csrf" value="<?= $CSRF ?>"><input type="hidden" name="action" value="save_time"><input type="hidden" name="event_id" value="<?= $eid ?>">
<input type="hidden" name="section_id" value="<?= (int)$sec['id'] ?>"><input type="hidden" name="device_id" value="<?= (int)$d['id'] ?>">
<td><strong>#<?= h($d['car_number']) ?></strong></td>
<td style="font-size:0.82rem"><?= h($d['driver_name']) ?></td>
<td><?= h($d['class'] ?? '') ?></td>
<td><div class="ti"><input type="number" name="minutes" value="<?= $sm ?>" min="0" max="99"><span style="font-weight:700;color:var(--mist)">:</span><input type="number" name="seconds" value="<?= number_format($ss, 1) ?>" min="0" max="59.9" step="0.1">
<?php if ($r): ?><span class="saved"><?= floor($r['time_seconds'] / 60) . ':' . str_pad(number_format(fmod($r['time_seconds'], 60), 1), 4, '0', STR_PAD_LEFT) ?></span><?php endif; ?></div></td>
<td><input type="number" name="penalty" value="<?= (int)($r['penalty_seconds'] ?? 0) ?>" min="0" style="width:58px;text-align:center"></td>
<td><select name="status"><?php foreach (['classified' => 'Classified', 'dnf' => 'DNF', 'dns' => 'DNS', 'dsq' => 'DSQ', 'notional' => 'Notional'] as $v => $t): ?><option value="<?= $v ?>" <?= ($r['status'] ?? 'classified') === $v ? 'selected' : '' ?>><?= $t ?></option><?php endforeach; ?></select></td>
<td><button type="submit" class="btn btn-green" style="padding:5px 12px"><i class="fas fa-save"></i></button></td>
</form></tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
</details>
<?php endforeach; ?>
</div>
<script>
// Logo boxes: click or drop an image -> uploads at once, then the page refreshes to show it
document.querySelectorAll('form.slot').forEach(function (f) {
  var input = f.querySelector('input[type=file]');
  function send(action) {
    var fd = new FormData(f); fd.set('action', action); fd.set('ajax', '1');
    if (action === 'remove_logo') fd.delete('file');
    f.classList.add('loading');
    fetch('results_entry.php', { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (j) { if (j.ok) { location.hash = 'branding'; location.reload(); } else { f.classList.remove('loading'); show(j.msg, false); } })
      .catch(function () { f.submit(); });   // fall back to a normal form post
  }
  function show(t, ok) { var m = document.getElementById('msg'); m.className = 'msg ' + (ok ? 'ok' : 'err'); m.textContent = t; m.style.display = ''; m.scrollIntoView({ behavior: 'smooth', block: 'center' }); }
  f.querySelector('.pick').addEventListener('click', function () { input.click(); });
  f.querySelector('.img').addEventListener('click', function () { input.click(); });
  input.addEventListener('change', function () { if (input.files.length) send('upload_logo'); });
  var rm = f.querySelector('.remove'); if (rm) rm.addEventListener('click', function () { if (confirm('Remove this logo?')) send('remove_logo'); });
  ['dragenter', 'dragover'].forEach(function (e) { f.addEventListener(e, function (ev) { ev.preventDefault(); f.classList.add('drag'); }); });
  ['dragleave', 'drop'].forEach(function (e) { f.addEventListener(e, function (ev) { ev.preventDefault(); f.classList.remove('drag'); }); });
  f.addEventListener('drop', function (ev) { if (ev.dataTransfer.files.length) { input.files = ev.dataTransfer.files; send('upload_logo'); } });
});
</script>
</body>
</html>
