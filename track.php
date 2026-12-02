<?php
require_once 'config/database.php';
$eventId = 11;

// ── API: positions ───────────────────────────────────────────────────────────
if (isset($_GET['api']) && $_GET['api'] === 'positions') {
    header('Content-Type: application/json');
    // Latest GPS point per active device from gps_data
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
    echo json_encode($q->fetchAll(PDO::FETCH_ASSOC));
    exit;
}

// ── API: drivers list ────────────────────────────────────────────────────────
if (isset($_GET['api']) && $_GET['api'] === 'drivers') {
    header('Content-Type: application/json');
    $q = $pdo->prepare("SELECT id, car_number, driver_name, vehicle_name, co_driver FROM devices WHERE status='active' ORDER BY CAST(car_number AS UNSIGNED)");
    $q->execute([]);
    echo json_encode($q->fetchAll(PDO::FETCH_ASSOC));
    exit;
}

// ── API: route ───────────────────────────────────────────────────────────────
if (isset($_GET['api']) && $_GET['api'] === 'route') {
    header('Content-Type: application/json');
    $q = $pdo->prepare("
        SELECT latitude AS lat, longitude AS lng, tc_type, tc_code, tc_name, order_number
        FROM time_controls
        WHERE event_id=? AND latitude IS NOT NULL AND longitude IS NOT NULL
        ORDER BY order_number ASC
    ");
    $q->execute([$eventId]);
    echo json_encode($q->fetchAll(PDO::FETCH_ASSOC));
    exit;
}

function haversine($lat1,$lon1,$lat2,$lon2){
    $R=6371000; $dLat=deg2rad($lat2-$lat1); $dLon=deg2rad($lon2-$lon1);
    $a=sin($dLat/2)*sin($dLat/2)+cos(deg2rad($lat1))*cos(deg2rad($lat2))*sin($dLon/2)*sin($dLon/2);
    return $R*2*atan2(sqrt($a),sqrt(1-$a));
}

// Try to get event name; fall back gracefully if table structure differs
$eventName = 'Rally Hub';
try {
    $eventQ = $pdo->prepare("SELECT event_name FROM rally_events WHERE id=? LIMIT 1");
    $eventQ->execute([$eventId]);
    $ev = $eventQ->fetch(PDO::FETCH_ASSOC);
    if ($ev) $eventName = $ev['event_name'];
} catch (Exception $e) {
    try {
        $eventQ = $pdo->prepare("SHOW TABLES LIKE '%event%'");
        $eventQ->execute();
        $tbl = $eventQ->fetchColumn();
        if ($tbl) {
            $eventQ2 = $pdo->prepare("SELECT * FROM `$tbl` WHERE id=? LIMIT 1");
            $eventQ2->execute([$eventId]);
            $ev = $eventQ2->fetch(PDO::FETCH_ASSOC);
            if ($ev) $eventName = $ev['event_name'] ?? $ev['name'] ?? 'Rally Hub';
        }
    } catch (Exception $e2) {}
}
?><!DOCTYPE html>
<html lang="en">
<head>
<title><?=htmlspecialchars($eventName)?> – Live Tracking — Rally Hub</title><link rel="icon" type="image/png" href="favicon.png">
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1,maximum-scale=1,user-scalable=no">
<meta name="theme-color" content="#0F1117">
<style>
*{box-sizing:border-box;margin:0;padding:0;-webkit-tap-highlight-color:transparent}
:root{
  --bg:#0F1117;--card:#1A1D23;--border:#2A2D35;--text:#E8EAF0;
  --sub:#8B8FA8;--accent:#D9831E;--green:#1E9E5A;
  color-scheme:dark
}
html,body{height:100%;background:var(--bg);color:var(--text);font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif;overflow:hidden}

/* ── Screens ── */
#screen-select,#screen-track{position:fixed;inset:0;display:flex;flex-direction:column}
#screen-track{display:none}

/* ── Select screen ── */
#select-header{
  background:rgba(15,17,23,.97);
  padding:env(safe-area-inset-top,14px) 16px 14px;
  border-bottom:1px solid var(--border);
  flex-shrink:0
}
#select-header h1{font-size:20px;font-weight:800;color:var(--accent);letter-spacing:-.3px}
#select-header p{font-size:13px;color:var(--sub);margin-top:3px}
#driver-grid{
  flex:1;overflow-y:auto;
  padding:12px;
  display:grid;
  grid-template-columns:repeat(auto-fill,minmax(160px,1fr));
  gap:10px;
  align-content:start
}
.driver-card{
  background:var(--card);border:1px solid var(--border);border-radius:14px;
  padding:16px 12px 14px;cursor:pointer;
  display:flex;flex-direction:column;align-items:center;gap:6px;
  transition:transform .12s,border-color .12s,box-shadow .12s;
  user-select:none
}
.driver-card:active{transform:scale(.96)}
.driver-card:hover{border-color:var(--accent);box-shadow:0 0 0 1px var(--accent)}
.driver-num{
  width:52px;height:52px;border-radius:12px;
  background:var(--accent);color:#fff;
  font-size:22px;font-weight:900;
  display:flex;align-items:center;justify-content:center
}
.driver-name{font-size:13px;font-weight:700;text-align:center;color:var(--text)}
.driver-codriver{font-size:10px;color:var(--sub);text-align:center}
.driver-car{font-size:11px;color:var(--accent);text-align:center;margin-top:2px}
#loading-msg{grid-column:1/-1;text-align:center;color:var(--sub);padding:40px;font-size:14px}

/* ── Track screen ── */
#track-header{
  position:absolute;top:0;left:0;right:0;
  background:rgba(15,17,23,.92);backdrop-filter:blur(10px);
  padding:env(safe-area-inset-top,10px) 12px 10px;
  display:flex;align-items:center;gap:10px;
  border-bottom:1px solid var(--border);z-index:20
}
#back-btn{
  background:var(--card);border:1px solid var(--border);
  color:var(--text);border-radius:8px;
  padding:6px 10px;font-size:13px;font-weight:600;cursor:pointer;
  flex-shrink:0
}
#track-driver-info{flex:1;overflow:hidden}
#track-driver-name{font-size:15px;font-weight:800;color:var(--text);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
#track-driver-sub{font-size:11px;color:var(--sub)}
#track-car-badge{
  background:var(--accent);color:#fff;
  border-radius:8px;padding:4px 10px;
  font-size:18px;font-weight:900;flex-shrink:0
}

#map{position:absolute;inset:0}

/* ── Speed card (bottom) ── */
#speed-card{
  position:absolute;bottom:env(safe-area-inset-bottom,0px);left:0;right:0;
  background:rgba(15,17,23,.94);backdrop-filter:blur(10px);
  border-top:1px solid var(--border);
  display:flex;align-items:center;gap:0;
  z-index:20;flex-shrink:0
}
#speedo-wrap{padding:10px 14px;flex-shrink:0}
#speedo-canvas{display:block;width:110px;height:110px}
#speed-stats{flex:1;padding:10px 8px;display:grid;grid-template-columns:1fr 1fr;gap:8px}
.stat{display:flex;flex-direction:column;gap:2px}
.stat .val{font-size:22px;font-weight:900;color:var(--accent);line-height:1}
.stat .lbl{font-size:9px;color:var(--sub);text-transform:uppercase;letter-spacing:.5px}
#stat-speed .val{color:#4DAAFF;font-size:28px}
#loc-info{padding:8px 12px 10px;display:flex;flex-direction:column;gap:4px;border-left:1px solid var(--border)}
#loc-info .loc-row{font-size:10px;color:var(--sub)}
#loc-info .loc-row span{color:var(--text);font-weight:600}

/* ── Pulse marker ── */
@keyframes pulse{0%{transform:scale(1);opacity:1}70%{transform:scale(2.5);opacity:0}100%{transform:scale(1);opacity:0}}
.car-pulse{animation:pulse 1.5s ease-out infinite}
</style>
</head>
<body>

<!-- Driver selection screen -->
<div id="screen-select">
  <div id="select-header">
    <h1>🏁 <?=htmlspecialchars($eventName)?></h1>
    <p>Select a driver to track live</p>
  </div>
  <div id="driver-grid">
    <div id="loading-msg">Loading drivers…</div>
  </div>
</div>

<!-- Tracking screen -->
<div id="screen-track">
  <div id="track-header">
    <button id="back-btn" onclick="goBack()">← Back</button>
    <div id="track-driver-info">
      <div id="track-driver-name">–</div>
      <div id="track-driver-sub">–</div>
    </div>
    <div id="track-car-badge">#–</div>
  </div>

  <div id="map"></div>

  <div id="speed-card">
    <div id="speedo-wrap">
      <canvas id="speedo-canvas" width="220" height="220"></canvas>
    </div>
    <div id="speed-stats">
      <div class="stat" id="stat-speed">
        <div class="val" id="val-speed">0</div>
        <div class="lbl">km/h</div>
      </div>
      <div class="stat">
        <div class="val" id="val-alt">–</div>
        <div class="lbl">Alt (m)</div>
      </div>
      <div class="stat">
        <div class="val" id="val-lat">–</div>
        <div class="lbl">Latitude</div>
      </div>
      <div class="stat">
        <div class="val" id="val-lng">–</div>
        <div class="lbl">Longitude</div>
      </div>
    </div>
  </div>
</div>

<script>
// ── Speedometer ──────────────────────────────────────────────────────────────
const canvas = document.getElementById('speedo-canvas');
const ctx = canvas.getContext('2d');
const CX=110,CY=110,R=100,MAX=280;
const startAng = 135*Math.PI/180, sweep = 270*Math.PI/180;

function drawSpeedo(speed){
  ctx.clearRect(0,0,220,220);
  // BG
  const bg=ctx.createRadialGradient(CX,CY,30,CX,CY,R);
  bg.addColorStop(0,'#1e1e1e');bg.addColorStop(1,'#0a0a0a');
  ctx.beginPath();ctx.arc(CX,CY,R,0,Math.PI*2);ctx.fillStyle=bg;ctx.fill();
  ctx.strokeStyle='#2a2a2a';ctx.lineWidth=2;ctx.stroke();

  // Arc track
  ctx.beginPath();ctx.arc(CX,CY,R-8,startAng,startAng+sweep);
  ctx.strokeStyle='#222';ctx.lineWidth=6;ctx.stroke();
  if(speed>0){
    const pct=Math.min(speed,MAX)/MAX;
    const grad=ctx.createLinearGradient(0,CY,220,CY);
    grad.addColorStop(0,'#1a6fff');grad.addColorStop(1,'#4DAAFF');
    ctx.beginPath();ctx.arc(CX,CY,R-8,startAng,startAng+sweep*pct);
    ctx.strokeStyle=grad;ctx.lineWidth=6;ctx.lineCap='round';ctx.stroke();
  }

  // Ticks
  for(let s=0;s<=MAX;s+=20){
    const a=startAng+(s/MAX)*sweep, major=s%80===0;
    const r1=major?R-20:R-14;
    ctx.beginPath();
    ctx.moveTo(CX+Math.cos(a)*r1,CY+Math.sin(a)*r1);
    ctx.lineTo(CX+Math.cos(a)*(R-8),CY+Math.sin(a)*(R-8));
    ctx.strokeStyle=major?'#888':'#444';ctx.lineWidth=major?2:1;ctx.stroke();
    if(major&&s>0&&s<MAX){
      ctx.font='bold 11px -apple-system,sans-serif';
      ctx.fillStyle='#666';ctx.textAlign='center';ctx.textBaseline='middle';
      ctx.fillText(s,CX+Math.cos(a)*(R-32),CY+Math.sin(a)*(R-32));
    }
  }

  // Needle
  const spd=Math.min(speed||0,MAX);
  const na=startAng+(spd/MAX)*sweep;
  ctx.save();ctx.shadowColor='rgba(77,170,255,.6)';ctx.shadowBlur=6;
  ctx.beginPath();
  ctx.moveTo(CX+Math.cos(na+.08)*15,CY+Math.sin(na+.08)*15);
  ctx.lineTo(CX+Math.cos(na)*(R-14),CY+Math.sin(na)*(R-14));
  ctx.lineTo(CX+Math.cos(na-.08)*15,CY+Math.sin(na-.08)*15);
  ctx.closePath();ctx.fillStyle='#4DAAFF';ctx.fill();ctx.restore();

  // Digital
  ctx.font='bold 36px -apple-system,sans-serif';
  ctx.fillStyle='#4DAAFF';ctx.textAlign='center';ctx.textBaseline='middle';
  ctx.fillText(Math.round(speed||0),CX,CY+8);

  // Center cap
  ctx.beginPath();ctx.arc(CX,CY,8,0,Math.PI*2);ctx.fillStyle='#444';ctx.fill();
}
drawSpeedo(0);

let currentSpd=0,targetSpd=0,animId=null;
function animateSpeedo(t){
  targetSpd=t;
  if(animId) return;
  function step(){
    currentSpd+=(targetSpd-currentSpd)*0.12;
    drawSpeedo(currentSpd);
    if(Math.abs(targetSpd-currentSpd)>0.5){ animId=requestAnimationFrame(step); }
    else{ drawSpeedo(targetSpd);animId=null; }
  }
  animId=requestAnimationFrame(step);
}

// ── State ────────────────────────────────────────────────────────────────────
let map, carMarker=null, routeLine=null, selectedDeviceId=null, allPositions=[];
const carColors=['#FF4444','#FF8800','#FFD700','#00CC66','#00AAFF','#AA44FF','#FF44AA','#44FFCC'];

// ── Drivers list ─────────────────────────────────────────────────────────────
function loadDrivers(){
  fetch('track.php?api=drivers')
    .then(r=>r.json()).then(drivers=>{
      const grid=document.getElementById('driver-grid');
      if(!drivers.length){grid.innerHTML='<div id="loading-msg">No active drivers found.</div>';return;}
      grid.innerHTML='';
      drivers.forEach((d,i)=>{
        const col=carColors[i%carColors.length];
        const card=document.createElement('div');
        card.className='driver-card';
        card.innerHTML=`
          <div class="driver-num" style="background:${col}">${d.car_number}</div>
          <div class="driver-name">${d.driver_name}</div>
          ${d.co_driver?`<div class="driver-codriver">/ ${d.co_driver}</div>`:''}
          <div class="driver-car">${d.vehicle_name||''}</div>`;
        card.onclick=()=>openTracking(d, col);
        grid.appendChild(card);
      });
    }).catch(()=>{
      document.getElementById('driver-grid').innerHTML='<div id="loading-msg">Could not load drivers.</div>';
    });
}

function openTracking(driver, color){
  selectedDeviceId = driver.id;
  document.getElementById('track-driver-name').textContent = driver.driver_name;
  document.getElementById('track-driver-sub').textContent = driver.vehicle_name || '';
  document.getElementById('track-car-badge').textContent = '#'+driver.car_number;
  document.getElementById('screen-select').style.display='none';
  document.getElementById('screen-track').style.display='flex';
  // Re-init map if needed
  if(!map) initMap(color);
  else { updateMarkerColor(color); loadRoute(); }
  startPolling();
}

function goBack(){
  document.getElementById('screen-track').style.display='none';
  document.getElementById('screen-select').style.display='flex';
  stopPolling();
  selectedDeviceId=null;
}

// ── Map ───────────────────────────────────────────────────────────────────────
let markerColor='#FF4444';
function initMap(color){
  markerColor=color||'#FF4444';
  map=new google.maps.Map(document.getElementById('map'),{
    center:{lat:0.36,lng:32.59},zoom:14,
    mapTypeId:'satellite',
    disableDefaultUI:true,
    zoomControl:true,
    gestureHandling:'greedy'
  });
  loadRoute();
}

function updateMarkerColor(c){ markerColor=c; }

function loadRoute(){
  fetch('track.php?api=route')
    .then(r=>r.json()).then(tcs=>{
      if(!tcs.length) return;
      if(routeLine){ routeLine.setMap(null); }
      const path=tcs.map(tc=>({lat:parseFloat(tc.lat),lng:parseFloat(tc.lng)}));
      routeLine=new google.maps.Polyline({
        path,map,geodesic:true,
        strokeColor:'#FF2222',strokeOpacity:.85,strokeWeight:4
      });
      // TC markers
      tcs.forEach(tc=>{
        const isStart=tc.tc_type==='ss_start'||tc.tc_type==='start'||tc.tc_type==='flying_start';
        const isFinish=tc.tc_type==='flying_finish';
        if(!isStart&&!isFinish) return;
        new google.maps.Marker({
          map,position:{lat:parseFloat(tc.lat),lng:parseFloat(tc.lng)},
          icon:{
            url:'data:image/svg+xml;charset=UTF-8,'+encodeURIComponent(isStart?`
              <svg xmlns="http://www.w3.org/2000/svg" width="32" height="40" viewBox="0 0 32 40">
                <circle cx="16" cy="33" r="4" fill="#00DD55" stroke="#000" stroke-width="1.5"/>
                <line x1="16" y1="29" x2="16" y2="4" stroke="#00DD55" stroke-width="2"/>
                <rect x="16" y="4" width="14" height="9" fill="#00DD55" stroke="#000"/>
                <text x="23" y="11" font-family="Arial" font-size="7" font-weight="bold" fill="#000" text-anchor="middle">SS</text>
              </svg>`:
              `<svg xmlns="http://www.w3.org/2000/svg" width="32" height="40" viewBox="0 0 32 40">
                <circle cx="16" cy="33" r="4" fill="#FF2222" stroke="#000" stroke-width="1.5"/>
                <line x1="16" y1="29" x2="16" y2="4" stroke="#FF2222" stroke-width="2"/>
                <rect x="16" y="4" width="14" height="9" fill="#111" stroke="#FF2222"/>
                <rect x="16" y="4" width="3.5" height="4.5" fill="#fff"/>
                <rect x="23" y="4" width="3.5" height="4.5" fill="#fff"/>
                <rect x="19.5" y="8.5" width="3.5" height="4.5" fill="#fff"/>
                <rect x="26.5" y="8.5" width="3" height="4.5" fill="#fff"/>
              </svg>`),
            scaledSize:new google.maps.Size(32,40),
            anchor:new google.maps.Point(16,33)
          },
          title:tc.tc_code+': '+tc.tc_name,zIndex:10
        });
      });
    }).catch(()=>{});
}

// ── Polling ───────────────────────────────────────────────────────────────────
let pollTimer=null;
function startPolling(){ poll(); pollTimer=setInterval(poll,3000); }
function stopPolling(){ if(pollTimer){clearInterval(pollTimer);pollTimer=null;} }

function poll(){
  if(!selectedDeviceId) return;
  fetch('track.php?api=positions')
    .then(r=>r.json()).then(data=>{
      allPositions=data;
      const d=data.find(x=>x.device_id==selectedDeviceId||x.device_id==selectedDeviceId);
      if(d) updateTracking(d);
    }).catch(()=>{});
}

function updateTracking(d){
  if(!d.lat||!d.lng) return;
  const pos={lat:parseFloat(d.lat),lng:parseFloat(d.lng)};
  const spd=parseFloat(d.speed_kmh)||0;

  // Update/create marker
  if(!carMarker){
    carMarker=new google.maps.Marker({
      map,position:pos,zIndex:20,
      icon:{
        path:google.maps.SymbolPath.CIRCLE,
        scale:16,fillColor:markerColor,fillOpacity:1,
        strokeColor:'#fff',strokeWeight:3
      },
      label:{text:'#'+d.car_number,color:'#fff',fontWeight:'900',fontSize:'11px'}
    });
  } else {
    carMarker.setPosition(pos);
  }
  map.panTo(pos);

  // Speedo
  animateSpeedo(spd);
  document.getElementById('val-speed').textContent=Math.round(spd);
  document.getElementById('val-alt').textContent=d.altitude?Math.round(d.altitude):'–';
  document.getElementById('val-lat').textContent=parseFloat(d.lat).toFixed(5);
  document.getElementById('val-lng').textContent=parseFloat(d.lng).toFixed(5);
}

// ── Google Maps callback ──────────────────────────────────────────────────────
function initMapCallback(){ /* called by Maps API — actual init happens in openTracking */ }

// Load on page start
loadDrivers();
</script>
<script async defer
  src="https://maps.googleapis.com/maps/api/js?key=AIzaSyDM4WIGpXLJc-hCul4tXMkn1-ZhX5bIcVA&callback=initMapCallback">
</script>
</body>
</html>
