<?php
require_once __DIR__ . '/rh_guard.php'; rh_require_staff([], ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST');
require_once 'config/database.php';

// Save entries
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action']??'') === 'save_entries') {
    header('Content-Type: application/json');
    try {
        $sectionId = intval($_POST['section_id']);
        $entries   = json_decode($_POST['entries'], true);
        if (!$entries) { echo json_encode(['success'=>false,'error'=>'No entries']); exit; }
        $pdo->prepare("DELETE FROM roadbook_entries WHERE section_id=?")->execute([$sectionId]);
        $num = 1;
        foreach ($entries as $e) {
            $pdo->prepare("INSERT INTO roadbook_entries (section_id,entry_number,cumulative_distance,partial_distance,tulip_type,instruction,note,created_at) VALUES (?,?,?,?,?,?,?,NOW())")
                ->execute([$sectionId,$num,round(floatval($e['dist_total']),3),round(floatval($e['dist_partial']),3),$e['tulip']??'straight',$e['instruction']??$e['notes']??'',$e['notes']??'']);
            $num++;
        }
        echo json_encode(['success'=>true,'count'=>count($entries)]);
    } catch (PDOException $ex) { echo json_encode(['success'=>false,'error'=>$ex->getMessage()]); }
    exit;
}

$events   = $pdo->query("SELECT id, event_name FROM rally_events ORDER BY event_date DESC")->fetchAll();
$eventId  = intval($_GET['event_id'] ?? ($events[0]['id'] ?? 0));
$sections = [];
if ($eventId) {
    $s = $pdo->prepare("SELECT id,section_name,section_code,distance_km FROM rally_sections WHERE event_id=? ORDER BY section_name");
    $s->execute([$eventId]); $sections = $s->fetchAll();
}
$sectionId = intval($_GET['section_id'] ?? ($sections[0]['id'] ?? 0));
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
<title>Record Logbook — Rally Hub</title><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.min.css">
<script src="https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.min.js"></script>
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;700;800;900&family=Barlow:wght@400;500;600&family=JetBrains+Mono:wght@500;700&display=swap" rel="stylesheet">
<style>
:root{--bg:#F0EDE6;--surface:#FFF;--surface2:#F7F4EF;--border:rgba(0,0,0,0.08);--amber:#D9831E;--amber-lt:#FEF3E2;--green:#1E9E5A;--green-lt:#E8F5EE;--red:#D7263D;--red-lt:#FDECEA;--blue:#1565C0;--blue-lt:#E3F0FF;--mist:#6B7280;--text:#1A1D23;--heading:#111318;}
*{box-sizing:border-box;margin:0;padding:0;-webkit-tap-highlight-color:transparent;}
body{background:var(--bg);color:var(--text);font-family:Barlow,sans-serif;min-height:100vh;}
.topbar{background:var(--surface);border-bottom:1px solid var(--border);display:flex;align-items:center;padding:0 16px;height:54px;gap:16px;position:sticky;top:0;z-index:100;}
.brand{font-family:"Barlow Condensed",sans-serif;font-size:1.1rem;font-weight:800;text-transform:uppercase;color:var(--heading);display:flex;align-items:center;gap:7px;text-decoration:none;}
.brand i{color:var(--amber);}
.wrap{padding:14px;max-width:700px;margin:0 auto;}
.page-title{font-family:"Barlow Condensed",sans-serif;font-weight:900;font-size:1.6rem;text-transform:uppercase;color:var(--heading);margin-bottom:3px;}
.page-title i{color:var(--amber);}
.page-sub{color:var(--mist);font-size:0.82rem;margin-bottom:14px;}
.phase-bar{display:flex;margin-bottom:14px;border-radius:10px;overflow:hidden;border:1px solid var(--border);}
.phase{flex:1;padding:10px 6px;text-align:center;background:var(--surface);font-family:"Barlow Condensed",sans-serif;font-weight:700;text-transform:uppercase;font-size:0.72rem;color:var(--mist);border-right:1px solid var(--border);}
.phase:last-child{border-right:none;}
.phase.active{background:var(--amber);color:#fff;}
.phase.done{background:var(--green-lt);color:var(--green);}
.sel-panel{background:var(--surface);border:1px solid var(--border);border-radius:10px;padding:14px;margin-bottom:12px;display:grid;grid-template-columns:1fr 1fr;gap:10px;}
.sel-label{font-family:"Barlow Condensed",sans-serif;font-weight:700;text-transform:uppercase;font-size:0.7rem;color:var(--mist);margin-bottom:3px;display:block;}
.sel-select{background:var(--surface2);border:1px solid var(--border);color:var(--text);padding:9px 12px;border-radius:7px;font-family:Barlow,sans-serif;font-size:0.85rem;width:100%;outline:none;}
.gps-bar{background:var(--surface);border:1px solid var(--border);border-radius:10px;padding:10px 14px;margin-bottom:10px;display:flex;align-items:center;justify-content:space-between;}
.gps-dot{width:9px;height:9px;border-radius:50%;background:var(--mist);display:inline-block;margin-right:7px;}
.gps-dot.locked{background:var(--green);}
.gps-dot.acq{background:var(--amber);animation:pulse 1s infinite;}
@keyframes pulse{0%,100%{opacity:1}50%{opacity:0.3}}
.stats-bar{display:grid;grid-template-columns:repeat(4,1fr);gap:8px;margin-bottom:12px;}
.stat-box{background:var(--surface);border:1px solid var(--border);border-radius:9px;padding:10px;text-align:center;}
.stat-val{font-family:"JetBrains Mono",monospace;font-weight:700;font-size:1.1rem;color:var(--amber);}
.stat-lbl{font-family:"Barlow Condensed",sans-serif;text-transform:uppercase;font-size:0.58rem;color:var(--mist);}
.rec-bar{background:var(--red-lt);border:1px solid rgba(215,38,61,0.3);border-radius:9px;padding:10px 14px;display:none;align-items:center;gap:10px;margin-bottom:10px;}
.rec-bar.show{display:flex;}
.rec-dot{width:11px;height:11px;border-radius:50%;background:var(--red);animation:pulse 0.8s infinite;}
.btn-main{width:100%;padding:20px;border:none;border-radius:13px;font-family:"Barlow Condensed",sans-serif;font-weight:900;text-transform:uppercase;font-size:1.4rem;cursor:pointer;touch-action:manipulation;margin-bottom:8px;transition:all 0.2s;display:flex;align-items:center;justify-content:center;gap:12px;}
.btn-main.idle{background:var(--green);color:#fff;}
.btn-main.recording{background:var(--red);color:#fff;}
.btn-main:disabled{background:var(--mist);color:rgba(255,255,255,0.6);cursor:not-allowed;}
.drive-hint{text-align:center;font-size:0.8rem;color:var(--mist);margin-bottom:14px;}
.processing{background:var(--surface);border:1px solid var(--border);border-radius:12px;padding:24px;text-align:center;display:none;margin-bottom:12px;}
.processing.show{display:block;}
.proc-icon{font-size:2rem;color:var(--amber);animation:spin 1s linear infinite;display:block;margin-bottom:10px;}
@keyframes spin{from{transform:rotate(0deg)}to{transform:rotate(360deg)}}
.proc-title{font-family:"Barlow Condensed",sans-serif;font-weight:800;text-transform:uppercase;font-size:1rem;color:var(--amber);}
.proc-steps{margin-top:10px;text-align:left;background:var(--surface2);border-radius:8px;padding:10px 14px;}
.proc-step{font-size:0.75rem;color:var(--mist);padding:3px 0;display:flex;align-items:center;gap:8px;}
.proc-step.done{color:var(--green);}
.proc-step.active{color:var(--amber);font-weight:600;}
/* REVIEW */
.review-section{display:none;}
.review-section.show{display:block;}
.review-header{background:var(--blue-lt);border:1px solid rgba(21,101,192,0.2);border-radius:10px;padding:12px 16px;margin-bottom:10px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;}
.review-title{font-family:"Barlow Condensed",sans-serif;font-weight:800;text-transform:uppercase;font-size:0.95rem;color:var(--blue);}
.review-prog{font-family:"JetBrains Mono",monospace;font-size:0.85rem;color:var(--blue);font-weight:700;}
.conf-summary{display:grid;grid-template-columns:repeat(3,1fr);gap:8px;margin-bottom:12px;}
.conf-box{background:var(--surface);border:1px solid var(--border);border-radius:8px;padding:10px;text-align:center;}
.conf-val{font-family:"JetBrains Mono",monospace;font-weight:700;font-size:1.1rem;}
.conf-lbl{font-family:"Barlow Condensed",sans-serif;text-transform:uppercase;font-size:0.6rem;color:var(--mist);}
.jct-card{background:var(--surface);border-radius:14px;overflow:hidden;margin-bottom:12px;border:2px solid var(--blue);}
.jct-card.conf-high{border-color:var(--green);}
.jct-card.conf-med{border-color:var(--amber);}
.jct-card.conf-low{border-color:var(--red);}
.jct-header{padding:10px 16px;display:flex;align-items:center;justify-content:space-between;color:#fff;}
.jct-header.conf-high{background:var(--green);}
.jct-header.conf-med{background:var(--amber);}
.jct-header.conf-low{background:var(--red);}
.jct-header.conf-fixed{background:var(--heading);}
.jct-num{font-family:"Barlow Condensed",sans-serif;font-weight:900;text-transform:uppercase;font-size:0.88rem;}
.jct-km{font-family:"JetBrains Mono",monospace;font-size:1.1rem;font-weight:700;}
.jct-map{width:100%;height:180px;}
.jct-body{padding:12px 14px;}
.jct-meta{display:grid;grid-template-columns:repeat(3,1fr);gap:6px;margin-bottom:10px;}
.meta-box{background:var(--surface2);border-radius:6px;padding:6px 8px;text-align:center;}
.meta-val{font-family:"JetBrains Mono",monospace;font-size:0.82rem;font-weight:700;color:var(--text);}
.meta-lbl{font-family:"Barlow Condensed",sans-serif;text-transform:uppercase;font-size:0.58rem;color:var(--mist);}
.conf-bar{height:6px;border-radius:3px;margin-bottom:10px;background:var(--surface2);}
.conf-bar-fill{height:100%;border-radius:3px;transition:width 0.3s;}
.jct-source{font-size:0.68rem;color:var(--mist);margin-bottom:8px;display:flex;align-items:center;gap:5px;}
.src-osrm{color:var(--green);}
.src-gps{color:var(--amber);}
.tulip-grid{display:grid;grid-template-columns:repeat(5,1fr);gap:5px;margin-bottom:10px;}
.t-btn{background:var(--surface2);border:2px solid var(--border);border-radius:8px;padding:7px 3px;display:flex;flex-direction:column;align-items:center;gap:2px;cursor:pointer;transition:all 0.12s;touch-action:manipulation;}
.t-btn:active,.t-btn.sel{border-color:var(--amber);background:var(--amber-lt);}
.t-btn .te{font-size:1.2rem;}
.t-btn .tl{font-family:"Barlow Condensed",sans-serif;font-weight:700;text-transform:uppercase;font-size:0.52rem;color:var(--mist);text-align:center;}
.t-btn.sel .tl{color:var(--amber);}
.jct-note{width:100%;background:var(--surface2);border:1px solid var(--border);border-radius:8px;padding:9px 12px;font-family:Barlow,sans-serif;font-size:0.9rem;color:var(--text);outline:none;margin-bottom:10px;}
.jct-note:focus{border-color:var(--amber);}
.rev-actions{display:grid;grid-template-columns:1fr 1fr;gap:10px;}
.btn-skip{background:var(--surface2);border:1px solid var(--border);color:var(--mist);padding:13px;border-radius:9px;font-family:"Barlow Condensed",sans-serif;font-weight:700;text-transform:uppercase;font-size:0.9rem;cursor:pointer;}
.btn-confirm{background:var(--green);border:none;color:#fff;padding:13px;border-radius:9px;font-family:"Barlow Condensed",sans-serif;font-weight:900;text-transform:uppercase;font-size:0.9rem;cursor:pointer;}
.save-ok{background:var(--green-lt);border:2px solid var(--green);border-radius:12px;padding:22px;text-align:center;display:none;margin-bottom:12px;}
.save-ok.show{display:block;}
.save-ok i{font-size:2.2rem;color:var(--green);display:block;margin-bottom:8px;}
.save-ok h3{font-family:"Barlow Condensed",sans-serif;font-size:1.2rem;font-weight:900;text-transform:uppercase;color:var(--green);}
.btn-view{display:inline-block;margin-top:10px;background:var(--green);color:#fff;padding:10px 22px;border-radius:8px;font-family:"Barlow Condensed",sans-serif;font-weight:800;text-transform:uppercase;text-decoration:none;}
.btn-pdf{display:inline-block;margin-top:8px;margin-left:8px;background:var(--red);color:#fff;padding:10px 22px;border-radius:8px;font-family:"Barlow Condensed",sans-serif;font-weight:800;text-transform:uppercase;text-decoration:none;}
.error-box{background:var(--red-lt);border:1px solid rgba(215,38,61,0.3);border-radius:10px;padding:14px;margin-bottom:12px;display:none;}
.error-box.show{display:block;}
@media(max-width:600px){.sel-panel{grid-template-columns:1fr;}.stats-bar{grid-template-columns:repeat(2,1fr);}}
</style>
</head>
<body>
<nav class="topbar">
    <a class="brand" href="index.php"><img src="uploads/rallyhublogo.png" alt="Rally Hub" class="rh-logo" style="height:32px;width:auto;vertical-align:middle;background:#fff;border-radius:6px;padding:2px 6px;"></a>
    <a href="roadbook.php" style="color:var(--mist);text-decoration:none;font-family:'Barlow Condensed',sans-serif;font-weight:600;font-size:0.8rem;text-transform:uppercase;margin-left:auto;">View Logbook</a>
    <a href="roadbook_pdf.php?section_id=<?=$sectionId?>" target="_blank" style="color:#fff;text-decoration:none;font-family:'Barlow Condensed',sans-serif;font-weight:700;font-size:0.78rem;text-transform:uppercase;background:var(--red);padding:6px 12px;border-radius:6px;">PDF</a>
</nav>

<div class="wrap">
    <div class="page-title"><i class="fas fa-route"></i> Record Logbook</div>
    <div class="page-sub">Drive the stage. System uses OSM road data + GPS to detect real junctions accurately.</div>

    <div class="phase-bar">
        <div class="phase active" id="ph1">1 · Drive</div>
        <div class="phase" id="ph2">2 · Process</div>
        <div class="phase" id="ph3">3 · Review</div>
        <div class="phase" id="ph4">4 · Save</div>
    </div>

    <div class="sel-panel">
        <div>
            <span class="sel-label">Event</span>
            <select class="sel-select" onchange="location='roadbook_recorder.php?event_id='+this.value">
                <?php foreach($events as $ev):?><option value="<?=$ev['id']?>" <?=$ev['id']==$eventId?'selected':''?>><?=htmlspecialchars($ev['event_name'])?></option><?php endforeach;?>
            </select>
        </div>
        <div>
            <span class="sel-label">Stage</span>
            <select class="sel-select" onchange="location='roadbook_recorder.php?event_id=<?=$eventId?>&section_id='+this.value">
                <option value="">— Select Stage —</option>
                <?php foreach($sections as $s):?><option value="<?=$s['id']?>" <?=$s['id']==$sectionId?'selected':''?>><?=htmlspecialchars(($s['section_code']?$s['section_code'].' — ':'').$s['section_name'].' ('.$s['distance_km'].'km)')?></option><?php endforeach;?>
            </select>
        </div>
    </div>

    <div class="gps-bar">
        <div><span class="gps-dot acq" id="gpsDot"></span><span id="gpsText" style="font-family:'Barlow Condensed',sans-serif;font-weight:700;text-transform:uppercase;font-size:0.82rem;">Acquiring GPS…</span></div>
        <div style="text-align:right;"><div id="gpsCoords" style="font-family:'JetBrains Mono',monospace;font-size:0.7rem;color:var(--mist);">—</div><div id="gpsAcc" style="font-family:'JetBrains Mono',monospace;font-size:0.68rem;color:var(--amber);"></div></div>
    </div>

    <div class="stats-bar">
        <div class="stat-box"><div class="stat-val" id="sDist">0.00</div><div class="stat-lbl">km driven</div></div>
        <div class="stat-box"><div class="stat-val" id="sPts">0</div><div class="stat-lbl">GPS points</div></div>
        <div class="stat-box"><div class="stat-val" id="sAcc">—</div><div class="stat-lbl">Accuracy</div></div>
        <div class="stat-box"><div class="stat-val" id="sSpd">0</div><div class="stat-lbl">km/h</div></div>
    </div>

    <div class="rec-bar" id="recBar">
        <div class="rec-dot"></div>
        <span style="font-family:'Barlow Condensed',sans-serif;font-weight:800;text-transform:uppercase;font-size:0.85rem;color:var(--red);flex:1;">Recording — drive to flying finish</span>
        <span id="recTime" style="font-family:'JetBrains Mono',monospace;font-size:1.1rem;color:var(--red);font-weight:700;">0:00</span>
    </div>

    <button class="btn-main idle" id="mainBtn" onclick="toggleRec()" disabled>
        <i class="fas fa-circle" id="btnIcon"></i> <span id="btnTxt">START RECORDING</span>
    </button>
    <div class="drive-hint" id="driveHint">Tap START at the stage begin · Drive the full stage · Tap STOP at flying finish</div>

    <div class="error-box" id="errBox"><i class="fas fa-triangle-exclamation" style="color:var(--red);margin-right:8px;"></i><span id="errMsg"></span></div>

    <!-- PROCESSING -->
    <div class="processing" id="proc">
        <i class="fas fa-cog proc-icon"></i>
        <div class="proc-title">Processing GPS Track…</div>
        <div class="proc-steps">
            <div class="proc-step" id="ps1"><i class="fas fa-circle-notch"></i> Filtering GPS quality</div>
            <div class="proc-step" id="ps2"><i class="fas fa-circle-notch"></i> Smoothing track</div>
            <div class="proc-step" id="ps3"><i class="fas fa-circle-notch"></i> OSRM map matching (OSM roads)</div>
            <div class="proc-step" id="ps4"><i class="fas fa-circle-notch"></i> Detecting junctions</div>
            <div class="proc-step" id="ps5"><i class="fas fa-circle-notch"></i> Querying OSM junction types</div>
            <div class="proc-step" id="ps6"><i class="fas fa-circle-notch"></i> Scoring confidence</div>
        </div>
    </div>

    <!-- REVIEW -->
    <div class="review-section" id="reviewSection">
        <div class="review-header">
            <div class="review-title"><i class="fas fa-satellite"></i> Review Junctions</div>
            <div class="review-prog"><span id="revCurr">1</span> / <span id="revTotal">0</span></div>
        </div>

        <div class="conf-summary" id="confSummary"></div>
        <div id="jctCard"></div>
    </div>

    <!-- SAVE SUCCESS -->
    <div class="save-ok" id="saveOk">
        <i class="fas fa-check-circle"></i>
        <h3>Logbook Saved!</h3>
        <p id="saveCount" style="color:var(--mist);font-size:0.85rem;margin-top:5px;"></p>
        <a href="roadbook.php?section_id=<?=$sectionId?>" class="btn-view">View Logbook</a>
        <a href="roadbook_pdf.php?section_id=<?=$sectionId?>" target="_blank" class="btn-pdf">Export PDF</a>
    </div>
</div>

<script>
const SID = <?=$sectionId?:0?>;

// ── TULIP TYPES ─────────────────────────────────────────────────
const TULIPS = [
    {id:'start',l:'Start',e:'🔴'},{id:'finish',l:'Finish',e:'🏁'},
    {id:'straight',l:'Straight',e:'↑'},{id:'slight_left',l:'Sl.L',e:'↖'},
    {id:'slight_right',l:'Sl.R',e:'↗'},{id:'easy_left',l:'Easy L',e:'↰'},
    {id:'easy_right',l:'Easy R',e:'↱'},{id:'medium_left',l:'Med L',e:'↩'},
    {id:'medium_right',l:'Med R',e:'↪'},{id:'tight_left',l:'Tight L',e:'⬅'},
    {id:'tight_right',l:'Tight R',e:'➡'},{id:'hairpin_left',l:'Hairpin L',e:'⟵'},
    {id:'hairpin_right',l:'Hairpin R',e:'⟶'},{id:'t_left',l:'T-Jct L',e:'◁'},
    {id:'t_right',l:'T-Jct R',e:'▷'},{id:'t_straight',l:'T-Jct S',e:'△'},
    {id:'crossroads_left',l:'X-Rds L',e:'←'},{id:'crossroads_right',l:'X-Rds R',e:'→'},
    {id:'crossroads_straight',l:'X-Rds S',e:'↕'},{id:'roundabout_left',l:'R.About L',e:'↺'},
    {id:'roundabout_right',l:'R.About R',e:'↻'},{id:'tc',l:'TC/Stop',e:'🛑'},
    {id:'service',l:'Service',e:'🔧'},{id:'keep_left',l:'Keep L',e:'◂'},
    {id:'keep_right',l:'Keep R',e:'▸'},
];
const EM = {}; TULIPS.forEach(t => EM[t.id] = t.e);

// ── STATE ────────────────────────────────────────────────────────
let recording = false, rawTrack = [], recStart = null, recTimer = null;
let lat = null, lng = null, acc = null, spd = 0;
let reviewList = [], reviewIdx = 0, confirmed = [], currentTulip = 'straight';
let jctMaps = {};

// ── GPS ──────────────────────────────────────────────────────────
if (navigator.geolocation) {
    navigator.geolocation.watchPosition(onGPS, onGPSErr,
        {enableHighAccuracy:true, timeout:15000, maximumAge:500});
}

function onGPS(p) {
    lat = p.coords.latitude; lng = p.coords.longitude;
    acc = Math.round(p.coords.accuracy);
    spd = p.coords.speed ? Math.round(p.coords.speed * 3.6) : 0;
    const heading = p.coords.heading;

    document.getElementById('gpsDot').className = 'gps-dot' + (acc <= 15 ? ' locked' : ' acq');
    document.getElementById('gpsText').textContent = acc <= 15 ? 'GPS Locked ✓' : 'GPS: ±'+acc+'m';
    document.getElementById('gpsCoords').textContent = lat.toFixed(5)+', '+lng.toFixed(5);
    document.getElementById('gpsAcc').textContent = '±'+acc+'m';
    document.getElementById('sSpd').textContent = spd;
    document.getElementById('sAcc').textContent = acc+'m';

    if (SID > 0 && acc <= 30) document.getElementById('mainBtn').disabled = false;

    if (recording) {
        rawTrack.push({
            lat, lng,
            ts:       p.timestamp,
            acc,
            spd,
            heading:  heading ?? null,
            alt:      p.coords.altitude ?? null,
        });

        document.getElementById('sPts').textContent = rawTrack.length;

        // Live distance estimate
        if (rawTrack.length > 1) {
            const prev = rawTrack[rawTrack.length - 2];
            const d = haversineKm(prev.lat, prev.lng, lat, lng);
            // Update cumulative
            rawTrack[rawTrack.length-1].cumDist = (rawTrack[rawTrack.length-2].cumDist||0) + d;
            document.getElementById('sDist').textContent = rawTrack[rawTrack.length-1].cumDist.toFixed(2);
        } else {
            rawTrack[0].cumDist = 0;
        }
    }
}

function onGPSErr(e) {
    document.getElementById('gpsDot').className = 'gps-dot acq';
    document.getElementById('gpsText').textContent = 'GPS: '+e.message;
}

function haversineKm(a,b,c,d){const R=6371,dL=(c-a)*Math.PI/180,dN=(d-b)*Math.PI/180;const x=Math.sin(dL/2)**2+Math.cos(a*Math.PI/180)*Math.cos(c*Math.PI/180)*Math.sin(dN/2)**2;return R*2*Math.atan2(Math.sqrt(x),Math.sqrt(1-x));}

// ── RECORDING ────────────────────────────────────────────────────
function toggleRec() { recording ? stopRec() : startRec(); }

function startRec() {
    rawTrack = []; recording = true; recStart = Date.now();
    document.getElementById('mainBtn').className = 'btn-main recording';
    document.getElementById('btnIcon').className = 'fas fa-stop';
    document.getElementById('btnTxt').textContent = 'STOP RECORDING';
    document.getElementById('recBar').classList.add('show');
    document.getElementById('driveHint').textContent = 'Recording… GPS collecting every second. Drive to flying finish then tap STOP.';
    document.getElementById('saveOk').classList.remove('show');
    document.getElementById('errBox').classList.remove('show');
    document.getElementById('sPts').textContent = '0';
    document.getElementById('sDist').textContent = '0.00';
    document.getElementById('ph1').className = 'phase active';
    recTimer = setInterval(() => {
        const e = Math.floor((Date.now()-recStart)/1000);
        document.getElementById('recTime').textContent = Math.floor(e/60)+':'+String(e%60).padStart(2,'0');
    }, 1000);
}

function stopRec() {
    recording = false; clearInterval(recTimer);
    document.getElementById('mainBtn').disabled = true;
    document.getElementById('recBar').classList.remove('show');
    document.getElementById('mainBtn').className = 'btn-main idle';
    document.getElementById('btnIcon').className = 'fas fa-circle';
    document.getElementById('btnTxt').textContent = 'START RECORDING';
    document.getElementById('driveHint').textContent = 'Processing…';

    if (rawTrack.length < 20) {
        showError('Not enough GPS points (' + rawTrack.length + '). Drive further before stopping.');
        document.getElementById('mainBtn').disabled = false;
        return;
    }
    processTrack();
}

// ── PROCESSING ───────────────────────────────────────────────────
async function processTrack() {
    document.getElementById('proc').classList.add('show');
    document.getElementById('ph1').className = 'phase done';
    document.getElementById('ph2').className = 'phase active';

    // Animate processing steps
    const steps = ['ps1','ps2','ps3','ps4','ps5','ps6'];
    steps.forEach(s => { document.getElementById(s).className = 'proc-step'; });

    // Show steps progressing while server processes
    let stepIdx = 0;
    const stepTimer = setInterval(() => {
        if (stepIdx > 0) document.getElementById(steps[stepIdx-1]).className = 'proc-step done';
        if (stepIdx < steps.length) {
            document.getElementById(steps[stepIdx]).className = 'proc-step active';
            stepIdx++;
        }
    }, 600);

    try {
        const response = await fetch('roadbook_process.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({points: rawTrack, debug: true})
        });
        const data = await response.json();

        clearInterval(stepTimer);
        steps.forEach(s => { document.getElementById(s).className = 'proc-step done'; });

        if (data.error) {
            document.getElementById('proc').classList.remove('show');
            showError('Processing failed: ' + data.error);
            document.getElementById('mainBtn').disabled = false;
            return;
        }

        // Log output
        if (data.log) console.log('Processing log:', data.log);
        console.log('Track:', data.track);
        console.log('Summary:', data.summary);

        setTimeout(() => {
            document.getElementById('proc').classList.remove('show');
            startReview(data.waypoints, data.summary, data.track);
        }, 500);

    } catch(e) {
        clearInterval(stepTimer);
        document.getElementById('proc').classList.remove('show');
        showError('Network error: ' + e.message);
        document.getElementById('mainBtn').disabled = false;
    }
}

// ── REVIEW ───────────────────────────────────────────────────────
function startReview(waypoints, summary, track) {
    reviewList = waypoints;
    confirmed  = [];
    reviewIdx  = 0;

    document.getElementById('ph2').className = 'phase done';
    document.getElementById('ph3').className = 'phase active';
    document.getElementById('revTotal').textContent = reviewList.length;

    // Confidence summary
    document.getElementById('confSummary').innerHTML = `
        <div class="conf-box"><div class="conf-val" style="color:var(--green);">${summary.high_confidence}</div><div class="conf-lbl">✓ High conf</div></div>
        <div class="conf-box"><div class="conf-val" style="color:var(--amber);">${summary.med_confidence}</div><div class="conf-lbl">⚠ Review</div></div>
        <div class="conf-box"><div class="conf-val">${summary.avg_confidence}%</div><div class="conf-lbl">Avg confidence</div></div>
    `;

    document.getElementById('reviewSection').classList.add('show');
    showJunction(0);
}

function getConfClass(conf) {
    if (conf >= 80) return 'conf-high';
    if (conf >= 60) return 'conf-med';
    return 'conf-low';
}

function showJunction(idx) {
    const j = reviewList[idx];
    if (!j) { finishReview(); return; }

    document.getElementById('revCurr').textContent = idx + 1;
    currentTulip = j.tulip || 'straight';

    const confClass = j.source === 'fixed' ? 'conf-fixed' : getConfClass(j.confidence);
    const confPct   = j.confidence || 0;
    const confColor = confPct >= 80 ? '#1E9E5A' : confPct >= 60 ? '#D9831E' : '#D7263D';

    const srcLabel = j.source === 'osrm' ? '<span class="src-osrm">✓ OSM road network</span>' :
                     j.source === 'gps'  ? '<span class="src-gps">⚠ GPS bearing only</span>' :
                     '<span style="color:var(--mist);">Fixed point</span>';

    const isFixed = j.source === 'fixed';

    const tulipHTML = TULIPS.map(t => `
        <div class="t-btn ${t.id === currentTulip ? 'sel' : ''}" onclick="pickTulip('${t.id}',this)">
            <div class="te">${t.e}</div><div class="tl">${t.l}</div>
        </div>`).join('');

    document.getElementById('jctCard').innerHTML = `
        <div class="jct-card ${confClass}">
            <div class="jct-header ${confClass}">
                <div class="jct-num">${isFixed ? (j.tulip==='start'?'🚦 Stage Start':'🏁 Flying Finish') : `Junction ${idx} · ${j.junction||'Junction'}`}</div>
                <div class="jct-km">${(j.dist_total||0).toFixed(2)} km</div>
            </div>
            <div class="jct-map" id="jmap_${idx}"></div>
            <div class="jct-body">
                ${!isFixed ? `
                <div class="jct-meta">
                    <div class="meta-box"><div class="meta-val">${Math.abs(j.angle||0)}°${(j.angle||0)>0?'R':'L'}</div><div class="meta-lbl">Turn angle</div></div>
                    <div class="meta-box"><div class="meta-val">${j.bearing_in||0}°</div><div class="meta-lbl">Heading in</div></div>
                    <div class="meta-box"><div class="meta-val">${j.bearing_out||0}°</div><div class="meta-lbl">Heading out</div></div>
                </div>
                <div class="jct-source">${srcLabel} &nbsp;·&nbsp; Confidence: <strong>${confPct}%</strong></div>
                <div class="conf-bar"><div class="conf-bar-fill" style="width:${confPct}%;background:${confColor};"></div></div>
                <div class="tulip-grid">${tulipHTML}</div>` : ''}
                <input type="text" class="jct-note" id="jctNote" placeholder="Notes (e.g. Airtel Tower, Borehole, DNM…)" value="${j.notes||''}">
                <div class="rev-actions">
                    <button class="btn-skip" onclick="skipJunction()"><i class="fas fa-times"></i> Skip</button>
                    <button class="btn-confirm" onclick="confirmJunction()"><i class="fas fa-check"></i> Confirm</button>
                </div>
            </div>
        </div>`;

    // Init Leaflet map for this junction
    setTimeout(() => {
        const mapDiv = document.getElementById('jmap_'+idx);
        if (!mapDiv) return;
        const lmap = L.map(mapDiv, {zoomControl:false, attributionControl:false}).setView([j.lat,j.lng],17);
        L.tileLayer('https://api.mapbox.com/styles/v1/mapbox/satellite-streets-v12/tiles/256/{z}/{x}/{y}?access_token=pk.eyJ1Ijoid2FuZ2licmlhbiIsImEiOiJjbXVoMzR1bzIwbXd5MnpwZjEyeXY2MXAxIn0.TOkvSusn9yfQ6aImJxkn2Q',{maxZoom:19}).addTo(lmap);

        // Draw GPS track segment near junction
        const nearby = rawTrack.filter(p => {
            const d = haversineKm(p.lat, p.lng, j.lat, j.lng);
            return d < 0.3;
        });
        if (nearby.length > 1) {
            L.polyline(nearby.map(p=>[p.lat,p.lng]), {color:'#FF6600',weight:4,opacity:0.9}).addTo(lmap);
        }
        // Junction marker with direction arrow
        L.circleMarker([j.lat,j.lng],{radius:10,fillColor:confPct>=80?'#1E9E5A':confPct>=60?'#D9831E':'#D7263D',color:'#fff',weight:3,opacity:1,fillOpacity:1}).addTo(lmap);
        jctMaps[idx] = lmap;
    }, 100);
}

function pickTulip(id, el) {
    document.querySelectorAll('.t-btn').forEach(b => b.classList.remove('sel'));
    el.classList.add('sel');
    currentTulip = id;
}

function confirmJunction() {
    const j = reviewList[reviewIdx];
    const prev = confirmed.length ? confirmed[confirmed.length-1] : null;
    const distLast = prev ? Math.max(0, Math.round((j.dist_total - prev.dist_total)*1000)/1000) : j.dist_total;
    const note = document.getElementById('jctNote')?.value?.trim() || '';
    const t = TULIPS.find(x => x.id === currentTulip);

    confirmed.push({
        dist_total:  j.dist_total,
        dist_partial: distLast,
        tulip:       currentTulip,
        instruction: note || (t?.l || currentTulip),
        notes:       note,
        confidence:  j.confidence,
        junction:    j.junction,
        source:      j.source,
    });

    // Destroy map to free memory
    if (jctMaps[reviewIdx]) { jctMaps[reviewIdx].remove(); delete jctMaps[reviewIdx]; }
    reviewIdx++;
    if (reviewIdx >= reviewList.length) { finishReview(); return; }
    showJunction(reviewIdx);
}

function skipJunction() {
    if (jctMaps[reviewIdx]) { jctMaps[reviewIdx].remove(); delete jctMaps[reviewIdx]; }
    reviewIdx++;
    if (reviewIdx >= reviewList.length) { finishReview(); return; }
    showJunction(reviewIdx);
}

function finishReview() {
    document.getElementById('reviewSection').classList.remove('show');
    document.getElementById('ph3').className = 'phase done';
    document.getElementById('ph4').className = 'phase active';
    document.getElementById('jctCard').innerHTML = '';
    saveAll();
}

// ── SAVE ─────────────────────────────────────────────────────────
function saveAll() {
    if (!confirmed.length || !SID) { showError('Nothing to save.'); return; }
    fetch('roadbook_recorder.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'action=save_entries&section_id='+SID+'&entries='+encodeURIComponent(JSON.stringify(confirmed))
    })
    .then(r => r.json())
    .then(d => {
        if (d.success) {
            document.getElementById('ph4').className = 'phase done';
            document.getElementById('saveOk').classList.add('show');
            document.getElementById('saveCount').textContent = d.count + ' entries saved — ' +
                confirmed.filter(c=>c.source==='osrm').length + ' from OSM road data, ' +
                confirmed.filter(c=>c.source==='gps').length + ' from GPS analysis.';
            document.getElementById('saveOk').scrollIntoView({behavior:'smooth'});
        } else showError('Save failed: ' + d.error);
    })
    .catch(e => showError('Error: ' + e.message));
}

function showError(msg) {
    document.getElementById('errMsg').textContent = msg;
    document.getElementById('errBox').classList.add('show');
}

if (!SID) document.getElementById('mainBtn').disabled = true;
</script>
</body>
</html>
