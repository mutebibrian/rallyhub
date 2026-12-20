<?php
require_once __DIR__ . '/rh_guard.php'; rh_require_staff([], ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST');
/**
 * roadbook_builder.php — Rally Hub Organiser Tool
 * Full Rally Navigator-style roadbook builder
 */
require_once 'config/database.php';
require_once __DIR__ . '/roadbook_lib.php';
rb_schema($pdo);

// Ensure extra columns exist
foreach ([
    "ALTER TABLE roadbook_entries ADD COLUMN cap_heading INT NULL",
    "ALTER TABLE roadbook_entries ADD COLUMN gps_lat DECIMAL(10,7) NULL",
    "ALTER TABLE roadbook_entries ADD COLUMN gps_lng DECIMAL(10,7) NULL",
    "ALTER TABLE roadbook_entries ADD COLUMN hazard_icons TEXT NULL",
] as $sql) {
    try { $pdo->exec($sql); } catch (PDOException $e) {}
}

// Save road book header (DAY, title, From/To TC, distances, time allowed)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action']??'') === 'save_meta') {
    header('Content-Type: application/json');
    $sid = intval($_POST['section_id'] ?? 0);
    if (!$sid) { echo json_encode(['success'=>false,'error'=>'No section']); exit; }
    $txt = fn($k, $n = 120) => mb_substr(trim((string)($_POST[$k] ?? '')), 0, $n);
    $num = fn($k) => (isset($_POST[$k]) && is_numeric($_POST[$k])) ? round((float)$_POST[$k], 3) : null;
    $col = preg_match('/^#[0-9a-f]{6}$/i', $_POST['title_color'] ?? '') ? $_POST['title_color'] : '#00B050';
    $paper = ($_POST['paper'] ?? '') === 'A4' ? 'A4' : 'Letter';
    try {
        $pdo->prepare("REPLACE INTO roadbook_meta (section_id,day_label,title,from_tc,to_tc,total_km,time_allowed,comp_name,comp_km,title_color,paper,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,NOW())")
            ->execute([$sid, $txt('day_label', 30), $txt('title'), $txt('from_tc'), $txt('to_tc'), $num('total_km'), $txt('time_allowed', 10), $txt('comp_name', 60), $num('comp_km'), $col, $paper]);
        echo json_encode(['success'=>true]);
    } catch (PDOException $e) { echo json_encode(['success'=>false,'error'=>$e->getMessage()]); }
    exit;
}

// Save waypoints
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action']??'') === 'save') {
    header('Content-Type: application/json');
    try {
        $sid = intval($_POST['section_id']);
        $wps = json_decode($_POST['waypoints'], true);
        if (!$wps || !$sid) { echo json_encode(['success'=>false,'error'=>'Missing data']); exit; }
        $pdo->prepare("DELETE FROM roadbook_entries WHERE section_id=?")->execute([$sid]);
        
        // ── Rebase distances to start at 0 ──
        // Find the first waypoint with a valid distance, subtract it from all
        $baseDist = null;
        foreach ($wps as $w) {
            if (isset($w['dist_total']) && is_numeric($w['dist_total']) && $w['dist_total'] > 0) {
                $baseDist = floatval($w['dist_total']);
                break;
            }
        }
        if ($baseDist === null || $baseDist == 0) $baseDist = 0;
        
        // Apply rebase to all waypoints
        foreach ($wps as &$w) {
            if (isset($w['dist_total'])) {
                $w['dist_total'] = round(max(0, floatval($w['dist_total']) - $baseDist), 3);
            }
            if (isset($w['dist_partial'])) {
                // Partial of first waypoint is 0; others stay as-is
                if (isset($w['entry_number']) && intval($w['entry_number']) === 0) {
                    $w['dist_partial'] = 0;
                }
            }
        }
        unset($w);
        // Force first waypoint's partial to 0
        if (count($wps) > 0) {
            $wps[0]['dist_total'] = 0;
            $wps[0]['dist_partial'] = 0;
        }
        
        $num = 1;
        foreach ($wps as $w) {
            $t = is_array($w['t'] ?? null) ? $w['t'] : rb_legacy_tulip($w['tulip'] ?? 'straight');
            $t = rb_tulip_model(['tulip_json' => json_encode($t)]);
            $pdo->prepare("INSERT INTO roadbook_entries (section_id,entry_number,cumulative_distance,partial_distance,tulip_type,tulip_json,instruction,note,cap_heading,gps_lat,gps_lng,hazard_icons,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,NOW())")
                ->execute([$sid,$num,round(floatval($w['dist_total']),3),round(floatval($w['dist_partial']),3),rb_tulip_name($t),json_encode($t),$w['instruction']??'',$w['notes']??'',$w['cap']??null,$w['lat']??null,$w['lng']??null,json_encode($w['icons']??[])]);
            $num++;
        }
        echo json_encode(['success'=>true,'count'=>count($wps)]);
    } catch (PDOException $e) { echo json_encode(['success'=>false,'error'=>$e->getMessage()]); }
    exit;
}

$events = $pdo->query("SELECT id,event_name FROM rally_events ORDER BY event_date DESC")->fetchAll();
$eventId = intval($_GET['event_id']??($events[0]['id']??0));
$sections = [];
if ($eventId) {
    $s = $pdo->prepare("SELECT id,section_name,section_code,distance_km,start_lat,start_lng,end_lat,end_lng FROM rally_sections WHERE event_id=? ORDER BY section_name");
    $s->execute([$eventId]); $sections = $s->fetchAll();
}
$sectionId = intval($_GET['section_id']??($sections[0]['id']??0));
$section = null;
foreach ($sections as $s) { if ($s['id']==$sectionId) { $section=$s; break; } }
$existing = [];
if ($sectionId) {
    try {
        $s = $pdo->prepare("SELECT * FROM roadbook_entries WHERE section_id=? ORDER BY entry_number");
        $s->execute([$sectionId]); $existing = $s->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {}
}
$rbMeta = null;
if ($section) {
    $ev = '';
    foreach ($events as $e) if ((int)$e['id'] === $eventId) $ev = $e['event_name'];
    $rbMeta = rb_meta($pdo, $section + ['event_name' => $ev]);
}
$MAPBOX = 'pk.eyJ1Ijoid2FuZ2licmlhbiIsImEiOiJjbXVoMzR1bzIwbXd5MnpwZjEyeXY2MXAxIn0.TOkvSusn9yfQ6aImJxkn2Q';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>Roadbook Builder — Rally Hub</title><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
<link href="https://api.mapbox.com/mapbox-gl-js/v3.3.0/mapbox-gl.css" rel="stylesheet">
<script src="https://api.mapbox.com/mapbox-gl-js/v3.3.0/mapbox-gl.js"></script>
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;700;800;900&family=Barlow:wght@400;500;600&family=JetBrains+Mono:wght@500;700&display=swap" rel="stylesheet">
<style>
:root{--bg:#F0EDE6;--surface:#FFF;--surface2:#F7F4EF;--border:rgba(0,0,0,0.08);--amber:#D9831E;--amber-lt:#FEF3E2;--green:#1E9E5A;--red:#D7263D;--red-lt:#FDECEA;--blue:#1565C0;--blue-lt:#E3F0FF;--mist:#6B7280;--text:#1A1D23;--heading:#111318;}
*{box-sizing:border-box;margin:0;padding:0;}
body{background:var(--bg);color:var(--text);font-family:Barlow,sans-serif;height:100vh;overflow:hidden;}
.topbar{background:var(--heading);display:flex;align-items:center;padding:0 16px;height:52px;gap:12px;position:relative;z-index:200;}
.brand{font-family:"Barlow Condensed",sans-serif;font-size:1.1rem;font-weight:800;text-transform:uppercase;color:#fff;display:flex;align-items:center;gap:7px;text-decoration:none;}
.brand i{color:var(--amber);}
.tnav{display:flex;align-items:center;gap:2px;flex:1;overflow-x:auto;}
.tnav a{color:rgba(255,255,255,0.5);text-decoration:none;padding:0 10px;height:52px;display:flex;align-items:center;font-family:"Barlow Condensed",sans-serif;font-weight:600;font-size:0.76rem;text-transform:uppercase;border-bottom:3px solid transparent;white-space:nowrap;}
.tnav a:hover{color:#fff;}
.tnav a.act{color:var(--amber);border-bottom-color:var(--amber);}
.tnav a.cta{background:var(--amber);color:#fff;border-radius:6px;height:32px;border-bottom:none;padding:0 12px;}
.tnav a.ctab{background:var(--blue);color:#fff;border-radius:6px;height:32px;border-bottom:none;padding:0 12px;}
.builder{display:grid;grid-template-columns:1fr 420px;height:calc(100vh - 52px);}
.map-wrap{position:relative;height:100%;}
#map{width:100%;height:100%;}
.map-tools{position:absolute;top:10px;left:10px;z-index:10;display:flex;flex-direction:column;gap:6px;}
.map-btn{background:#fff;border:none;border-radius:8px;width:38px;height:38px;display:flex;align-items:center;justify-content:center;cursor:pointer;box-shadow:0 2px 8px rgba(0,0,0,0.2);font-size:0.85rem;color:var(--text);transition:all 0.15s;}
.map-btn:hover{background:var(--amber);color:#fff;}
.map-btn.active{background:var(--blue);color:#fff;}
.map-btn.red{background:var(--red);color:#fff;}
.import-bar{position:absolute;bottom:10px;left:10px;z-index:10;background:#fff;border-radius:10px;padding:8px 12px;box-shadow:0 2px 12px rgba(0,0,0,0.15);display:flex;align-items:center;gap:8px;font-size:0.75rem;}
.import-bar label{background:var(--blue);color:#fff;padding:5px 10px;border-radius:6px;cursor:pointer;font-family:"Barlow Condensed",sans-serif;font-weight:700;text-transform:uppercase;font-size:0.72rem;}
#kmlInput{display:none;}
.snap-toggle{position:absolute;top:10px;right:10px;z-index:10;background:#fff;border-radius:8px;padding:6px 12px;box-shadow:0 2px 8px rgba(0,0,0,0.2);display:flex;align-items:center;gap:8px;font-size:0.75rem;font-family:"Barlow Condensed",sans-serif;font-weight:700;text-transform:uppercase;cursor:pointer;}
.snap-toggle input{accent-color:var(--blue);}
.panel{background:var(--surface);border-left:1px solid var(--border);display:flex;flex-direction:column;height:100%;overflow:hidden;}
.stage-sel{padding:12px;border-bottom:1px solid var(--border);flex-shrink:0;}
.sel-row{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-bottom:8px;}
.slbl{font-family:"Barlow Condensed",sans-serif;font-weight:700;text-transform:uppercase;font-size:0.68rem;color:var(--mist);margin-bottom:3px;display:block;}
.ssel{background:var(--surface2);border:1px solid var(--border);color:var(--text);padding:7px 10px;border-radius:6px;font-family:Barlow,sans-serif;font-size:0.8rem;width:100%;outline:none;}
.wp-list{flex:1;overflow-y:auto;padding:8px;}
.wp-item{background:var(--surface2);border:1px solid var(--border);border-radius:9px;padding:8px 10px;margin-bottom:6px;display:grid;grid-template-columns:24px 56px 46px 1fr auto;gap:7px;align-items:center;cursor:pointer;transition:all 0.12s;}
.wp-item:hover{border-color:var(--amber);}
.wp-item.sel{border-color:var(--amber);background:var(--amber-lt);}
.wp-item.wp-start{border-left:3px solid var(--green);}
.wp-item.wp-finish{border-left:3px solid var(--red);}
.wp-item.wp-hazard{border-left:3px solid #FF6600;}
.wp-item.wp-normal{border-left:3px solid var(--blue);}
.wi-num{font-family:"JetBrains Mono",monospace;font-size:0.72rem;color:var(--mist);text-align:center;}
.wi-icon{font-size:1.2rem;text-align:center;}
.wi-km{font-family:"JetBrains Mono",monospace;font-size:0.75rem;color:var(--amber);text-align:center;}
.wi-type{font-family:"Barlow Condensed",sans-serif;font-weight:800;text-transform:uppercase;font-size:0.76rem;}
.wi-cap{font-family:"JetBrains Mono",monospace;font-size:0.62rem;color:var(--mist);}
.wi-del{background:none;border:none;color:var(--mist);cursor:pointer;font-size:0.82rem;padding:3px;}
.wi-del:hover{color:var(--red);}
.wp-icons-mini{display:flex;gap:2px;flex-wrap:wrap;margin-top:2px;}
.wp-icons-mini img{width:18px;height:18px;}
.edit-panel{border-top:1px solid var(--border);padding:12px;flex-shrink:0;background:var(--surface2);display:none;max-height:70vh;overflow-y:auto;}
.edit-panel.show{display:block;}
.edit-title{font-family:"Barlow Condensed",sans-serif;font-weight:800;text-transform:uppercase;font-size:0.85rem;color:var(--amber);margin-bottom:10px;display:flex;align-items:center;justify-content:space-between;}
.tulip-grid{display:grid;grid-template-columns:repeat(5,1fr);gap:4px;margin-bottom:10px;}
.tul-ed{display:flex;gap:8px;margin-bottom:6px;}
.tul-canvas{flex:0 0 166px;height:120px;border-radius:4px;overflow:hidden;cursor:crosshair;box-shadow:0 0 0 1px var(--border);}
.tul-canvas svg{display:block;width:166px;height:120px;}
.tul-tools{flex:1;display:flex;flex-direction:column;gap:5px;min-width:0;}
.tul-seg{display:flex;border:1px solid var(--border);border-radius:6px;overflow:hidden;}
.tul-seg button{flex:1;border:none;background:var(--surface);padding:5px 2px;font-family:"Barlow Condensed",sans-serif;font-weight:700;font-size:0.68rem;text-transform:uppercase;cursor:pointer;color:var(--mist);}
.tul-seg button.on{background:var(--amber);color:#fff;}
.tul-hint{font-size:0.66rem;color:var(--mist);line-height:1.25;}
.tul-chk{font-size:0.72rem;display:flex;align-items:center;gap:5px;cursor:pointer;}
.tul-clear{border:1px solid var(--border);background:none;border-radius:5px;padding:4px;font-size:0.66rem;cursor:pointer;color:var(--mist);}
.tul-presets{display:grid;grid-template-columns:repeat(6,1fr);gap:4px;margin-bottom:10px;}
.tul-presets button{border:1.5px solid var(--border);border-radius:4px;padding:0;background:#fff;cursor:pointer;overflow:hidden;}
.tul-presets button:hover{border-color:var(--amber);}
.tul-presets svg{display:block;width:100%;height:auto;}
.wi-tul svg{display:block;width:56px;height:40px;border-radius:2px;}
.meta-modal{position:fixed;inset:0;background:rgba(0,0,0,.45);display:none;align-items:center;justify-content:center;z-index:9999;padding:16px;}
.meta-modal.show{display:flex;}
.meta-box{background:#fff;border-radius:10px;padding:16px;width:min(520px,100%);max-height:92vh;overflow:auto;}
.meta-box h4{display:flex;justify-content:space-between;align-items:center;margin:0 0 4px;font-family:"Barlow Condensed",sans-serif;text-transform:uppercase;}
.meta-box h4 button{background:none;border:none;cursor:pointer;color:var(--mist);}
.meta-note{font-size:0.75rem;color:var(--mist);margin:0 0 10px;}
.meta-grid{display:grid;grid-template-columns:1fr 1fr;gap:8px;}
.meta-grid label{display:flex;flex-direction:column;gap:3px;font-size:0.68rem;font-weight:700;text-transform:uppercase;color:var(--mist);font-family:"Barlow Condensed",sans-serif;}
.meta-grid label.wide{grid-column:1/-1;}
.meta-grid input,.meta-grid select{padding:7px;border:1px solid var(--border);border-radius:6px;font-size:0.85rem;font-family:Barlow,sans-serif;color:#000;}
.meta-grid input[type=color]{padding:2px;height:34px;}
.meta-save{margin-top:12px;width:100%;background:var(--amber);color:#fff;border:none;padding:10px;border-radius:7px;font-family:"Barlow Condensed",sans-serif;font-weight:800;text-transform:uppercase;cursor:pointer;}
.t-btn{background:var(--surface);border:1.5px solid var(--border);border-radius:6px;padding:5px 2px;display:flex;flex-direction:column;align-items:center;gap:1px;cursor:pointer;transition:all 0.12s;font-size:0.95rem;}
.t-btn:hover,.t-btn.sel{border-color:var(--amber);background:var(--amber-lt);}
.t-btn span{font-family:"Barlow Condensed",sans-serif;font-weight:700;text-transform:uppercase;font-size:0.5rem;color:var(--mist);text-align:center;}
.t-btn.sel span{color:var(--amber);}
.cap-box{background:var(--surface);border:1px solid var(--border);border-radius:6px;padding:6px 10px;margin-bottom:8px;display:flex;align-items:center;gap:8px;}
.cap-val{font-family:"JetBrains Mono",monospace;font-weight:700;font-size:1rem;color:var(--blue);}
.cap-lbl{font-family:"Barlow Condensed",sans-serif;text-transform:uppercase;font-size:0.65rem;color:var(--mist);}
.edit-note{width:100%;background:var(--surface);border:1px solid var(--border);border-radius:6px;padding:8px 10px;font-family:Barlow,sans-serif;font-size:0.85rem;color:var(--text);outline:none;margin-bottom:8px;}
.edit-note:focus{border-color:var(--amber);}
/* ── ICON PICKER TABS ── */
.icon-tabs{display:flex;flex-wrap:wrap;gap:3px;margin:10px 0 8px;border-bottom:2px solid var(--border);padding-bottom:6px;}
.icon-tab{background:var(--surface);border:1.5px solid var(--border);border-radius:5px;padding:5px 8px;font-family:"Barlow Condensed",sans-serif;font-weight:700;text-transform:uppercase;font-size:0.65rem;color:var(--mist);cursor:pointer;transition:all 0.12s;white-space:nowrap;}
.icon-tab:hover{border-color:var(--amber);color:var(--amber);}
.icon-tab.act{background:var(--amber);color:#fff;border-color:var(--amber);}
.icon-pane{display:none;max-height:230px;overflow-y:auto;background:var(--surface);border:1px solid var(--border);border-radius:6px;padding:8px;margin-bottom:10px;}
.icon-pane.act{display:block;}
.icon-grid{display:grid;grid-template-columns:repeat(6,1fr);gap:5px;}
.icon-cell{background:var(--surface2);border:1.5px solid var(--border);border-radius:5px;padding:3px;display:flex;flex-direction:column;align-items:center;gap:1px;cursor:pointer;transition:all 0.12s;user-select:none;}
.icon-cell:hover{border-color:var(--amber);transform:scale(1.05);}
.icon-cell.on{border-color:var(--red);background:var(--red-lt);}
.icon-cell img,.icon-cell svg{width:36px;height:36px;display:block;object-fit:contain;}
.icon-cell .lbl{font-family:"Barlow Condensed",sans-serif;font-weight:700;font-size:0.48rem;color:var(--mist);text-transform:uppercase;text-align:center;line-height:1;}
/* Note text buttons */
.note-grid{display:grid;grid-template-columns:repeat(5,1fr);gap:5px;}
.note-btn{background:var(--surface2);border:1.5px solid var(--border);border-radius:5px;padding:8px 4px;font-family:"Barlow Condensed",sans-serif;font-weight:800;font-size:0.75rem;color:var(--text);cursor:pointer;transition:all 0.12s;text-align:center;}
.note-btn:hover{border-color:var(--amber);background:var(--amber-lt);}
.note-btn.on{border-color:var(--red);background:var(--red-lt);color:var(--red);}
.bottom-bar{background:var(--surface);border-top:1px solid var(--border);padding:10px 12px;flex-shrink:0;display:flex;gap:8px;}
.btn-save{flex:1;background:var(--amber);color:#fff;border:none;padding:11px;border-radius:7px;font-family:"Barlow Condensed",sans-serif;font-weight:900;text-transform:uppercase;font-size:0.9rem;cursor:pointer;}
.btn-pdf{background:var(--red-lt);color:var(--red);border:1px solid rgba(215,38,61,0.2);padding:9px 10px;border-radius:7px;font-family:"Barlow Condensed",sans-serif;font-weight:700;text-transform:uppercase;font-size:0.75rem;cursor:pointer;text-decoration:none;display:flex;align-items:center;gap:4px;}
.btn-gpx{background:var(--blue-lt);color:var(--blue);border:1px solid rgba(21,101,192,0.2);padding:9px 10px;border-radius:7px;font-family:"Barlow Condensed",sans-serif;font-weight:700;text-transform:uppercase;font-size:0.75rem;cursor:pointer;text-decoration:none;display:flex;align-items:center;gap:4px;}
.toast{position:fixed;bottom:20px;left:50%;transform:translateX(-50%);background:var(--green);color:#fff;padding:10px 22px;border-radius:20px;font-family:"Barlow Condensed",sans-serif;font-weight:700;text-transform:uppercase;font-size:0.82rem;display:none;z-index:1000;box-shadow:0 4px 20px rgba(0,0,0,0.2);}
.toast.show{display:block;}
.empty{text-align:center;padding:30px 16px;color:var(--mist);}
.empty i{font-size:2rem;color:var(--amber);opacity:0.35;display:block;margin-bottom:8px;}
@media(max-width:900px){.builder{grid-template-columns:1fr;}.panel{height:50vh;}}

.autodetect-panel{position:absolute;top:10px;right:180px;z-index:10;background:#fff;border-radius:10px;padding:12px;box-shadow:0 2px 12px rgba(0,0,0,0.2);display:none;min-width:260px;font-size:0.75rem;font-family:Barlow,sans-serif;}
.autodetect-panel.show{display:block;}
.autodetect-panel h4{font-family:"Barlow Condensed",sans-serif;font-weight:800;text-transform:uppercase;font-size:0.85rem;color:var(--amber);margin-bottom:10px;display:flex;justify-content:space-between;align-items:center;}
.autodetect-panel label{display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;font-family:"Barlow Condensed",sans-serif;font-weight:600;text-transform:uppercase;font-size:0.7rem;color:var(--mist);}
.autodetect-panel input[type=number]{width:70px;padding:4px 6px;border:1px solid var(--border);border-radius:4px;font-family:"JetBrains Mono",monospace;font-size:0.72rem;text-align:right;}
.autodetect-panel .hint{font-size:0.65rem;color:var(--mist);margin-top:6px;line-height:1.4;}
.review-bar{position:absolute;bottom:60px;left:50%;transform:translateX(-50%);z-index:15;background:#fff;border-radius:10px;padding:10px 16px;box-shadow:0 4px 20px rgba(0,0,0,0.25);display:none;align-items:center;gap:12px;font-family:"Barlow Condensed",sans-serif;}
.review-bar.show{display:flex;}
.review-bar .summary{font-size:0.85rem;font-weight:700;color:var(--text);}
.review-bar .summary b{color:var(--amber);}
.review-bar button{padding:6px 14px;border-radius:6px;border:none;font-family:"Barlow Condensed",sans-serif;font-weight:800;text-transform:uppercase;font-size:0.72rem;cursor:pointer;}
.review-bar .btn-accept{background:var(--green);color:#fff;}
.review-bar .btn-discard{background:var(--red-lt);color:var(--red);border:1px solid rgba(215,38,61,0.2);}

</style>
</head>
<body>
<div class="toast" id="toast"></div>

<nav class="topbar">
    <a class="brand" href="index.php"><img src="uploads/rallyhublogo.png" alt="Rally Hub" class="rh-logo" style="height:32px;width:auto;vertical-align:middle;background:#fff;border-radius:6px;padding:2px 6px;"></a>
    <div class="tnav">
        <a href="index.php">Dashboard</a>
        <a href="roadbook_builder.php" class="act">Build Roadbook</a>
        <a href="roadbook.php">View Roadbook</a>
        <a href="roadbook_pdf.php?section_id=<?=$sectionId?>" target="_blank" class="cta"><i class="fas fa-file-pdf"></i> PDF</a>
        <a href="roadbook_export_gpx.php?section_id=<?=$sectionId?>" target="_blank" class="ctab"><i class="fas fa-download"></i> GPX</a>
    </div>
</nav>

<div class="builder">
    <div class="map-wrap">
        <div id="map"></div>
        <div class="map-tools">
            <button class="map-btn active" id="btnAddWP" onclick="setMode('add')" title="Add Waypoint"><i class="fas fa-map-pin"></i></button>
            <button class="map-btn" id="btnPan" onclick="setMode('pan')" title="Pan Map"><i class="fas fa-hand"></i></button>
            <button class="map-btn red" onclick="clearAll()" title="Clear All"><i class="fas fa-trash"></i></button>
            <button class="map-btn" onclick="fitBounds()" title="Fit to Stage"><i class="fas fa-compress-arrows-alt"></i></button>
            <button class="map-btn" id="btnAuto" onclick="toggleAutoDetect()" title="Auto-detect turns from track"><i class="fas fa-magic"></i></button>
            <button class="map-btn" id="btnAutoSettings" onclick="toggleSettings()" title="Auto-detect settings" style="font-size:0.65rem;"><i class="fas fa-sliders"></i></button>
        </div>
        <div class="snap-toggle" onclick="snapEnabled=!snapEnabled;this.querySelector('input').checked=snapEnabled;">
            <input type="checkbox" id="snapCheck" checked>
            <label for="snapCheck">Snap to Roads</label>
        </div>
        <div class="import-bar">
            <span style="color:var(--mist);">Import track:</span>
            <label for="kmlInput"><i class="fas fa-upload"></i> KML / GPX</label>
            <input type="file" id="kmlInput" accept=".kml,.gpx" onchange="importFile(this)">
        </div>
        <!-- Auto-detect settings panel -->
        <div class="autodetect-panel" id="autoPanel">
            <h4>⚙ Auto-Detect Settings <button onclick="toggleSettings()" style="background:none;border:none;cursor:pointer;color:var(--mist);"><i class="fas fa-times"></i></button></h4>
            <label>Simplify (m) <input type="number" id="cfgSimplify" value="8" min="1" max="50" step="1"></label>
            <label>Turn threshold (°) <input type="number" id="cfgTurn" value="15" min="5" max="90" step="1"></label>
            <label>Min spacing (m) <input type="number" id="cfgSpacing" value="40" min="10" max="500" step="5"></label>
            <label>Straight marks (m) <input type="number" id="cfgStraight" value="500" min="0" max="5000" step="50"></label>
            <div class="hint">
                Lower <b>simplify</b> = more points kept.<br>
                Lower <b>turn threshold</b> = more waypoints.<br>
                Set <b>straight marks</b> to 0 to disable.
            </div>
        </div>

        <!-- Review bar (appears after auto-detect) -->
        <div class="review-bar" id="reviewBar">
            <span class="summary" id="reviewSummary">✨ <b>0</b> waypoints detected</span>
            <button class="btn-accept" onclick="acceptAutoDetect()">✓ Accept</button>
            <button class="btn-discard" onclick="discardAutoDetect()">✗ Discard</button>
        </div>

    </div>

    <div class="panel">
        <div class="stage-sel">
            <div class="sel-row">
                <div>
                    <span class="slbl">Event</span>
                    <select class="ssel" onchange="location='roadbook_builder.php?event_id='+this.value">
                        <?php foreach($events as $ev):?>
                        <option value="<?=$ev['id']?>" <?=$ev['id']==$eventId?'selected':''?>><?=htmlspecialchars($ev['event_name'])?></option>
                        <?php endforeach;?>
                    </select>
                </div>
                <div>
                    <span class="slbl">Stage</span>
                    <select class="ssel" onchange="location='roadbook_builder.php?event_id=<?=$eventId?>&section_id='+this.value">
                        <option value="">— Select —</option>
                        <?php foreach($sections as $s):?>
                        <option value="<?=$s['id']?>" <?=$s['id']==$sectionId?'selected':''?>><?=htmlspecialchars(($s['section_code']?$s['section_code'].' — ':'').$s['section_name'].' ('.$s['distance_km'].'km)')?></option>
                        <?php endforeach;?>
                    </select>
                </div>
            </div>
            <div style="font-size:0.72rem;color:var(--mist);display:flex;align-items:center;gap:6px;">
                <i class="fas fa-circle-info" style="color:var(--amber);"></i>
                Click map to place waypoints · Click waypoint to edit · Double-click to delete
            </div>
        </div>

        <div class="wp-list" id="wpList">
            <div class="empty" id="emptyMsg">
                <i class="fas fa-map-pin"></i>
                <p>Click on the map to place waypoints at each junction.</p>
                <p style="margin-top:6px;font-size:0.72rem;">Or import a KML/GPX track file.</p>
            </div>
        </div>

        <div class="edit-panel" id="editPanel">
            <div class="edit-title">
                <span id="editTitle">Edit Junction</span>
                <button onclick="closeEdit()" style="background:none;border:none;color:var(--mist);cursor:pointer;"><i class="fas fa-times"></i></button>
            </div>

            <div class="cap-box" id="capBox" style="display:none;">
                <div style="font-size:1.3rem;">🧭</div>
                <div>
                    <div class="cap-val" id="capVal">—</div>
                    <div class="cap-lbl">CAP Heading (bearing to next)</div>
                </div>
            </div>

            <div style="font-family:'Barlow Condensed',sans-serif;font-weight:700;text-transform:uppercase;font-size:0.7rem;color:var(--mist);margin-bottom:5px;">Tulip diagram</div>
            <div class="tul-ed">
                <div id="tulCanvas" class="tul-canvas" title="Click to place"></div>
                <div class="tul-tools">
                    <div class="tul-seg" id="tulTool">
                        <button data-tool="exit" class="on">Exit road</button>
                        <button data-tool="road">Side road</button>
                        <button data-tool="mark">Mark</button>
                    </div>
                    <div class="tul-hint" id="tulHint">Click where the route leaves the junction.</div>
                    <label class="tul-chk"><input type="checkbox" id="tulIsland"> Island / roundabout</label>
                    <select id="tulKind" class="edit-note" style="padding:5px;margin:0;">
                        <option value="normal">Normal box</option>
                        <option value="ff">Flying finish (FF)</option>
                        <option value="stop">STOP control</option>
                    </select>
                    <button class="tul-clear" onclick="tulClear()">Clear side roads &amp; marks</button>
                </div>
            </div>
            <div class="tul-presets" id="tulPresets"></div>

            <div style="font-family:'Barlow Condensed',sans-serif;font-weight:700;text-transform:uppercase;font-size:0.7rem;color:var(--mist);margin-bottom:2px;"><i class="fas fa-icons" style="color:var(--amber);margin-right:5px;"></i>Roadbook Icons</div>
            <div class="icon-tabs" id="iconTabs"></div>
            <div id="iconPanes"></div>

            <label style="display:block;font-family:'Barlow Condensed',sans-serif;font-weight:700;text-transform:uppercase;font-size:0.7rem;color:var(--mist);margin-bottom:3px;">Information (shown in roadbook)</label>
            <textarea class="edit-note" id="editNote" rows="3" placeholder="Information text — e.g.&#10;UNDER BRIDGE&#10;Hospital on right&#10;Speed 50 km/h" style="resize:vertical;min-height:60px;font-family:Barlow,sans-serif;"></textarea>
            <label style="display:block;font-family:'Barlow Condensed',sans-serif;font-weight:700;text-transform:uppercase;font-size:0.7rem;color:var(--mist);margin-bottom:3px;margin-top:8px;">Short Instruction (list label)</label>
            <input type="text" class="edit-note" id="editInstruction" placeholder="e.g. Hard Left — Highway junction">

            <button onclick="applyEdit()" style="width:100%;background:var(--amber);color:#fff;border:none;padding:10px;border-radius:7px;font-family:'Barlow Condensed',sans-serif;font-weight:800;text-transform:uppercase;cursor:pointer;"><i class="fas fa-check"></i> Apply Changes</button>
        </div>

        <div class="bottom-bar">
            <button class="btn-gpx" onclick="openMeta()" title="Road book header"><i class="fas fa-heading"></i> Header</button>
            <a class="btn-pdf" href="roadbook_pdf.php?section_id=<?=$sectionId?>" target="_blank"><i class="fas fa-file-pdf"></i> PDF</a>
            <a class="btn-gpx" href="roadbook_export_gpx.php?section_id=<?=$sectionId?>" target="_blank"><i class="fas fa-download"></i> GPX</a>
            <button class="btn-save" onclick="saveAll()"><i class="fas fa-save"></i> Save Roadbook</button>
        </div>
    </div>
</div>

<div class="meta-modal" id="metaModal" onclick="if(event.target===this)closeMeta()">
  <form class="meta-box" id="metaForm" onsubmit="saveMeta(event)">
    <h4>Road book header <button type="button" onclick="closeMeta()"><i class="fas fa-times"></i></button></h4>
    <p class="meta-note">Printed at the top of every page, as in the FMU road book.</p>
    <div class="meta-grid">
      <label>Day<input name="day_label" value="<?=htmlspecialchars($rbMeta['day_label']??'')?>" placeholder="DAY 1"></label>
      <label>Title colour<input name="title_color" type="color" value="<?=htmlspecialchars($rbMeta['title_color']??'#00B050')?>"></label>
      <label class="wide">Title<input name="title" value="<?=htmlspecialchars($rbMeta['title']??'')?>" placeholder="FMU SPRINT 4 2026"></label>
      <label class="wide">From TC<input name="from_tc" value="<?=htmlspecialchars($rbMeta['from_tc']??'')?>" placeholder="START- LANE -A"></label>
      <label class="wide">To TC<input name="to_tc" value="<?=htmlspecialchars($rbMeta['to_tc']??'')?>" placeholder="FF - LANE -A"></label>
      <label>Distance (km)<input name="total_km" type="number" step="0.01" value="<?=htmlspecialchars((string)($rbMeta['total_km']??''))?>" placeholder="to the STOP"></label>
      <label>Time allowed (hr:min)<input name="time_allowed" value="<?=htmlspecialchars($rbMeta['time_allowed']??'')?>" placeholder="00:05"></label>
      <label>Comp section name<input name="comp_name" value="<?=htmlspecialchars($rbMeta['comp_name']??'')?>" placeholder="LANE A"></label>
      <label>Comp distance (km)<input name="comp_km" type="number" step="0.01" value="<?=htmlspecialchars((string)($rbMeta['comp_km']??''))?>" placeholder="start to FF"></label>
      <label>Paper<select name="paper"><option<?=($rbMeta['paper']??'')!=='A4'?' selected':''?>>Letter</option><option<?=($rbMeta['paper']??'')==='A4'?' selected':''?>>A4</option></select></label>
    </div>
    <button type="submit" class="meta-save"><i class="fas fa-check"></i> Save header</button>
  </form>
</div>

<script src="roadbook_tulip.js?v=1"></script>
<script>
mapboxgl.accessToken = '<?=$MAPBOX?>';

const SID = <?=$sectionId?:0?>;
const SEC = <?=$section?json_encode(['slat'=>floatval($section['start_lat']),'slng'=>floatval($section['start_lng']),'elat'=>floatval($section['end_lat']),'elng'=>floatval($section['end_lng']),'km'=>floatval($section['distance_km']),'name'=>$section['section_name'],'code'=>$section['section_code']]):'null'?>;

let waypoints = <?=json_encode(array_map(fn($e)=>[
    'lat'       => floatval($e['gps_lat']??0) ?: null,
    'lng'       => floatval($e['gps_lng']??0) ?: null,
    'dist_total'=> floatval($e['cumulative_distance']),
    'dist_partial'=> floatval($e['partial_distance']),
    'tulip'     => $e['tulip_type']??'straight',
    't'         => rb_tulip_model($e),
    'instruction'=> $e['instruction']??'',
    'notes'     => $e['note']??'',
    'cap'       => $e['cap_heading']??null,
    'icons'     => json_decode($e['hazard_icons']??'[]', true)??[],
], $existing))?>;

let mode = 'add';
let snapEnabled = true;
let selectedIdx = null;
let markers = [];

// ── TULIP TYPES ──
const TULIPS = [
    {id:'start',l:'Start',e:'🔴'},{id:'finish',l:'Finish',e:'🏁'},
    {id:'straight',l:'Straight',e:'↑'},{id:'slight_left',l:'Sl.L',e:'↖'},
    {id:'slight_right',l:'Sl.R',e:'↗'},{id:'easy_left',l:'Easy L',e:'↰'},
    {id:'easy_right',l:'Easy R',e:'↱'},{id:'medium_left',l:'Med L',e:'↩'},
    {id:'medium_right',l:'Med R',e:'↪'},{id:'tight_left',l:'Tight L',e:'⬅'},
    {id:'tight_right',l:'Tight R',e:'➡'},{id:'hairpin_left',l:'Hairpin L',e:'⟵'},
    {id:'hairpin_right',l:'Hairpin R',e:'⟶'},{id:'t_left',l:'T-Jct L',e:'◁'},
    {id:'t_right',l:'T-Jct R',e:'▷'},{id:'t_straight',l:'T-Str',e:'△'},
    {id:'crossroads_left',l:'X-Rds L',e:'←'},{id:'crossroads_right',l:'X-Rds R',e:'→'},
    {id:'crossroads_straight',l:'X-Rds S',e:'↕'},{id:'roundabout_left',l:'R.About L',e:'↺'},
    {id:'roundabout_right',l:'R.About R',e:'↻'},{id:'tc',l:'TC/Stop',e:'🛑'},
    {id:'service',l:'Service',e:'🔧'},{id:'keep_left',l:'Keep L',e:'◂'},
    {id:'keep_right',l:'Keep R',e:'▸'},
];
const EM = {}; TULIPS.forEach(t=>EM[t.id]=t.e);

// ── ICON CATEGORIES (manifest) ──
// Each entry: {file: 'name.svg' or 'name.png', code: 'A1', tip: 'Description'}
const ICON_CATALOG = {
    signs: {
        label: 'Signs',
        icons: [
            {file:'warn_generic.svg',      code:'A1',  tip:'Generic warning'},
            {file:'warn_curve_right.svg',  code:'A2',  tip:'Curve right'},
            {file:'warn_curve_left.svg',   code:'A3',  tip:'Curve left'},
            {file:'warn_bumpy.svg',        code:'A4',  tip:'Bumpy road'},
            {file:'warn_bump.svg',         code:'A5',  tip:'Bump'},
            {file:'warn_dip.svg',          code:'A6',  tip:'Dip'},
            {file:'warn_narrow_left.svg',  code:'A7',  tip:'Narrow left'},
            {file:'warn_narrow_right.svg', code:'A8',  tip:'Narrow right'},
            {file:'warn_steep_down.svg',   code:'A9',  tip:'Steep descent'},
            {file:'warn_steep_up.svg',     code:'A10', tip:'Steep ascent'},
            {file:'warn_slippery.svg',     code:'A11', tip:'Slippery'},
            {file:'warn_rocks.svg',        code:'A12', tip:'Falling rocks'},
            {file:'warn_pedestrian.svg',   code:'A13', tip:'Pedestrians'},
            {file:'warn_children.svg',     code:'A14', tip:'Children'},
            {file:'warn_animals.svg',      code:'A15', tip:'Animals'},
            {file:'warn_roadworks.svg',    code:'A16', tip:'Roadworks'},
            {file:'warn_rail_crossing.svg',code:'A17', tip:'Railway crossing'},
            {file:'warn_bridge.svg',       code:'A18', tip:'Bridge'},
            {file:'warn_wind.svg',         code:'A19', tip:'Crosswind'},
            {file:'warn_twoway.svg',       code:'A20', tip:'Two-way traffic'},
        ]
    },
    speed: {
        label: 'Speed',
        icons: [
            {file:'tsd.svg', code:'TSD', tip:'TSD Time'},
            ...[5,10,15,20,25,30,35,40,45,50,55,60,65,70,75,80,85,90,95,100,
                110,120,125,130,135,140,145,150,155,160,165,170,175,180].map(n=>({file:`spd${n}.svg`, code:`S${n}`, tip:`${n} km/h`})),
            {file:'nospeed.svg', code:'S0', tip:'No speed'},
        ]
    },
    terrain: {
        label: 'Terrain',
        icons: [
            {file:'jump.svg',         code:'T1',  tip:'Jump'},
            {file:'crest.svg',        code:'T2',  tip:'Crest'},
            {file:'dip.svg',          code:'T3',  tip:'Dip'},
            {file:'water.svg',        code:'T4',  tip:'Water crossing'},
            {file:'ruts.svg',         code:'T5',  tip:'Ruts'},
            {file:'bumpy.svg',        code:'T6',  tip:'Bumpy'},
            {file:'rough.svg',        code:'T7',  tip:'Rough'},
            {file:'rocks.svg',        code:'T8',  tip:'Rocks'},
            {file:'sand.svg',         code:'T9',  tip:'Sand'},
            {file:'mud.svg',          code:'T10', tip:'Mud'},
            {file:'grass.svg',        code:'T11', tip:'Grass'},
            {file:'dir_straight.svg', code:'T12', tip:'Straight'},
            {file:'dir_left.svg',     code:'T13', tip:'Turn left'},
            {file:'dir_right.svg',    code:'T14', tip:'Turn right'},
            {file:'curve_easy.svg',   code:'T15', tip:'Easy curve'},
            {file:'curve_medium.svg', code:'T16', tip:'Medium curve'},
            {file:'curve_tight.svg',  code:'T17', tip:'Tight curve'},
            {file:'t_left.svg',       code:'T18', tip:'T-junction L'},
            {file:'t_right.svg',      code:'T19', tip:'T-junction R'},
            {file:'y_junction.svg',   code:'T20', tip:'Y-junction'},
            {file:'x_junction.svg',   code:'T21', tip:'Crossroads'},
            {file:'narrow.svg',       code:'T22', tip:'Narrow'},
            {file:'drop.svg',         code:'T23', tip:'Drop'},
        ]
    },
    note: {
        label: 'Note',
        icons: []
    },
    cap: {
        label: 'CAP',
        icons: Array.from({length:24}, (_,i) => {
            const deg = i*15;
            return {file:`cap${String(deg).padStart(3,'0')}.svg`, code:`CAP${deg}`, tip:`Heading ${deg}°`};
        })
    },
    danger: {
        label: 'Danger',
        icons: [
            {file:'warn.svg',       code:'D0', tip:'Warning'},
            {file:'dng1.svg',       code:'D1', tip:'Danger level 1'},
            {file:'dng2.svg',       code:'D2', tip:'Danger level 2'},
            {file:'dng3.svg',       code:'D3', tip:'Danger level 3'},
            {file:'stop.svg',       code:'D4', tip:'Stop'},
            {file:'arrow_left.svg', code:'D5', tip:'Sharp left'},
            {file:'arrow_right.svg',code:'D6', tip:'Sharp right'},
        ]
    },
    control: {
        label: 'Control',
        icons: [
            {file:'mand_straight.svg',   code:'C1', tip:'Go straight'},
            {file:'mand_right.svg',      code:'C2', tip:'Turn right'},
            {file:'mand_left.svg',       code:'C3', tip:'Turn left'},
            {file:'mand_roundabout.svg', code:'C4', tip:'Roundabout'},
            {file:'mand_pedestrian.svg', code:'C5', tip:'Pedestrian path'},
            {file:'prohibit_all.svg',    code:'C6', tip:'No entry'},
            {file:'prohibit_noentry.svg',code:'C7', tip:'Wrong way'},
            {file:'prohibit_noovertake.svg', code:'C8', tip:'No overtaking'},
            {file:'prohibit_nopark.svg', code:'C9', tip:'No parking'},
            {file:'prohibit_nostop.svg', code:'C10',tip:'No stopping'},
        ]
    },
    distance: {
        label: 'Distance',
        icons: [
            '25m','50m','75m','100m','125m','150m','175m','200m','225m','250m',
            '275m','300m','325m','350m','375m','400m','500m','1km','2km','3km',
            '4km','5km','10km','MODIF','INVIS'
        ].map(d => ({file:`${d}.svg`, code:`D${d}`, tip:d}))
    },
    landmarks: {
        label: 'Landmarks',
        icons: [
            {file:'village_left.svg',  code:'L1',  tip:'Village (L)'},
            {file:'take_straight.svg', code:'L2',  tip:'Take straight'},
            {file:'fuel.svg',          code:'L3',  tip:'Fuel'},
            {file:'medical.svg',       code:'L4',  tip:'Medical'},
            {file:'radio.svg',         code:'L5',  tip:'Radio point'},
            {file:'spectators.svg',    code:'L6',  tip:'Spectators'},
            {file:'tree.svg',          code:'L7',  tip:'Tree'},
            {file:'house.svg',         code:'L8',  tip:'House'},
            {file:'bridge.svg',        code:'L9',  tip:'Bridge'},
            {file:'water.svg',         code:'L10', tip:'Water'},
            {file:'windmill.svg',      code:'L11', tip:'Windmill'},
            {file:'railway.svg',       code:'L12', tip:'Railway'},
        ]
    },
};

// NOTE text abbreviations (not images)
const NOTE_CODES = [
    'ASS','DSS','P','PP','RO','P/','HP','HFP',
    'FR0','SA','GV','DN','DNX','DNT','L1','L2','L3',
    'VG','L','R','L/R','R/L','onL','onR','kpL','kpR',
    'kpS','-V','+V','ALT','/','IN','ET','A','CX',
    'E3','QT','TJS','NBX','IMP','EFF','ORN','BAD','RP','BTW',
];

const ICON_BASE = 'roadbook_icons/';

// ── TULIP EDITOR (free angles, same drawing as the PDF) ──
const TW = 166, TH = 120;
function tOf(w) { if (!w.t) w.t = RB.legacy(w.tulip); return w.t; }
let edT = null, edTool = 'exit';
const TUL_HINT = {exit:'Click where the route leaves the junction.', road:'Click to add a side road; click on one to remove it.', mark:'Click beside the road to add a white mark (house, tree, rock); click again to remove.'};
const TUL_PRESETS = [
    ['Straight',{exit:0}],['Keep L',{exit:-20,roads:[25]}],['Keep R',{exit:20,roads:[-25]}],
    ['Left',{exit:-90}],['Right',{exit:90}],['T left',{exit:-90,roads:[90]}],['T right',{exit:90,roads:[-90]}],
    ['Cross',{exit:0,roads:[-90,90]}],['Easy L',{exit:-45}],['Easy R',{exit:45}],['Hairpin L',{exit:-165}],['Hairpin R',{exit:165}],
];
function tulDraw() {
    if (!edT) return;
    const w = waypoints[selectedIdx];
    document.getElementById('tulCanvas').innerHTML = RB.svg(edT, selectedIdx + 1, edT.kind === 'ff' ? 0 : null, TW, TH);
    document.getElementById('tulIsland').checked = !!edT.island;
    document.getElementById('tulKind').value = edT.kind;
}
document.getElementById('tulCanvas').addEventListener('click', e => {
    if (!edT) return;
    const r = e.currentTarget.getBoundingClientRect();
    const a = Math.round(RB.angleAt(edT, (e.clientX - r.left) * TW / r.width, (e.clientY - r.top) * TH / r.height, TW, TH));
    const near = (list) => list.findIndex(x => Math.abs(((x - a + 540) % 360) - 180) < 14);
    if (edTool === 'exit') edT.exit = Math.abs(a) < 5 ? 0 : a;
    else { const k = edTool === 'road' ? 'roads' : 'marks', i = near(edT[k]); if (i >= 0) edT[k].splice(i, 1); else if (edT[k].length < 8) edT[k].push(a); }
    tulDraw();
});
document.querySelectorAll('#tulTool button').forEach(b => b.onclick = () => {
    edTool = b.dataset.tool;
    document.querySelectorAll('#tulTool button').forEach(x => x.classList.toggle('on', x === b));
    document.getElementById('tulHint').textContent = TUL_HINT[edTool];
});
document.getElementById('tulIsland').onchange = e => { if (edT) { edT.island = e.target.checked; tulDraw(); } };
document.getElementById('tulKind').onchange = e => { if (edT) { edT.kind = e.target.value; tulDraw(); } };
function tulClear() { if (edT) { edT.roads = []; edT.marks = []; tulDraw(); } }
(function () {
    const box = document.getElementById('tulPresets');
    TUL_PRESETS.forEach(([label, m]) => {
        const b = document.createElement('button'); b.type = 'button'; b.title = label;
        b.innerHTML = RB.svg(RB.norm(m), null, null, TW, TH);
        b.onclick = () => { if (!edT) return; const k = edT.kind; edT = RB.norm(m); edT.kind = k; tulDraw(); };
        box.appendChild(b);
    });
})();

// ── ROAD BOOK HEADER ──
function openMeta() { if (!SID) return showToast('Choose a stage first'); document.getElementById('metaModal').classList.add('show'); }
function closeMeta() { document.getElementById('metaModal').classList.remove('show'); }
async function saveMeta(ev) {
    ev.preventDefault();
    const fd = new FormData(document.getElementById('metaForm'));
    fd.append('action', 'save_meta'); fd.append('section_id', SID);
    try {
        const r = await (await fetch(location.pathname, {method:'POST', body:fd})).json();
        if (r.success) { closeMeta(); showToast('✓ Header saved'); } else showToast('Error: ' + (r.error || 'not saved'));
    } catch (e) { showToast('Network error'); }
}

// Build icon tabs + panes
let activeCat = 'signs';
function buildIconPicker() {
    const tabsEl = document.getElementById('iconTabs');
    const panesEl = document.getElementById('iconPanes');
    tabsEl.innerHTML = ''; panesEl.innerHTML = '';

    Object.entries(ICON_CATALOG).forEach(([key, cat]) => {
        const tab = document.createElement('button');
        tab.className = 'icon-tab' + (key===activeCat ? ' act' : '');
        tab.textContent = cat.label;
        tab.onclick = () => {
            activeCat = key;
            document.querySelectorAll('.icon-tab').forEach(x=>x.classList.remove('act'));
            tab.classList.add('act');
            document.querySelectorAll('.icon-pane').forEach(x=>x.classList.remove('act'));
            document.getElementById('pane-'+key).classList.add('act');
        };
        tabsEl.appendChild(tab);

        const pane = document.createElement('div');
        pane.className = 'icon-pane' + (key===activeCat ? ' act' : '');
        pane.id = 'pane-' + key;

        if (key === 'note') {
            const grid = document.createElement('div');
            grid.className = 'note-grid';
            NOTE_CODES.forEach(code => {
                const b = document.createElement('div');
                b.className = 'note-btn'; b.dataset.id = 'NOTE:'+code;
                b.textContent = code;
                b.onclick = () => b.classList.toggle('on');
                grid.appendChild(b);
            });
            pane.appendChild(grid);
        } else {
            const grid = document.createElement('div');
            grid.className = 'icon-grid';
            cat.icons.forEach(ic => {
                const cell = document.createElement('div');
                cell.className = 'icon-cell'; cell.dataset.id = key+':'+ic.code;
                cell.title = ic.tip + ' (' + ic.code + ')';
                const img = document.createElement('img');
                img.src = ICON_BASE + key + '/' + ic.file;
                img.alt = ic.tip;
                img.onerror = () => { img.style.opacity='0.3'; img.title='Missing: '+ic.file; };
                cell.appendChild(img);
                const lbl = document.createElement('div');
                lbl.className = 'lbl';
                lbl.textContent = ic.code;
                cell.appendChild(lbl);
                cell.onclick = () => cell.classList.toggle('on');
                grid.appendChild(cell);
            });
            pane.appendChild(grid);
        }
        panesEl.appendChild(pane);
    });
}
buildIconPicker();

// ── MATHS ──
function hav(a,b,c,d){const R=6371,dL=(c-a)*Math.PI/180,dN=(d-b)*Math.PI/180;const x=Math.sin(dL/2)**2+Math.cos(a*Math.PI/180)*Math.cos(c*Math.PI/180)*Math.sin(dN/2)**2;return R*2*Math.atan2(Math.sqrt(x),Math.sqrt(1-x));}
function brng(a,b,c,d){const dN=(d-b)*Math.PI/180;const y=Math.sin(dN)*Math.cos(c*Math.PI/180);const x=Math.cos(a*Math.PI/180)*Math.sin(c*Math.PI/180)-Math.sin(a*Math.PI/180)*Math.cos(c*Math.PI/180)*Math.cos(dN);return Math.round((Math.atan2(y,x)*180/Math.PI+360)%360);}
function bdiff(a,b){let d=b-a;while(d>180)d-=360;while(d<-180)d+=360;return d;}
function tulipFromAngle(angle){const a=Math.abs(angle);if(a>=150)return angle<0?'hairpin_left':'hairpin_right';if(a>=100)return angle<0?'tight_left':'tight_right';if(a>=55)return angle<0?'medium_left':'medium_right';if(a>=25)return angle<0?'easy_left':'easy_right';if(a>=10)return angle<0?'slight_left':'slight_right';return'straight';}

// ── MAP SETUP ──
const center = SEC ? [SEC.slng, SEC.slat] : [32.6488, 0.3479];
const map = new mapboxgl.Map({
    container: 'map',
    style: 'mapbox://styles/mapbox/satellite-streets-v12',
    center, zoom: SEC ? 13 : 10,
    attributionControl: false,
});
map.addControl(new mapboxgl.NavigationControl(), 'bottom-right');
map.addControl(new mapboxgl.ScaleControl(), 'bottom-left');

map.on('load', () => {
    map.addSource('route', {type:'geojson', data:{type:'Feature',geometry:{type:'LineString',coordinates:[]}}});
    map.addLayer({id:'route-line', type:'line', source:'route', paint:{'line-color':'#D9831E','line-width':3,'line-dasharray':[2,1]}});
    map.addSource('import-track', {type:'geojson', data:{type:'Feature',geometry:{type:'LineString',coordinates:[]}}});
    map.addLayer({id:'import-track-line', type:'line', source:'import-track', paint:{'line-color':'#FF6600','line-width':4,'line-opacity':0.7}});

    if (SEC && SEC.slat) {
        new mapboxgl.Marker({color:'#1E9E5A'}).setLngLat([SEC.slng, SEC.slat]).addTo(map);
        new mapboxgl.Marker({color:'#D7263D'}).setLngLat([SEC.elng, SEC.elat]).addTo(map);
        const b = new mapboxgl.LngLatBounds();
        b.extend([SEC.slng, SEC.slat]); b.extend([SEC.elng, SEC.elat]);
        map.fitBounds(b, {padding:60});
    }
    if (waypoints.length) { redrawMarkers(); renderList(); }
});

map.on('click', async e => {
    if (mode !== 'add') return;
    let lat = e.lngLat.lat, lng = e.lngLat.lng;
    if (snapEnabled && waypoints.length > 0) {
        const prev = waypoints.filter(w=>w.lat).slice(-1)[0];
        if (prev) {
            try {
                const coords = `${prev.lng},${prev.lat};${lng},${lat}`;
                const res = await fetch(`https://api.mapbox.com/matching/v5/mapbox/driving/${coords}?geometries=geojson&radiuses=30;30&access_token=${mapboxgl.accessToken}`);
                const data = await res.json();
                if (data.code === 'Ok' && data.matchings?.[0]) {
                    const coords2 = data.matchings[0].geometry.coordinates;
                    const snapped = coords2[coords2.length-1];
                    lat = snapped[1]; lng = snapped[0];
                }
            } catch(e) {}
        }
    }
    addWaypoint(lat, lng);
});

function addWaypoint(lat, lng) {
    const prev = waypoints.filter(w=>w.lat).slice(-1)[0];
    const distTotal = prev
        ? Math.round((prev.dist_total + hav(prev.lat,prev.lng,lat,lng)) * 1000) / 1000
        : (SEC ? Math.round(hav(SEC.slat,SEC.slng,lat,lng)*1000)/1000 : 0);
    const distPartial = prev
        ? Math.round((distTotal - prev.dist_total) * 1000) / 1000
        : distTotal;

    let tulip = 'straight';
    if (waypoints.length >= 1 && prev) {
        const prevPrev = waypoints.filter(w=>w.lat).slice(-2,-1)[0];
        if (prevPrev) {
            const b1 = brng(prevPrev.lat, prevPrev.lng, prev.lat, prev.lng);
            const b2 = brng(prev.lat, prev.lng, lat, lng);
            const angle = bdiff(b1, b2);
            tulip = tulipFromAngle(angle);
            const prevIdx = waypoints.map(w=>w.lat).lastIndexOf(prev.lat);
            if (prevIdx >= 0) {
                waypoints[prevIdx].tulip = tulip;
                waypoints[prevIdx].t = Object.assign(tOf(waypoints[prevIdx]), {exit: Math.abs(angle) < 5 ? 0 : Math.round(angle)});
                waypoints[prevIdx].cap = brng(prev.lat, prev.lng, lat, lng);
            }
        }
    }

    let newTulip = waypoints.length === 0 ? 'start' : 'straight';

    waypoints.push({
        lat, lng,
        dist_total: distTotal, dist_partial: distPartial,
        tulip: newTulip, t: RB.norm({exit:0}), instruction: '', notes: '', cap: null, icons: [],
    });
    redrawMarkers(); renderList();
}

function deleteWaypoint(i) {
    waypoints.splice(i, 1);
    recalcDistances(); redrawMarkers(); renderList(); closeEdit();
}

function recalcDistances() {
    let prev = null;
    waypoints.forEach((w, i) => {
        if (!w.lat) return;
        if (!prev) {
            w.dist_total = SEC ? Math.round(hav(SEC.slat,SEC.slng,w.lat,w.lng)*1000)/1000 : 0;
            w.dist_partial = w.dist_total;
        } else {
            const d = hav(prev.lat, prev.lng, w.lat, w.lng);
            w.dist_partial = Math.round(d * 1000) / 1000;
            w.dist_total = Math.round((prev.dist_total + d) * 1000) / 1000;
        }
        if (i > 0 && prev) prev.cap = brng(prev.lat, prev.lng, w.lat, w.lng);
        prev = w;
    });
}

function redrawMarkers() {
    markers.forEach(m => m.remove());
    markers = [];
    const colors = {start:'#1E9E5A', finish:'#D7263D', tc:'#D7263D', service:'#1E9E5A'};
    waypoints.forEach((w, i) => {
        if (!w.lat) return;
        const color = colors[w.tulip] || '#D9831E';
        const el = document.createElement('div');
        el.style.cssText = `width:28px;height:28px;border-radius:50%;background:${color};border:3px solid #fff;box-shadow:0 2px 8px rgba(0,0,0,0.3);display:flex;align-items:center;justify-content:center;font-family:'Barlow Condensed',sans-serif;font-weight:800;font-size:0.7rem;color:#fff;cursor:pointer;`;
        el.textContent = i + 1;
        el.onclick = () => openEdit(i);
        el.ondblclick = (e) => { e.stopPropagation(); if(confirm('Delete waypoint '+(i+1)+'?')) deleteWaypoint(i); };
        const m = new mapboxgl.Marker({element: el}).setLngLat([w.lng, w.lat]).addTo(map);
        markers.push(m);
    });
    const coords = waypoints.filter(w=>w.lat).map(w=>[w.lng, w.lat]);
    map.getSource('route')?.setData({type:'Feature',geometry:{type:'LineString',coordinates:coords}});
}

function openEdit(i) {
    selectedIdx = i;
    const w = waypoints[i];
    document.getElementById('editPanel').classList.add('show');
    document.getElementById('editTitle').textContent = `Waypoint ${i+1} — ${(w.dist_total||0).toFixed(2)} km`;

    edT = RB.norm(JSON.parse(JSON.stringify(tOf(w))));
    tulDraw();

    // Clear all icon selections
    document.querySelectorAll('.icon-cell.on, .note-btn.on').forEach(el => el.classList.remove('on'));

    // Select icons that match this waypoint's saved icons
    (w.icons||[]).forEach(code => {
        const el = document.querySelector(`[data-id$=":${CSS.escape(code)}"]`);
        if (el) el.classList.add('on');
    });

    document.getElementById('editNote').value = w.notes || '';
    document.getElementById('editInstruction').value = w.instruction || '';

    if (w.cap !== null && w.cap !== undefined) {
        document.getElementById('capBox').style.display = 'flex';
        document.getElementById('capVal').textContent = w.cap + '°';
    } else {
        document.getElementById('capBox').style.display = 'none';
    }

    document.querySelectorAll('.wp-item').forEach((el,idx) => el.classList.toggle('sel', idx===i));
    if (w.lat) map.flyTo({center:[w.lng,w.lat], zoom:Math.max(map.getZoom(),16), duration:500});
}

function closeEdit() {
    selectedIdx = null; edT = null;
    document.getElementById('editPanel').classList.remove('show');
    document.querySelectorAll('.wp-item').forEach(el => el.classList.remove('sel'));
}

function applyEdit() {
    if (selectedIdx === null) return;
    const w = waypoints[selectedIdx];
    if (edT) { w.t = RB.norm(edT); w.tulip = RB.name(w.t); }
    w.notes = document.getElementById('editNote').value;
    w.instruction = document.getElementById('editInstruction').value.trim();

    // Collect icon codes (icon cells) + note codes
    const iconCodes = Array.from(document.querySelectorAll('.icon-cell.on')).map(el => el.dataset.id.split(':')[1]);
    const noteCodes = Array.from(document.querySelectorAll('.note-btn.on')).map(el => el.dataset.id.split(':')[1]);
    w.icons = [...iconCodes, ...noteCodes];

    redrawMarkers(); renderList();
    showToast('✓ Waypoint updated');
}

const CATS = {start:'wp-start', finish:'wp-finish', tc:'wp-hazard', service:'wp-hazard'};

function renderList() {
    const list = document.getElementById('wpList');
    if (!list) return;

    // Empty state
    if (!waypoints.length) {
        list.innerHTML = '<div class="empty" id="emptyMsg">' +
            '<i class="fas fa-map-pin"></i>' +
            '<p>Click on the map to place waypoints at each junction.</p>' +
            '<p style="margin-top:6px;font-size:0.72rem;">Or import a KML/GPX track file.</p>' +
            '</div>';
        return;
    }

    // Non-empty — build the list
    let html = '';
    waypoints.forEach((w, i) => {
        const cat = CATS[w.tulip] || 'wp-normal';

        // Mini icon previews from saved codes
        const iconsHtml = (w.icons || []).slice(0, 6).map(code => {
            for (const [catKey, catVal] of Object.entries(ICON_CATALOG)) {
                if (catKey === 'note') continue;
                const found = catVal.icons.find(ic => ic.code === code);
                if (found) {
                    return '<img src="' + ICON_BASE + catKey + '/' + found.file + '" alt="' + code + '" title="' + code + '">';
                }
            }
            // Note codes render as text chips
            return '<span style="font-family:\'Barlow Condensed\',sans-serif;font-size:0.6rem;background:#eee;padding:1px 3px;border-radius:2px;">' + code + '</span>';
        }).join('');

        const cap = (w.cap !== null && w.cap !== undefined) ? '<div class="wi-cap">CAP: ' + w.cap + '&deg;</div>' : '';
        const notes = w.notes ? '<div style="font-size:0.65rem;color:var(--mist);">' + w.notes + '</div>' : '';

        html += '<div class="wp-item ' + cat + '" data-idx="' + i + '">' +
            '<div class="wi-num">' + (i + 1) + '</div>' +
            '<div class="wi-icon wi-tul">' + RB.svg(tOf(w), null, null, TW, TH) + '</div>' +
            '<div class="wi-km">' + (w.dist_total || 0).toFixed(2) +
                '<br><span style="font-size:0.6rem;color:var(--mist);">+' + (w.dist_partial || 0).toFixed(2) + '</span></div>' +
            '<div>' +
                '<div class="wi-type">' + (w.instruction || w.tulip.replace(/_/g, ' ')) + '</div>' +
                cap + notes +
                '<div class="wp-icons-mini">' + iconsHtml + '</div>' +
            '</div>' +
            '<button class="wi-del" data-del="' + i + '" title="Delete"><i class="fas fa-times"></i></button>' +
            '</div>';
    });

    list.innerHTML = html;

    // Attach click handlers (avoids inline onclick escaping issues)
    list.querySelectorAll('.wp-item').forEach(el => {
        const idx = parseInt(el.dataset.idx);
        el.addEventListener('click', (e) => {
            if (e.target.closest('.wi-del')) return;  // handled separately
            openEdit(idx);
        });
    });

    // Delete buttons
    list.querySelectorAll('.wi-del').forEach(btn => {
        btn.addEventListener('click', (e) => {
            e.stopPropagation();
            const idx = parseInt(btn.dataset.del);
            if (confirm('Delete waypoint ' + (idx + 1) + '?')) {
                deleteWaypoint(idx);
            }
        });
    });
}

function setMode(m) {
    mode = m;
    map.getCanvas().style.cursor = m === 'add' ? 'crosshair' : '';
    document.getElementById('btnAddWP').classList.toggle('active', m==='add');
    document.getElementById('btnPan').classList.toggle('active', m==='pan');
}

function clearAll() {
    if (!waypoints.length || !confirm('Clear all waypoints?')) return;
    waypoints = []; redrawMarkers(); renderList(); closeEdit();
}

function fitBounds() {
    if (!waypoints.filter(w=>w.lat).length && !SEC) return;
    const b = new mapboxgl.LngLatBounds();
    waypoints.filter(w=>w.lat).forEach(w=>b.extend([w.lng,w.lat]));
    if (SEC) { b.extend([SEC.slng,SEC.slat]); b.extend([SEC.elng,SEC.elat]); }
    if (!b.isEmpty()) map.fitBounds(b, {padding:60});
}

function importFile(input) {
    const file = input.files[0];
    if (!file) return;
    const reader = new FileReader();
    reader.onload = e => {
        const txt = e.target.result;
        let coords = [];
        if (file.name.toLowerCase().endsWith('.kml')) {
            const parser = new DOMParser();
            const doc = parser.parseFromString(txt, 'text/xml');
            const gxCoords = doc.getElementsByTagNameNS('http://www.google.com/kml/ext/2.2', 'coord');
            if (gxCoords.length) {
                for (let c of gxCoords) {
                    const parts = c.textContent.trim().split(' ');
                    if (parts.length >= 2) coords.push([parseFloat(parts[0]), parseFloat(parts[1])]);
                }
            } else {
                const coordEls = doc.getElementsByTagName('coordinates');
                for (let el of coordEls) {
                    el.textContent.trim().split(/\s+/).forEach(c => {
                        const p = c.split(',');
                        if (p.length >= 2) coords.push([parseFloat(p[0]), parseFloat(p[1])]);
                    });
                }
            }
        } else if (file.name.toLowerCase().endsWith('.gpx')) {
            const parser = new DOMParser();
            const doc = parser.parseFromString(txt, 'text/xml');
            const trkpts = doc.getElementsByTagName('trkpt');
            for (let pt of trkpts) {
                const lat = parseFloat(pt.getAttribute('lat'));
                const lon = parseFloat(pt.getAttribute('lon'));
                if (!isNaN(lat) && !isNaN(lon)) coords.push([lon, lat]);
            }
        }
        if (!coords.length) { alert('No coordinates found in file.'); return; }
        map.getSource('import-track').setData({type:'Feature',geometry:{type:'LineString',coordinates:coords}});
        const b = new mapboxgl.LngLatBounds();
        coords.forEach(c => b.extend(c));
        map.fitBounds(b, {padding:60});
        showToast(`Track loaded: ${coords.length} GPS points.`);
        input.value = '';
    };
    reader.readAsText(file);
}

function saveAll() {
    if (!waypoints.length || !SID) { alert('Add waypoints first.'); return; }
    fetch('roadbook_builder.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'action=save&section_id='+SID+'&waypoints='+encodeURIComponent(JSON.stringify(waypoints))
    })
    .then(r=>r.json())
    .then(d => {
        if (d.success) showToast('✓ ' + d.count + ' waypoints saved!');
        else alert('Failed: ' + d.error);
    })
    .catch(e => alert(e.message));
}

function showToast(msg) {
    const t = document.getElementById('toast');
    t.textContent = msg; t.classList.add('show');
    setTimeout(() => t.classList.remove('show'), 3000);
}

setMode('add');

// ═══════════════════════════════════════════════════════════════
//  AUTO-DETECT ENGINE
// ═══════════════════════════════════════════════════════════════
let autoDetectOn = false;
let lastImportCoords = null;
let pendingAutoWaypoints = null;

function toggleAutoDetect() {
    autoDetectOn = !autoDetectOn;
    const btn = document.getElementById('btnAuto');
    btn.classList.toggle('active', autoDetectOn);
    btn.style.background = autoDetectOn ? '#1E9E5A' : '';
    btn.style.color = autoDetectOn ? '#fff' : '';
    showToast(autoDetectOn ? '✨ Auto-detect ON — import a track' : 'Auto-detect OFF — click to add manually');
    if (autoDetectOn) document.getElementById('autoPanel').classList.add('show');
}

function toggleSettings() {
    document.getElementById('autoPanel').classList.toggle('show');
}

// ── Douglas-Peucker simplification ───────────────────────────────
function perpDist(p, a, b) {
    const [x, y] = p, [x1, y1] = a, [x2, y2] = b;
    const dx = x2 - x1, dy = y2 - y1;
    if (dx === 0 && dy === 0) return Math.hypot(x - x1, y - y1);
    const t = ((x - x1) * dx + (y - y1) * dy) / (dx * dx + dy * dy);
    const px = x1 + t * dx, py = y1 + t * dy;
    return Math.hypot(x - px, y - py);
}

function douglasPeucker(points, epsilon) {
    if (points.length < 3) return points.slice();
    const first = points[0], last = points[points.length - 1];
    let maxD = 0, index = 0;
    for (let i = 1; i < points.length - 1; i++) {
        const d = perpDist(points[i], first, last);
        if (d > maxD) { maxD = d; index = i; }
    }
    if (maxD > epsilon) {
        const left = douglasPeucker(points.slice(0, index + 1), epsilon);
        const right = douglasPeucker(points.slice(index), epsilon);
        return left.slice(0, -1).concat(right);
    }
    return [first, last];
}

// Convert meters tolerance to degrees (approximate, at the track's latitude)
function metersToDeg(meters, lat) {
    const degPerMeterLat = 1 / 111320;
    const degPerMeterLng = 1 / (111320 * Math.cos(lat * Math.PI / 180));
    // We work in 2D XY after transforming, so return a rough scalar
    return meters * Math.max(degPerMeterLat, degPerMeterLng);
}

// ── Main auto-detect ─────────────────────────────────────────────
function autoDetectTurns(coords) {
    if (coords.length < 3) { showToast('Track too short'); return null; }

    const cfg = {
        simplify:   parseFloat(document.getElementById('cfgSimplify').value) || 8,
        turn:       parseFloat(document.getElementById('cfgTurn').value) || 15,
        spacing:    parseFloat(document.getElementById('cfgSpacing').value) || 40,
        straight:   parseFloat(document.getElementById('cfgStraight').value) || 500,
    };

    // 1. Convert [lng,lat] → local XY in meters for accurate DP
    const lat0 = coords[0][1];
    const lng0 = coords[0][0];
    const cosLat = Math.cos(lat0 * Math.PI / 180);
    const xy = coords.map(([lng, lat]) => [
        (lng - lng0) * 111320 * cosLat,
        (lat - lat0) * 111320
    ]);

    // 2. Douglas-Peucker
    const simplifiedXY = douglasPeucker(xy, cfg.simplify);

    // Map back to original coords by finding closest
    const simplified = simplifiedXY.map(([x, y]) => {
        // find nearest original
        let best = 0, bestD = Infinity;
        for (let i = 0; i < xy.length; i++) {
            const d = (xy[i][0] - x) ** 2 + (xy[i][1] - y) ** 2;
            if (d < bestD) { bestD = d; best = i; }
        }
        return coords[best];
    });

    // 3. Detect turns at each simplified vertex
    const detected = [];
    for (let i = 1; i < simplified.length - 1; i++) {
        const [lngA, latA] = simplified[i - 1];
        const [lngB, latB] = simplified[i];
        const [lngC, latC] = simplified[i + 1];

        const bearingIn  = brng(latA, lngA, latB, lngB);
        const bearingOut = brng(latB, lngB, latC, lngC);
        const delta = bdiff(bearingIn, bearingOut);
        const absDelta = Math.abs(delta);

        if (absDelta < cfg.turn) continue;

        // Distance from start
        let distTotal = 0;
        for (let j = 1; j <= i; j++) {
            distTotal += hav(simplified[j-1][1], simplified[j-1][0], simplified[j][1], simplified[j][0]);
        }

        detected.push({
            lat: latB, lng: lngB,
            dist_total: Math.round(distTotal * 1000) / 1000,
            angle: delta,
            cap: bearingOut,
        });
    }

    // 4. Enforce minimum spacing
    const filtered = [];
    let lastDist = -Infinity;
    for (const d of detected) {
        if (d.dist_total - lastDist >= cfg.spacing / 1000) {
            filtered.push(d);
            lastDist = d.dist_total;
        }
    }

    // 5. Insert straight markers on long gaps
    const withStraights = [];
    let prevDist = 0;
    for (const d of filtered) {
        if (cfg.straight > 0 && d.dist_total - prevDist > cfg.straight / 1000) {
            // Insert straight markers between prevDist and d.dist_total
            const gap = d.dist_total - prevDist;
            const n = Math.floor(gap / (cfg.straight / 1000));
            for (let k = 1; k <= n; k++) {
                const targetDist = prevDist + k * (cfg.straight / 1000);
                // Interpolate lat/lng along the segment
                // Simple linear interpolation between last waypoint and d
                const lastWP = withStraights[withStraights.length - 1] || { lat: SEC?.slat, lng: SEC?.slng, dist_total: 0 };
                if (lastWP.lat) {
                    const t = (targetDist - lastWP.dist_total) / (d.dist_total - lastWP.dist_total);
                    withStraights.push({
                        lat: lastWP.lat + t * (d.lat - lastWP.lat),
                        lng: lastWP.lng + t * (d.lng - lastWP.lng),
                        dist_total: targetDist,
                        angle: 0,
                        cap: null,
                        isStraight: true,
                    });
                }
            }
        }
        withStraights.push(d);
        prevDist = d.dist_total;
    }

    // 6. Convert to waypoints
    const wps = [];
    withStraights.forEach((d, i) => {
        const prevWp = wps[wps.length - 1];
        const distPartial = prevWp ? d.dist_total - prevWp.dist_total : d.dist_total;

        let tulip;
        if (i === 0) tulip = 'start';
        else if (d.isStraight) tulip = 'straight';
        else tulip = tulipFromAngle(d.angle);

        wps.push({
            lat: d.lat, lng: d.lng,
            dist_total: d.dist_total,
            dist_partial: Math.round(distPartial * 1000) / 1000,
            tulip,
            t: RB.norm({exit: (i === 0 || d.isStraight) ? 0 : Math.round(d.angle)}),
            instruction: '',
            notes: '',
            cap: d.cap,
            icons: [],
        });
    });

    return wps;
}

// ── Preview / Accept / Discard ───────────────────────────────────
let originalWaypointsBeforeAuto = null;

function previewAutoDetect(wps) {
    pendingAutoWaypoints = wps;
    originalWaypointsBeforeAuto = waypoints.slice();
    waypoints = wps;
    redrawMarkers();
    renderList();

    // Show review bar
    const counts = { hairpin:0, tight:0, medium:0, easy:0, slight:0, straight:0 };
    wps.forEach(w => {
        if (w.tulip.includes('hairpin')) counts.hairpin++;
        else if (w.tulip.includes('tight')) counts.tight++;
        else if (w.tulip.includes('medium')) counts.medium++;
        else if (w.tulip.includes('easy')) counts.easy++;
        else if (w.tulip.includes('slight')) counts.slight++;
        else if (w.tulip === 'straight') counts.straight++;
    });

    document.getElementById('reviewSummary').innerHTML =
        `✨ <b>${wps.length}</b> waypoints · ` +
        `${counts.hairpin} hairpins · ${counts.tight} tight · ${counts.medium} med · ` +
        `${counts.easy} easy · ${counts.slight} slight · ${counts.straight} straight`;
    document.getElementById('reviewBar').classList.add('show');
}

function acceptAutoDetect() {
    document.getElementById('reviewBar').classList.remove('show');
    pendingAutoWaypoints = null;
    originalWaypointsBeforeAuto = null;
    showToast('✓ Auto-detected waypoints accepted — review and add hazards');
}

function discardAutoDetect() {
    if (originalWaypointsBeforeAuto !== null) {
        waypoints = originalWaypointsBeforeAuto;
        redrawMarkers();
        renderList();
    }
    document.getElementById('reviewBar').classList.remove('show');
    pendingAutoWaypoints = null;
    originalWaypointsBeforeAuto = null;
    showToast('Auto-detect discarded');
}

// ═══════════════════════════════════════════════════════════════
//  HOOK INTO importFile — replace the existing function
// ═══════════════════════════════════════════════════════════════
function importFile(input) {
    const file = input.files[0];
    if (!file) return;
    const reader = new FileReader();
    reader.onload = e => {
        const txt = e.target.result;
        let coords = [];

        if (file.name.toLowerCase().endsWith('.kml')) {
            const parser = new DOMParser();
            const doc = parser.parseFromString(txt, 'text/xml');
            const gxCoords = doc.getElementsByTagNameNS('http://www.google.com/kml/ext/2.2', 'coord');
            if (gxCoords.length) {
                for (let c of gxCoords) {
                    const parts = c.textContent.trim().split(' ');
                    if (parts.length >= 2) coords.push([parseFloat(parts[0]), parseFloat(parts[1])]);
                }
            } else {
                const coordEls = doc.getElementsByTagName('coordinates');
                for (let el of coordEls) {
                    el.textContent.trim().split(/\s+/).forEach(c => {
                        const p = c.split(',');
                        if (p.length >= 2) coords.push([parseFloat(p[0]), parseFloat(p[1])]);
                    });
                }
            }
        } else if (file.name.toLowerCase().endsWith('.gpx')) {
            const parser = new DOMParser();
            const doc = parser.parseFromString(txt, 'text/xml');
            const trkpts = doc.getElementsByTagName('trkpt');
            for (let pt of trkpts) {
                const lat = parseFloat(pt.getAttribute('lat'));
                const lon = parseFloat(pt.getAttribute('lon'));
                if (!isNaN(lat) && !isNaN(lon)) coords.push([lon, lat]);
            }
        }

        if (!coords.length) { alert('No coordinates found in file.'); return; }

        lastImportCoords = coords;

        // Draw the orange track
        map.getSource('import-track').setData({
            type: 'Feature',
            geometry: { type: 'LineString', coordinates: coords }
        });

        // Fit view
        const b = new mapboxgl.LngLatBounds();
        coords.forEach(c => b.extend(c));
        map.fitBounds(b, { padding: 60 });

        showToast(`Track loaded: ${coords.length} GPS points`);

        // If auto-detect is ON, run it
        if (autoDetectOn) {
            setTimeout(() => {
                try {
                    const detected = autoDetectTurns(coords);
                    if (detected && detected.length) {
                        previewAutoDetect(detected);
                    } else {
                        showToast('No turns detected — try lowering the threshold');
                    }
                } catch(err) {
                    console.error(err);
                    showToast('Auto-detect failed: ' + err.message);
                }
            }, 400);
        }

        input.value = '';
    };
    reader.readAsText(file);
}

// ═══════════════════════════════════════════════════════════════
//  RE-RUN AUTO-DETECT WITH CURRENT SETTINGS
// ═══════════════════════════════════════════════════════════════
function rerunAutoDetect() {
    if (!lastImportCoords) { showToast('Import a track first'); return; }
    const detected = autoDetectTurns(lastImportCoords);
    if (detected && detected.length) {
        previewAutoDetect(detected);
    } else {
        showToast('No turns detected');
    }
}

// Add a "Re-run" button to the settings panel
document.addEventListener('DOMContentLoaded', () => {
    const panel = document.getElementById('autoPanel');
    if (panel) {
        const btn = document.createElement('button');
        btn.textContent = '↻ Re-run on last track';
        btn.style.cssText = 'width:100%;margin-top:8px;padding:7px;background:var(--blue);color:#fff;border:none;border-radius:5px;font-family:"Barlow Condensed",sans-serif;font-weight:700;text-transform:uppercase;font-size:0.7rem;cursor:pointer;';
        btn.onclick = rerunAutoDetect;
        panel.appendChild(btn);
    }
});

</script>
</body>
</html>
