<?php
require_once __DIR__ . '/marshal_auth.php';
require_once 'config/database.php';
require_once __DIR__ . "/rh_db.php";
$eventId = rh_active_event_id($pdo, 13);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json');
    $deviceId  = intval($_POST['device_id'] ?? 0);
    $sectionId = intval($_POST['section_id'] ?? 0);

    // ── SAVE START (pre-programmed) ───────────────────────────────────────────
    if ($_POST['action'] === 'save_start') {
        $startStr = trim($_POST['start_time'] ?? '');
        if (!$startStr) { echo json_encode(['ok'=>false,'msg'=>'Enter a start time.']); exit; }
        if (strlen($startStr)===5) $startStr.=':00';
        $startDt = new DateTime(date('Y-m-d').' '.$startStr);
        $ex = $pdo->prepare("SELECT id FROM section_times WHERE device_id=? AND section_id=? AND event_id=?");
        $ex->execute([$deviceId,$sectionId,$eventId]);
        if ($ex->fetch()) {
            $pdo->prepare("UPDATE section_times SET start_time=?,status='started',updated_at=NOW() WHERE device_id=? AND section_id=? AND event_id=?")->execute([$startDt->format('Y-m-d H:i:s'),$deviceId,$sectionId,$eventId]);
        } else {
            $pdo->prepare("INSERT INTO section_times(device_id,section_id,event_id,start_time,end_time,total_seconds,penalty_seconds,status,created_at,updated_at) VALUES(?,?,?,?,NULL,0,0,'started',NOW(),NOW())")->execute([$deviceId,$sectionId,$eventId,$startDt->format('Y-m-d H:i:s')]);
        }
        echo json_encode(['ok'=>true,'msg'=>'Start saved: '.$startDt->format('H:i:s')]);
        exit;
    }

    // ── BULK SAVE STARTS ─────────────────────────────────────────────────────
    if ($_POST['action'] === 'bulk_save_starts') {
        $entries = json_decode($_POST['entries'] ?? '[]', true);
        if (!is_array($entries)) { echo json_encode(['ok'=>false,'msg'=>'Invalid data.']); exit; }
        $saved = 0;
        foreach ($entries as $e) {
            $dId = intval($e['device_id'] ?? 0);
            $st  = trim($e['start_time'] ?? '');
            if (!$dId || !$st) continue;
            if (strlen($st)===5) $st.=':00';
            $dt = new DateTime(date('Y-m-d').' '.$st);
            $ex = $pdo->prepare("SELECT id FROM section_times WHERE device_id=? AND section_id=? AND event_id=?");
            $ex->execute([$dId,$sectionId,$eventId]);
            if ($ex->fetch()) {
                $pdo->prepare("UPDATE section_times SET start_time=?,status='started',updated_at=NOW() WHERE device_id=? AND section_id=? AND event_id=?")->execute([$dt->format('Y-m-d H:i:s'),$dId,$sectionId,$eventId]);
            } else {
                $pdo->prepare("INSERT INTO section_times(device_id,section_id,event_id,start_time,end_time,total_seconds,penalty_seconds,status,created_at,updated_at) VALUES(?,?,?,?,NULL,0,0,'started',NOW(),NOW())")->execute([$dId,$sectionId,$eventId,$dt->format('Y-m-d H:i:s')]);
            }
            $saved++;
        }
        echo json_encode(['ok'=>true,'msg'=>"Saved $saved start times."]);
        exit;
    }

    // ── SAVE FINISH (stamped time) ────────────────────────────────────────────
    if ($_POST['action'] === 'save_finish') {
        $finishStr = trim($_POST['finish_time'] ?? '');
        if (!$finishStr) { echo json_encode(['ok'=>false,'msg'=>'No stamp time. Tap the car number first.']); exit; }
        if (strlen($finishStr)===5) $finishStr.=':00';

        $stRow = $pdo->prepare("SELECT start_time FROM section_times WHERE device_id=? AND section_id=? AND event_id=?");
        $stRow->execute([$deviceId,$sectionId,$eventId]);
        $stData = $stRow->fetch(PDO::FETCH_ASSOC);

        if ($stData && $stData['start_time']) {
            $startDt = new DateTime($stData['start_time']);
        } else {
            $gps = $pdo->prepare("SELECT tci.actual_checkin FROM tc_checkins tci JOIN time_controls tc ON tc.id=tci.tc_id AND tc.tc_type='ss_start' AND tc.event_id=? WHERE tci.device_id=? AND tci.event_id=? ORDER BY tci.actual_checkin DESC LIMIT 1");
            $gps->execute([$eventId,$deviceId,$eventId]);
            $gRow = $gps->fetch(PDO::FETCH_ASSOC);
            if (!$gRow) { echo json_encode(['ok'=>false,'msg'=>'No start time found. Set start times first.']); exit; }
            $startDt = new DateTime($gRow['actual_checkin']);
        }

        $finishDt = new DateTime($startDt->format('Y-m-d').' '.$finishStr);
        if ($finishDt < $startDt) $finishDt->modify('+1 day');
        $secs = $finishDt->getTimestamp() - $startDt->getTimestamp();
        if ($secs <= 0) { echo json_encode(['ok'=>false,'msg'=>'Finish must be after start ('.$startDt->format('H:i:s').').']); exit; }

        $ex = $pdo->prepare("SELECT id FROM section_times WHERE device_id=? AND section_id=? AND event_id=?");
        $ex->execute([$deviceId,$sectionId,$eventId]);
        if ($ex->fetch()) {
            $pdo->prepare("UPDATE section_times SET start_time=?,end_time=?,total_seconds=?,status='completed',updated_at=NOW() WHERE device_id=? AND section_id=? AND event_id=?")->execute([$startDt->format('Y-m-d H:i:s'),$finishDt->format('Y-m-d H:i:s'),$secs,$deviceId,$sectionId,$eventId]);
        } else {
            $pdo->prepare("INSERT INTO section_times(device_id,section_id,event_id,start_time,end_time,total_seconds,penalty_seconds,status,created_at,updated_at) VALUES(?,?,?,?,?,?,0,'completed',NOW(),NOW())")->execute([$deviceId,$sectionId,$eventId,$startDt->format('Y-m-d H:i:s'),$finishDt->format('Y-m-d H:i:s'),$secs]);
        }
        $m=floor($secs/60); $s=$secs%60;
        echo json_encode(['ok'=>true,'msg'=>"Stage: {$m}:".sprintf('%02d',$s),'secs'=>$secs]);
        exit;
    }
    echo json_encode(['ok'=>false,'msg'=>'Unknown action.']); exit;
}

// ── PAGE LOAD ─────────────────────────────────────────────────────────────────
$sq = $pdo->prepare("SELECT id,section_name,section_code FROM rally_sections WHERE event_id=? AND status IN('active','completed') ORDER BY section_code,section_name");
$sq->execute([$eventId]); $stages=$sq->fetchAll(PDO::FETCH_ASSOC);
$sel = isset($_GET['section']) ? intval($_GET['section']) : ($stages[0]['id']??0);

$cars = [];
if ($sel) {
    $cq = $pdo->prepare("
        SELECT d.id AS device_id, d.car_number, d.driver_name, d.co_driver, d.team_name,
               tci.actual_checkin AS gps_start_time,
               st.start_time AS saved_start, st.end_time AS saved_end,
               st.total_seconds AS saved_secs, st.status AS st_status
        FROM devices d
        LEFT JOIN tc_checkins tci ON tci.id=(
            SELECT t2.id FROM tc_checkins t2
            JOIN time_controls tc2 ON tc2.id=t2.tc_id AND tc2.tc_type='ss_start' AND tc2.event_id=?
            WHERE t2.device_id=d.id AND t2.event_id=?
            ORDER BY t2.actual_checkin DESC LIMIT 1
        )
        LEFT JOIN section_times st ON st.device_id=d.id AND st.section_id=? AND st.event_id=?
        WHERE d.status='active'
        ORDER BY CAST(d.car_number AS UNSIGNED), d.car_number
    ");
    $cq->execute([$eventId,$eventId,$sel,$eventId]);
    $cars = $cq->fetchAll(PDO::FETCH_ASSOC);
}

foreach ($cars as &$c) {
    if ($c['saved_start']) {
        $c['eff_start'] = (new DateTime($c['saved_start']))->format('H:i:s');
        $c['start_src'] = 'saved';
    } elseif ($c['gps_start_time']) {
        $c['eff_start'] = (new DateTime($c['gps_start_time']))->format('H:i:s');
        $c['start_src'] = 'gps';
    } else {
        $c['eff_start'] = '';
        $c['start_src'] = 'none';
    }
    $c['is_done'] = $c['st_status'] === 'completed' && $c['saved_secs'] > 0;
}
unset($c);

$startsDone  = count(array_filter($cars, fn($c)=>$c['start_src']!=='none'));
$finishDone  = count(array_filter($cars, fn($c)=>$c['is_done']));
$total       = count($cars);
?><!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
<title>Flying Finish Marshal — Rally Hub</title><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0,maximum-scale=1.0">
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;700;800;900&family=Barlow:wght@400;500;600;700&display=swap" rel="stylesheet">
<style>
:root{
  --bg:#F0EDE6;--card:#FFF;--border:rgba(0,0,0,.10);--text:#1A1D23;
  --sub:#6B7280;--accent:#D9831E;--green:#1E7A45;--red:#C0392B;
  --blue:#2563EB;--blue-bg:#EBF1FD;--blue-bdr:#BDD3FE;
  --green-bg:#EAF7EF;--green-bdr:#1E7A45;
  --warn:#B45309;--warn-bg:#FEF3C7;--warn-bdr:#FCD34D;
  --hdr:#FFF;--stamp-bg:#1E7A45;--stamp-active:#D9831E;
  color-scheme:light;
}
[data-theme="dark"]{
  --bg:#0F1117;--card:#1A1D23;--border:#2A2D35;--text:#E8EAF0;
  --sub:#8B8FA8;--accent:#D9831E;--green:#1E9E5A;--red:#E03A3A;
  --blue:#5BB5F5;--blue-bg:#1A2A3A;--blue-bdr:#2A4A6A;
  --green-bg:#0D2A1A;--green-bdr:#1E9E5A;
  --warn:#D97706;--warn-bg:#2A1F0A;--warn-bdr:#92400E;
  --hdr:#1A1D23;--stamp-bg:#1E9E5A;--stamp-active:#D9831E;
  color-scheme:dark;
}
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:'Barlow',-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif;background:var(--bg);color:var(--text);min-height:100vh;padding-bottom:80px;transition:background .2s,color .2s}

/* Header */
.hdr{background:var(--hdr);border-bottom:3px solid var(--accent);padding:12px 16px;position:sticky;top:0;z-index:20;box-shadow:0 2px 8px rgba(0,0,0,.06)}
.hdr-top{display:flex;align-items:center;justify-content:space-between;margin-bottom:10px}
.hdr-top h1{font-family:'Barlow Condensed',sans-serif;font-size:1.1rem;font-weight:800;letter-spacing:.05em;text-transform:uppercase;display:flex;align-items:center;gap:10px}
.hdr-top h1 img{height:28px;width:auto}
.theme-btn{background:none;border:1.5px solid var(--border);border-radius:20px;padding:4px 10px;font-size:.78rem;font-weight:600;cursor:pointer;color:var(--sub);white-space:nowrap}
.stage-row{display:flex;align-items:center;gap:8px}
.stage-row label{font-size:.7rem;color:var(--sub);text-transform:uppercase;letter-spacing:.06em;font-weight:600;white-space:nowrap}
.stage-row select{flex:1;background:var(--bg);color:var(--text);border:1.5px solid var(--border);border-radius:8px;padding:7px 10px;font-size:.88rem;font-weight:600;appearance:none;-webkit-appearance:none;background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='8'%3E%3Cpath fill='%236B7280' d='M6 8L0 0h12z'/%3E%3C/svg%3E");background-repeat:no-repeat;background-position:right 10px center}

/* Tabs */
.tabs{display:grid;grid-template-columns:1fr 1fr;background:var(--card);border-bottom:1px solid var(--border);position:sticky;top:97px;z-index:15}
.tab{padding:10px 8px;text-align:center;cursor:pointer;font-size:.82rem;font-weight:600;color:var(--sub);border-bottom:3px solid transparent;transition:color .15s,border-color .15s;user-select:none}
.tab.active{color:var(--accent);border-color:var(--accent)}
.tab-badge{display:inline-block;background:var(--bg);border:1px solid var(--border);border-radius:10px;font-size:.68rem;padding:1px 6px;margin-left:4px;font-weight:700}
.tab.active .tab-badge{background:var(--accent);color:#fff;border-color:var(--accent)}

/* Meta bar */
.meta{padding:8px 16px 0;display:flex;align-items:center;justify-content:space-between}
.clk{font-size:.75rem;color:var(--sub);font-feature-settings:'tnum'}
.prog{font-size:.72rem;color:var(--sub)}

/* Cards container */
.cards{padding:10px 12px 0}
.sec-note{font-size:.7rem;color:var(--sub);padding:2px 4px 6px;font-style:italic}

/* ── START TIMES TAB ── */
.bulk-bar{background:var(--card);border:1.5px solid var(--border);border-radius:12px;padding:12px;margin-bottom:10px}
.bulk-bar h3{font-size:.8rem;font-weight:700;margin-bottom:8px;color:var(--accent)}
.bulk-row{display:flex;gap:8px;align-items:flex-end;flex-wrap:wrap}
.bulk-field{flex:1;min-width:100px}
.bulk-field label{display:block;font-size:.65rem;text-transform:uppercase;letter-spacing:.07em;color:var(--sub);margin-bottom:4px;font-weight:600}
.bulk-field input[type=time]{width:100%;background:var(--card);color:var(--text);border:1.5px solid var(--border);border-radius:8px;padding:8px 10px;font-size:.95rem;font-weight:700;text-align:center;-webkit-appearance:none}
.bulk-field input[type=number]{width:100%;background:var(--card);color:var(--text);border:1.5px solid var(--border);border-radius:8px;padding:8px 10px;font-size:.95rem;font-weight:700;text-align:center;-webkit-appearance:none}
.bbtn{flex:0 0 auto;background:var(--accent);color:#fff;border:none;border-radius:8px;padding:9px 14px;font-size:.82rem;font-weight:800;cursor:pointer;white-space:nowrap}
.bulk-msg{margin-top:6px;font-size:.75rem;padding:5px 8px;border-radius:6px;display:none;font-weight:600}
.bulk-msg.ok{background:var(--green-bg);color:var(--green);border:1px solid var(--green-bdr)}
.bulk-msg.er{background:var(--warn-bg);color:var(--warn);border:1px solid var(--warn-bdr)}

/* Car card */
.cc{background:var(--card);border:1.5px solid var(--border);border-radius:12px;margin-bottom:10px;overflow:hidden;box-shadow:0 1px 4px rgba(0,0,0,.04)}
.cc.done{background:var(--green-bg);border-color:var(--green-bdr)}
.cc.started{border-color:var(--blue-bdr)}
.ch{display:flex;align-items:center;gap:10px;padding:10px 12px;border-bottom:1px solid var(--border)}
.cn{width:38px;height:38px;border-radius:8px;background:var(--accent);color:#fff;font-size:.82rem;font-weight:800;display:flex;align-items:center;justify-content:center;flex-shrink:0;letter-spacing:.01em}
.cn.done{background:var(--green)}
.cn.started{background:var(--blue)}
.ci{flex:1;min-width:0}
.ci .nm{font-size:.88rem;font-weight:700;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.ci .sb2{font-size:.7rem;color:var(--sub);margin-top:1px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.badge-row{display:flex;gap:4px;flex-shrink:0}
.badge{font-size:.66rem;font-weight:700;border-radius:20px;padding:2px 7px;white-space:nowrap}
.b-done{background:var(--green);color:#fff}
.b-gps{background:var(--blue-bg);color:var(--blue);border:1px solid var(--blue-bdr)}
.b-saved{background:var(--blue-bg);color:var(--blue);border:1px solid var(--blue-bdr)}
.b-warn{background:var(--warn-bg);color:var(--warn);border:1px solid var(--warn-bdr)}
.cb{padding:10px 12px}
.frow{display:flex;gap:8px;align-items:flex-end;flex-wrap:wrap}
.ff{flex:1;min-width:120px}
.ff label{display:block;font-size:.65rem;text-transform:uppercase;letter-spacing:.07em;color:var(--sub);margin-bottom:4px;font-weight:600}
.ff input[type=time]{width:100%;background:var(--card);color:var(--text);border:1.5px solid var(--border);border-radius:8px;padding:9px 10px;font-size:1rem;font-weight:700;letter-spacing:.04em;text-align:center;-webkit-appearance:none}
.ff input[type=time]:focus{outline:none;border-color:var(--accent)}
.brow{display:flex;gap:6px;margin-top:8px}
.bnow{flex:0 0 auto;background:var(--blue-bg);color:var(--blue);border:1.5px solid var(--blue-bdr);border-radius:8px;padding:9px 12px;font-size:.78rem;font-weight:700;cursor:pointer;white-space:nowrap}
.bsv{flex:1;background:var(--accent);color:#fff;border:none;border-radius:8px;padding:9px 14px;font-size:.88rem;font-weight:800;cursor:pointer}
.bsv.done{background:var(--green)}
.bsv:disabled{opacity:.6;cursor:not-allowed}
.mb{margin-top:6px;font-size:.78rem;padding:6px 10px;border-radius:6px;text-align:center;font-weight:600;display:none}
.mb.ok{background:rgba(30,158,90,.12);color:var(--green);border:1px solid var(--green-bdr)}
.mb.er{background:rgba(224,58,58,.12);color:var(--red);border:1px solid var(--red)}

/* ── FLYING FINISH TAB ── */
/* Stamp button — large, tap instantly */
.stamp-wrap{padding:10px 12px 0}
.stamp-hint{font-size:.72rem;color:var(--sub);text-align:center;margin-bottom:6px;font-style:italic}

.ff-card{background:var(--card);border:1.5px solid var(--border);border-radius:14px;margin-bottom:10px;overflow:hidden;box-shadow:0 1px 4px rgba(0,0,0,.04);transition:border-color .15s}
.ff-card.done{background:var(--green-bg);border-color:var(--green-bdr)}
.ff-card.stamped{border-color:var(--accent)}

.ff-ch{display:flex;align-items:center;gap:0;cursor:pointer;-webkit-tap-highlight-color:transparent;user-select:none}
.stamp-btn{flex:0 0 70px;height:70px;background:var(--stamp-bg);color:#fff;display:flex;flex-direction:column;align-items:center;justify-content:center;font-size:.65rem;font-weight:800;text-transform:uppercase;letter-spacing:.06em;gap:2px;transition:background .1s,transform .1s;touch-action:manipulation}
.stamp-btn:active,.stamp-btn.flash{background:var(--stamp-active);transform:scale(.96)}
.stamp-btn.done-bg{background:var(--green)}
.stamp-icon{font-size:1.6rem;line-height:1}
.ff-info{flex:1;padding:10px 12px;min-width:0}
.ff-cn{display:flex;align-items:center;gap:8px;margin-bottom:3px}
.ff-num{background:var(--accent);color:#fff;border-radius:6px;padding:2px 7px;font-size:.82rem;font-weight:800}
.ff-num.done{background:var(--green)}
.ff-nm{font-size:.88rem;font-weight:700;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.ff-sub{font-size:.7rem;color:var(--sub);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.ff-times{display:flex;gap:10px;margin-top:5px;flex-wrap:wrap}
.ff-t{font-size:.72rem}
.ff-t span{color:var(--sub)}
.ff-t strong{font-feature-settings:'tnum';color:var(--text)}
.ff-result{font-size:1rem;font-weight:800;color:var(--green);margin-top:4px;display:none}

.ff-body{padding:10px 12px;border-top:1px solid var(--border)}
.stamp-disp{background:var(--blue-bg);border:1.5px solid var(--blue-bdr);border-radius:8px;padding:10px;text-align:center;margin-bottom:8px;display:none}
.stamp-disp .st-label{font-size:.65rem;color:var(--sub);text-transform:uppercase;letter-spacing:.07em;font-weight:600}
.stamp-disp .st-time{font-size:1.4rem;font-weight:800;letter-spacing:.06em;color:var(--blue);font-feature-settings:'tnum'}
.stamp-disp .st-ms{font-size:.75rem;color:var(--sub);margin-top:1px}
.save-row{display:flex;gap:6px}
.bsave{flex:1;background:var(--accent);color:#fff;border:none;border-radius:8px;padding:10px 14px;font-size:.9rem;font-weight:800;cursor:pointer}
.bsave.done{background:var(--green)}
.bsave:disabled{opacity:.5;cursor:not-allowed}
.bclear{flex:0 0 auto;background:var(--bg);color:var(--sub);border:1.5px solid var(--border);border-radius:8px;padding:10px 12px;font-size:.82rem;font-weight:700;cursor:pointer}
.ff-msg{margin-top:6px;font-size:.78rem;padding:6px 10px;border-radius:6px;text-align:center;font-weight:600;display:none}
.ff-msg.ok{background:rgba(30,158,90,.12);color:var(--green);border:1px solid var(--green-bdr)}
.ff-msg.er{background:rgba(224,58,58,.12);color:var(--red);border:1px solid var(--red)}

.no-start-overlay{background:rgba(180,83,9,.08);border:1px solid var(--warn-bdr);border-radius:6px;padding:6px 10px;font-size:.75rem;color:var(--warn);font-weight:600;text-align:center;margin-bottom:4px}

.empty{padding:36px 20px;text-align:center;color:var(--sub);font-size:.9rem}
.empty strong{display:block;font-size:1.1rem;color:var(--text);margin-bottom:6px}
</style>
</head>
<body>
<div class="hdr">
  <div class="hdr-top">
    <h1><img src="uploads/rallyhublogo.png" alt="Rally Hub">Flying Finish Marshal</h1>
    <a href="cars.php" style="background:#1E9E5A;color:#fff;border:none;padding:7px 14px;border-radius:8px;font-size:.8rem;font-weight:800;text-decoration:none;margin-right:8px;">⊕ Cars</a>
  </div>
  <div class="stage-row">
    <label>Stage</label>
    <select onchange="location.href='?section='+this.value">
      <?php foreach($stages as $s): ?>
      <option value="<?=$s['id']?>"<?=$s['id']==$sel?' selected':''?>><?=htmlspecialchars($s['section_code']?$s['section_code'].' – '.$s['section_name']:$s['section_name'])?></option>
      <?php endforeach; ?>
    </select>
  </div>
</div>

<div class="tabs">
  <div class="tab active" id="tab-start" onclick="switchTab('start')">
    📋 Start Times
    <span class="tab-badge" id="tb-start"><?=$startsDone?>/<?=$total?></span>
  </div>
  <div class="tab" id="tab-finish" onclick="switchTab('finish')">
    🏁 Flying Finish
    <span class="tab-badge" id="tb-finish"><?=$finishDone?>/<?=$total?></span>
  </div>
</div>

<div class="meta">
  <div class="clk" id="clk"></div>
  <div class="prog" id="prog-label"></div>
</div>

<!-- ▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓ START TIMES PANEL ▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓ -->
<div id="panel-start" class="cards">
<?php if(empty($cars)): ?>
  <div class="empty"><strong>No cars yet</strong>Select a stage above.</div>
<?php else: ?>
  <!-- Bulk fill -->
  <div class="bulk-bar">
    <h3>⚡ Set All Start Times (from Timecard)</h3>
    <div class="bulk-row">
      <div class="bulk-field">
        <label>Car #1 Start</label>
        <input type="time" step="1" id="bulk-first" placeholder="HH:MM:SS">
      </div>
      <div class="bulk-field">
        <label>Interval (sec)</label>
        <input type="number" id="bulk-interval" value="60" min="1" max="600">
      </div>
      <button class="bbtn" onclick="bulkFill()">Fill All</button>
    </div>
    <div style="margin-top:6px;font-size:.7rem;color:var(--sub)">Enter the first car's start time and interval. Fills all cars in order. Save All to confirm.</div>
    <button class="bbtn" style="width:100%;margin-top:8px;background:var(--green)" onclick="bulkSave()">💾 Save All Start Times</button>
    <div class="bulk-msg" id="bulk-msg"></div>
  </div>

  <div class="sec-note">Or set individual start times below:</div>
  <?php foreach($cars as $c):
    $src  = $c['start_src'];
    $done = $src !== 'none';
    $cardClass = $done ? ($c['is_done']?'cc done':'cc started') : 'cc';
    $cnClass   = $done ? ($c['is_done']?'cn done':'cn started') : 'cn';
  ?>
  <div class="<?=$cardClass?>" id="sc-<?=$c['device_id']?>">
    <div class="ch">
      <div class="<?=$cnClass?>"><?=htmlspecialchars($c['car_number'])?></div>
      <div class="ci">
        <div class="nm"><?=htmlspecialchars($c['driver_name'])?></div>
        <div class="sb2"><?=htmlspecialchars(trim(($c['co_driver']?$c['co_driver'].' · ':'').$c['team_name']))?></div>
      </div>
      <div class="badge-row">
        <?php if($c['is_done']): ?><span class="badge b-done">✓ Done</span>
        <?php elseif($src==='saved'): ?><span class="badge b-saved">✓ Set</span>
        <?php elseif($src==='gps'): ?><span class="badge b-gps">GPS</span>
        <?php else: ?><span class="badge b-warn">Not Set</span><?php endif; ?>
      </div>
    </div>
    <div class="cb">
      <div class="frow">
        <div class="ff">
          <label>Scheduled Start<?php if($src==='gps'): ?> <span style="font-size:.6rem;color:var(--blue)">(GPS)</span><?php endif; ?></label>
          <input type="time" step="1" id="st-<?=$c['device_id']?>"
                 value="<?=$c['eff_start']?htmlspecialchars($c['eff_start']):''?>">
        </div>
      </div>
      <div class="brow">
        <button class="bsv<?=$done?' done':''?>" id="ssb-<?=$c['device_id']?>"
                onclick="saveStart(<?=$c['device_id']?>,<?=$sel?>)">
          <?=$done?'✓ Update':'Save Start'?>
        </button>
      </div>
      <div class="mb" id="sm-<?=$c['device_id']?>"></div>
    </div>
  </div>
  <?php endforeach; ?>
<?php endif; ?>
</div>

<!-- ▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓ FLYING FINISH PANEL ▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓ -->
<div id="panel-finish" class="cards" style="display:none">
<?php if(empty($cars)): ?>
  <div class="empty"><strong>No cars yet</strong>Select a stage above.</div>
<?php else: ?>
  <div class="sec-note">👆 Tap the green button the instant each car crosses the flying finish line.</div>
  <?php foreach($cars as $c):
    $src = $c['start_src'];
    $sm  = $c['is_done'] ? (floor($c['saved_secs']/60).':'.sprintf('%02d',$c['saved_secs']%60)) : '';
    $fv  = $c['saved_end'] ? (new DateTime($c['saved_end']))->format('H:i:s') : '';
    $hasStart = $src !== 'none';
  ?>
  <div class="ff-card<?=$c['is_done']?' done':($hasStart?' ':'')?>">
    <div class="ff-ch" onclick="<?=$hasStart?'stampCar('.$c['device_id'].')':'void(0)'?>">
      <div class="stamp-btn<?=$c['is_done']?' done-bg':''?>" id="sbtn-<?=$c['device_id']?>">
        <span class="stamp-icon"><?=$c['is_done']?'✓':'🏁'?></span>
        <span><?=$c['is_done']?$sm:'TAP'?></span>
      </div>
      <div class="ff-info">
        <div class="ff-cn">
          <div class="ff-num<?=$c['is_done']?' done':''?>"><?=htmlspecialchars($c['car_number'])?></div>
          <div class="ff-nm"><?=htmlspecialchars($c['driver_name'])?></div>
        </div>
        <div class="ff-sub"><?=htmlspecialchars(trim(($c['co_driver']?$c['co_driver'].' · ':'').$c['team_name']))?></div>
        <div class="ff-times">
          <div class="ff-t"><span>Start: </span><strong id="fst-<?=$c['device_id']?>"><?=$hasStart?htmlspecialchars($c['eff_start']):'—'?></strong></div>
          <?php if($fv): ?><div class="ff-t"><span>Finish: </span><strong><?=htmlspecialchars($fv)?></strong></div><?php endif; ?>
        </div>
        <?php if($c['is_done']): ?><div class="ff-result" id="fr-<?=$c['device_id']?>" style="display:block">Stage: <?=$sm?></div><?php else: ?><div class="ff-result" id="fr-<?=$c['device_id']?>"></div><?php endif; ?>
      </div>
    </div>
    <?php if(!$hasStart): ?>
    <div class="ff-body">
      <div class="no-start-overlay">⚠ No start time set — go to Start Times tab first</div>
    </div>
    <?php else: ?>
    <div class="ff-body" id="fbody-<?=$c['device_id']?>">
      <div class="stamp-disp<?=$fv?' ':''?>" id="sdisp-<?=$c['device_id']?>"<?=$fv?' style="display:block"':''?>>
        <div class="st-label">Stamped Finish Time</div>
        <div class="st-time" id="stime-<?=$c['device_id']?>"><?=$fv?htmlspecialchars($fv):'--:--:--'?></div>
        <div class="st-ms" id="sms-<?=$c['device_id']?>">tap car to re-stamp</div>
      </div>
      <div class="save-row">
        <button class="bsave<?=$c['is_done']?' done':''?>" id="fsb-<?=$c['device_id']?>"
                onclick="saveFinish(<?=$c['device_id']?>,<?=$sel?>)"
                <?=$fv?'':' disabled'?>>
          <?=$c['is_done']?'✓ Re-Save':'Save Finish'?>
        </button>
        <button class="bclear" onclick="clearStamp(<?=$c['device_id']?>)">✕</button>
      </div>
      <div class="ff-msg" id="fm-<?=$c['device_id']?>"></div>
    </div>
    <?php endif; ?>
  </div>
  <?php endforeach; ?>
<?php endif; ?>
</div>

<script>
// ── Tab switching ────────────────────────────────────────────────────────────
let curTab = 'start';
function switchTab(t) {
  curTab = t;
  document.getElementById('panel-start').style.display  = t==='start'  ? '' : 'none';
  document.getElementById('panel-finish').style.display = t==='finish' ? '' : 'none';
  document.getElementById('tab-start').className  = 'tab' + (t==='start'  ? ' active' : '');
  document.getElementById('tab-finish').className = 'tab' + (t==='finish' ? ' active' : '');
  try { localStorage.setItem('mftab', t); } catch(e){}
}
try { const t=localStorage.getItem('mftab'); if(t) switchTab(t); } catch(e){}

// ── Clock ────────────────────────────────────────────────────────────────────
let startDoneCount = <?=$startsDone?>;
let finishDoneCount = <?=$finishDone?>;
const totalCars = <?=$total?>;
function tick(){
  const n=new Date();
  document.getElementById('clk').textContent='Time: '+n.toTimeString().slice(0,8);
  document.getElementById('prog-label').textContent=
    (curTab==='start'?startDoneCount:finishDoneCount)+'/'+totalCars+' saved';
}
tick();setInterval(tick,1000);

// ── Bulk fill ────────────────────────────────────────────────────────────────
const carOrder = [<?php echo implode(',', array_column($cars,'device_id')); ?>];

function bulkFill() {
  const firstEl = document.getElementById('bulk-first');
  const intEl   = document.getElementById('bulk-interval');
  const first   = firstEl.value;
  const intSec  = parseInt(intEl.value) || 60;
  if (!first) { showBulkMsg('Enter the first car start time.', 0); return; }

  // Parse HH:MM or HH:MM:SS
  const parts = first.split(':').map(Number);
  let totalSec = parts[0]*3600 + parts[1]*60 + (parts[2]||0);

  carOrder.forEach((dId, idx) => {
    const el = document.getElementById('st-'+dId);
    if (!el) return;
    const s = totalSec + idx * intSec;
    const h = Math.floor(s/3600)%24;
    const m = Math.floor(s/60)%60;
    const ss = s%60;
    el.value = pad(h)+':'+pad(m)+':'+pad(ss);
  });
  showBulkMsg('Times filled — check then tap Save All.', 1);
}
function pad(n){ return String(n).padStart(2,'0'); }

function bulkSave() {
  const entries = [];
  carOrder.forEach(dId => {
    const el = document.getElementById('st-'+dId);
    if (el && el.value) entries.push({device_id: dId, start_time: el.value});
  });
  if (!entries.length) { showBulkMsg('No times to save.', 0); return; }
  const btn = document.querySelector('.bbtn[onclick="bulkSave()"]');
  btn.disabled = true; btn.textContent = 'Saving…';
  const fd = new FormData();
  fd.append('action','bulk_save_starts');
  fd.append('section_id', <?=$sel?>);
  fd.append('entries', JSON.stringify(entries));
  fetch('marshal_finish.php',{method:'POST',body:fd})
    .then(r=>r.json()).then(d=>{
      btn.disabled=false; btn.textContent='💾 Save All Start Times';
      showBulkMsg(d.msg, d.ok?1:0);
      if(d.ok){
        startDoneCount = entries.length;
        document.getElementById('tb-start').textContent=startDoneCount+'/'+totalCars;
        carOrder.forEach(dId=>{
          const card=document.getElementById('sc-'+dId);
          if(card){card.classList.add('started');card.classList.remove('done');}
          const cn=document.querySelector('#sc-'+dId+' .cn');
          if(cn){cn.classList.add('started');}
          const ssb=document.getElementById('ssb-'+dId);
          if(ssb){ssb.classList.add('done');ssb.textContent='✓ Update';}
          // Enable finish inputs
          const fbtn=document.getElementById('fsb-'+dId);
          if(fbtn) fbtn.disabled=false;
          const sbtn=document.getElementById('sbtn-'+dId);
          if(sbtn && !sbtn.classList.contains('done-bg')) sbtn.style.cursor='pointer';
        });
      }
    }).catch(()=>{btn.disabled=false;btn.textContent='💾 Save All Start Times';showBulkMsg('Network error.',0);});
}
function showBulkMsg(txt,ok){
  const el=document.getElementById('bulk-msg');
  el.textContent=txt;el.className='bulk-msg '+(ok?'ok':'er');el.style.display='block';
  if(ok)setTimeout(()=>el.style.display='none',4000);
}

// ── Save individual start ────────────────────────────────────────────────────
function saveStart(dId, sId) {
  const stEl = document.getElementById('st-'+dId);
  let st = stEl.value;
  if (!st) { showMsg('sm-'+dId,'Enter a start time.',0); return; }
  const btn = document.getElementById('ssb-'+dId);
  const was = btn.classList.contains('done');
  btn.disabled=true; btn.textContent='Saving…';
  const fd=new FormData();
  fd.append('action','save_start');fd.append('device_id',dId);
  fd.append('section_id',sId);fd.append('start_time',st);
  fetch('marshal_finish.php',{method:'POST',body:fd})
    .then(r=>r.json()).then(d=>{
      btn.disabled=false;
      if(d.ok){
        btn.textContent='✓ Update';btn.classList.add('done');
        const card=document.getElementById('sc-'+dId);
        card.classList.add('started');card.classList.remove('done');
        card.querySelector('.cn').classList.add('started');
        if(!was){startDoneCount++;document.getElementById('tb-start').textContent=startDoneCount+'/'+totalCars;}
        // Update finish panel start display
        const fst=document.getElementById('fst-'+dId);
        if(fst) fst.textContent=st;
        const fbtn=document.getElementById('fsb-'+dId);
        if(fbtn) fbtn.disabled=false;
        showMsg('sm-'+dId,d.msg,1);
      } else { btn.textContent=was?'✓ Update':'Save Start'; showMsg('sm-'+dId,d.msg,0); }
    }).catch(()=>{btn.disabled=false;btn.textContent=was?'✓ Update':'Save Start';showMsg('sm-'+dId,'Network error.',0);});
}

// ── Stamp (tap-to-capture) ───────────────────────────────────────────────────
const stamps = {}; // dId -> {time, ms}

function stampCar(dId) {
  const now = new Date();
  const h=now.getHours(), m=now.getMinutes(), s=now.getSeconds(), ms=now.getMilliseconds();
  const timeStr = pad(h)+':'+pad(m)+':'+pad(s);
  stamps[dId] = {time: timeStr, ms: ms};

  // Flash the button
  const sbtn = document.getElementById('sbtn-'+dId);
  if(sbtn){ sbtn.classList.add('flash'); setTimeout(()=>sbtn.classList.remove('flash'),200); }

  // Show stamp display
  const disp = document.getElementById('sdisp-'+dId);
  const stimeEl = document.getElementById('stime-'+dId);
  const smsEl = document.getElementById('sms-'+dId);
  if(disp){ disp.style.display='block'; }
  if(stimeEl){ stimeEl.textContent = timeStr; }
  if(smsEl){ smsEl.textContent = ms+'ms · tap car to re-stamp'; }

  // Enable save button
  const fbtn = document.getElementById('fsb-'+dId);
  if(fbtn){ fbtn.disabled=false; if(!fbtn.classList.contains('done')) fbtn.textContent='Save Finish'; }

  // Visual feedback on card
  const card = document.querySelector('.ff-card:has(#sbtn-'+dId+')') ||
               document.getElementById('sbtn-'+dId)?.closest('.ff-card');
  if(card) card.classList.add('stamped');
}

function clearStamp(dId) {
  delete stamps[dId];
  const disp=document.getElementById('sdisp-'+dId);
  const smsEl=document.getElementById('sms-'+dId);
  if(disp) disp.style.display='none';
  const fbtn=document.getElementById('fsb-'+dId);
  if(fbtn && !fbtn.classList.contains('done')){ fbtn.disabled=true; fbtn.textContent='Save Finish'; }
  const card=document.getElementById('sbtn-'+dId)?.closest('.ff-card');
  if(card) card.classList.remove('stamped');
}

// ── Save finish ──────────────────────────────────────────────────────────────
function saveFinish(dId, sId) {
  const stamp = stamps[dId];
  // fallback: check if stime element has a value (pre-saved from server)
  const stimeEl = document.getElementById('stime-'+dId);
  const ft = stamp ? stamp.time : (stimeEl ? stimeEl.textContent.trim() : '');
  if (!ft || ft==='--:--:--') { showFFMsg(dId,'Tap the car to stamp finish time first.',0); return; }

  const btn = document.getElementById('fsb-'+dId);
  const was = btn.classList.contains('done');
  btn.disabled=true; btn.textContent='Saving…';
  const fd=new FormData();
  fd.append('action','save_finish');fd.append('device_id',dId);
  fd.append('section_id',sId);fd.append('finish_time',ft);
  fetch('marshal_finish.php',{method:'POST',body:fd})
    .then(r=>r.json()).then(d=>{
      btn.disabled=false;
      if(d.ok){
        btn.textContent='✓ Re-Save';btn.classList.add('done');
        const card=document.getElementById('sbtn-'+dId)?.closest('.ff-card');
        if(card){card.classList.add('done');card.classList.remove('stamped');}
        const sbtn=document.getElementById('sbtn-'+dId);
        if(sbtn){sbtn.classList.add('done-bg');sbtn.querySelector('.stamp-icon').textContent='✓';}
        const frEl=document.getElementById('fr-'+dId);
        if(frEl){frEl.textContent=d.msg.replace('Saved! ','');frEl.style.display='block';}
        // update stamp display text
        const sbt=sbtn?.querySelector('span:last-child');
        if(sbt) sbt.textContent=d.msg.replace('Saved! Stage: ','');
        // update start card badge
        const sc=document.getElementById('sc-'+dId);
        if(sc){sc.classList.add('done');sc.querySelector('.cn')?.classList.replace('started','done');}
        if(!was){finishDoneCount++;document.getElementById('tb-finish').textContent=finishDoneCount+'/'+totalCars;}
        showFFMsg(dId,d.msg,1);
      } else { btn.textContent=was?'✓ Re-Save':'Save Finish'; showFFMsg(dId,d.msg,0); }
    }).catch(()=>{btn.disabled=false;btn.textContent=was?'✓ Re-Save':'Save Finish';showFFMsg(dId,'Network error.',0);});
}

function showMsg(id,txt,ok){
  const el=document.getElementById(id);
  el.textContent=txt;el.className='mb '+(ok?'ok':'er');el.style.display='block';
  if(ok)setTimeout(()=>el.style.display='none',4000);
}
function showFFMsg(dId,txt,ok){
  const el=document.getElementById('fm-'+dId);
  if(!el) return;
  el.textContent=txt;el.className='ff-msg '+(ok?'ok':'er');el.style.display='block';
  if(ok)setTimeout(()=>el.style.display='none',4000);
}

// ── Theme ────────────────────────────────────────────────────────────────────
function toggleTheme(){
  const h=document.documentElement;
  const dark=h.getAttribute('data-theme')==='dark';
  h.setAttribute('data-theme',dark?'light':'dark');
  document.getElementById('themeBtn').textContent=dark?'🌙 Dark':'☀️ Light';
  try{localStorage.setItem('mtheme',dark?'light':'dark');}catch(e){}
}
// Always light theme; clear any earlier dark-mode choice.
try{localStorage.removeItem('mtheme');}catch(e){}
</script>
</body>
</html>