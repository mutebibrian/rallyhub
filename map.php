<?php
require_once 'config/database.php';
$eventId = 13;

// API requests bypass auth (map display data is read-only)
if (!isset($_GET['api'])) {
    require_once __DIR__ . '/marshal_auth.php';
} else {
    // the map's data feeds need a signed-in user as well (FIA 2.3.3 / 2.3.4)
    require_once __DIR__ . '/rh_guard.php';
    rh_require_staff();
}

// ── AJAX: section route waypoints ───────────────────────────────────────────
if (isset($_GET['api']) && $_GET['api'] === 'route') {
    header('Content-Type: application/json');
    $sectionId = intval($_GET['section'] ?? 0);
    if (!$sectionId) {
        // No section selected — return all sections as SC+FF pairs
        $q = $pdo->prepare("
            SELECT section_code, section_name,
                   start_lat, start_lng, end_lat, end_lng
            FROM rally_sections
            WHERE event_id=? AND start_lat IS NOT NULL AND end_lat IS NOT NULL
            ORDER BY section_code
        ");
        $q->execute([$eventId]);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        $points = [];
        foreach ($rows as $r) {
            $points[] = [
                'tc_code'  => $r['section_code'].'-SC',
                'tc_name'  => $r['section_name'].' Start',
                'tc_type'  => 'flying_start',
                'lat'      => $r['start_lat'],
                'lng'      => $r['start_lng'],
                'order_number' => count($points)
            ];
            $points[] = [
                'tc_code'  => $r['section_code'].'-FF',
                'tc_name'  => $r['section_name'].' Finish',
                'tc_type'  => 'flying_finish',
                'lat'      => $r['end_lat'],
                'lng'      => $r['end_lng'],
                'order_number' => count($points)
            ];
        }
        echo json_encode($points);
        exit;
    }
    // Specific section — return its SC and FF as a 2-point route
    $q = $pdo->prepare("
        SELECT section_code, section_name,
               start_lat, start_lng, end_lat, end_lng
        FROM rally_sections WHERE id=?
    ");
    $q->execute([$sectionId]);
    $r = $q->fetch(PDO::FETCH_ASSOC);
    if (!$r || !$r['start_lat'] || !$r['end_lat']) { echo json_encode([]); exit; }
    echo json_encode([
        [
            'tc_code'  => $r['section_code'].'-SC',
            'tc_name'  => $r['section_name'].' Start Control',
            'tc_type'  => 'flying_start',
            'lat'      => $r['start_lat'],
            'lng'      => $r['start_lng'],
            'order_number' => 1
        ],
        [
            'tc_code'  => $r['section_code'].'-FF',
            'tc_name'  => $r['section_name'].' Flying Finish',
            'tc_type'  => 'flying_finish',
            'lat'      => $r['end_lat'],
            'lng'      => $r['end_lng'],
            'order_number' => 2
        ]
    ]);
    exit;
}

// ── AJAX: all sections list ──────────────────────────────────────────────────
if (isset($_GET['api']) && $_GET['api'] === 'sections') {
    header('Content-Type: application/json');
    $q = $pdo->prepare("SELECT id,section_name,section_code FROM rally_sections WHERE event_id=? AND status IN('active','completed') ORDER BY section_code,section_name");
    $q->execute([$eventId]);
    echo json_encode($q->fetchAll(PDO::FETCH_ASSOC));
    exit;
}

// ── AJAX: live positions & speed ────────────────────────────────────────────
if (isset($_GET['api']) && $_GET['api'] === 'positions') {
    header('Content-Type: application/json');
    $devices = [];
    // Use gps_data table — latest point per device
    $q = $pdo->prepare("
        SELECT g.device_id,
               g.latitude AS lat, g.longitude AS lng,
               g.speed AS speed_kmh, g.altitude,
               g.timestamp AS recorded_at,
               d.car_number, d.driver_name, d.vehicle_name
        FROM gps_data g
        JOIN devices d ON d.id = g.device_id
        WHERE g.id IN (SELECT MAX(id) FROM gps_data GROUP BY device_id)
          AND d.status = 'active'
        ORDER BY d.car_number
    ");
    $q->execute();
    $devices = $q->fetchAll(PDO::FETCH_ASSOC);
    require_once __DIR__ . '/rh_vehicle_state.php';
    $st = rh_vehicle_states($pdo, array_column($devices, 'speed_kmh', 'device_id'));
    foreach ($devices as &$dv) $dv['state'] = $st[$dv['device_id']] ?? 'transport_stopped';
    unset($dv);
    echo json_encode($devices);
    exit;
}

function haversine($lat1,$lon1,$lat2,$lon2) {
    $R = 6371000;
    $dLat = deg2rad($lat2-$lat1); $dLon = deg2rad($lon2-$lon1);
    $a = sin($dLat/2)*sin($dLat/2)+cos(deg2rad($lat1))*cos(deg2rad($lat2))*sin($dLon/2)*sin($dLon/2);
    return $R * 2 * atan2(sqrt($a), sqrt(1-$a));
}

// ── PAGE ────────────────────────────────────────────────────────────────────
$stagesQ = $pdo->prepare("SELECT id,section_name,section_code FROM rally_sections WHERE event_id=? AND status IN('active','completed') ORDER BY section_code,section_name");
$stagesQ->execute([$eventId]);
$stages = $stagesQ->fetchAll(PDO::FETCH_ASSOC);
?><!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
<title>Live Tracker — Rally Hub</title><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1,maximum-scale=1">
<style>
:root{--bg:#F0EDE6;--card:#FFFFFF;--border:rgba(0,0,0,.10);--text:#1A1D23;--sub:#6B7280;--accent:#D9831E;--green:#1E9E5A;color-scheme:light}
*{box-sizing:border-box;margin:0;padding:0}
body{background:var(--bg);color:var(--text);font-family:'Barlow',-apple-system,BlinkMacSystemFont,sans-serif;height:100dvh;display:flex;flex-direction:column;overflow:hidden}
#topbar{display:flex;align-items:center;gap:8px;padding:10px 12px;background:#fff;border-bottom:1px solid var(--border);box-shadow:0 1px 8px rgba(0,0,0,.05);z-index:10;flex-shrink:0}
#topbar h1{font-family:'Barlow Condensed',sans-serif;font-size:17px;font-weight:800;letter-spacing:.06em;text-transform:uppercase;color:#111318;flex:1;display:flex;align-items:center;gap:12px}
#topbar h1 img{height:30px;width:auto}
#topbar a.back{color:var(--sub);text-decoration:none;font-family:'Barlow Condensed',sans-serif;font-weight:600;font-size:13px;letter-spacing:.06em;text-transform:uppercase;padding:6px 10px;border-radius:6px}
#topbar a.back:hover{background:#FEF3E2;color:var(--accent)}
#stageSelect{background:var(--card);border:1px solid var(--border);color:var(--text);border-radius:8px;padding:5px 8px;font-size:13px}
#mapWrap{flex:1;position:relative;overflow:hidden}
#map{width:100%;height:100%}

/* ── Speedometer overlay ── */
#speedo-overlay{
  position:absolute;bottom:80px;right:12px;
  display:flex;flex-direction:column;align-items:center;
  pointer-events:none;z-index:5;
}
#speedo-canvas{width:180px;height:180px;filter:drop-shadow(0 4px 14px rgba(0,0,0,.35))}
#speedo-label{margin-top:4px;background:rgba(255,255,255,.95);border-radius:6px;padding:3px 14px;font-size:12px;font-weight:700;letter-spacing:2px;color:#111318;text-align:center;box-shadow:0 1px 6px rgba(0,0,0,.2)}
#speedo-coords{margin-top:4px;background:rgba(255,255,255,.92);border-radius:5px;padding:2px 10px;font-size:10px;color:#4B5563;text-align:center;letter-spacing:.5px}

/* ── Car list panel ── */
#carPanel{
  position:absolute;right:8px;top:8px;width:160px;
  background:rgba(255,255,255,.96);border:1px solid var(--border);border-radius:10px;box-shadow:0 4px 16px rgba(0,0,0,.15);
  overflow:hidden;z-index:5;
}
#carPanel h3{font-size:11px;font-weight:700;color:var(--sub);text-transform:uppercase;letter-spacing:1px;padding:8px 10px 6px;border-bottom:1px solid var(--border)}
#carList{max-height:220px;overflow-y:auto}
.car-item{display:flex;align-items:center;gap:8px;padding:7px 10px;cursor:pointer;border-bottom:1px solid rgba(0,0,0,.05);transition:background .15s}
.car-item:hover,.car-item.active{background:#FEF3E2}
.car-num{background:var(--accent);color:#fff;border-radius:4px;font-size:11px;font-weight:800;padding:2px 5px;min-width:24px;text-align:center}
.car-info{flex:1;overflow:hidden}
.car-name{font-size:11px;font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.car-spd{font-size:10px;color:var(--sub)}

/* ── Bottom info bar ── */
#infoBar{
  position:absolute;bottom:0;left:0;right:0;
  background:rgba(255,255,255,.96);border-top:1px solid var(--border);box-shadow:0 -2px 10px rgba(0,0,0,.08);
  display:flex;justify-content:space-around;padding:8px 4px;z-index:5;
}
.info-stat{text-align:center}
.info-stat .val{font-size:16px;font-weight:800;color:var(--accent)}
.info-stat .lbl{font-size:9px;color:var(--sub);text-transform:uppercase;letter-spacing:.5px}
</style>
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;700;800&family=Barlow:wght@400;500;600&display=swap" rel="stylesheet">
<script src="assets/rally-car-icon.js"></script>
</head>
<body>

<div id="topbar">
  <h1><img src="uploads/rallyhublogo.png" alt="Rally Hub">Live Tracker</h1>
  <select id="stageSelect">
    <option value="">All stages</option>
    <?php foreach($stages as $s): ?>
    <option value="<?=(int)$s['id']?>"><?=htmlspecialchars($s['section_code'].' – '.$s['section_name'])?></option>
    <?php endforeach; ?>
  </select>
  <a class="back" href="index.php">Dashboard</a>
</div>

<div id="mapWrap">
  <div id="map"></div>
  <div id="vehicleLegend" style="position:absolute;left:8px;top:8px;z-index:5;display:flex;flex-wrap:wrap;gap:6px 12px;max-width:calc(100% - 190px);background:rgba(255,255,255,.95);border:1px solid rgba(0,0,0,.1);border-radius:8px;padding:6px 10px;font:600 11px Barlow,system-ui,sans-serif;color:#1A1D23;box-shadow:0 2px 8px rgba(0,0,0,.12)"></div>
  <script>document.addEventListener("DOMContentLoaded",function(){ if(window.rallyCarLegend) rallyCarLegend(document.getElementById("vehicleLegend")); });</script>

  <!-- Speedometer -->
  <div id="speedo-overlay">
    <canvas id="speedo-canvas" width="360" height="360"></canvas>
    <div id="speedo-label">SELECT A CAR</div>
    <div id="speedo-coords">Lat: — | Lon: — | Alt: —</div>
  </div>

  <!-- Car list -->
  <div id="carPanel">
    <h3>Cars</h3>
    <div id="carList"></div>
  </div>

  <!-- Bottom bar -->
  <div id="infoBar">
    <div class="info-stat"><div class="val" id="statCars">—</div><div class="lbl">Active</div></div>
    <div class="info-stat"><div class="val" id="statTop">—</div><div class="lbl">Top km/h</div></div>
    <div class="info-stat"><div class="val" id="statAvg">—</div><div class="lbl">Avg km/h</div></div>
    <div class="info-stat"><div class="val" id="statTime">—</div><div class="lbl">Updated</div></div>
  </div>
</div>

<script>
// ── Speedometer drawing ──────────────────────────────────────────────────────
const canvas = document.getElementById('speedo-canvas');
const ctx = canvas.getContext('2d');
const CX = 180, CY = 180, R = 160;

function drawSpeedo(speed) {
  ctx.clearRect(0,0,360,360);

  // Outer ring
  ctx.beginPath(); ctx.arc(CX,CY,R,0,Math.PI*2);
  const bg = ctx.createRadialGradient(CX,CY,60,CX,CY,R);
  bg.addColorStop(0,'#ffffff'); bg.addColorStop(1,'#eceae4');
  ctx.fillStyle=bg; ctx.fill();
  ctx.strokeStyle='#D9831E'; ctx.lineWidth=3; ctx.stroke();

  // Tick marks  (0-280 km/h; arc from 225° to 315° = 270° sweep)
  const startAngle = 135 * Math.PI/180;
  const sweep = 270 * Math.PI/180;
  const maxSpeed = 280;
  for (let s=0; s<=maxSpeed; s+=10) {
    const ang = startAngle + (s/maxSpeed)*sweep;
    const major = s%40===0;
    const inner = major ? R-28 : R-18;
    ctx.beginPath();
    ctx.moveTo(CX+Math.cos(ang)*inner, CY+Math.sin(ang)*inner);
    ctx.lineTo(CX+Math.cos(ang)*(R-6), CY+Math.sin(ang)*(R-6));
    ctx.strokeStyle = major ? '#111318' : '#9CA3AF';
    ctx.lineWidth = major ? 2.5 : 1;
    ctx.stroke();
    if (major) {
      const tr = R-42;
      ctx.font='bold 18px -apple-system,sans-serif';
      ctx.fillStyle='#374151'; ctx.textAlign='center'; ctx.textBaseline='middle';
      ctx.fillText(s, CX+Math.cos(ang)*tr, CY+Math.sin(ang)*tr);
    }
  }

  // "Speed" label
  ctx.font='bold 16px -apple-system,sans-serif';
  ctx.fillStyle='#6B7280'; ctx.textAlign='center'; ctx.textBaseline='middle';
  ctx.fillText('Speed', CX, CY-30);

  // Digital readout
  ctx.font='bold 68px -apple-system,sans-serif';
  ctx.fillStyle='#D9831E'; ctx.textAlign='center'; ctx.textBaseline='middle';
  ctx.fillText(Math.round(speed||0), CX, CY+20);

  // Needle
  const spd = Math.min(speed||0, maxSpeed);
  const needleAng = startAngle + (spd/maxSpeed)*sweep;
  ctx.save();
  ctx.shadowColor='rgba(215,38,61,.35)'; ctx.shadowBlur=6;
  ctx.beginPath();
  ctx.moveTo(CX+Math.cos(needleAng+0.06)*22, CY+Math.sin(needleAng+0.06)*22);
  ctx.lineTo(CX+Math.cos(needleAng)*(R-12), CY+Math.sin(needleAng)*(R-12));
  ctx.lineTo(CX+Math.cos(needleAng-0.06)*22, CY+Math.sin(needleAng-0.06)*22);
  ctx.closePath();
  ctx.fillStyle='#D7263D'; ctx.fill();
  ctx.restore();

  // Center cap
  ctx.beginPath(); ctx.arc(CX,CY,14,0,Math.PI*2);
  ctx.fillStyle='#888'; ctx.fill();
  ctx.beginPath(); ctx.arc(CX,CY,8,0,Math.PI*2);
  ctx.fillStyle='#555'; ctx.fill();
}
drawSpeedo(0);

// ── Google Maps & live data ──────────────────────────────────────────────────
let markerHeading={}, markerState={};
let map, markers={}, infoWindows={}, selectedId=null, animFrames={};
let routePolyline=null, tcMarkers=[], currentSectionId=null;
const carColors=['#E53935','#F57C00','#C99A00','#1E9E5A','#1E88E5','#8E24AA','#D81B60','#00897B'];

function initMap(){
  map = new google.maps.Map(document.getElementById('map'),{
    center:{lat:0,lng:30},zoom:12,
    mapTypeId:'satellite',
    disableDefaultUI:true,
    zoomControl:true,
    styles:[{featureType:'all',elementType:'labels',stylers:[{visibility:'off'}]}]
  });
  // Load first section route automatically
  const sel = document.getElementById('stageSelect');
  if(sel.options.length>1){ var idx=1; for(var i=1;i<sel.options.length;i++){if(sel.options[i].value>=131){idx=i;break;}} sel.selectedIndex=idx; loadRoute(sel.value); }
  sel.addEventListener('change',()=>loadRoute(sel.value));
  poll();
  setInterval(poll, 2000);
}

function loadRoute(sectionId){
  if(!sectionId){ clearRoute(); return; }
  currentSectionId=sectionId;
  fetch('map.php?api=route&section='+sectionId)
    .then(r=>r.json()).then(tcs=>{
      clearRoute();
      if(!tcs.length) return;
      const tcPath = tcs.map(tc=>({lat:parseFloat(tc.lat),lng:parseFloat(tc.lng)}));
      // Draw road-following route from GPS waypoints
      fetch('/api/waypoints.php?section_id='+sectionId)
        .then(r=>r.json()).then(wpts=>{
          const path = (wpts&&wpts.length>=2) ? wpts : tcPath;
          routePolyline = new google.maps.Polyline({
            path, map,
            geodesic:true,
            strokeColor:'#FF6600',
            strokeOpacity:0.9,
            strokeWeight:4
          });
        }).catch(()=>{
          routePolyline = new google.maps.Polyline({
            path:tcPath, map,
            geodesic:true,
            strokeColor:'#FF2222',
            strokeOpacity:0.9,
            strokeWeight:4
          });
        });
      // TC markers
      tcs.forEach(tc=>{
        const isStart = tc.tc_type==='ss_start'||tc.tc_type==='start'||tc.tc_type==='flying_start';
        const isFinish = tc.tc_type==='flying_finish';
        let markerIcon;
        if(isStart){
          markerIcon = {
            url:'data:image/svg+xml;charset=UTF-8,'+encodeURIComponent(`
              <svg xmlns="http://www.w3.org/2000/svg" width="36" height="44" viewBox="0 0 36 44">
                <circle cx="18" cy="36" r="5" fill="#00DD55" stroke="#000" stroke-width="2"/>
                <line x1="18" y1="31" x2="18" y2="4" stroke="#00DD55" stroke-width="2.5"/>
                <rect x="18" y="4" width="16" height="10" fill="#00DD55" stroke="#000" stroke-width="1"/>
                <text x="26" y="13" font-family="Arial" font-size="8" font-weight="bold" fill="#000" text-anchor="middle">SS</text>
              </svg>`),
            scaledSize: new google.maps.Size(36,44),
            anchor: new google.maps.Point(18,36)
          };
        } else if(isFinish){
          markerIcon = {
            url:'data:image/svg+xml;charset=UTF-8,'+encodeURIComponent(`
              <svg xmlns="http://www.w3.org/2000/svg" width="36" height="44" viewBox="0 0 36 44">
                <circle cx="18" cy="36" r="5" fill="#FF2222" stroke="#000" stroke-width="2"/>
                <line x1="18" y1="31" x2="18" y2="4" stroke="#FF2222" stroke-width="2.5"/>
                <rect x="18" y="4" width="16" height="10" fill="#222" stroke="#FF2222" stroke-width="1"/>
                <rect x="18" y="4" width="4" height="5" fill="#fff"/>
                <rect x="26" y="4" width="4" height="5" fill="#fff"/>
                <rect x="22" y="9" width="4" height="5" fill="#fff"/>
                <rect x="30" y="9" width="4" height="5" fill="#fff"/>
                <text x="26" y="13" font-family="Arial" font-size="0" fill="#000" text-anchor="middle">FF</text>
              </svg>`),
            scaledSize: new google.maps.Size(36,44),
            anchor: new google.maps.Point(18,36)
          };
        } else {
          markerIcon = {
            path: google.maps.SymbolPath.CIRCLE,
            scale: 6, fillColor:'#FFFFFF', fillOpacity:0.9,
            strokeColor:'#333', strokeWeight:1.5
          };
        }
        const m = new google.maps.Marker({
          map, position:{lat:parseFloat(tc.lat),lng:parseFloat(tc.lng)},
          icon: markerIcon,
          title: tc.tc_code+': '+tc.tc_name,
          zIndex: isStart||isFinish ? 10 : 5
        });
        tcMarkers.push(m);
      });
      // Fit map to route
      const bounds = new google.maps.LatLngBounds();
      path.forEach(p=>bounds.extend(p));
      map.fitBounds(bounds,{top:60,bottom:120,left:10,right:180});
    }).catch(()=>{});
}

function clearRoute(){
  if(routePolyline){ routePolyline.setMap(null); routePolyline=null; }
  tcMarkers.forEach(m=>m.setMap(null)); tcMarkers=[];
}

// ── Smooth animation state ───────────────────────────────────────────────────
const markerAnim = {}; // device_id → {fromLat,fromLng,toLat,toLng,start,dur}
const ANIM_DUR = 1900; // ms — slightly under poll interval so it finishes in time

function animateMarkers(ts) {
  requestAnimationFrame(animateMarkers);
  Object.keys(markerAnim).forEach(id => {
    const a = markerAnim[id];
    if (!markers[id]) return;
    const elapsed = ts - a.start;
    const t = Math.min(elapsed / a.dur, 1);
    // Ease in-out for natural movement
    const ease = t < 0.5 ? 2*t*t : -1+(4-2*t)*t;
    const lat = a.fromLat + (a.toLat - a.fromLat) * ease;
    const lng = a.fromLng + (a.toLng - a.fromLng) * ease;
    markers[id].setPosition({lat, lng});
    // Pan map if this car is selected
    if (id == selectedId) map.panTo({lat, lng});
  });
}
requestAnimationFrame(animateMarkers);

let allData=[];
function poll(){
  fetch('map.php?api=positions')
    .then(r=>r.json()).then(data=>{
      allData=data;
      updateMap(data);
      updatePanel(data);
      updateStats(data);
      document.getElementById('statTime').textContent = new Date().toLocaleTimeString('en-GB',{hour:'2-digit',minute:'2-digit',second:'2-digit'});
    }).catch(()=>{});
}

function updateMap(data){
  const now = performance.now();
  data.forEach((d,i)=>{
    if(!d.lat||!d.lng) return;
    const toLat = parseFloat(d.lat);
    const toLng = parseFloat(d.lng);
    const color = carColors[i%carColors.length];

    if(!markers[d.device_id]){
      // First time — place marker directly
      markerHeading[d.device_id] = 0; markerState[d.device_id] = d.state;
      markers[d.device_id] = new google.maps.Marker({
        map, position:{lat:toLat, lng:toLng}, zIndex:100,
        title:'#'+d.car_number+(d.driver_name?' — '+d.driver_name:''),
        icon:rallyCarMapIcon(d.car_number, 0, rallyCarStateColour(d.state))
      });
      markers[d.device_id].addListener('click', ()=>selectCar(d.device_id));
      markerAnim[d.device_id] = {fromLat:toLat, fromLng:toLng, toLat, toLng, start:now, dur:ANIM_DUR};
    } else {
      if (markerState[d.device_id] !== d.state) {   // state changed: recolour now (FIA table 2-6)
        markerState[d.device_id] = d.state;
        markers[d.device_id].setIcon(rallyCarMapIcon(d.car_number, markerHeading[d.device_id] || 0, rallyCarStateColour(d.state)));
      }
      // Animate from current rendered position to new position
      const cur = markers[d.device_id].getPosition();
      const fromLat = cur.lat();
      const fromLng = cur.lng();
      // Only animate if position actually changed (avoids jitter on stale data)
      if(Math.abs(fromLat-toLat)>0.000005 || Math.abs(fromLng-toLng)>0.000005){
        markerAnim[d.device_id] = {fromLat, fromLng, toLat, toLng, start:now, dur:ANIM_DUR};
        // turn the car to face where it's heading
        const brg = rallyCarBearing(fromLat, fromLng, toLat, toLng);
        if (brg !== null && Math.abs(brg - markerHeading[d.device_id]) > 3) {
          markerHeading[d.device_id] = brg;
          markers[d.device_id].setIcon(rallyCarMapIcon(d.car_number, brg, rallyCarStateColour(d.state)));
        }
      }
    }
  });
}

function selectCar(id){
  selectedId=id;
  document.querySelectorAll('.car-item').forEach(el=>el.classList.toggle('active',el.dataset.id==id));
  refreshSpeedo();
  if(markers[id]) map.panTo(markers[id].getPosition());
}

function refreshSpeedo(){
  const d = allData.find(x=>x.device_id==selectedId);
  if(!d) return;
  const spd = parseFloat(d.speed_kmh)||0;
  animateSpeedo(spd);
  const label = document.getElementById('speedo-label');
  label.textContent = (d.section_name||d.tc_name||'STAGE').toUpperCase();
  const coords = document.getElementById('speedo-coords');
  coords.textContent = `Lat: ${parseFloat(d.lat||0).toFixed(6)}° | Lon: ${parseFloat(d.lng||0).toFixed(6)}° | Alt: ${d.altitude?Math.round(d.altitude)+' m':'—'}`;
}

let currentSpeed=0, targetSpeed=0;
function animateSpeedo(target){
  targetSpeed=target;
  function step(){
    const diff=targetSpeed-currentSpeed;
    if(Math.abs(diff)<0.5){currentSpeed=targetSpeed;drawSpeedo(currentSpeed);return;}
    currentSpeed+=diff*0.12;
    drawSpeedo(currentSpeed);
    requestAnimationFrame(step);
  }
  step();
}

function updatePanel(data){
  const list=document.getElementById('carList');
  list.innerHTML='';
  data.forEach((d,i)=>{
    const div=document.createElement('div');
    div.className='car-item'+(d.device_id==selectedId?' active':'');
    div.dataset.id=d.device_id;
    const spd=parseFloat(d.speed_kmh)||0;
    div.innerHTML=`<div class="car-num">${d.car_number||'?'}</div><div class="car-info"><div class="car-name">${d.driver_name||d.vehicle_name||'Car '+d.car_number}</div><div class="car-spd">${spd>0?Math.round(spd)+' km/h':'—'}</div></div>`;
    div.addEventListener('click',()=>selectCar(d.device_id));
    list.appendChild(div);
  });
  if(!selectedId && data.length) selectCar(data[0].device_id);
  else if(selectedId) refreshSpeedo();
}

function updateStats(data){
  const speeds=data.map(d=>parseFloat(d.speed_kmh)||0).filter(s=>s>0);
  document.getElementById('statCars').textContent=data.length||'—';
  document.getElementById('statTop').textContent=speeds.length?Math.round(Math.max(...speeds)):'—';
  document.getElementById('statAvg').textContent=speeds.length?Math.round(speeds.reduce((a,b)=>a+b,0)/speeds.length):'—';
}
</script>
<script src="https://maps.googleapis.com/maps/api/js?key=AIzaSyDM4WIGpXLJc-hCul4tXMkn1-ZhX5bIcVA&callback=initMap" async defer></script>
</body>
</html>
