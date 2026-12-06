<?php
// compensation.php — Time Compensation Calculator | Rally Hub
if (session_status() === PHP_SESSION_NONE) session_start();
if (empty($_SESSION['logged_in']) || !in_array($_SESSION['role'] ?? '', ['admin', 'organiser', 'coc'], true)) {
    if (isset($_GET['action'])) { http_response_code(403); header('Content-Type: application/json'); echo json_encode(['error' => 'Not signed in']); exit; }
    header('Location: login.php?redirect=compensation.php'); exit;
}
require_once __DIR__ . '/rh_db.php';
$conn = rh_new_mysqli();
if($conn->connect_error) die(json_encode(['error'=>$conn->connect_error]));
$conn->set_charset('utf8mb4');

function haversine($lat1,$lon1,$lat2,$lon2){
    $R=6371; $dLat=deg2rad($lat2-$lat1); $dLon=deg2rad($lon2-$lon1);
    $a=sin($dLat/2)*sin($dLat/2)+cos(deg2rad($lat1))*cos(deg2rad($lat2))*sin($dLon/2)*sin($dLon/2);
    return $R*2*atan2(sqrt($a),sqrt(1-$a));
}
function normTs($ts){ return strlen((string)$ts)>10 ? intval($ts/1000) : intval($ts); }
function fmt($sec){
    if($sec===null||$sec==='') return '--';
    $s=abs($sec); $m=floor($s/60); $s2=$s%60;
    return ($sec<0?'-':'').sprintf('%d:%02d',$m,$s2);
}

$action = $_GET['action'] ?? '';

// ── Sections for event ───────────────────────────────────────────────────────
if($action==='sections'){
    $eid=(int)$_GET['event_id'];
    $r=$conn->query("SELECT id,section_name,section_code,distance_km FROM rally_sections WHERE event_id=$eid AND status!='cancelled' ORDER BY id");
    $out=[]; while($row=$r->fetch_assoc()) $out[]=$row;
    header('Content-Type: application/json'); echo json_encode($out); exit;
}

// ── Stopped-car alerts ───────────────────────────────────────────────────────
if($action==='incidents'){
    $sid=(int)$_GET['section_id'];
    $sec=$conn->query("SELECT * FROM rally_sections WHERE id=$sid")->fetch_assoc();
    $q="SELECT a.id,a.device_id,a.latitude,a.longitude,a.created_at,a.speed,a.alert_value,
               d.car_number,d.driver_name
        FROM alerts a JOIN devices d ON d.id=a.device_id
        WHERE a.alert_type='section_stopped' ORDER BY a.created_at DESC LIMIT 50";
    $r=$conn->query($q); $out=[];
    while($row=$r->fetch_assoc()) $out[]=$row;
    header('Content-Type: application/json');
    echo json_encode(['section'=>$sec,'alerts'=>$out]); exit;
}

// ── Cars on a section (for manual mode) ─────────────────────────────────────
if($action==='section_cars'){
    $sid=(int)$_GET['section_id'];
    $r=$conn->query("SELECT asr.device_id,asr.start_time,d.car_number,d.driver_name,d.co_driver
        FROM active_section_runs asr
        JOIN devices d ON d.id=asr.device_id
        WHERE asr.section_id=$sid ORDER BY asr.start_time ASC");
    $out=[]; while($row=$r->fetch_assoc()) $out[]=$row;
    header('Content-Type: application/json'); echo json_encode($out); exit;
}

// ── Speed profile for one car on a section (for slowdown chart) ──────────────
if($action==='car_speed'){
    $sid   =(int)$_GET['section_id'];
    $dev_id=(int)$_GET['device_id'];

    $run=$conn->query("SELECT start_time FROM active_section_runs
        WHERE section_id=$sid AND device_id=$dev_id ORDER BY created_at DESC LIMIT 1")->fetch_assoc();
    if(!$run){ header('Content-Type: application/json'); echo json_encode([]); exit; }

    $sec=$conn->query("SELECT start_lat,start_lng,distance_km FROM rally_sections WHERE id=$sid")->fetch_assoc();
    $start_ts=strtotime($run['start_time']);
    $end_ts=$start_ts+7200; // 2hr window max
    $start_ms=$start_ts*1000; $end_ms=$end_ts*1000;

    $rows=$conn->query("SELECT latitude,longitude,speed,timestamp FROM gps_data
        WHERE device_id=$dev_id
        AND ((timestamp>9999999999 AND timestamp BETWEEN $start_ms AND $end_ms)
          OR (timestamp<=9999999999 AND timestamp BETWEEN $start_ts AND $end_ts))
        ORDER BY timestamp ASC");

    $points=[]; $cum_dist=0; $prev=null;
    while($g=$rows->fetch_assoc()){
        $ts=normTs($g['timestamp']);
        if($prev){
            $d=haversine((float)$prev['lat'],(float)$prev['lng'],(float)$g['latitude'],(float)$g['longitude']);
            $cum_dist+=$d;
        }
        $sec_dist=(float)$sec['distance_km'];
        if($cum_dist>$sec_dist+1) break; // past stage end
        $points[]=[
            'ts'   =>$ts,
            'km'   =>round($cum_dist,3),
            'speed'=>(float)$g['speed'],
            'lat'  =>(float)$g['latitude'],
            'lng'  =>(float)$g['longitude'],
            'dt'   =>date('H:i:s',$ts)
        ];
        $prev=['lat'=>$g['latitude'],'lng'=>$g['longitude']];
    }
    header('Content-Type: application/json'); echo json_encode($points); exit;
}

// ── Core compensation calculator (shared by both modes) ──────────────────────
function calculateCompensation($conn,$sid,$event_id,$block_time_ts,$block_lat,$block_lng,$car_a_device_id){
    $sec=$conn->query("SELECT * FROM rally_sections WHERE id=$sid")->fetch_assoc();
    $sec_start_lat=(float)$sec['start_lat']; $sec_start_lng=(float)$sec['start_lng'];
    $block_km=haversine($sec_start_lat,$sec_start_lng,$block_lat,$block_lng);
    $block_dt=date('Y-m-d H:i:s',$block_time_ts);
    $block_ts_ms=$block_time_ts*1000;

    $cars_on_stage=$conn->query("SELECT asr.*,d.car_number,d.driver_name,d.co_driver
        FROM active_section_runs asr JOIN devices d ON d.id=asr.device_id
        WHERE asr.section_id=$sid AND asr.start_time<='$block_dt'
          AND asr.device_id!=$car_a_device_id ORDER BY asr.start_time ASC");

    $results=[];
    while($car=$cars_on_stage->fetch_assoc()){
        $dev_id=(int)$car['device_id'];
        $car_start_ts=strtotime($car['start_time']);

        // Position of Car B at block time
        $car_start_ms=$car_start_ts*1000;
        $gps_at_block=$conn->query("SELECT latitude,longitude,speed,timestamp FROM gps_data
            WHERE device_id=$dev_id
            AND ((timestamp>9999999999 AND timestamp<=$block_ts_ms AND timestamp>=$car_start_ms)
              OR (timestamp<=9999999999 AND timestamp<=$block_time_ts AND timestamp>=$car_start_ts))
            ORDER BY timestamp DESC LIMIT 1")->fetch_assoc();
        if(!$gps_at_block) continue;

        $carB_dist=haversine($sec_start_lat,$sec_start_lng,(float)$gps_at_block['latitude'],(float)$gps_at_block['longitude']);
        if($carB_dist>=$block_km+0.1) continue; // already past

        // GPS pace: section start to 90s before incident
        $pace_end=$block_time_ts-90; $pace_end_ms=$pace_end*1000;
        $gps_rows=$conn->query("SELECT latitude,longitude,speed,timestamp FROM gps_data
            WHERE device_id=$dev_id
            AND ((timestamp>9999999999 AND timestamp BETWEEN $car_start_ms AND $pace_end_ms)
              OR (timestamp<=9999999999 AND timestamp BETWEEN $car_start_ts AND $pace_end))
            ORDER BY timestamp ASC");

        $prev=null; $speed_sum=0; $speed_cnt=0;
        while($g=$gps_rows->fetch_assoc()){
            if((float)$g['speed']>5){ $speed_sum+=(float)$g['speed']; $speed_cnt++; }
            $prev=$g;
        }
        if($speed_cnt<3) continue;

        $avg_speed=$speed_sum/$speed_cnt;
        $remaining=max(0,(float)$sec['distance_km']-$block_km);
        $expected_remaining=($avg_speed>0)?($remaining/$avg_speed)*3600:0;
        $elapsed_to_block=$block_time_ts-$car_start_ts;
        $expected_total=round($elapsed_to_block+$expected_remaining);

        $actual=$conn->query("SELECT total_seconds,end_time,status FROM section_times
            WHERE device_id=$dev_id AND section_id=$sid ORDER BY created_at DESC LIMIT 1")->fetch_assoc();
        $actual_total=$actual?(float)$actual['total_seconds']:null;
        $comp=($actual_total&&$expected_total>0)?round($actual_total-$expected_total):null;
        if($comp!==null&&$comp<5) $comp=null;

        $results[]=[
            'device_id'       =>$dev_id,
            'car_number'      =>$car['car_number'],
            'driver_name'     =>$car['driver_name'],
            'co_driver'       =>$car['co_driver'],
            'dist_at_block'   =>round($carB_dist,2),
            'avg_speed_kmh'   =>round($avg_speed,1),
            'pace_per_km_s'   =>$avg_speed>0?round(3600/$avg_speed):null,
            'expected_total_s'=>$expected_total,
            'actual_total_s'  =>$actual_total,
            'compensation_s'  =>$comp,
            'has_finish'      =>$actual!==null,
            'finish_status'   =>$actual['status']??null,
        ];
    }
    return ['block_km'=>round($block_km,2),'section'=>$sec,'affected'=>$results];
}

// ── Calculate (alert mode) ───────────────────────────────────────────────────
if($action==='calculate'){
    $sid=(int)$_GET['section_id'];
    $eid=(int)$_GET['event_id'];
    $alert_id=(int)$_GET['alert_id'];
    $alert=$conn->query("SELECT a.*,d.car_number,d.driver_name FROM alerts a
        JOIN devices d ON d.id=a.device_id WHERE a.id=$alert_id")->fetch_assoc();
    if(!$alert){ header('Content-Type: application/json'); echo json_encode(['error'=>'Alert not found']); exit; }

    $block_ts=strtotime($alert['created_at']);
    $res=calculateCompensation($conn,$sid,$eid,$block_ts,(float)$alert['latitude'],(float)$alert['longitude'],(int)$alert['device_id']);
    $res['car_a']=$alert; $res['block_time']=$alert['created_at'];
    $res['mode']='alert';
    header('Content-Type: application/json'); echo json_encode($res); exit;
}

// ── Calculate (manual slowdown mode) ────────────────────────────────────────
if($action==='calculate_manual'){
    $sid    =(int)$_GET['section_id'];
    $eid    =(int)$_GET['event_id'];
    $dev_id =(int)$_GET['device_id'];
    $inc_ts =(int)$_GET['incident_ts'];
    $inc_lat=(float)$_GET['incident_lat'];
    $inc_lng=(float)$_GET['incident_lng'];

    $car_a=$conn->query("SELECT d.*,c.driver_name as cdriver,c.co_driver_name FROM devices d
        LEFT JOIN cars c ON c.device_id=d.id WHERE d.id=$dev_id")->fetch_assoc();

    $res=calculateCompensation($conn,$sid,$eid,$inc_ts,$inc_lat,$inc_lng,$dev_id);
    $res['car_a']=[
        'device_id' =>$dev_id,
        'car_number'=>$car_a['car_number'],
        'driver_name'=>$car_a['driver_name'],
        'latitude'  =>$inc_lat,
        'longitude' =>$inc_lng,
        'created_at'=>date('Y-m-d H:i:s',$inc_ts),
    ];
    $res['block_time']=date('Y-m-d H:i:s',$inc_ts);
    $res['mode']='manual';
    header('Content-Type: application/json'); echo json_encode($res); exit;
}

// ── Save approved compensation ───────────────────────────────────────────────
if($action==='approve'&&$_SERVER['REQUEST_METHOD']==='POST'){
    $data=json_decode(file_get_contents('php://input'),true);
    $sid=(int)$data['section_id']; $eid=(int)$data['event_id'];
    $block_km=(float)$data['block_km']; $block_lat=(float)$data['block_lat']; $block_lng=(float)$data['block_lng'];
    $car_a_num=$conn->real_escape_string($data['car_a']);
    $saved=0;
    foreach($data['approved'] as $item){
        $dev_id=(int)$item['device_id']; $comp_s=(int)$item['compensation_s'];
        $reason=$conn->real_escape_string($item['reason']??"Impeded by Car $car_a_num at km $block_km");
        $conn->query("UPDATE section_times SET penalty_seconds=penalty_seconds-$comp_s,status='notional',
            notional_reason='$reason',blockage_km=$block_km,blockage_lat=$block_lat,blockage_lng=$block_lng,
            updated_at=NOW() WHERE device_id=$dev_id AND section_id=$sid ORDER BY created_at DESC LIMIT 1");
        $conn->query("INSERT INTO results_manual (event_id,section_id,device_id,time_seconds,penalty_seconds,
            status,notional_reason,entered_by,created_at,updated_at)
            VALUES ($eid,$sid,$dev_id,0,-$comp_s,'notional','$reason','Compensation Calculator',NOW(),NOW())
            ON DUPLICATE KEY UPDATE penalty_seconds=-$comp_s,notional_reason='$reason',updated_at=NOW()");
        $saved++;
    }
    header('Content-Type: application/json'); echo json_encode(['saved'=>$saved]); exit;
}

// ═══════════════════════════════════════════════════════════════════════════════
// MAIN PAGE
// ═══════════════════════════════════════════════════════════════════════════════
$events=$conn->query("SELECT id,event_name,event_code,event_date,status FROM rally_events ORDER BY event_date DESC LIMIT 20");
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Time Compensation — Rally Hub</title>
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;700;800;900&family=Barlow:wght@400;500;600&display=swap" rel="stylesheet"><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
<style>
*{box-sizing:border-box;margin:0;padding:0}
:root{--bg:#F0EDE6;--surface:#FFFFFF;--surface2:#F7F4EF;--orange:#D9831E;--green:#1E9E5A;--red:#D7263D;--blue:#4B5563;--text:#1A1D23;--muted:#6B7280;--border:rgba(0,0,0,0.10);--yellow:#B7791F}
body{background:var(--bg);color:var(--text);font-family:'Barlow',system-ui,sans-serif;min-height:100vh}
.page-head{display:flex;align-items:center;gap:12px;margin-bottom:22px}
.page-head h1{font-family:'Barlow Condensed',sans-serif;font-weight:900;font-size:1.8rem;text-transform:uppercase;letter-spacing:.04em;color:#111318}
.page-head .sub{color:var(--muted);font-size:.9rem}
header{background:var(--surface2);border-bottom:3px solid var(--orange);padding:18px 32px;display:flex;align-items:center;gap:16px}
header h1{font-size:22px;font-weight:700}
.container{max-width:1100px;margin:0 auto;padding:32px 24px}
.card{background:var(--surface);border:1px solid var(--border);border-radius:12px;padding:28px;margin-bottom:24px;box-shadow:0 1px 8px rgba(0,0,0,.04)}
.card-title{font-family:'Barlow Condensed',sans-serif;font-size:14px;color:var(--orange);letter-spacing:2px;text-transform:uppercase;font-weight:700;margin-bottom:16px}
label{display:block;font-size:14px;color:var(--blue);margin-bottom:6px;font-weight:600}
select,input[type=text],input[type=number]{width:100%;padding:12px 16px;background:var(--surface);border:1px solid var(--border);border-radius:8px;color:var(--text);font-size:15px;outline:none}
select:focus,input:focus{border-color:var(--orange)}
.row{display:grid;grid-template-columns:1fr 1fr;gap:20px}
.btn{padding:11px 24px;border:none;border-radius:8px;font-family:'Barlow Condensed',sans-serif;letter-spacing:.05em;text-transform:uppercase;font-size:14px;font-weight:700;cursor:pointer;transition:opacity .2s}
.btn-orange{background:var(--orange);color:#fff}.btn-orange:hover{opacity:.85}
.btn-green{background:var(--green);color:#fff}.btn-green:hover{opacity:.85}
.btn-ghost{background:transparent;border:1px solid var(--border);color:var(--blue)}.btn-ghost:hover{border-color:var(--orange);color:var(--orange)}
.badge{display:inline-block;padding:3px 10px;border-radius:20px;font-size:12px;font-weight:700}
.badge-orange{background:#FEF3E2;color:var(--orange);border:1px solid var(--orange)}
.badge-red{background:#FDECEA;color:var(--red);border:1px solid var(--red)}
.badge-green{background:#E8F5EE;color:var(--green);border:1px solid var(--green)}
.badge-yellow{background:#FFF8E1;color:var(--yellow);border:1px solid #F2C94C}
table{width:100%;border-collapse:collapse;font-size:14px}
th{background:var(--surface2);font-family:'Barlow Condensed',sans-serif;color:var(--blue);font-size:12px;letter-spacing:1px;text-transform:uppercase;padding:12px 16px;text-align:left}
td{padding:14px 16px;border-bottom:1px solid var(--border)}
tr:last-child td{border-bottom:none}
.incident-item{background:var(--surface2);border:1px solid var(--border);border-radius:8px;padding:14px 18px;margin-bottom:8px;cursor:pointer;transition:border-color .2s}
.incident-item:hover,.incident-item.selected{border-color:var(--orange)}
.incident-item.selected{background:#FEF3E2}
.comp-row{background:var(--surface2);border:1px solid var(--border);border-radius:10px;padding:20px;margin-bottom:12px}
.comp-row .car-header{display:flex;align-items:center;gap:12px;margin-bottom:14px}
.car-num{background:var(--orange);color:#fff;font-family:'Barlow Condensed',sans-serif;font-size:18px;font-weight:700;padding:4px 14px;border-radius:6px}
.comp-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;margin-bottom:14px}
.comp-stat{background:var(--surface);border:1px solid var(--border);border-radius:8px;padding:12px;text-align:center}
.comp-stat .v{font-size:20px;font-weight:700;color:var(--text)}
.comp-stat .l{font-size:11px;color:var(--muted);text-transform:uppercase;letter-spacing:1px;margin-top:4px}
.comp-approve{display:flex;align-items:center;gap:12px;padding-top:14px;border-top:1px solid var(--border);flex-wrap:wrap}
.comp-approve input[type=number]{width:120px}
.hidden{display:none}
.no-data{color:var(--muted);font-size:14px;padding:16px;text-align:center}
.success-banner{background:#E8F5EE;border:1px solid var(--green);border-radius:10px;padding:20px;text-align:center;font-size:16px;font-weight:600;color:var(--green)}
.alert-box{background:#FDECEA;border:1px solid var(--red);border-radius:10px;padding:20px;margin-bottom:16px}
.info-box{background:var(--surface2);border:1px solid var(--border);border-radius:10px;padding:16px;font-size:14px;color:var(--blue);line-height:1.6}
.step-num{background:var(--orange);color:#fff;width:28px;height:28px;border-radius:50%;display:inline-flex;align-items:center;justify-content:center;font-weight:700;font-size:14px;margin-right:10px;flex-shrink:0}
.step-head{display:flex;align-items:center;margin-bottom:16px}

/* Tabs */
.tabs{display:flex;gap:0;margin-bottom:20px;border-bottom:2px solid var(--border)}
.tab{padding:10px 22px;cursor:pointer;font-size:14px;font-weight:600;color:var(--muted);border-bottom:3px solid transparent;margin-bottom:-2px;transition:all .2s}
.tab:hover{color:var(--text)}
.tab.active{color:var(--orange);border-bottom-color:var(--orange)}

/* Speed chart */
#speed-chart-wrap{background:var(--surface2);border:1px solid var(--border);border-radius:10px;padding:16px;margin-top:16px}
#speed-chart-title{font-size:13px;color:var(--blue);margin-bottom:10px}
#speed-canvas{width:100%;height:200px;cursor:crosshair;display:block}
#speed-hint{font-size:12px;color:var(--muted);margin-top:8px}
#incident-confirm{margin-top:14px;padding:14px;background:var(--surface);border:1px solid var(--border);border-radius:8px;display:flex;align-items:center;gap:14px}
.slowdown-zone{background:#FFF8E1;border:1px solid #F2C94C;border-radius:6px;padding:6px 12px;font-size:13px;color:var(--yellow)}
</style>
</head>
<body>
<?php $rh_title = 'Time Compensation'; include __DIR__ . '/rh_topbar.php'; ?>

<div class="container">
  <div class="page-head"><div><h1>Time Compensation Calculator</h1><div class="sub">Compensate cars delayed by an incident on a stage</div></div></div>
  <div class="info-box" style="margin-bottom:24px">
    <strong style="color:var(--text)">Two modes:</strong>
    Use <strong style="color:var(--orange)">Alert Mode</strong> when a car stop alert already fired.
    Use <strong style="color:var(--orange)">Slowdown Mode</strong> when a car just slowed down (puncture, mechanical) — the system reads their GPS speed chart and you click the incident point.
  </div>

  <!-- STEP 1 -->
  <div class="card">
    <div class="step-head"><span class="step-num">1</span><div class="card-title">Select Event &amp; Stage Section</div></div>
    <div class="row">
      <div>
        <label>Rally Event</label>
        <select id="sel-event" onchange="loadSections()">
          <option value="">— choose event —</option>
          <?php while($e=$events->fetch_assoc()):?>
          <option value="<?=$e['id']?>"><?=htmlspecialchars($e['event_name'])?> (<?=$e['event_code']?>)</option>
          <?php endwhile;?>
        </select>
      </div>
      <div>
        <label>Stage / Section</label>
        <select id="sel-section" onchange="onSectionChange()" disabled>
          <option value="">— choose section —</option>
        </select>
      </div>
    </div>
  </div>

  <!-- STEP 2 -->
  <div class="card hidden" id="step2">
    <div class="step-head"><span class="step-num">2</span><div class="card-title">Identify the Incident</div></div>

    <div class="tabs">
      <div class="tab active" id="tab-alert" onclick="switchTab('alert')">🚨 Stopped Car Alert</div>
      <div class="tab" id="tab-manual" onclick="switchTab('manual')">📉 Slowdown / Impeding</div>
    </div>

    <!-- Alert tab -->
    <div id="pane-alert">
      <p style="color:var(--muted);font-size:13px;margin-bottom:12px">Select the car stop alert that caused the blockage:</p>
      <div id="incidents-list"><div class="no-data">Loading…</div></div>
    </div>

    <!-- Manual tab -->
    <div id="pane-manual" class="hidden">
      <div class="row" style="margin-bottom:16px">
        <div>
          <label>Select Car A (the slowing car)</label>
          <select id="sel-car-a" onchange="loadSpeedChart()">
            <option value="">— choose car —</option>
          </select>
        </div>
        <div style="display:flex;align-items:flex-end">
          <div class="info-box" style="font-size:13px;padding:12px">
            After selecting a car, a speed graph appears.<br>
            <strong style="color:var(--text)">Click the graph</strong> at the point where the car slowed down.
          </div>
        </div>
      </div>

      <div id="speed-chart-wrap" class="hidden">
        <div id="speed-chart-title">Speed profile — click where the slowdown started</div>
        <canvas id="speed-canvas" height="200"></canvas>
        <div id="speed-hint">👆 Click on the chart at the point where Car A slowed down or started impeding others</div>
        <div id="slowdown-zones"></div>
        <div id="incident-confirm" class="hidden">
          <div>
            <div style="font-size:13px;color:var(--muted)">Selected incident point</div>
            <div style="font-size:18px;font-weight:700;color:var(--orange)" id="inc-summary">—</div>
          </div>
          <button class="btn btn-orange" onclick="runManualCalc()">Calculate Compensation →</button>
          <button class="btn btn-ghost" onclick="clearIncident()">Clear</button>
        </div>
      </div>
    </div>
  </div>

  <!-- STEP 3 -->
  <div class="card hidden" id="step3">
    <div class="step-head"><span class="step-num">3</span><div class="card-title">Compensation Calculation</div></div>
    <div id="calc-loading" class="hidden" style="color:var(--orange);padding:12px 0;font-size:14px">⏳ Calculating GPS pace for affected cars…</div>
    <div id="calc-results"></div>
  </div>

  <!-- STEP 4 -->
  <div class="card hidden" id="step4">
    <div class="step-head"><span class="step-num">4</span><div class="card-title">Approve &amp; Apply to Standings</div></div>
    <div id="approve-area"></div>
    <div style="margin-top:20px">
      <button class="btn btn-green" onclick="submitApproval()" id="btn-approve">✓ Apply Compensation to Standings</button>
    </div>
    <div id="save-result" class="hidden" style="margin-top:16px"></div>
  </div>
</div>

<script>
let selectedAlertId=null, calcData=null, approvals={};
let speedPoints=[], incidentPoint=null, activeTab='alert';

function show(id){document.getElementById(id).classList.remove('hidden')}
function hide(id){document.getElementById(id).classList.add('hidden')}

function loadSections(){
  const eid=document.getElementById('sel-event').value;
  const sel=document.getElementById('sel-section');
  sel.innerHTML='<option value="">Loading…</option>'; sel.disabled=true;
  ['step2','step3','step4'].forEach(hide);
  if(!eid)return;
  fetch(`compensation.php?action=sections&event_id=${eid}`)
    .then(r=>r.json()).then(data=>{
      sel.innerHTML='<option value="">— choose section —</option>';
      data.forEach(s=>{ sel.innerHTML+=`<option value="${s.id}">${s.section_name} (${s.section_code}) — ${s.distance_km}km</option>`; });
      sel.disabled=false;
    });
}

function onSectionChange(){
  const sid=document.getElementById('sel-section').value;
  if(!sid){['step2','step3','step4'].forEach(hide);return;}
  ['step3','step4'].forEach(hide);
  show('step2');
  loadIncidents(sid);
  loadSectionCars(sid);
}

function switchTab(tab){
  activeTab=tab;
  document.getElementById('tab-alert').classList.toggle('active',tab==='alert');
  document.getElementById('tab-manual').classList.toggle('active',tab==='manual');
  document.getElementById('pane-alert').classList.toggle('hidden',tab!=='alert');
  document.getElementById('pane-manual').classList.toggle('hidden',tab!=='manual');
  ['step3','step4'].forEach(hide); selectedAlertId=null; incidentPoint=null;
}

// ── Alert mode ───────────────────────────────────────────────────────────────
function loadIncidents(sid){
  document.getElementById('incidents-list').innerHTML='<div class="no-data">Loading alerts…</div>';
  fetch(`compensation.php?action=incidents&section_id=${sid}`)
    .then(r=>r.json()).then(data=>{
      const list=document.getElementById('incidents-list');
      if(!data.alerts||data.alerts.length===0){
        list.innerHTML='<div class="no-data">No car-stop alerts found. Try the Slowdown mode.</div>'; return;
      }
      list.innerHTML='';
      data.alerts.forEach(a=>{
        const dt=new Date(a.created_at).toLocaleTimeString('en-GB');
        list.innerHTML+=`<div class="incident-item" id="inc-${a.id}"
          onclick="selectAlert(${a.id},'${a.created_at}',${a.latitude},${a.longitude},'${a.car_number}','${a.driver_name}',${a.device_id})">
          <div style="display:flex;align-items:center;gap:12px">
            <span class="badge badge-red">STOPPED</span>
            <strong>Car #${a.car_number}</strong> — ${a.driver_name}
            <span style="margin-left:auto;color:var(--muted);font-size:13px">${dt}</span>
          </div>
          <div style="color:var(--muted);font-size:12px;margin-top:5px">
            GPS: ${parseFloat(a.latitude).toFixed(5)}, ${parseFloat(a.longitude).toFixed(5)} &nbsp;|&nbsp; Speed at stop: ${a.speed} km/h
          </div>
        </div>`;
      });
    });
}

function selectAlert(id,created_at,lat,lng,car_num,driver,dev_id){
  document.querySelectorAll('.incident-item').forEach(el=>el.classList.remove('selected'));
  document.getElementById('inc-'+id).classList.add('selected');
  selectedAlertId=id;
  runAlertCalc();
}

function runAlertCalc(){
  const sid=document.getElementById('sel-section').value;
  const eid=document.getElementById('sel-event').value;
  show('step3'); document.getElementById('calc-results').innerHTML='';
  show('calc-loading'); hide('step4'); approvals={};
  fetch(`compensation.php?action=calculate&section_id=${sid}&alert_id=${selectedAlertId}&event_id=${eid}`)
    .then(r=>r.json()).then(data=>{ hide('calc-loading'); calcData=data; renderCalc(data); });
}

// ── Manual slowdown mode ─────────────────────────────────────────────────────
function loadSectionCars(sid){
  fetch(`compensation.php?action=section_cars&section_id=${sid}`)
    .then(r=>r.json()).then(data=>{
      const sel=document.getElementById('sel-car-a');
      sel.innerHTML='<option value="">— choose car —</option>';
      data.forEach(c=>{ sel.innerHTML+=`<option value="${c.device_id}" data-start="${c.start_time}">#${c.car_number} — ${c.driver_name}</option>`; });
    });
}

function loadSpeedChart(){
  const sel=document.getElementById('sel-car-a');
  const dev_id=sel.value;
  const sid=document.getElementById('sel-section').value;
  if(!dev_id||!sid){hide('speed-chart-wrap');return;}
  show('speed-chart-wrap');
  document.getElementById('speed-chart-title').textContent='Loading GPS speed data…';
  incidentPoint=null; hide('incident-confirm');

  fetch(`compensation.php?action=car_speed&section_id=${sid}&device_id=${dev_id}`)
    .then(r=>r.json()).then(pts=>{
      speedPoints=pts;
      drawSpeedChart(pts);
      detectSlowdowns(pts);
    });
}

function drawSpeedChart(pts){
  const canvas=document.getElementById('speed-canvas');
  const ctx=canvas.getContext('2d');
  const W=canvas.offsetWidth||800; const H=200;
  canvas.width=W; canvas.height=H;

  if(!pts||pts.length<2){
    ctx.fillStyle='#6B7280'; ctx.font='14px Barlow, sans-serif';
    ctx.fillText('Not enough GPS data for this car/section.',20,100);
    document.getElementById('speed-chart-title').textContent='Insufficient GPS data';
    return;
  }

  const maxKm=Math.max(...pts.map(p=>p.km));
  const maxSpd=Math.max(...pts.map(p=>p.speed),10);
  const avgSpd=pts.reduce((s,p)=>s+p.speed,0)/pts.length;

  // Grid
  ctx.fillStyle='#FFFFFF'; ctx.fillRect(0,0,W,H);
  ctx.strokeStyle='#E4DED3'; ctx.lineWidth=1;
  for(let i=0;i<=4;i++){
    const y=H-10-(i/4)*(H-30);
    ctx.beginPath(); ctx.moveTo(40,y); ctx.lineTo(W-10,y); ctx.stroke();
    ctx.fillStyle='#6B7280'; ctx.font='11px Barlow, sans-serif';
    ctx.fillText(Math.round((i/4)*maxSpd)+' km/h',2,y+4);
  }

  // Avg speed line
  const avgY=H-10-((avgSpd/maxSpd)*(H-30));
  ctx.strokeStyle='#E4DED3'; ctx.setLineDash([4,4]); ctx.lineWidth=1;
  ctx.beginPath(); ctx.moveTo(40,avgY); ctx.lineTo(W-10,avgY); ctx.stroke();
  ctx.setLineDash([]);
  ctx.fillStyle='#6B7280'; ctx.font='11px Barlow, sans-serif';
  ctx.fillText('avg '+Math.round(avgSpd)+' km/h',W-80,avgY-4);

  // Speed line — colour segments by speed vs avg
  ctx.lineWidth=2.5;
  for(let i=1;i<pts.length;i++){
    const x1=40+(pts[i-1].km/maxKm)*(W-50);
    const y1=H-10-((pts[i-1].speed/maxSpd)*(H-30));
    const x2=40+(pts[i].km/maxKm)*(W-50);
    const y2=H-10-((pts[i].speed/maxSpd)*(H-30));
    ctx.strokeStyle=(pts[i].speed<avgSpd*0.6)?'#D7263D':(pts[i].speed<avgSpd*0.8)?'#E0A800':'#1E9E5A';
    ctx.beginPath(); ctx.moveTo(x1,y1); ctx.lineTo(x2,y2); ctx.stroke();
  }

  // Km labels
  ctx.fillStyle='#6B7280'; ctx.font='11px Barlow, sans-serif';
  for(let k=0;k<=Math.floor(maxKm);k+=2){
    const x=40+(k/maxKm)*(W-50);
    ctx.fillText('km '+k,x-10,H-2);
  }

  document.getElementById('speed-chart-title').textContent=
    `Speed profile — ${pts.length} GPS points · Max ${Math.round(maxSpd)} km/h · Avg ${Math.round(avgSpd)} km/h · Click where slowdown started`;

  // Click handler
  canvas.onclick=function(e){
    const rect=canvas.getBoundingClientRect();
    const cx=(e.clientX-rect.left)*(W/rect.width);
    const km=Math.max(0,((cx-40)/(W-50))*maxKm);
    // Find nearest GPS point
    let nearest=pts.reduce((best,p)=>Math.abs(p.km-km)<Math.abs(best.km-km)?p:best,pts[0]);
    incidentPoint=nearest;
    // Redraw with marker
    drawSpeedChart(pts);
    const mx=40+(nearest.km/maxKm)*(W-50);
    const my=H-10-((nearest.speed/maxSpd)*(H-30));
    ctx.fillStyle='#D9831E'; ctx.beginPath(); ctx.arc(mx,my,7,0,Math.PI*2); ctx.fill();
    ctx.strokeStyle='#FFFFFF'; ctx.lineWidth=2; ctx.stroke();
    ctx.strokeStyle='#D9831E'; ctx.setLineDash([4,4]); ctx.lineWidth=1;
    ctx.beginPath(); ctx.moveTo(mx,0); ctx.lineTo(mx,H); ctx.stroke();
    ctx.setLineDash([]);

    document.getElementById('inc-summary').textContent=
      `km ${nearest.km} · ${nearest.dt} · Speed ${nearest.speed} km/h`;
    show('incident-confirm');
  };
}

function detectSlowdowns(pts){
  if(!pts||pts.length<5){document.getElementById('slowdown-zones').innerHTML='';return;}
  const avg=pts.reduce((s,p)=>s+p.speed,0)/pts.length;
  const zones=[]; let inZone=false; let zStart=null;
  pts.forEach(p=>{
    if(p.speed<avg*0.6&&!inZone){inZone=true;zStart=p;}
    else if(p.speed>=avg*0.6&&inZone){inZone=false;zones.push({start:zStart,end:p});}
  });
  if(!zones.length){document.getElementById('slowdown-zones').innerHTML='<div style="font-size:12px;color:var(--muted);margin-top:8px">No significant slowdowns detected automatically — click manually on the chart.</div>';return;}
  let html='<div style="margin-top:10px;display:flex;flex-wrap:wrap;gap:8px"><span style="font-size:12px;color:var(--muted)">Detected slow zones:</span>';
  zones.forEach(z=>{
    html+=`<span class="slowdown-zone">km ${z.start.km}–${z.end.km} · min speed ${Math.round(Math.min(z.start.speed,z.end.speed))} km/h</span>`;
  });
  html+='</div>';
  document.getElementById('slowdown-zones').innerHTML=html;
}

function clearIncident(){ incidentPoint=null; hide('incident-confirm'); drawSpeedChart(speedPoints); }

function runManualCalc(){
  if(!incidentPoint){alert('Please click the speed chart to select the incident point');return;}
  const sid=document.getElementById('sel-section').value;
  const eid=document.getElementById('sel-event').value;
  const dev_id=document.getElementById('sel-car-a').value;
  show('step3'); document.getElementById('calc-results').innerHTML='';
  show('calc-loading'); hide('step4'); approvals={};
  const url=`compensation.php?action=calculate_manual&section_id=${sid}&event_id=${eid}&device_id=${dev_id}&incident_ts=${incidentPoint.ts}&incident_lat=${incidentPoint.lat}&incident_lng=${incidentPoint.lng}`;
  fetch(url).then(r=>r.json()).then(data=>{ hide('calc-loading'); calcData=data; renderCalc(data); });
}

// ── Render calculation results ───────────────────────────────────────────────
function fmt(s){
  if(s===null||s===undefined)return '--';
  const neg=s<0; s=Math.abs(s);
  return (neg?'-':'')+Math.floor(s/60)+':'+String(s%60).padStart(2,'0');
}

function renderCalc(data){
  const area=document.getElementById('calc-results');
  if(!data.affected||data.affected.length===0){
    area.innerHTML='<div class="no-data">No other cars were behind Car A at the time of the incident, or insufficient GPS data.</div>'; return;
  }
  const modeLabel=data.mode==='manual'?'<span class="badge badge-yellow">SLOWDOWN</span>':'<span class="badge badge-red">STOPPED</span>';
  let html=`<div class="alert-box" style="margin-bottom:20px">
    <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap">
      ${modeLabel} <strong>Car #${data.car_a.car_number}</strong> ${data.car_a.driver_name}
      <span style="color:var(--muted)">incident at</span>
      <strong>km ${data.block_km}</strong>
      <span style="color:var(--muted)">·</span>
      <strong>${new Date(data.block_time).toLocaleTimeString('en-GB')}</strong>
    </div>
  </div>
  <p style="color:var(--blue);font-size:13px;margin-bottom:16px">${data.affected.length} car(s) were behind and may have been impeded:</p>`;

  data.affected.forEach(car=>{
    const compColor=car.compensation_s?'var(--green)':'var(--muted)';
    const defaultComp=car.compensation_s||0;
    html+=`<div class="comp-row">
      <div class="car-header">
        <span class="car-num">#${car.car_number}</span>
        <div>
          <div style="font-weight:700;font-size:16px">${car.driver_name}</div>
          <div style="font-size:13px;color:var(--muted)">${car.co_driver||''}</div>
        </div>
        <span class="badge badge-orange" style="margin-left:auto">Was at km ${car.dist_at_block} when incident occurred</span>
      </div>
      <div class="comp-grid">
        <div class="comp-stat">
          <div class="v">${car.avg_speed_kmh} km/h</div>
          <div class="l">Pace before incident</div>
        </div>
        <div class="comp-stat">
          <div class="v">${fmt(car.expected_total_s)}</div>
          <div class="l">Expected stage time</div>
        </div>
        <div class="comp-stat">
          <div class="v">${car.has_finish?fmt(car.actual_total_s):'<span style="color:var(--orange);font-size:14px">Still on stage</span>'}</div>
          <div class="l">Actual stage time</div>
        </div>
        <div class="comp-stat">
          <div class="v" style="color:${compColor}">${car.compensation_s?fmt(car.compensation_s):'No data'}</div>
          <div class="l">Suggested compensation</div>
        </div>
      </div>
      <div class="comp-approve">
        <input type="checkbox" id="chk-${car.device_id}" onchange="toggleApprove(${car.device_id},'${car.car_number}')" ${car.compensation_s?'checked':''} style="width:18px;height:18px;accent-color:var(--orange)">
        <label for="chk-${car.device_id}" style="margin:0;color:var(--text);cursor:pointer">Apply compensation</label>
        <div>
          <div style="font-size:11px;color:var(--muted);margin-bottom:3px">Seconds to deduct</div>
          <input type="number" id="sec-${car.device_id}" value="${defaultComp}" min="0" max="3600" style="width:120px" onchange="updateApproval(${car.device_id},'${car.car_number}')">
        </div>
        <input type="text" id="reason-${car.device_id}" placeholder="Reason" value="Impeded by Car #${data.car_a.car_number} at km ${data.block_km}" style="flex:1;min-width:200px">
      </div>
    </div>`;
    if(car.compensation_s){
      approvals[car.device_id]={device_id:car.device_id,car_number:car.car_number,compensation_s:car.compensation_s,reason:`Impeded by Car #${data.car_a.car_number} at km ${data.block_km}`};
    }
  });
  area.innerHTML=html; show('step4'); renderApproveArea();
}

function toggleApprove(dev_id,car_num){
  const chk=document.getElementById('chk-'+dev_id);
  if(chk.checked){
    const s=parseInt(document.getElementById('sec-'+dev_id).value)||0;
    const r=document.getElementById('reason-'+dev_id).value;
    approvals[dev_id]={device_id:dev_id,car_number:car_num,compensation_s:s,reason:r};
  } else delete approvals[dev_id];
  renderApproveArea();
}

function updateApproval(dev_id,car_num){
  if(document.getElementById('chk-'+dev_id).checked){
    approvals[dev_id]={device_id:dev_id,car_number:car_num,
      compensation_s:parseInt(document.getElementById('sec-'+dev_id).value)||0,
      reason:document.getElementById('reason-'+dev_id).value};
  }
  renderApproveArea();
}

function renderApproveArea(){
  const area=document.getElementById('approve-area');
  const keys=Object.keys(approvals);
  if(!keys.length){area.innerHTML='<div class="no-data">No cars selected for compensation.</div>';return;}
  let html='<table><thead><tr><th>Car</th><th>Seconds deducted</th><th>Equivalent time</th><th>Reason</th></tr></thead><tbody>';
  keys.forEach(k=>{
    const a=approvals[k];
    html+=`<tr><td><strong>#${a.car_number}</strong></td><td style="color:var(--green);font-weight:700">${a.compensation_s}s</td><td>${fmt(a.compensation_s)}</td><td style="color:var(--muted);font-size:13px">${a.reason||''}</td></tr>`;
  });
  html+='</tbody></table>'; area.innerHTML=html;
}

function submitApproval(){
  const sid=document.getElementById('sel-section').value;
  const eid=document.getElementById('sel-event').value;
  const btn=document.getElementById('btn-approve');
  btn.disabled=true; btn.textContent='Saving…';
  Object.keys(approvals).forEach(k=>{
    const inp=document.getElementById('reason-'+k);
    if(inp) approvals[k].reason=inp.value;
  });
  const payload={
    section_id:parseInt(sid),event_id:parseInt(eid),
    block_km:calcData.block_km,
    block_lat:calcData.car_a.latitude,block_lng:calcData.car_a.longitude,
    car_a:calcData.car_a.car_number,
    approved:Object.values(approvals)
  };
  fetch('compensation.php?action=approve',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(payload)})
    .then(r=>r.json()).then(res=>{
      btn.disabled=false; btn.textContent='✓ Apply Compensation to Standings';
      const r=document.getElementById('save-result');
      r.className='success-banner'; r.textContent=`✓ Compensation applied for ${res.saved} car(s). Standings updated.`;
      show('save-result');
    });
}
</script>
</body>
</html>
