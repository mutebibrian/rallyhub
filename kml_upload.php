<?php
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/rh_guard.php';
rh_require_staff(['admin','organiser','coc'], !empty($_GET['sections']) || $_SERVER['REQUEST_METHOD'] === 'POST');
require_once __DIR__ . '/rh_db.php';
$pdo = rh_new_pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

if (isset($_GET['sections'])) {
    header('Content-Type: application/json');
    $rows = $pdo->query("SELECT id, section_code, section_name FROM rally_sections ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
    echo json_encode($rows);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $sectionId = intval($_POST['section_id'] ?? 0);
    if (!$sectionId) { echo json_encode(['error' => 'No section selected']); exit; }
    if (empty($_FILES['kml']['tmp_name'])) { echo json_encode(['error' => 'No KML file uploaded']); exit; }
    $kml = file_get_contents($_FILES['kml']['tmp_name']);
    preg_match_all('/<gx:coord>\s*([-\d.]+)\s+([-\d.]+)\s+([-\d.]+)\s*<\/gx:coord>/', $kml, $m);
    if (empty($m[1])) {
        preg_match_all('/([-\d.]+),([-\d.]+),([-\d.]+)/', $kml, $m);
        if (empty($m[1])) { echo json_encode(['error' => 'No coordinates found in KML']); exit; }
    }
    $lons = $m[1]; $lats = $m[2];
    $startLng = (isset($_POST['start_lng']) && $_POST['start_lng'] !== '') ? floatval($_POST['start_lng']) : floatval($lons[0]);
    $startLat = (isset($_POST['start_lat']) && $_POST['start_lat'] !== '') ? floatval($_POST['start_lat']) : floatval($lats[0]);
    $endLng   = (isset($_POST['end_lng'])   && $_POST['end_lng']   !== '') ? floatval($_POST['end_lng'])   : floatval($lons[count($lons)-1]);
    $endLat   = (isset($_POST['end_lat'])   && $_POST['end_lat']   !== '') ? floatval($_POST['end_lat'])   : floatval($lats[count($lats)-1]);
    $wp = [];
    for ($i = 0; $i < count($lons); $i++) $wp[] = ['lat' => floatval($lats[$i]), 'lng' => floatval($lons[$i])];
    function hkm($a,$b,$c,$d){$R=6371;$x=deg2rad($c-$a);$y=deg2rad($d-$b);$z=sin($x/2)*sin($x/2)+cos(deg2rad($a))*cos(deg2rad($c))*sin($y/2)*sin($y/2);return $R*2*atan2(sqrt($z),sqrt(1-$z));}
    $dist = 0;
    for ($i = 1; $i < count($lats); $i++) $dist += hkm(floatval($lats[$i-1]), floatval($lons[$i-1]), floatval($lats[$i]), floatval($lons[$i]));
    $set = "start_lat=:sl,start_lng=:sn,end_lat=:el,end_lng=:en,distance_km=:d,route_waypoints=:w";
    $params = ['sl'=>$startLat,'sn'=>$startLng,'el'=>$endLat,'en'=>$endLng,'d'=>round($dist,3),'w'=>json_encode($wp),'id'=>$sectionId];
    $startR = $endR = null;
    if (isset($_POST['start_radius']) && $_POST['start_radius'] !== '') { $set .= ",start_radius=:sr"; $params['sr'] = $startR = intval($_POST['start_radius']); }
    if (isset($_POST['end_radius'])   && $_POST['end_radius']   !== '') { $set .= ",end_radius=:er";   $params['er'] = $endR   = intval($_POST['end_radius']); }
    $pdo->prepare("UPDATE rally_sections SET $set WHERE id=:id")->execute($params);
    $sec = $pdo->query("SELECT section_code, section_name FROM rally_sections WHERE id=$sectionId")->fetch();
    echo json_encode(['success'=>true,'section'=>$sec['section_code'].' — '.$sec['section_name'],'start'=>['lat'=>$startLat,'lng'=>$startLng],'finish'=>['lat'=>$endLat,'lng'=>$endLng],'distance_km'=>round($dist,3),'points'=>count($lons),'start_radius'=>$startR,'end_radius'=>$endR]);
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>KML Section Updater — Rally Hub</title><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@400;600;700;800&family=Barlow:wght@400;500;600&display=swap">
<style>
:root{--bg:#F0EDE6;--surface:#FFFFFF;--surface2:#F7F4EF;--border:rgba(0,0,0,0.10);--fg:#1A1D23;--muted:#6B7280;--accent:#D9831E;--accent-hi:#b8691a;--success:#1E9E5A;--danger:#D7263D;--font-d:'Barlow Condensed',sans-serif;--font-b:'Barlow',sans-serif;color-scheme:light}
*,*::before,*::after{box-sizing:border-box}
body{margin:0;padding:0;background:var(--bg);color:var(--fg);font-family:var(--font-b);font-size:15px}
.header{display:flex;align-items:center;gap:14px;padding-bottom:20px;border-bottom:1px solid var(--border);margin-bottom:32px}
.hicon{width:42px;height:42px;background:var(--accent);border-radius:8px;display:grid;place-items:center;flex-shrink:0}
.hicon svg{width:22px;height:22px;fill:#fff}
.htitle{font-family:var(--font-d);font-size:22px;font-weight:800;letter-spacing:.04em;text-transform:uppercase;line-height:1}
.hsub{font-size:12px;color:var(--muted);letter-spacing:.06em;text-transform:uppercase;margin-top:4px}
.card{background:var(--surface);border:1px solid var(--border);border-radius:12px;padding:24px;max-width:560px;box-shadow:0 1px 8px rgba(0,0,0,.04)}
.rh-page{max-width:960px;margin:0 auto;padding:28px 16px 60px}
.field{margin-bottom:20px}
label{display:block;font-family:var(--font-d);font-size:11px;font-weight:700;letter-spacing:.12em;text-transform:uppercase;color:var(--muted);margin-bottom:8px}
select{width:100%;padding:10px 14px;background:var(--surface2);border:1px solid var(--border);border-radius:7px;color:var(--fg);font-family:var(--font-b);font-size:15px;outline:none;cursor:pointer;appearance:none;background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='8' viewBox='0 0 12 8'%3E%3Cpath d='M1 1l5 5 5-5' stroke='%236b7a90' stroke-width='1.8' fill='none' stroke-linecap='round'/%3E%3C/svg%3E");background-repeat:no-repeat;background-position:right 14px center}
select:focus{border-color:var(--accent)}
.dropzone{border:2px dashed var(--border);border-radius:10px;padding:36px 24px;text-align:center;cursor:pointer;transition:border-color .18s,background .18s;position:relative;background:var(--surface2)}
.dropzone:hover,.dropzone.dragover{border-color:var(--accent);background:#FEF3E2}
.dropzone input[type=file]{position:absolute;inset:0;opacity:0;cursor:pointer;width:100%;height:100%}
.dz-icon{width:40px;height:40px;margin:0 auto 12px;color:var(--muted)}
.dz-title{font-family:var(--font-d);font-size:16px;font-weight:700;letter-spacing:.04em;color:var(--fg)}
.dz-hint{font-size:12px;color:var(--muted);margin-top:4px}
.dropzone.has-file{border-color:var(--success);border-style:solid}
.dropzone.has-file .dz-icon{color:var(--success)}
.fname{font-family:var(--font-d);font-size:15px;font-weight:700;color:var(--success);margin-top:6px;word-break:break-all}
.divider{height:1px;background:var(--border);margin:24px 0}
.opts{display:flex;gap:12px;flex-wrap:wrap;margin-bottom:20px}
.pill{display:flex;align-items:center;gap:8px;padding:7px 14px;background:var(--surface2);border:1px solid var(--border);border-radius:20px;cursor:pointer;font-size:13px;color:var(--muted);user-select:none;transition:border-color .15s,color .15s}
.pill input{display:none}
.dot{width:8px;height:8px;border-radius:50%;background:var(--border);transition:background .15s}
.pill:has(input:checked){border-color:var(--accent);color:var(--fg)}
.pill:has(input:checked) .dot{background:var(--accent)}
.ovr{display:grid;grid-template-columns:1fr 1fr;gap:12px;padding:16px;background:var(--surface2);border-radius:8px;border:1px solid var(--border);margin-bottom:20px}
.ovr.hidden{display:none}
.ig{display:flex;flex-direction:column;gap:6px}
.ig label{margin-bottom:0}
.ig input{padding:8px 10px;background:var(--surface);border:1px solid var(--border);border-radius:6px;color:var(--fg);font-family:var(--font-b);font-size:14px;outline:none;font-variant-numeric:tabular-nums}
.ig input:focus{border-color:var(--accent)}
.btn{width:100%;padding:13px;background:var(--accent);border:none;border-radius:8px;color:#fff;font-family:var(--font-d);font-size:17px;font-weight:800;letter-spacing:.1em;text-transform:uppercase;cursor:pointer;transition:background .15s,transform .1s}
.btn:hover{background:var(--accent-hi)}
.btn:active{transform:scale(.98)}
.btn:disabled{background:var(--surface2);color:var(--muted);cursor:not-allowed;transform:none}
.pw{height:3px;background:var(--border);border-radius:2px;overflow:hidden;margin-top:14px}
.pb{height:100%;background:var(--accent);border-radius:2px;width:0%;transition:width .4s ease}
.result{margin-top:20px;border-radius:10px;padding:20px;display:none}
.result.ok{background:#E8F5EE;border:1px solid #b7e2c8}
.result.err{background:#FDECEA;border:1px solid #f5c2c0}
.rh{display:flex;align-items:center;gap:10px;font-family:var(--font-d);font-size:16px;font-weight:800;letter-spacing:.06em;text-transform:uppercase;margin-bottom:14px}
.badge{width:22px;height:22px;border-radius:50%;display:grid;place-items:center;font-size:13px}
.result.ok .badge{background:var(--success);color:#fff}
.result.err .badge{background:var(--danger);color:#fff}
.result.ok .rh{color:var(--success)}
.result.err .rh{color:var(--danger)}
.cg{display:grid;grid-template-columns:1fr 1fr;gap:12px}
.cb{background:var(--surface);border:1px solid var(--border);border-radius:8px;padding:12px 14px}
.cl{font-family:var(--font-d);font-size:10px;font-weight:700;letter-spacing:.12em;text-transform:uppercase;color:var(--muted);margin-bottom:6px}
.cv{font-variant-numeric:tabular-nums;font-size:14px;font-weight:600;line-height:1.5}
.sr{display:flex;gap:20px;flex-wrap:wrap;margin-top:14px;padding-top:14px;border-top:1px solid var(--border)}
.sv{font-family:var(--font-d);font-size:22px;font-weight:800;color:var(--fg);font-variant-numeric:tabular-nums}
.sl{font-size:11px;color:var(--muted);letter-spacing:.06em;text-transform:uppercase}
.et{font-size:14px;color:var(--fg);margin-top:4px}
@media(max-width:420px){.cg,.ovr{grid-template-columns:1fr}}
</style>
</head>
<body>
<?php $rh_title = 'KML Upload'; include __DIR__ . '/rh_topbar.php'; ?>
<div class="rh-page">
<div class="header">
  <div class="hicon"><svg viewBox="0 0 24 24"><path d="M12 2C8.13 2 5 5.13 5 9c0 5.25 7 13 7 13s7-7.75 7-13c0-3.87-3.13-7-7-7zm0 9.5c-1.38 0-2.5-1.12-2.5-2.5s1.12-2.5 2.5-2.5 2.5 1.12 2.5 2.5-1.12 2.5-2.5 2.5z"/></svg></div>
  <div><div class="htitle">KML Section Updater</div><div class="hsub">Rally Hub &middot; Stage Route Tool</div></div>
</div>
<div class="card">
  <form id="F" enctype="multipart/form-data">
    <div class="field">
      <label>Stage Section</label>
      <select name="section_id" id="SS"><option>Loading…</option></select>
    </div>
    <div class="field">
      <label>KML File</label>
      <div class="dropzone" id="DZ">
        <input type="file" name="kml" id="KI" accept=".kml">
        <div class="dz-icon" id="DI">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5">
            <path d="M7 16a4 4 0 01-.88-7.903A5 5 0 1115.9 6L16 6a5 5 0 011 9.9M15 13l-3-3m0 0l-3 3m3-3v12" stroke-linecap="round" stroke-linejoin="round"/>
          </svg>
        </div>
        <div class="dz-title" id="DT">Drop KML file here</div>
        <div class="dz-hint" id="DH">or click to browse</div>
        <div class="fname" id="FN" hidden></div>
      </div>
    </div>
    <div class="divider"></div>
    <div style="margin-bottom:14px">
      <label>Override Options</label>
      <div class="opts">
        <label class="pill"><input type="checkbox" id="OS"><span class="dot"></span> Custom Start</label>
        <label class="pill"><input type="checkbox" id="OF"><span class="dot"></span> Custom Finish</label>
        <label class="pill"><input type="checkbox" id="OR"><span class="dot"></span> Set Radii</label>
      </div>
    </div>
    <div class="ovr hidden" id="OW">
      <div class="ig" id="SLaG" style="display:none"><label>Start Lat</label><input type="number" name="start_lat" step="0.00001" placeholder="0.36711"></div>
      <div class="ig" id="SLnG" style="display:none"><label>Start Lng</label><input type="number" name="start_lng" step="0.00001" placeholder="32.73852"></div>
      <div class="ig" id="ELaG" style="display:none"><label>Finish Lat</label><input type="number" name="end_lat" step="0.00001" placeholder="0.36871"></div>
      <div class="ig" id="ELnG" style="display:none"><label>Finish Lng</label><input type="number" name="end_lng" step="0.00001" placeholder="32.73844"></div>
      <div class="ig" id="SRG" style="display:none"><label>Start Radius (m)</label><input type="number" name="start_radius" placeholder="30"></div>
      <div class="ig" id="ERG" style="display:none"><label>Finish Radius (m)</label><input type="number" name="end_radius" placeholder="100"></div>
    </div>
    <button class="btn" type="submit" id="SB">Update Section</button>
    <div class="pw" id="PW" hidden><div class="pb" id="PB"></div></div>
  </form>
  <div class="result" id="R"></div>
</div>
<script>
fetch('kml_upload.php?sections=1').then(r=>r.json()).then(d=>{
  document.getElementById('SS').innerHTML=d.map(s=>`<option value="${s.id}">${s.section_code} — ${s.section_name}</option>`).join('');
}).catch(()=>{document.getElementById('SS').innerHTML='<option value="">Error loading sections</option>';});

const dz=document.getElementById('DZ'),ki=document.getElementById('KI');
dz.addEventListener('dragover',e=>{e.preventDefault();dz.classList.add('dragover');});
dz.addEventListener('dragleave',()=>dz.classList.remove('dragover'));
dz.addEventListener('drop',e=>{e.preventDefault();dz.classList.remove('dragover');if(e.dataTransfer.files[0])sf(e.dataTransfer.files[0]);});
ki.addEventListener('change',()=>{if(ki.files[0])sf(ki.files[0]);});

function sf(f){
  dz.classList.add('has-file');
  document.getElementById('DI').innerHTML='<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" stroke-linecap="round" stroke-linejoin="round"/></svg>';
  document.getElementById('DT').textContent='File ready';
  document.getElementById('DH').hidden=true;
  const fn=document.getElementById('FN');fn.textContent=f.name;fn.hidden=false;
  const dt=new DataTransfer();dt.items.add(f);ki.files=dt.files;
}

function uo(){
  const s=document.getElementById('OS').checked,f=document.getElementById('OF').checked,r=document.getElementById('OR').checked,any=s||f||r;
  document.getElementById('OW').classList.toggle('hidden',!any);
  ['SLaG','SLnG'].forEach(id=>document.getElementById(id).style.display=s?'':'none');
  ['ELaG','ELnG'].forEach(id=>document.getElementById(id).style.display=f?'':'none');
  ['SRG','ERG'].forEach(id=>document.getElementById(id).style.display=r?'':'none');
}
['OS','OF','OR'].forEach(id=>document.getElementById(id).addEventListener('change',uo));

document.getElementById('F').addEventListener('submit',async e=>{
  e.preventDefault();
  const btn=document.getElementById('SB'),pw=document.getElementById('PW'),pb=document.getElementById('PB'),res=document.getElementById('R');
  btn.disabled=true;btn.textContent='Uploading…';pw.hidden=false;res.style.display='none';
  let p=0;const t=setInterval(()=>{p=Math.min(p+8,85);pb.style.width=p+'%';},120);
  try{
    const d=await(await fetch('kml_upload.php',{method:'POST',body:new FormData(e.target)})).json();
    clearInterval(t);pb.style.width='100%';setTimeout(()=>{pw.hidden=true;pb.style.width='0%';},600);
    res.style.display='block';
    if(d.success){
      res.className='result ok';
      res.innerHTML=`<div class="rh"><div class="badge">✓</div>${d.section}</div><div class="cg"><div class="cb"><div class="cl">🚦 Start</div><div class="cv">${d.start.lat}<br>${d.start.lng}</div></div><div class="cb"><div class="cl">🏁 Finish</div><div class="cv">${d.finish.lat}<br>${d.finish.lng}</div></div></div><div class="sr"><div ><div class="sv">${d.distance_km} km</div><div class="sl">Distance</div></div><div><div class="sv">${d.points.toLocaleString()}</div><div class="sl">GPS Points</div></div>${d.start_radius?`<div><div class="sv">${d.start_radius}m</div><div class="sl">Start Radius</div></div>`:''} ${d.end_radius?`<div><div class="sv">${d.end_radius}m</div><div class="sl">Finish Radius</div></div>`:''}</div>`;
    } else {
      res.className='result err';
      res.innerHTML=`<div class="rh"><div class="badge">✕</div>Failed</div><div class="et">${d.error}</div>`;
    }
  }catch(err){
    clearInterval(t);pw.hidden=true;res.style.display='block';res.className='result err';
    res.innerHTML<`<div class="rh"><div class="badge">✕</div>Network Error</div><div class="et">${err.message}</div>`;
  }
  btn.disabled=false;btn.textContent='Update Section';
});
</script>
</div>
</body>
</html>
