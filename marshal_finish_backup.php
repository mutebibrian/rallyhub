<?php
/**
 * Marshal Flying Finish Timing Entry
 * Backup timing: marshal enters finish time, start time pre-filled from SS_START check-in
 * Place at: /var/www/html/marshal_finish.php
 */

require_once 'config/database.php';

// --- Active event ---
$eventId = 11;

// --- Handle AJAX save ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json');

    if ($_POST['action'] === 'save_finish') {
        $deviceId  = intval($_POST['device_id']);
        $sectionId = intval($_POST['section_id']);
        $finishStr = trim($_POST['finish_time']); // "HH:MM:SS" or "YYYY-MM-DD HH:MM:SS"

        // Fetch the SS_START check-in time for this device+section
        $stmt = $pdo->prepare("
            SELECT tci.actual_checkin
            FROM tc_checkins tci
            JOIN time_controls tc ON tc.id = tci.tc_id
            WHERE tci.device_id = ?
              AND tc.section_id = ?
              AND tc.tc_type    = 'ss_start'
              AND tc.event_id   = ?
            ORDER BY tci.actual_checkin DESC
            LIMIT 1
        ");
        $stmt->execute([$deviceId, $sectionId, $eventId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            echo json_encode(['ok' => false, 'msg' => 'No SS_START check-in found for this car/stage.']);
            exit;
        }

        $startDt = new DateTime($row['actual_checkin']);

        // Parse finish time — accept "HH:MM:SS" (today's date) or full datetime
        if (preg_match('/^\d{2}:\d{2}:\d{2}$/', $finishStr)) {
            $finishDt = new DateTime($startDt->format('Y-m-d') . ' ' . $finishStr);
            // If finish < start (crossed midnight), add one day
            if ($finishDt < $startDt) {
                $finishDt->modify('+1 day');
            }
        } else {
            try {
                $finishDt = new DateTime($finishStr);
            } catch (Exception $e) {
                echo json_encode(['ok' => false, 'msg' => 'Invalid finish time format.']);
                exit;
            }
        }

        $totalSeconds = $finishDt->getTimestamp() - $startDt->getTimestamp();

        if ($totalSeconds <= 0) {
            echo json_encode(['ok' => false, 'msg' => 'Finish time must be after start time. Start: ' . $startDt->format('H:i:s')]);
            exit;
        }

        // Upsert section_times
        $stmtCheck = $pdo->prepare("SELECT id FROM section_times WHERE device_id=? AND section_id=?");
        $stmtCheck->execute([$deviceId, $sectionId]);
        $existing = $stmtCheck->fetch(PDO::FETCH_ASSOC);

        if ($existing) {
            $stmtU = $pdo->prepare("
                UPDATE section_times
                SET total_seconds=?, start_time=?, finish_time=?, status='completed', source='marshal', updated_at=NOW()
                WHERE device_id=? AND section_id=?
            ");
            // Try with finish_time column; if it doesn't exist we catch and retry without it
            try {
                $stmtU->execute([$totalSeconds, $row['actual_checkin'], $finishDt->format('Y-m-d H:i:s'), $deviceId, $sectionId]);
            } catch (PDOException $e) {
                $stmtU2 = $pdo->prepare("
                    UPDATE section_times SET total_seconds=?, start_time=?, status='completed', updated_at=NOW()
                    WHERE device_id=? AND section_id=?
                ");
                $stmtU2->execute([$totalSeconds, $row['actual_checkin'], $deviceId, $sectionId]);
            }
        } else {
            try {
                $stmtI = $pdo->prepare("
                    INSERT INTO section_times (device_id, section_id, total_seconds, start_time, finish_time, status, source, penalty_seconds, created_at, updated_at)
                    VALUES (?, ?, ?, ?, ?, 'completed', 'marshal', 0, NOW(), NOW())
                ");
                $stmtI->execute([$deviceId, $sectionId, $totalSeconds, $row['actual_checkin'], $finishDt->format('Y-m-d H:i:s')]);
            } catch (PDOException $e) {
                $stmtI2 = $pdo->prepare("
                    INSERT INTO section_times (device_id, section_id, total_seconds, start_time, status, penalty_seconds, created_at, updated_at)
                    VALUES (?, ?, ?, ?, 'completed', 0, NOW(), NOW())
                ");
                $stmtI2->execute([$deviceId, $sectionId, $totalSeconds, $row['actual_checkin']]);
            }
        }

        $m  = floor($totalSeconds / 60);
        $s  = $totalSeconds % 60;
        echo json_encode(['ok' => true, 'msg' => "Saved! Stage time: {$m}:" . sprintf('%02d', $s)]);
        exit;
    }

    echo json_encode(['ok' => false, 'msg' => 'Unknown action.']);
    exit;
}

// --- Load active stages ---
$stages = $pdo->prepare("
    SELECT id, section_name, section_code
    FROM rally_sections
    WHERE event_id = ? AND status IN ('active','running','pending')
    ORDER BY section_code, section_name
");
$stages->execute([$eventId]);
$stages = $stages->fetchAll(PDO::FETCH_ASSOC);

// --- Load cars for a selected stage (or first stage) ---
$selectedSection = isset($_GET['section']) ? intval($_GET['section']) : ($stages[0]['id'] ?? 0);

$cars = [];
if ($selectedSection) {
    $carsQ = $pdo->prepare("
        SELECT
            d.id            AS device_id,
            d.car_number,
            d.driver_name,
            d.team_name,
            tci.actual_checkin AS start_time,
            st.total_seconds   AS saved_seconds,
            st.status          AS saved_status
        FROM devices d
        JOIN tc_checkins tci  ON tci.device_id = d.id
        JOIN time_controls tc ON tc.id = tci.tc_id
            AND tc.tc_type  = 'ss_start'
            AND tc.section_id = ?
            AND tc.event_id   = ?
        LEFT JOIN section_times st ON st.device_id = d.id AND st.section_id = ?
        ORDER BY CAST(d.car_number AS UNSIGNED), d.car_number
    ");
    $carsQ->execute([$selectedSection, $eventId, $selectedSection]);
    $cars = $carsQ->fetchAll(PDO::FETCH_ASSOC);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0">
<title>Flying Finish Marshal</title><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
<style>
:root {
  --bg:     #0F1117;
  --card:   #1A1D23;
  --border: #2A2D35;
  --text:   #E8EAF0;
  --sub:    #8B8FA8;
  --accent: #D9831E;
  --green:  #1E9E5A;
  --red:    #E03A3A;
  --amber:  #D9831E;
  --saved:  #0D2A1A;
  --saved-border: #1E9E5A;
  color-scheme: dark;
}
* { box-sizing: border-box; margin: 0; padding: 0; }
body {
  font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;
  background: var(--bg);
  color: var(--text);
  min-height: 100vh;
  padding-bottom: 40px;
}

/* ── Header ── */
.hdr {
  background: var(--card);
  border-bottom: 2px solid var(--accent);
  padding: 14px 16px 12px;
  position: sticky; top: 0; z-index: 10;
}
.hdr h1 { font-size: 1.1rem; font-weight: 700; letter-spacing: .02em; }
.hdr p  { font-size: .75rem; color: var(--sub); margin-top: 2px; }

/* ── Stage selector ── */
.stage-bar {
  background: #12151C;
  padding: 12px 16px;
  border-bottom: 1px solid var(--border);
}
.stage-bar label { font-size: .72rem; color: var(--sub); text-transform: uppercase; letter-spacing: .07em; display: block; margin-bottom: 6px; }
.stage-bar select {
  width: 100%;
  background: var(--card);
  color: var(--text);
  border: 1.5px solid var(--border);
  border-radius: 8px;
  padding: 10px 12px;
  font-size: .95rem;
  font-weight: 600;
  appearance: none;
  -webkit-appearance: none;
  background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='8' viewBox='0 0 12 8'%3E%3Cpath fill='%238B8FA8' d='M6 8L0 0h12z'/%3E%3C/svg%3E");
  background-repeat: no-repeat;
  background-position: right 12px center;
  cursor: pointer;
}

/* ── Car cards ── */
.cars { padding: 12px 12px 0; }
.car-card {
  background: var(--card);
  border: 1.5px solid var(--border);
  border-radius: 12px;
  margin-bottom: 12px;
  overflow: hidden;
  transition: border-color .2s;
}
.car-card.is-saved {
  background: var(--saved);
  border-color: var(--saved-border);
}
.car-head {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 12px 14px;
  border-bottom: 1px solid var(--border);
}
.car-num {
  background: var(--accent);
  color: #fff;
  font-size: .85rem;
  font-weight: 800;
  width: 40px; height: 40px;
  border-radius: 8px;
  display: flex; align-items: center; justify-content: center;
  flex-shrink: 0;
  letter-spacing: .01em;
}
.car-num.saved-num { background: var(--green); }
.car-info { flex: 1; min-width: 0; }
.car-info .name { font-size: .9rem; font-weight: 700; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.car-info .team { font-size: .72rem; color: var(--sub); margin-top: 2px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.saved-badge {
  font-size: .7rem; font-weight: 700;
  background: var(--green);
  color: #fff;
  border-radius: 20px;
  padding: 2px 8px;
  flex-shrink: 0;
}

.car-body { padding: 12px 14px; }
.time-row {
  display: flex;
  gap: 10px;
  align-items: flex-end;
  flex-wrap: wrap;
}
.time-field { flex: 1; min-width: 130px; }
.time-field label {
  display: block;
  font-size: .67rem;
  text-transform: uppercase;
  letter-spacing: .07em;
  color: var(--sub);
  margin-bottom: 5px;
  font-weight: 600;
}
.time-field .start-val {
  background: #12151C;
  border: 1.5px solid var(--border);
  border-radius: 8px;
  padding: 10px 12px;
  font-size: 1rem;
  font-weight: 700;
  color: var(--text);
  letter-spacing: .04em;
  text-align: center;
}
.time-field input[type="time"] {
  width: 100%;
  background: var(--card);
  color: var(--text);
  border: 1.5px solid var(--border);
  border-radius: 8px;
  padding: 10px 12px;
  font-size: 1rem;
  font-weight: 700;
  letter-spacing: .04em;
  text-align: center;
  -webkit-appearance: none;
}
.time-field input[type="time"]:focus {
  outline: none;
  border-color: var(--accent);
}

.btn-row { display: flex; gap: 8px; margin-top: 10px; }
.btn-now {
  flex: 0 0 auto;
  background: #1A2A3A;
  color: #5BB5F5;
  border: 1.5px solid #2A4A6A;
  border-radius: 8px;
  padding: 10px 14px;
  font-size: .8rem;
  font-weight: 700;
  cursor: pointer;
  letter-spacing: .03em;
  white-space: nowrap;
}
.btn-now:active { opacity: .75; }
.btn-save {
  flex: 1;
  background: var(--accent);
  color: #fff;
  border: none;
  border-radius: 8px;
  padding: 10px 16px;
  font-size: .9rem;
  font-weight: 800;
  cursor: pointer;
  letter-spacing: .03em;
}
.btn-save:active { opacity: .8; }
.btn-save.saved { background: var(--green); }

.saved-time {
  margin-top: 8px;
  font-size: .8rem;
  color: var(--green);
  font-weight: 700;
  text-align: center;
  letter-spacing: .03em;
}

.msg-box {
  margin-top: 8px;
  font-size: .8rem;
  padding: 7px 10px;
  border-radius: 6px;
  text-align: center;
  font-weight: 600;
  display: none;
}
.msg-box.ok  { background: rgba(30,158,90,.2); color: var(--green); border: 1px solid var(--green); }
.msg-box.err { background: rgba(224,58,58,.2);  color: var(--red);   border: 1px solid var(--red); }

.empty { padding: 40px 20px; text-align: center; color: var(--sub); font-size: .9rem; }
.empty strong { display: block; font-size: 1.1rem; color: var(--text); margin-bottom: 8px; }

.clock {
  text-align: right;
  font-size: .75rem;
  color: var(--sub);
  padding: 8px 16px 0;
  font-feature-settings: 'tnum';
}
</style>
</head>
<body>

<div class="hdr">
  <h1>🏁 Flying Finish Marshal</h1>
  <p>Backup timing entry — record finish times trackside</p>
</div>

<div class="stage-bar">
  <label>Select Stage</label>
  <select id="stageSelect" onchange="changeStage(this.value)">
    <?php foreach ($stages as $s): ?>
    <option value="<?= $s['id'] ?>" <?= $s['id'] == $selectedSection ? 'selected' : '' ?>>
      <?= htmlspecialchars($s['section_code'] ? $s['section_code'].' – '.$s['section_name'] : $s['section_name']) ?>
    </option>
    <?php endforeach; ?>
  </select>
</div>

<div class="clock" id="liveClock"></div>

<div class="cars">

<?php if (empty($cars)): ?>
  <div class="empty">
    <strong>No cars started yet</strong>
    Cars appear here once they check in at the SS Start time control.
  </div>
<?php else: ?>

  <?php foreach ($cars as $c):
    $startDt = new DateTime($c['start_time']);
    $isSaved = $c['saved_status'] === 'completed' && $c['saved_seconds'] > 0;
    $savedMin = $isSaved ? floor($c['saved_seconds'] / 60) : 0;
    $savedSec = $isSaved ? $c['saved_seconds'] % 60 : 0;
  ?>
  <div class="car-card <?= $isSaved ? 'is-saved' : '' ?>" id="card-<?= $c['device_id'] ?>">
    <div class="car-head">
      <div class="car-num <?= $isSaved ? 'saved-num' : '' ?>"><?= htmlspecialchars($c['car_number']) ?></div>
      <div class="car-info">
        <div class="name"><?= htmlspecialchars($c['driver_name']) ?></div>
        <div class="team"><?= htmlspecialchars($c['team_name'] ?: '—') ?></div>
      </div>
      <?php if ($isSaved): ?>
        <span class="saved-badge">✓ SAVED</span>
      <?php endif; ?>
    </div>
    <div class="car-body">
      <div class="time-row">
        <div class="time-field">
          <label>SS Start Time</label>
          <div class="start-val"><?= $startDt->format('H:i:s') ?></div>
        </div>
        <div class="time-field">
          <label>Flying Finish Time</label>
          <input type="time" step="1"
                 id="finish-<?= $c['device_id'] ?>"
                 value=""
                 placeholder="--:--:--">
        </div>
      </div>
      <div class="btn-row">
        <button class="btn-now" onclick="setNow(<?= $c['device_id'] ?>)">⏱ NOW</button>
        <button class="btn-save <?= $isSaved ? 'saved' : '' ?>"
                id="btn-<?= $c['device_id'] ?>"
                onclick="saveFinish(<?= $c['device_id'] ?>, <?= $selectedSection ?>)">
          <?= $isSaved ? '✓ Re-Save' : 'Save Time' ?>
        </button>
      </div>
      <?php if ($isSaved): ?>
        <div class="saved-time" id="saved-display-<?= $c['device_id'] ?>">
          Stage time: <?= $savedMin ?>:<?= sprintf('%02d', $savedSec) ?>
        </div>
      <?php else: ?>
        <div class="saved-time" id="saved-display-<?= $c['device_id'] ?>" style="display:none"></div>
      <?php endif; ?>
      <div class="msg-box" id="msg-<?= $c['device_id'] ?>"></div>
    </div>
  </div>
  <?php endforeach; ?>

<?php endif; ?>
</div>

<script>
function changeStage(id) {
  window.location.href = '?section=' + id;
}

function setNow(deviceId) {
  const now = new Date();
  const hh = String(now.getHours()).padStart(2, '0');
  const mm = String(now.getMinutes()).padStart(2, '0');
  const ss = String(now.getSeconds()).padStart(2, '0');
  document.getElementById('finish-' + deviceId).value = hh + ':' + mm + ':' + ss;
}

function saveFinish(deviceId, sectionId) {
  const finishInput = document.getElementById('finish-' + deviceId);
  const finishTime  = finishInput.value;
  const msgBox      = document.getElementById('msg-' + deviceId);
  const btn         = document.getElementById('btn-' + deviceId);

  // Need seconds — HTML time input gives HH:MM, add :00 if needed
  let timeVal = finishTime;
  if (timeVal && timeVal.length === 5) timeVal += ':00';

  if (!timeVal) {
    showMsg(msgBox, 'Enter a finish time first.', false);
    return;
  }

  btn.disabled = true;
  btn.textContent = 'Saving…';

  const form = new FormData();
  form.append('action',      'save_finish');
  form.append('device_id',   deviceId);
  form.append('section_id',  sectionId);
  form.append('finish_time', timeVal);

  fetch('marshal_finish.php', { method: 'POST', body: form })
    .then(r => r.json())
    .then(data => {
      btn.disabled = false;
      if (data.ok) {
        showMsg(msgBox, data.msg, true);
        btn.textContent  = '✓ Re-Save';
        btn.classList.add('saved');
        const card = document.getElementById('card-' + deviceId);
        card.classList.add('is-saved');
        const numEl = card.querySelector('.car-num');
        numEl.classList.add('saved-num');
        // Show saved time
        const disp = document.getElementById('saved-display-' + deviceId);
        disp.textContent = data.msg;
        disp.style.display = 'block';
        // Add saved badge if not present
        if (!card.querySelector('.saved-badge')) {
          const badge = document.createElement('span');
          badge.className = 'saved-badge';
          badge.textContent = '✓ SAVED';
          card.querySelector('.car-head').appendChild(badge);
        }
      } else {
        btn.textContent = 'Save Time';
        showMsg(msgBox, data.msg, false);
      }
    })
    .catch(() => {
      btn.disabled = false;
      btn.textContent = 'Save Time';
      showMsg(msgBox, 'Network error — try again.', false);
    });
}

function showMsg(el, text, ok) {
  el.textContent  = text;
  el.className    = 'msg-box ' + (ok ? 'ok' : 'err');
  el.style.display = 'block';
  if (ok) setTimeout(() => { el.style.display = 'none'; }, 4000);
}

// Live clock
function updateClock() {
  const now  = new Date();
  const time = now.toTimeString().slice(0, 8);
  document.getElementById('liveClock').textContent = 'Current time: ' + time;
}
updateClock();
setInterval(updateClock, 1000);
</script>
</body>
</html>
