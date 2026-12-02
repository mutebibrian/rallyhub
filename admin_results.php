<?php
// ============================================================
// Rally Hub — Admin Results, Penalty Editor & Results Export
// ============================================================
session_start();

$DB_HOST    = 'localhost';
$DB_USER    = 'walts_user';
$DB_PASS    = 'WaltsRally2026!';
$DB_NAME    = 'waltvdzj_timing';
$ADMIN_PASS = 'RallyHub2026!';

// --- Auth ---
if (isset($_POST['login_pass'])) {
    if ($_POST['login_pass'] === $ADMIN_PASS) $_SESSION['admin'] = true;
    else $login_error = true;
}
if (isset($_GET['logout'])) { session_destroy(); header('Location: admin_results.php'); exit; }
if (!empty($_SESSION['logged_in']) && in_array($_SESSION['role'] ?? '', ['admin', 'coc'], true)) $_SESSION['admin'] = true;
if (!($_SESSION['admin'] ?? false)) { showLogin($login_error ?? false); exit; }

// --- DB ---
$pdo = new PDO("mysql:host=$DB_HOST;dbname=$DB_NAME;charset=utf8mb4", $DB_USER, $DB_PASS);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

// --- Event name from DB (never hardcoded) ---
(function() use ($pdo) {
    try {
        $q = $pdo->prepare("SELECT championship_name, venue, date_range FROM rally_branding WHERE event_id=13 LIMIT 1");
        $q->execute();
        $b = $q->fetch();
        $name = '';
        if (!empty($b['championship_name'])) {
            $name = $b['championship_name'];
        } elseif (!empty($b['venue'])) {
            $name = trim($b['venue'] . (!empty($b['date_range']) ? ' ' . $b['date_range'] : ''));
        }
        define('EVENT_NAME', $name ?: 'Rally Results');
    } catch (Exception $e) {
        define('EVENT_NAME', 'Rally Results');
    }
})();

define('CHAIRMAN',   'Brian WANGI');
define('STEWARD1',   '');
define('STEWARD2',   '');

$SECTIONS = [
    2386 => ['code'=>'SS1',   'leg'=>1, 'label'=>'SS1',                             'dist'=>'',       'rally_id'=>null],
    1875 => ['code'=>'SSS1A', 'leg'=>1, 'label'=>'SSS1A — Sandline Eco Resort 1',   'dist'=>'1.50 km','rally_id'=>null],
    1876 => ['code'=>'SSS1B', 'leg'=>1, 'label'=>'SSS1B — Sandline Eco Resort 2',   'dist'=>'1.50 km','rally_id'=>null],
    2390 => ['code'=>'SS4',   'leg'=>2, 'label'=>'SS4',                             'dist'=>'',       'rally_id'=>133],
    2392 => ['code'=>'SS6',   'leg'=>2, 'label'=>'SS6',                             'dist'=>'',       'rally_id'=>135],
    2926 => ['code'=>'SS9',   'leg'=>2, 'label'=>'SS9',                             'dist'=>'',       'rally_id'=>null],
];
$LEG1_IDS = [2386, 1875, 1876];
$LEG2_IDS = [2390, 2392, 2926];
$ALL_IDS  = array_merge($LEG1_IDS, $LEG2_IDS);

// Fetch rally_section_id from DB for sections that don't have it hardcoded
foreach ($SECTIONS as $id => &$s) {
    if ($s['rally_id'] === null) {
        $r = $pdo->query("SELECT rally_section_id FROM rhl_sections WHERE id=$id")->fetch();
        if ($r) $s['rally_id'] = $r['rally_section_id'];
    }
}
unset($s);

// --- Save penalty ---
$save_msg = '';
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['save_penalty'])) {
    $car    = trim($_POST['car_number']);
    $sec_id = (int)$_POST['rally_section_id'];
    $pen    = (int)$_POST['penalty_seconds'];
    $reason = trim($_POST['penalty_reason'] ?? '');
    $status = $_POST['car_status'] ?? 'classified';
    $dev = $pdo->prepare("SELECT id FROM devices WHERE car_number=? AND vehicle_type='rally_car' AND status='active'");
    $dev->execute([$car]);
    $device_id = $dev->fetchColumn();
    if (!$device_id) {
        // Fallback: any device with that car_number
        $dev2 = $pdo->prepare("SELECT id FROM devices WHERE car_number=? LIMIT 1");
        $dev2->execute([$car]);
        $device_id = $dev2->fetchColumn();
    }
    if (!$device_id) {
        $save_msg = "⚠️ Car $car not found in devices table.";
    } else {
        $exists = $pdo->prepare("SELECT id FROM results_manual WHERE device_id=? AND section_id=?");
        $exists->execute([$device_id, $sec_id]);
        if ($exists->fetchColumn()) {
            $pdo->prepare("UPDATE results_manual SET penalty_seconds=?, notional_reason=?, status=?, entered_by='admin', updated_at=NOW() WHERE device_id=? AND section_id=?")
                ->execute([$pen, $reason, $status, $device_id, $sec_id]);
        } else {
            $pdo->prepare("INSERT INTO results_manual (event_id,section_id,device_id,penalty_seconds,notional_reason,status,entered_by) VALUES (13,?,?,?,?,?,'admin')")
                ->execute([$sec_id, $device_id, $pen, $reason, $status]);
        }
        $save_msg = "✅ Saved: Car $car — {$pen}s penalty.";
    }
}

$sel_section_raw = $_GET['section'] ?? array_key_first($SECTIONS);
$print_mode      = ($sel_section_raw === 'print');
$sel_section     = $print_mode ? 0 : (int)$sel_section_raw;
if (!$print_mode && !isset($SECTIONS[$sel_section]) && $sel_section !== 0)
    $sel_section = array_key_first($SECTIONS);
$sec = $SECTIONS[$sel_section] ?? null;

// --- Shared helpers -----------------------------------------------------------
function fmt($sec) {
    if (!$sec && $sec!==0) return '—';
    $h=floor($sec/3600); $m=floor(($sec%3600)/60); $s=$sec-$h*3600-$m*60;
    return sprintf('%d:%02d:%06.3f', $h, $m, $s);
}
function fmtGap($t,$best) {
    if (!$t||!$best) return '';
    $d=$t-$best; return $d>0?'+'.number_format($d,3):'';
}
// Official-sheet time format  0:02:16.20
function ofmt($sec) {
    if ($sec===null||$sec<0) return '-';
    $h=(int)($sec/3600); $m=(int)(($sec%3600)/60); $s=$sec-$h*3600-$m*60;
    return sprintf('%d:%02d:%05.2f',$h,$m,$s);
}
function odiff($sec) {
    if ($sec===null||$sec==0) return '-';
    $sec=abs($sec); $m=(int)($sec/60); $s=$sec-$m*60;
    return sprintf('+%d:%05.2f',$m,$s);
}
// Uganda flag as base64 (inline — no file needed)
define('UGA_FLAG_B64', 'data:image/jpeg;base64,/9j/4AAQSkZJRgABAQEAYABgAAD/4QAiRXhpZgAATU0AKgAAAAgAAQESAAMAAAABAAEAAAAAAAD/2wBDAAIBAQIBAQICAgICAgICAwUDAwMDAwYEBAMFBwYHBwcGBwcICQsJCAgKCAcHCg0KCgsMDAwMBwkODw0MDgsMDAz/2wBDAQICAgMDAwYDAwYMCAcIDAwMDAwMDAwMDAwMDAwMDAwMDAwMDAwMDAwMDAwMDAwMDAwMDAwMDAwMDAwMDAwMDAz/wAARCAARABoDASIAAhEBAxEB/8QAHwAAAQUBAQEBAQEAAAAAAAAAAAECAwQFBgcICQoL/8QAtRAAAgEDAwIEAwUFBAQAAAF9AQIDAAQRBRIhMUEGE1FhByJxFDKBkaEII0KxwRVS0fAkM2JyggkKFhcYGRolJicoKSo0NTY3ODk6Q0RFRkdISUpTVFVWV1hZWmNkZWZnaGlqc3R1dnd4eXqDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uHi4+Tl5ufo6erx8vP09fb3+Pn6/8QAHwEAAwEBAQEBAQEBAQAAAAAAAAECAwQFBgcICQoL/8QAtREAAgECBAQDBAcFBAQAAQJ3AAECAxEEBSExBhJBUQdhcRMiMoEIFEKRobHBCSMzUvAVYnLRChYkNOEl8RcYGRomJygpKjU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6goOEhYaHiImKkpOUlZaXmJmaoqOkpaanqKmqsrO0tba3uLm6wsPExcbHyMnK0tPU1dbX2Nna4uPk5ebn6Onq8vP09fb3+Pn6/9oADAMBAAIRAxEAPwD5x/4dzf8ABPP/AKKF+0B/31b/APyur074Y/8ABBr9kP4zeA7rxN4X1H9pLWNFtbW+vjNFLZK88Fl5H2uSKNrEPKIvtMAbYpyZAq7mDAea/wDDr39i/wD6Oq+KH/gsuP8A5Cr6g/Z98Vfs9fs4fs7WHw50f9pHUtQh8OXF/c+F/EGo+GL5tc8JtfBPtS2k8UMaNG7IknlTxyxmRQWVwFUfxzh8+wqk/bZtmrVulCqtf/BD0+R/TGacBqVOKy7hzExlzK7m5TXL9pJRpQfM+jcrLqmfLf8Aw7m/4J5/9FC/aA/76t//AJXUf8O5v+Cef/RQv2gP++rf/wCV1SD/AIJe/sXgf8nVfFD/AMFdx/8AIVH/AA69/Yv/AOjqvih/4LLj/wCQq5/7ep/9DfNP/Cer/wDKT0v9R8u/6JnGf+DP/vc8Nooor7o/0GCiiigD/9k=');
define('LOGO_NRC', 'data:image/jpeg;base64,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');
define('LOGO_SMC', 'data:image/jpeg;base64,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');
define('LOGO_FMU', 'data:image/jpeg;base64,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');

function nat3($n) {
    $map=['UG'=>'UGA','KE'=>'KEN','TZ'=>'TAN','RW'=>'RWA'];
    return $map[strtoupper(trim($n))]??strtoupper(trim($n))?:'UGA';
}
function nat_html($n) {
    $code = strtoupper(trim($n)) ?: 'UG';
    if ($code === 'UG') {
        return '<img src="'.UGA_FLAG_B64.'" alt="UGA" title="Uganda" style="height:12px;width:20px;object-fit:cover;vertical-align:middle;border:1px solid #ccc">';
    }
    $map=['KE'=>'KEN','TZ'=>'TAN','RW'=>'RWA'];
    return htmlspecialchars($map[$code] ?? $code);
}

// --- Admin-view queries -------------------------------------------------------
function getSectionResults($pdo, $rhl_id, $rally_id) {
    $sql = "SELECT ff.car_number, d.driver_name, d.id AS device_id,
        ff.elapsed_seconds AS raw_sec,
        COALESCE(rm.penalty_seconds,0) AS penalty_sec,
        (ff.elapsed_seconds+COALESCE(rm.penalty_seconds,0)) AS corrected_sec,
        COALESCE(rm.notional_reason,'') AS pen_reason,
        COALESCE(rm.status,'classified') AS rm_status,
        ff.is_dnf
      FROM rhl_ff_times ff
      LEFT JOIN devices d ON d.car_number=ff.car_number
      LEFT JOIN results_manual rm ON rm.device_id=d.id AND rm.section_id=?
      WHERE ff.section_id=?
      ORDER BY ff.is_dnf ASC, corrected_sec ASC";
    $q=$pdo->prepare($sql); $q->execute([$rally_id,$rhl_id]); return $q->fetchAll();
}
function getOverall($pdo) {
    $sql = "SELECT ff.car_number, ANY_VALUE(d.driver_name) AS driver_name,
        GROUP_CONCAT(rhs.section_code ORDER BY rhs.id) AS sections,
        COUNT(DISTINCT ff.section_id) AS stages_done,
        SUM(ff.elapsed_seconds+COALESCE(rm.penalty_seconds,0)) AS total_sec
      FROM rhl_ff_times ff
      JOIN rhl_sections rhs ON rhs.id=ff.section_id
      LEFT JOIN devices d ON d.car_number=ff.car_number
      LEFT JOIN results_manual rm ON rm.device_id=d.id AND rm.section_id=rhs.rally_section_id
      WHERE ff.section_id IN (2386,1875,1876,2390,2392,2926) AND ff.is_dnf=0
      GROUP BY ff.car_number ORDER BY stages_done DESC, total_sec ASC";
    return $pdo->query($sql)->fetchAll();
}

// --- Official-sheet queries ---------------------------------------------------
function sheetSection($pdo, $section_id) {
    $sql="SELECT ff.car_number,
        ANY_VALUE(COALESCE(da.driver_name, d.driver_name)) AS driver_name,
        ANY_VALUE(COALESCE(da.co_driver,   d.co_driver))   AS co_driver,
        ANY_VALUE(COALESCE(da.car_model,   da.vehicle_name, d.car_model, d.vehicle_name,'')) AS car_model,
        ANY_VALUE(COALESCE(da.class,       d.class,''))    AS grp_class,
        ANY_VALUE(COALESCE(da.nationality, d.nationality,'UG')) AS nationality,
        ANY_VALUE(ff.elapsed_seconds) AS raw_sec,
        ANY_VALUE(COALESCE(rm.penalty_seconds,0)) AS pen_sec,
        ANY_VALUE(ff.elapsed_seconds + COALESCE(rm.penalty_seconds,0)) AS total_sec,
        ANY_VALUE(ff.is_dnf) AS is_dnf
      FROM rhl_ff_times ff
      LEFT JOIN devices d  ON d.car_number=ff.car_number
      LEFT JOIN devices da ON da.car_number=ff.car_number AND da.vehicle_type='rally_car' AND da.status='active'
      LEFT JOIN results_manual rm ON rm.device_id=COALESCE(da.id,d.id) AND rm.section_id=?
      WHERE ff.section_id=?
      GROUP BY ff.car_number
      ORDER BY ANY_VALUE(ff.is_dnf) ASC, ANY_VALUE(ff.elapsed_seconds + COALESCE(rm.penalty_seconds,0)) ASC";
    $q=$pdo->prepare($sql); $q->execute([$section_id,$section_id]);
    $rows=$q->fetchAll();
    $pos=1;$ldr=null;$prv=null;
    foreach($rows as &$r){
        if($r['is_dnf']){$r['pos']='DNF';$r['dfl']=null;$r['dpv']=null;continue;}
        $r['pos']=$pos++;
        if($ldr===null)$ldr=$r['total_sec'];
        $r['dfl']=$r['total_sec']-$ldr;
        $r['dpv']=($prv!==null)?$r['total_sec']-$prv:0;
        $prv=$r['total_sec'];
    }
    return $rows;
}
function sheetOverall($pdo, $ids) {
    $in=implode(',',array_map('intval',$ids));
    $sql="SELECT ff.car_number,
        ANY_VALUE(COALESCE(da.driver_name, d.driver_name)) AS driver_name,
        ANY_VALUE(COALESCE(da.co_driver,   d.co_driver))   AS co_driver,
        ANY_VALUE(COALESCE(da.car_model, da.vehicle_name, d.car_model, d.vehicle_name,'')) AS car_model,
        ANY_VALUE(COALESCE(da.class, d.class,'')) AS grp_class,
        ANY_VALUE(COALESCE(da.nationality, d.nationality,'UG')) AS nationality,
        COUNT(DISTINCT ff.section_id) AS stages_done,
        SUM(ff.elapsed_seconds+COALESCE(rm.penalty_seconds,0)) AS total_sec
      FROM rhl_ff_times ff
      LEFT JOIN devices d  ON d.car_number=ff.car_number
      LEFT JOIN devices da ON da.car_number=ff.car_number AND da.vehicle_type='rally_car' AND da.status='active'
      LEFT JOIN rhl_sections rhs ON rhs.id=ff.section_id
      LEFT JOIN results_manual rm ON rm.device_id=COALESCE(da.id,d.id) AND rm.section_id=rhs.rally_section_id
      WHERE ff.section_id IN ($in) AND ff.is_dnf=0
      GROUP BY ff.car_number ORDER BY stages_done DESC, total_sec ASC";
    $rows=$pdo->query($sql)->fetchAll();
    $pos=1;$ldr=null;$prv=null;
    foreach($rows as &$r){
        $r['pos']=$pos++;$r['is_dnf']=0;
        if($ldr===null)$ldr=$r['total_sec'];
        $r['dfl']=$r['total_sec']-$ldr;
        $r['dpv']=($prv!==null)?$r['total_sec']-$prv:0;
        $prv=$r['total_sec'];
    }
    return $rows;
}

// --- Fetch event branding from rally_branding table --------------------------
function getEventBranding($pdo, $event_id=13) {
    try {
        $q = $pdo->prepare("SELECT logo_path, championship_logo_path, championship_name, venue, date_range FROM rally_branding WHERE event_id=? LIMIT 1");
        $q->execute([$event_id]);
        return $q->fetch() ?: [];
    } catch(Exception $e) { return []; }
}
function brandingImgSrc($filename) {
    // Files are stored in /var/www/html/uploads/
    if (empty($filename)) return null;
    $abs = $_SERVER['DOCUMENT_ROOT'].'/uploads/'.$filename;
    if (file_exists($abs)) return '/uploads/'.htmlspecialchars($filename);
    return null;
}

// --- Build print sheets -------------------------------------------------------
$print_sheets = [];
if ($print_mode) {
    $psheet = $_GET['psheet'] ?? 'all';
    if ($psheet === 'all' || $psheet === 'leg1') {
        foreach ([2386,1875,1876] as $sid) {
            $s=$SECTIONS[$sid];
            $dist=$s['dist']?' ('.$s['dist'].')':'';
            $print_sheets[]=[ 'title'=>EVENT_NAME.', Stage Results — '.$s['label'].$dist, 'sub'=>'Leg 1', 'rows'=>sheetSection($pdo,$sid), 'mode'=>'section' ];
        }
        $print_sheets[]=[ 'title'=>EVENT_NAME.', Final Classification — Leg 1','sub'=>'SS1 · SSS1A · SSS1B','rows'=>sheetOverall($pdo,$LEG1_IDS),'mode'=>'overall' ];
    }
    if ($psheet === 'all' || $psheet === 'leg2') {
        foreach ([2390,2392,2926] as $sid) {
            $s=$SECTIONS[$sid];
            $print_sheets[]=[ 'title'=>EVENT_NAME.', Stage Results — '.$s['label'], 'sub'=>'Leg 2', 'rows'=>sheetSection($pdo,$sid), 'mode'=>'section' ];
        }
        $print_sheets[]=[ 'title'=>EVENT_NAME.', Final Classification — Leg 2','sub'=>'SS4 · SS6 · SS9','rows'=>sheetOverall($pdo,$LEG2_IDS),'mode'=>'overall' ];
    }
    if ($psheet === 'all' || $psheet === 'overall') {
        $print_sheets[]=[ 'title'=>EVENT_NAME.', Final Classification — Overall','sub'=>'All Legs Combined','rows'=>sheetOverall($pdo,$ALL_IDS),'mode'=>'overall' ];
    }
    if ($psheet !== 'all' && $psheet !== 'leg1' && $psheet !== 'leg2' && $psheet !== 'overall') {
        // Single section by code
        foreach ($SECTIONS as $sid=>$s) {
            if ($s['code']===strtoupper($psheet)) {
                $dist=$s['dist']?' ('.$s['dist'].')':'';
                $print_sheets[]=[ 'title'=>EVENT_NAME.', Stage Results — '.$s['label'].$dist, 'sub'=>'Leg '.$s['leg'], 'rows'=>sheetSection($pdo,$sid), 'mode'=>'section' ];
            }
        }
    }
}

// Admin view data (only if not in print mode)
$rows = $overall = [];
if (!$print_mode) {
    if ($sel_section > 0 && $sec) $rows = getSectionResults($pdo, $sel_section, $sec['rally_id']);
    $overall = getOverall($pdo);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Rally Hub — Results Admin</title><link rel="icon" type="image/png" href="favicon.png">
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;700;800;900&family=Barlow:wght@400;500;600;700&display=swap" rel="stylesheet">
<style>
/* --- SHARED --------------------------------------------------------------- */
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:'Barlow','Segoe UI',sans-serif;background:#F0EDE6;color:#1A1D23;min-height:100vh}

/* --- ADMIN STYLES ---------------------------------------------------------- */
header{background:#fff;padding:10px 24px;display:flex;align-items:center;justify-content:space-between;border-bottom:1px solid rgba(0,0,0,.08);box-shadow:0 1px 8px rgba(0,0,0,.05);position:sticky;top:0;z-index:50}
header h1{font-family:'Barlow Condensed',sans-serif;font-size:19px;font-weight:800;letter-spacing:.06em;text-transform:uppercase;color:#111318;display:flex;align-items:center;gap:14px}
header h1 img{height:32px;width:auto}
header .hbtns{display:flex;gap:12px;align-items:center}
header a{color:#6B7280;font-family:'Barlow Condensed',sans-serif;font-weight:600;letter-spacing:.06em;text-transform:uppercase;font-size:13px;text-decoration:none}
header a:hover{color:#D9831E}
.container{max-width:1150px;margin:0 auto;padding:20px 16px}
.tabs{display:flex;gap:8px;margin-bottom:20px;flex-wrap:wrap}
.tab{padding:8px 18px;border-radius:8px;border:1px solid rgba(0,0,0,.10);background:#fff;color:#4B5563;font-family:'Barlow Condensed',sans-serif;text-transform:uppercase;text-decoration:none;font-size:13px;font-weight:600;letter-spacing:.5px}
.tab.active{background:#D9831E;color:#fff;border-color:#D9831E}
.tab.print-tab{background:#dafbe1;color:#116329;border-color:#82cfaa}
.tab.print-tab.active{background:#116329;color:#fff;border-color:#116329}
.msg{padding:10px 16px;border-radius:6px;margin-bottom:16px;font-size:14px;font-weight:600}
.msg.ok{background:#dafbe1;color:#116329;border:1px solid #82cfaa}
.msg.err{background:#ffebe9;color:#82071e;border:1px solid #ff8182}
.card{background:#fff;border:1px solid rgba(0,0,0,.08);border-radius:12px;overflow:hidden;margin-bottom:24px;box-shadow:0 1px 8px rgba(0,0,0,.04)}
.card-head{background:#fff;border-top:3px solid #D9831E;border-bottom:1px solid rgba(0,0,0,.08);padding:12px 16px;font-family:'Barlow Condensed',sans-serif;font-size:14px;font-weight:800;letter-spacing:.06em;text-transform:uppercase;color:#6B7280;display:flex;justify-content:space-between;align-items:center}
.card-head span{color:#111318}
table.admin-tbl{width:100%;border-collapse:collapse;font-size:13px}
table.admin-tbl th{background:#F7F4EF;font-family:'Barlow Condensed',sans-serif;padding:8px 12px;text-align:left;font-size:11px;letter-spacing:.8px;text-transform:uppercase;color:#57606a;border-bottom:1px solid #d0d7de}
table.admin-tbl td{padding:9px 12px;border-bottom:1px solid #eaeef2;color:#1a1a2e}
table.admin-tbl tr:last-child td{border-bottom:none}
table.admin-tbl tr:hover td{background:#FEF3E2}
.pos{font-weight:800;color:#c77800;width:36px}
.car{font-weight:700;color:#111318}
.time{font-family:monospace;color:#116329;font-weight:600}
.gap{font-family:monospace;color:#57606a;font-size:12px}
.pen{color:#c0392b;font-family:monospace;font-weight:600}
.dnf{color:#8b949e;font-style:italic}
.stages{font-size:11px;color:#57606a}
.edit-btn{background:#fff;border:1px solid #d0d7de;border-radius:4px;color:#57606a;padding:3px 10px;cursor:pointer;font-size:11px}
.edit-btn:hover{border-color:#D9831E;color:#D9831E}
.modal-bg{display:none;position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:100;align-items:center;justify-content:center}
.modal-bg.open{display:flex}
.modal{background:#fff;border:1px solid #d0d7de;border-radius:10px;padding:24px;width:380px;max-width:95vw;box-shadow:0 8px 24px rgba(0,0,0,.15)}
.modal h3{font-size:15px;margin-bottom:16px;color:#1a1a2e}
.form-group{margin-bottom:14px}
.form-group label{display:block;font-size:12px;color:#57606a;margin-bottom:5px;text-transform:uppercase;letter-spacing:.5px}
.form-group input,.form-group select,.form-group textarea{width:100%;background:#f6f8fa;border:1px solid #d0d7de;border-radius:5px;color:#1a1a2e;padding:8px 10px;font-size:13px}
.form-group input:focus,.form-group select:focus{outline:none;border-color:#D9831E;background:#fff;box-shadow:0 0 0 3px #FEF3E2}
.btn-row{display:flex;gap:8px;justify-content:flex-end;margin-top:4px}
.btn{padding:8px 18px;border-radius:8px;font-family:'Barlow Condensed',sans-serif;letter-spacing:.05em;text-transform:uppercase;border:none;cursor:pointer;font-size:13px;font-weight:600}
.btn-save{background:#D9831E;color:#fff}.btn-save:hover{background:#b8691a}
.btn-cancel{background:#f6f8fa;color:#57606a;border:1px solid #d0d7de}.btn-cancel:hover{background:#eaeef2}
.print-btn{background:#dafbe1;color:#116329;border:1px solid #82cfaa;border-radius:5px;padding:6px 14px;font-size:12px;cursor:pointer;font-weight:600}

/* --- PRINT / OFFICIAL SHEET STYLES ---------------------------------------- */
@page{size:11in 8.5in;margin:10mm 13mm}

.print-toolbar{background:#116329;color:#fff;padding:12px 20px;display:flex;gap:12px;align-items:center;flex-wrap:wrap;border-radius:0 0 8px 8px;margin-bottom:20px}
.print-toolbar strong{font-size:15px}
.print-toolbar .pbtn{background:#fff;color:#116329;border:none;padding:7px 20px;border-radius:4px;font-size:13px;font-weight:700;cursor:pointer}
.print-toolbar .plinks{margin-left:auto;display:flex;gap:10px;flex-wrap:wrap}
.print-toolbar .plinks a{color:#a7f3c8;font-size:12px;text-decoration:none}
.print-toolbar .plinks a:hover{color:#fff}
.print-toolbar .plinks a.active{color:#fff;font-weight:700;text-decoration:underline}

.sheet{width:100%;display:flex;flex-direction:column;page-break-after:always;background:#fff}
.sheet:last-child{page-break-after:avoid}

@media screen{
  .sheet{background:#fff;width:272mm;margin:0 auto 28px;padding:10mm 14mm;box-shadow:0 2px 10px rgba(0,0,0,.3)}
}

.page-hdr{display:flex;align-items:center;gap:8px;border-bottom:2.5px solid #000;padding-bottom:6px;margin-bottom:5px}
.logo-box{width:72px;text-align:center;flex-shrink:0}
.logo-box img{max-height:52px;max-width:70px;object-fit:contain}
.logo-txt{font-size:7.5pt;border:1px solid #999;padding:3px 6px;border-radius:2px;display:inline-block;line-height:1.4;font-family:Arial,sans-serif;color:#000}
.logo-ctr{flex:1;text-align:center}
.logo-ctr img{max-height:56px;max-width:160px;object-fit:contain}
.logo-ctr .logo-txt{font-size:9pt;font-weight:bold}

.sheet-title{text-align:center;font-size:10.5pt;font-weight:bold;text-transform:uppercase;letter-spacing:.4px;margin:4px 0 1px;font-family:Arial,sans-serif;color:#000}
.sheet-sub{text-align:center;font-size:8pt;color:#333;margin-bottom:5px;font-family:Arial,sans-serif}

table.rtbl{width:100%;border-collapse:collapse;font-size:8pt;table-layout:fixed;font-family:Arial,Helvetica,sans-serif}
table.rtbl thead th{border-top:1.5px solid #000;border-bottom:1.5px solid #000;padding:3px 3px;text-align:left;font-weight:bold;white-space:nowrap;overflow:hidden;text-decoration:underline;line-height:1.3;color:#000}
table.rtbl tbody td{padding:2.5px 3px;border-bottom:.5px solid #ddd;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;color:#000}
table.rtbl tbody tr:nth-child(even) td{background:#f4f4f4}
table.rtbl tbody tr.pdnf td{color:#888;font-style:italic}
.c-pos{width:24px;text-align:center;font-weight:bold}
.c-car{width:36px;font-weight:bold}
.c-nat{width:28px;font-size:7.5pt;color:#444}
.c-drv{width:110px;font-weight:bold}
.c-co{width:100px}
.c-veh{width:100px}
.c-grp{width:65px}
.c-time{width:68px;font-family:'Courier New',monospace;text-align:right;font-size:7.5pt}
.c-dfl{width:56px;font-family:'Courier New',monospace;text-align:right;font-size:7.5pt;color:#333}
.c-dpv{width:56px;font-family:'Courier New',monospace;text-align:right;font-size:7.5pt;color:#333}

.sheet-footer{margin-top:auto;padding-top:14px;border-top:1px solid #000;display:flex;justify-content:space-between;gap:20px}
.sig-block{flex:1}
.sig-line{border-bottom:1px solid #000;min-height:26px;margin-bottom:3px}
.sig-label{font-size:7pt;font-family:Arial,sans-serif;color:#000}

/* Print hides admin chrome */
@media print{
  header,.tabs,.print-toolbar,.modal-bg,.edit-btn{display:none!important}
  body{background:#fff;font-family:Arial,sans-serif}
  .print-container{padding:0!important}
  .sheet{margin:0;padding:0;width:100%;box-shadow:none}
}
/* Screen hides print sheets in admin mode */
.print-container{display:none}
</style>
</head>
<body>

<?php if ($print_mode): ?>
<!-- --------------------------------------------------------
     PRINT / OFFICIAL RESULTS VIEW
     -------------------------------------------------------- -->

<header>
  <h1><a href="index.php" style="display:flex"><img src="uploads/rallyhublogo.png" alt="Rally Hub"></a>Official Results</h1>
  <div class="hbtns">
    <a href="admin_results.php">← Back to Admin</a>
    <a href="?logout=1">Logout</a>
  </div>
</header>

<div style="max-width:285mm;margin:0 auto;padding:0 0 40px">

<div class="print-toolbar">
  <strong>🖨️ Print / Export Results</strong>
  <button class="pbtn" onclick="window.print()">Print / Save PDF</button>
  <div class="plinks">
    <?php $psheet=$_GET['psheet']??'all'; ?>
    <a href="?section=print&psheet=all"     class="<?=$psheet==='all'?'active':''?>">All Sheets</a>
    <a href="?section=print&psheet=SS1"     class="<?=$psheet==='SS1'?'active':''?>">SS1</a>
    <a href="?section=print&psheet=SSS1A"   class="<?=$psheet==='SSS1A'?'active':''?>">SSS1A</a>
    <a href="?section=print&psheet=SSS1B"   class="<?=$psheet==='SSS1B'?'active':''?>">SSS1B</a>
    <a href="?section=print&psheet=leg1"    class="<?=$psheet==='leg1'?'active':''?>">Leg 1 Overall</a>
    <a href="?section=print&psheet=SS4"     class="<?=$psheet==='SS4'?'active':''?>">SS4</a>
    <a href="?section=print&psheet=SS6"     class="<?=$psheet==='SS6'?'active':''?>">SS6</a>
    <a href="?section=print&psheet=SS9"     class="<?=$psheet==='SS9'?'active':''?>">SS9</a>
    <a href="?section=print&psheet=leg2"    class="<?=$psheet==='leg2'?'active':''?>">Leg 2 Overall</a>
    <a href="?section=print&psheet=overall" class="<?=$psheet==='overall'?'active':''?>">Overall</a>
  </div>
</div>

<?php foreach ($print_sheets as $sheet): ?>
<div class="sheet">

  <?php $branding = getEventBranding($pdo, 13);
        $rallyLogoSrc = brandingImgSrc($branding['logo_path'] ?? '');
        $champLogoSrc = brandingImgSrc($branding['championship_logo_path'] ?? '');
  ?>
  <div class="page-hdr">
    <div class="logo-box">
      <?php if($rallyLogoSrc): ?>
        <img src="<?=$rallyLogoSrc?>" alt="Rally Logo" style="max-height:52px;max-width:80px;object-fit:contain">
      <?php else: ?>
        <img src="<?=LOGO_SMC?>" alt="SMC" style="max-height:52px;max-width:70px;object-fit:contain">
      <?php endif; ?>
    </div>
    <div class="logo-ctr">
      <?php if($champLogoSrc): ?>
        <img src="<?=$champLogoSrc?>" alt="Championship Logo" style="max-height:60px;max-width:180px;object-fit:contain">
      <?php else: ?>
        <img src="<?=LOGO_NRC?>" alt="KCB NRC" style="max-height:56px;max-width:160px;object-fit:contain">
      <?php endif; ?>
    </div>
    <div class="logo-box">
      <img src="<?=LOGO_FMU?>" alt="FMU" style="max-height:52px;max-width:70px;object-fit:contain">
    </div>
  </div>

  <div class="sheet-title"><?=htmlspecialchars($sheet['title'])?></div>
  <div class="sheet-sub"><?=htmlspecialchars($sheet['sub'])?></div>

  <table class="rtbl">
    <colgroup>
      <col class="c-pos"><col class="c-car"><col class="c-nat">
      <col class="c-drv"><col class="c-nat"><col class="c-co">
      <col class="c-veh"><col class="c-grp">
      <col class="c-time"><col class="c-dfl"><col class="c-dpv">
    </colgroup>
    <thead><tr>
      <th class="c-pos">Pos</th>
      <th class="c-car">Car<br>No.</th>
      <th class="c-nat">NAT</th>
      <th class="c-drv">Driver<br>Name</th>
      <th class="c-nat">NAT</th>
      <th class="c-co">Co-Driver<br>Name</th>
      <th class="c-veh">Car</th>
      <th class="c-grp">Grp/<br>Class/Div</th>
      <th class="c-time" style="text-align:right"><?=$sheet['mode']==='section'?'Stage<br>Time':'Total<br>Time'?></th>
      <th class="c-dfl" style="text-align:right">Diff.<br>Leader</th>
      <th class="c-dpv" style="text-align:right">Diff.<br>Prev</th>
    </tr></thead>
    <tbody>
    <?php if(empty($sheet['rows'])): ?>
      <tr><td colspan="11" style="text-align:center;padding:14px 0;color:#666">No results recorded for this stage</td></tr>
    <?php endif; ?>
    <?php foreach($sheet['rows'] as $r):
        $dnf=!empty($r['is_dnf']);
        $nat=nat3($r['nationality']??'UG');
        $drv=strtoupper(trim($r['driver_name']??''));
        $cod=strtoupper(trim($r['co_driver']??''));
        $veh=trim($r['car_model']??'');
        $grp=trim($r['grp_class']??'');
    ?>
      <tr<?=$dnf?' class="pdnf"':''?>>
        <td class="c-pos"><?=htmlspecialchars($r['pos'])?></td>
        <td class="c-car"><?=htmlspecialchars($r['car_number'])?></td>
        <td class="c-nat"><?=nat_html($r['nationality']??'UG')?></td>
        <td class="c-drv" title="<?=htmlspecialchars($drv)?>"><?=htmlspecialchars($drv)?></td>
        <td class="c-nat"><?=nat_html($r['nationality']??'UG')?></td>
        <td class="c-co"  title="<?=htmlspecialchars($cod)?>"><?=htmlspecialchars($cod)?></td>
        <td class="c-veh" title="<?=htmlspecialchars($veh)?>"><?=htmlspecialchars($veh)?></td>
        <td class="c-grp"><?=htmlspecialchars($grp)?></td>
        <td class="c-time"><?=$dnf?'DNF':ofmt($r['total_sec'])?></td>
        <td class="c-dfl"><?=(!$dnf&&isset($r['dfl'])&&$r['dfl']>0)?odiff($r['dfl']):'-'?></td>
        <td class="c-dpv"><?=(!$dnf&&isset($r['dpv'])&&$r['dpv']>0)?odiff($r['dpv']):'-'?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>

  <div class="sheet-footer">
    <div class="sig-block"><div class="sig-line"></div><div class="sig-label">CHAIRMAN : <?=htmlspecialchars(CHAIRMAN)?>............................</div></div>
    <div class="sig-block"><div class="sig-line"></div><div class="sig-label">STEWARD: <?=htmlspecialchars(STEWARD1)?> ............................</div></div>
    <div class="sig-block"><div class="sig-line"></div><div class="sig-label">STEWARD: <?=htmlspecialchars(STEWARD2)?> ............................</div></div>
  </div>
</div>
<?php endforeach; ?>

</div><!-- /print wrapper -->

<?php else: ?>
<!-- --------------------------------------------------------
     ADMIN VIEW
     -------------------------------------------------------- -->

<header>
  <h1><a href="index.php" style="display:flex"><img src="uploads/rallyhublogo.png" alt="Rally Hub"></a>Results &amp; Penalties</h1>
  <div class="hbtns">
    <a href="?section=print" style="background:#116329;color:#fff;padding:7px 14px;border-radius:5px;font-weight:700;font-size:13px;text-decoration:none">🖨️ Print Results</a>
    <a href="?logout=1">Logout</a>
  </div>
</header>

<div class="container">

<?php if ($save_msg): ?>
<div class="msg <?=str_starts_with($save_msg,'?')?'ok':'err'?>"><?=htmlspecialchars($save_msg)?></div>
<?php endif; ?>

<div class="tabs">
  <?php foreach ($SECTIONS as $id=>$s): ?>
  <a href="?section=<?=$id?>" class="tab <?=$id===$sel_section?'active':''?>">
    <?=htmlspecialchars($s['code'])?> <span style="font-size:10px;opacity:.6">(Leg <?=$s['leg']?>)</span>
  </a>
  <?php endforeach; ?>
  <a href="?section=0" class="tab <?=$sel_section===0&&!$print_mode?'active':''?>">🏆 Overall</a>
  <a href="?section=print" class="tab print-tab">🖨️ Print Results</a>
</div>

<?php if ($sel_section > 0 && $sec): ?>
<div class="card">
  <div class="card-head">
    <span><?=htmlspecialchars($sec['code'])?> — Stage Results</span>
    <span style="font-weight:400;font-size:11px"><?=count($rows)?> entries</span>
  </div>
  <table class="admin-tbl">
    <thead><tr>
      <th>Pos</th><th>Car</th><th>Driver</th>
      <th>Raw Time</th><th>Penalty</th><th>Corrected</th><th>Gap</th><th>Action</th>
    </tr></thead>
    <tbody>
    <?php $pos=1;$best=null;
    foreach($rows as $r):
      if(!$r['is_dnf']&&$best===null) $best=$r['corrected_sec']; ?>
    <tr>
      <td class="pos"><?=$r['is_dnf']?'DNF':$pos++?></td>
      <td class="car"><?=htmlspecialchars($r['car_number'])?></td>
      <td><?=htmlspecialchars($r['driver_name']??'—')?></td>
      <td class="time"><?=fmt($r['raw_sec'])?></td>
      <td class="pen"><?=$r['penalty_sec']>0?'+'.$r['penalty_sec'].'s':''?></td>
      <td class="<?=$r['is_dnf']?'dnf':'time'?>"><?=$r['is_dnf']?'DNF':fmt($r['corrected_sec'])?></td>
      <td class="gap"><?=$r['is_dnf']?'':fmtGap($r['corrected_sec'],$best)?></td>
      <td><button class="edit-btn" onclick="openModal('<?=htmlspecialchars($r['car_number'])?>','<?=$sec['rally_id']?>','<?=$r['penalty_sec']?>','<?=htmlspecialchars(addslashes($r['pen_reason']))?>','<?=$r['rm_status']?>')">Edit</button></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<div class="card">
  <div class="card-head"><span>🏆 Overall — All Sections</span></div>
  <table class="admin-tbl">
    <thead><tr>
      <th>Pos</th><th>Car</th><th>Driver</th><th>Sections</th><th>Total Time</th><th>Gap</th>
    </tr></thead>
    <tbody>
    <?php $op=1;$ob=null;
    foreach($overall as $r):
      if($ob===null&&$r['stages_done']==6) $ob=$r['total_sec']; ?>
    <tr>
      <td class="pos"><?=$op++?></td>
      <td class="car"><?=htmlspecialchars($r['car_number'])?></td>
      <td><?=htmlspecialchars($r['driver_name']??'—')?></td>
      <td class="stages"><?=htmlspecialchars($r['sections'])?></td>
      <td class="time"><?=fmt($r['total_sec'])?></td>
      <td class="gap"><?=fmtGap($r['total_sec'],$ob)?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

</div><!-- /container -->

<!-- Penalty modal -->
<div class="modal-bg" id="modal">
  <div class="modal">
    <h3>Edit Penalty / Status</h3>
    <form method="POST">
      <input type="hidden" name="save_penalty" value="1">
      <input type="hidden" name="car_number" id="m_car">
      <input type="hidden" name="rally_section_id" id="m_secid">
      <div class="form-group"><label>Car Number</label><input type="text" id="m_car_disp" readonly style="opacity:.6"></div>
      <div class="form-group"><label>Penalty (seconds)</label><input type="number" name="penalty_seconds" id="m_pen" min="0" value="0"></div>
      <div class="form-group"><label>Reason</label><input type="text" name="penalty_reason" id="m_reason" placeholder="e.g. Jump start, late arrival..."></div>
      <div class="form-group">
        <label>Status</label>
        <select name="car_status" id="m_status">
          <option value="classified">Classified</option>
          <option value="dnf">DNF</option>
          <option value="dns">DNS</option>
          <option value="dsq">DSQ</option>
          <option value="notional">Notional</option>
        </select>
      </div>
      <div class="btn-row">
        <button type="button" class="btn btn-cancel" onclick="closeModal()">Cancel</button>
        <button type="submit" class="btn btn-save">Save</button>
      </div>
    </form>
  </div>
</div>

<script>
function openModal(car,secid,pen,reason,status){
  document.getElementById('m_car').value=car;
  document.getElementById('m_car_disp').value='Car '+car;
  document.getElementById('m_secid').value=secid;
  document.getElementById('m_pen').value=pen||0;
  document.getElementById('m_reason').value=reason||'';
  var s=document.getElementById('m_status');
  for(var i=0;i<s.options.length;i++) s.options[i].selected=s.options[i].value===status;
  document.getElementById('modal').classList.add('open');
}
function closeModal(){document.getElementById('modal').classList.remove('open');}
document.getElementById('modal').addEventListener('click',function(e){if(e.target===this)closeModal();});
</script>

<?php endif; ?>

</body>
</html>
<?php

function showLogin($err=false){?>
<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Rally Hub Admin</title><link rel="icon" type="image/png" href="favicon.png">
<style>body{background:#F0EDE6;display:flex;align-items:center;justify-content:center;min-height:100vh;font-family:'Barlow','Segoe UI',sans-serif}
.box{background:#fff;border:1px solid rgba(0,0,0,.08);border-radius:14px;padding:36px 32px;width:340px;box-shadow:0 10px 30px rgba(0,0,0,.08);text-align:center}
.box img{height:56px;width:auto;margin-bottom:8px}
h2{color:#111318;font-size:20px;margin-bottom:4px}p{color:#6B7280;font-size:13px;margin-bottom:24px}
input{width:100%;background:#fff;border:1px solid rgba(0,0,0,.15);border-radius:8px;color:#1A1D23;padding:10px 12px;font-size:14px;margin-bottom:14px;box-sizing:border-box}
button{width:100%;background:#D9831E;color:#fff;border:none;border-radius:8px;padding:11px;font-size:14px;font-weight:700;cursor:pointer;text-transform:uppercase;letter-spacing:.05em}
.err{color:#D7263D;font-size:13px;margin-bottom:12px}
</style></head><body>
<div class="box">
  <img src="uploads/rallyhublogo.png" alt="Rally Hub">
  <p>Results &amp; Penalty Admin</p>
  <?php if($err):?><div class="err">⚠️ Incorrect password</div><?php endif;?>
  <form method="POST">
    <input type="password" name="login_pass" placeholder="Admin password" autofocus>
    <button type="submit">Login</button>
  </form>
</div>
</body></html>
<?php }