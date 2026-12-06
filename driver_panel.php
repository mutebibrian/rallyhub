<?php
require_once __DIR__ . '/rh_guard.php'; rh_require_app();   // app token or signed in (see config/secrets.example.php)
/**
 * Driver COM Panel — Rally Hub
 * Matches the GeoTraq COM Box layout:
 *   OVERTAKE (blue)  | SOS (red)
 *   DANGER (amber)   | OK/QUIT (green)
 */
require_once 'config/database.php';

$deviceId = intval($_GET['device_id'] ?? 0);
$devices  = $pdo->query("SELECT id, driver_name, vehicle_name, car_number FROM devices WHERE status='active' ORDER BY driver_name")->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black">
    <title>COM Panel — Rally Hub</title><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@700;800;900&family=Barlow:wght@500;600&display=swap" rel="stylesheet">
    <style>
        :root {
            --blue:   #1565C0;
            --amber:  #F57F17;
            --red:    #C62828;
            --green:  #2E7D32;
            --dark:   #F0EDE6;
            --surface:#FFFFFF;
            --border: rgba(0,0,0,0.10);
        }
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
        html, body {
            height: 100%; width: 100%;
            background: var(--dark); color: #1A1D23;
            font-family: 'Barlow Condensed', sans-serif;
            overflow: hidden;
            -webkit-user-select: none; user-select: none;
            -webkit-touch-callout: none;
        }
        .wrap {
            height: 100dvh;
            display: flex; flex-direction: column;
            padding: env(safe-area-inset-top, 10px) 10px env(safe-area-inset-bottom, 10px) 10px;
            gap: 8px;
        }
        .header {
            display: flex; align-items: center; justify-content: space-between;
            padding: 4px 2px; flex-shrink: 0;
        }
        .brand {
            font-size: 0.85rem; font-weight: 800; text-transform: uppercase;
            letter-spacing: 0.1em; color: #6B7280;
            display: flex; align-items: center; gap: 6px;
        }
        .brand i { color: #D9831E; }
        .device-select {
            background: var(--surface); border: 1px solid var(--border);
            border-radius: 20px; padding: 5px 12px;
            display: flex; align-items: center; gap: 6px;
            font-size: 0.78rem; color: #4B5563; box-shadow: 0 1px 4px rgba(0,0,0,.05);
        }
        .device-select select {
            background: transparent; border: none; color: #1A1D23;
            font-family: 'Barlow Condensed', sans-serif;
            font-size: 0.78rem; font-weight: 600; outline: none; max-width: 150px;
        }
        .device-select select option { background: #fff; color: #1A1D23; }
        .statusbar {
            background: var(--surface); border: 1px solid var(--border);
            border-radius: 8px; padding: 7px 14px;
            display: flex; align-items: center; justify-content: space-between;
            font-size: 0.72rem; color: #6B7280; flex-shrink: 0; box-shadow: 0 1px 4px rgba(0,0,0,.05);
        }
        .status-live { display: flex; align-items: center; gap: 6px; }
        .dot { width: 7px; height: 7px; border-radius: 50%; background: #2E7D32; box-shadow: 0 0 6px #2E7D32; animation: blink 2s infinite; }
        @keyframes blink { 0%,100%{opacity:1}50%{opacity:0.3} }
        .com-label {
            text-align: center; font-size: 0.65rem; font-weight: 700;
            text-transform: uppercase; letter-spacing: 0.18em;
            color: #9CA3AF; flex-shrink: 0;
        }
        .grid {
            flex: 1; display: grid;
            grid-template-columns: 1fr 1fr;
            grid-template-rows: 1fr 1fr;
            gap: 8px; min-height: 0;
        }
        .com-btn {
            border: none; border-radius: 14px; color: #fff;
            display: flex; flex-direction: column;
            align-items: center; justify-content: center;
            gap: 8px; cursor: pointer;
            position: relative; overflow: hidden;
            transition: transform 0.07s, filter 0.07s;
            -webkit-tap-highlight-color: transparent;
            touch-action: manipulation; padding: 12px;
        }
        .com-btn:active { transform: scale(0.95); filter: brightness(1.2); }
        .btn-overtake {
            background: linear-gradient(145deg, #1976D2 0%, #0D47A1 100%);
            box-shadow: 0 6px 18px rgba(21,101,192,0.30), inset 0 1px 0 rgba(255,255,255,0.15);
        }
        .btn-sos {
            background: linear-gradient(145deg, #E53935 0%, #8B0000 100%);
            box-shadow: 0 6px 18px rgba(198,40,40,0.30), inset 0 1px 0 rgba(255,255,255,0.15);
        }
        .btn-danger {
            background: linear-gradient(145deg, #FB8C00 0%, #E65100 100%);
            box-shadow: 0 6px 18px rgba(245,127,23,0.30), inset 0 1px 0 rgba(255,255,255,0.15);
        }
        .btn-ok {
            background: linear-gradient(145deg, #43A047 0%, #1B5E20 100%);
            box-shadow: 0 6px 18px rgba(46,125,50,0.30), inset 0 1px 0 rgba(255,255,255,0.15);
        }
        .btn-circle {
            width: clamp(52px, 18vw, 80px); height: clamp(52px, 18vw, 80px);
            border-radius: 50%;
            background: rgba(0,0,0,0.25);
            border: 3px solid rgba(255,255,255,0.25);
            display: flex; align-items: center; justify-content: center;
            font-size: clamp(1.4rem, 5vw, 2rem);
            box-shadow: inset 0 2px 4px rgba(0,0,0,0.3);
            flex-shrink: 0;
        }
        .btn-label {
            font-size: clamp(0.9rem, 4vw, 1.4rem); font-weight: 900;
            text-transform: uppercase; letter-spacing: 0.08em; line-height: 1;
            text-shadow: 0 1px 3px rgba(0,0,0,0.4);
        }
        .btn-sub {
            font-size: clamp(0.55rem, 2vw, 0.7rem); opacity: 0.7;
            text-transform: uppercase; letter-spacing: 0.06em;
            font-weight: 700; text-align: center; line-height: 1.2;
        }
        .ripple {
            position: absolute; border-radius: 50%;
            background: rgba(255,255,255,0.2);
            transform: scale(0); animation: rip 0.5s linear;
            pointer-events: none;
        }
        @keyframes rip { to { transform: scale(5); opacity: 0; } }
        .overlay {
            position: fixed; inset: 0; background: rgba(17,19,24,0.55);
            display: flex; align-items: center; justify-content: center;
            z-index: 900; opacity: 0; pointer-events: none; transition: opacity 0.2s;
        }
        .overlay.show { opacity: 1; pointer-events: all; }
        .confirm-box {
            background: #FFFFFF; border: 2px solid #C62828; box-shadow: 0 20px 50px rgba(0,0,0,.25);
            border-radius: 18px; padding: 30px 24px;
            max-width: 320px; width: 90%; text-align: center;
        }
        .confirm-box .ci { font-size: 3rem; margin-bottom: 12px; }
        .confirm-box h2 {
            font-size: 1.6rem; font-weight: 900; text-transform: uppercase;
            letter-spacing: 0.06em; margin-bottom: 8px; color: #C62828;
        }
        .confirm-box p {
            font-size: 0.85rem; color: #4B5563;
            margin-bottom: 24px; font-family: 'Barlow', sans-serif;
        }
        .confirm-btns { display: flex; gap: 10px; }
        .confirm-btns button {
            flex: 1; padding: 14px; border: none; border-radius: 10px;
            font-family: 'Barlow Condensed', sans-serif; font-weight: 800;
            font-size: 1rem; text-transform: uppercase; letter-spacing: 0.05em; cursor: pointer;
        }
        .c-yes { background: #C62828; color: #fff; }
        .c-no  { background: #F3F4F6; color: #374151; }
        .flash {
            position: fixed; inset: 0; z-index: 800;
            display: flex; flex-direction: column;
            align-items: center; justify-content: center; gap: 16px;
            opacity: 0; pointer-events: none; transition: opacity 0.15s; color: #fff;
        }
        .flash.show { opacity: 1; }
        .flash-icon { font-size: clamp(3rem, 15vw, 5rem); }
        .flash-msg {
            font-size: clamp(1.4rem, 6vw, 2.2rem); font-weight: 900;
            text-transform: uppercase; letter-spacing: 0.05em; text-align: center;
        }
        .flash-sub { font-size: clamp(0.75rem, 3vw, 1rem); opacity: 0.75; text-align: center; font-family: 'Barlow', sans-serif; }
    </style>
</head>
<body>
<div class="wrap">
    <div class="header">
        <div class="brand"><img src="uploads/rallyhublogo.png" alt="Rally Hub" class="rh-logo" style="height:32px;width:auto;vertical-align:middle;background:#fff;border-radius:6px;padding:2px 6px;"></div>
        <div class="device-select">
            <i class="fas fa-user" style="color:#D9831E;font-size:0.7rem;"></i>
            <select id="devSel" onchange="setDevice(this.value)">
                <option value="0">— Select Driver —</option>
                <?php foreach ($devices as $d): ?>
                <option value="<?= $d['id'] ?>" <?= $d['id']==$deviceId?'selected':'' ?>>
                    <?= htmlspecialchars(($d['car_number']?'#'.$d['car_number'].' ':'').$d['driver_name']) ?>
                </option>
                <?php endforeach; ?>
            </select>
        </div>
    </div>
    <div class="statusbar">
        <div class="status-live"><span class="dot"></span><span>COM PANEL ACTIVE</span></div>
        <div style="display:flex;align-items:center;gap:8px;">
            <span id="queueBadge" style="display:none;background:#F57F17;color:#fff;font-size:0.65rem;font-weight:700;padding:2px 8px;border-radius:10px;text-transform:uppercase;letter-spacing:0.05em;"></span>
            <span id="gpsInfo" style="font-family:monospace;font-size:0.68rem;">GPS acquiring…</span>
        </div>
    </div>
    <div class="com-label">COM BOX &nbsp;·&nbsp; RALLY HUB</div>
    <div class="grid">
        <button class="com-btn btn-overtake" onclick="send('overtake',event)">
            <div class="btn-circle"><i class="fas fa-forward"></i></div>
            <div class="btn-label">Overtake</div>
            <div class="btn-sub">Request to pass</div>
        </button>
        <button class="com-btn btn-sos" id="sosBtn" onclick="confirmSOS(event)">
            <div class="btn-circle"><i class="fas fa-plus" style="font-size:1.6em;font-weight:900;"></i></div>
            <div class="btn-label">SOS</div>
            <div class="btn-sub">Emergency only</div>
        </button>
        <button class="com-btn btn-danger" onclick="send('danger',event)">
            <div class="btn-circle"><i class="fas fa-triangle-exclamation"></i></div>
            <div class="btn-label">Danger</div>
            <div class="btn-sub">Hazard ahead</div>
        </button>
        <button class="com-btn btn-ok" onclick="send('ok',event)">
            <div class="btn-circle"><i class="fas fa-check" style="font-size:1.4em;font-weight:900;"></i></div>
            <div class="btn-label">OK / Quit</div>
            <div class="btn-sub">All clear / cancel</div>
        </button>
    </div>
</div>

<div class="overlay" id="sosOverlay">
    <div class="confirm-box">
        <div class="ci">??</div>
        <h2>Confirm SOS</h2>
        <p>This sends an emergency alert to the admin immediately with your GPS location. Only use if you are in genuine distress.</p>
        <div class="confirm-btns">
            <button class="c-no" onclick="cancelSOS()">Cancel</button>
            <button class="c-yes" onclick="fireSOS()">Send SOS</button>
        </div>
    </div>
</div>

<div class="flash" id="flash">
    <div class="flash-icon" id="flashIcon"></div>
    <div class="flash-msg" id="flashMsg"></div>
    <div class="flash-sub" id="flashSub"></div>
</div>

<script>
let deviceId = <?= $deviceId ?>, lat = null, lng = null;
let lastGoodLat = null, lastGoodLng = null, gpsSource = 'none';

function updateGPSDisplay() {
    const el = document.getElementById('gpsInfo');
    if (!el) return;
    if (lat && lng) {
        el.textContent = lat.toFixed(5) + ', ' + lng.toFixed(5) + ' (' + gpsSource + ')';
        el.style.color = gpsSource === 'phone' ? '#4CAF50' : '#FF9800';
    } else {
        el.textContent = 'GPS acquiring…';
        el.style.color = '';
    }
}

// Fetch last known position from tracker (FMB920) as immediate fallback
// This runs right away so we always have SOMETHING even before phone GPS locks
fetch('driver_alert.php?action=lastpos&device_id=' + deviceId)
    .then(r => r.json())
    .then(d => {
        if (d.lat && d.lng && !lat) {
            // Only use tracker position if phone GPS hasn't locked yet
            lat = d.lat; lng = d.lng;
            lastGoodLat = lat; lastGoodLng = lng;
            gpsSource = 'tracker';
            updateGPSDisplay();
        }
    })
    .catch(() => {});

// Phone GPS — high accuracy, keeps updating as car moves
// This will eventually replace the tracker fallback with live phone position
if (navigator.geolocation) {
    // Immediate low-accuracy fix first (fast)
    navigator.geolocation.getCurrentPosition(
        p => {
            lat = p.coords.latitude; lng = p.coords.longitude;
            lastGoodLat = lat; lastGoodLng = lng;
            gpsSource = 'phone';
            updateGPSDisplay();
        },
        () => {},
        { enableHighAccuracy: false, timeout: 5000, maximumAge: 30000 }
    );
    // Then high-accuracy continuous watch
    navigator.geolocation.watchPosition(
        p => {
            lat = p.coords.latitude; lng = p.coords.longitude;
            lastGoodLat = lat; lastGoodLng = lng;
            gpsSource = 'phone';
            updateGPSDisplay();
        },
        () => {
            // Phone GPS lost — fall back to last good position we had
            if (lastGoodLat) {
                lat = lastGoodLat; lng = lastGoodLng;
                document.getElementById('gpsInfo').textContent =
                    lat.toFixed(5) + ', ' + lng.toFixed(5) + ' (last known)';
                document.getElementById('gpsInfo').style.color = '#FF9800';
            } else {
                document.getElementById('gpsInfo').textContent = 'GPS unavailable';
            }
        },
        { enableHighAccuracy: true, timeout: 15000, maximumAge: 5000 }
    );
}

// -- CONFIG — set your admin WhatsApp/SMS number here ---------------------
// Format: international without + e.g. 256701234567 for Uganda
const ADMIN_PHONE = '256701234567';

// -- Offline queue — saved in localStorage, retried every 15s --------------
const QUEUE_KEY = 'rally_alert_queue';

function queueLoad()        { try { return JSON.parse(localStorage.getItem(QUEUE_KEY) || '[]'); } catch(e) { return []; } }
function queueSave(q)       { try { localStorage.setItem(QUEUE_KEY, JSON.stringify(q)); } catch(e) {} }
function queueAdd(payload)  { const q = queueLoad(); q.push({...payload, queued_at: Date.now(), attempts: 0}); queueSave(q); }
function queueRemove(idx)   { const q = queueLoad(); q.splice(idx, 1); queueSave(q); }

// Try to flush queued alerts when connection is restored
async function flushQueue() {
    const q = queueLoad();
    if (!q.length) return;
    for (let i = q.length - 1; i >= 0; i--) {
        const item = q[i];
        // Drop if queued more than 30 minutes ago — too stale to be useful
        if (Date.now() - item.queued_at > 30 * 60 * 1000) { queueRemove(i); continue; }
        try {
            const r = await fetch('driver_alert.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(item),
                signal: AbortSignal.timeout(5000)
            });
            if (r.ok) {
                queueRemove(i);
                updateQueueBadge();
            }
        } catch(e) { /* still offline, leave in queue */ }
    }
}

function updateQueueBadge() {
    const q = queueLoad();
    const badge = document.getElementById('queueBadge');
    if (!badge) return;
    if (q.length > 0) {
        badge.textContent = q.length + ' pending';
        badge.style.display = 'inline';
    } else {
        badge.style.display = 'none';
    }
}

// Retry every 15 seconds
setInterval(flushQueue, 15000);

// Also retry when device comes back online
window.addEventListener('online', flushQueue);

// -- Helpers ----------------------------------------------------------------
function setDevice(v) {
    deviceId = parseInt(v);
    const url = new URL(window.location);
    url.searchParams.set('device_id', v);
    history.replaceState({}, '', url);
}

function ripple(btn, e) {
    const r = document.createElement('span');
    const rect = btn.getBoundingClientRect();
    const sz = Math.max(rect.width, rect.height);
    r.className = 'ripple';
    r.style.cssText = `width:${sz}px;height:${sz}px;left:${(e.clientX||rect.left+rect.width/2)-rect.left-sz/2}px;top:${(e.clientY||rect.top+rect.height/2)-rect.top-sz/2}px`;
    btn.appendChild(r);
    setTimeout(() => r.remove(), 600);
}

const flashCfg = {
    overtake: { bg:'rgba(21,101,192,0.92)',  icon:'⏩', msg:'OVERTAKE SENT',  sub:'Sending to admin…' },
    sos:      { bg:'rgba(198,40,40,0.95)',   icon:'🆘', msg:'SOS SENT',       sub:'Help is on the way' },
    danger:   { bg:'rgba(245,127,23,0.92)', icon:'⚠️', msg:'DANGER SIGNAL',  sub:'Hazard reported' },
    ok:       { bg:'rgba(46,125,50,0.92)',  icon:'✅', msg:'OK / ALL CLEAR', sub:'Signal sent' },
};

function showFlash(type, queued) {
    const cfg = flashCfg[type], el = document.getElementById('flash');
    el.style.background = cfg.bg;
    document.getElementById('flashIcon').textContent = cfg.icon;
    document.getElementById('flashMsg').textContent  = cfg.msg;
    document.getElementById('flashSub').textContent  = queued
        ? '📶 Offline — saved, will send when signal returns'
        : cfg.sub;
    el.classList.add('show');
    setTimeout(() => el.classList.remove('show'), 3000);
}

// -- SMS fallback — opens SMS app with pre-written message -----------------
function sendSMSFallback(type, driverName) {
    const labels = {
        sos:     '🆘 SOS EMERGENCY — SEND HELP',
        danger:  '⚠️ DANGER / Hazard on Stage',
        overtake:'⏩ Overtake Request',
        ok:      '✅ OK / All Clear'
    };

    // Use best available coordinates
    const useLat = lat || lastGoodLat;
    const useLng = lng || lastGoodLng;

    let locationText = '';
    let mapsLink = '';

    if (useLat && useLng) {
        locationText = `\nGPS: ${useLat.toFixed(6)}, ${useLng.toFixed(6)}`;
        // Google Maps link — admin can tap this directly from SMS to open maps
        mapsLink = `\nMap: https://maps.google.com/?q=${useLat.toFixed(6)},${useLng.toFixed(6)}`;
    } else {
        locationText = '\nGPS: Could not get location — check tracker';
    }

    const coordSource = gpsSource !== 'none'
        ? `\nSource: ${gpsSource}`
        : '';

    const msgText = [
        'RALLY HUB ALERT',
        labels[type] || type,
        `Driver: ${driverName}`,
        `Time: ${new Date().toLocaleTimeString()}`,
        locationText,
        mapsLink,
        coordSource,
    ].join('\n');

    const msg = encodeURIComponent(msgText);
    // Opens native SMS app — works on 2G, even very weak signal
    window.location.href = `sms:${ADMIN_PHONE}?body=${msg}`;
}

// -- Main send function -----------------------------------------------------
async function send(type, e) {
    if (e) ripple(e.currentTarget, e);
    if (!deviceId) { alert('Please select your driver name first.'); return; }

    const payload = { type, device_id: deviceId, lat, lng };
    const driverName = document.getElementById('devSel').options[document.getElementById('devSel').selectedIndex]?.text || 'Driver';

    // Check if we have any connection at all
    const isOnline = navigator.onLine;

    if (isOnline) {
        try {
            const r = await fetch('driver_alert.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload),
                signal: AbortSignal.timeout(6000)   // 6 second timeout
            });
            if (r.ok) {
                showFlash(type, false);
                return;
            }
        } catch(err) {
            // Fetch failed — connection too slow or no signal
            console.warn('Send failed:', err.message);
        }
    }

    // -- OFFLINE / SLOW SIGNAL PATH -----------------------------------------
    // 1. Save to offline queue — will retry automatically every 15s
    queueAdd(payload);
    updateQueueBadge();

    // 2. Show queued feedback
    showFlash(type, true);

    // 3. For SOS and Danger — also open SMS immediately as backup
    if (type === 'sos' || type === 'danger') {
        // Short delay so the flash is visible first
        setTimeout(() => {
            if (confirm('No internet signal. Open SMS to alert admin directly?')) {
                sendSMSFallback(type, driverName);
            }
        }, 1200);
    }
}

function confirmSOS(e) { if (e) ripple(e.currentTarget, e); document.getElementById('sosOverlay').classList.add('show'); }
function cancelSOS()    { document.getElementById('sosOverlay').classList.remove('show'); }
function fireSOS()      {
    document.getElementById('sosOverlay').classList.remove('show');
    document.body.style.background = '#FDECEA';
    setTimeout(() => document.body.style.background = '', 300);
    send('sos', null);
}

// Keep screen on
if ('wakeLock' in navigator) navigator.wakeLock.request('screen').catch(() => {});

// Initial queue check
updateQueueBadge();
flushQueue();
</script>

<!-- ══ Red flag + Race Control messages (FIA 2.4.3 / 2.4.5) ══ -->
<style>
#rfOverlay{position:fixed;inset:0;z-index:2000;background:#C62828;color:#fff;display:none;flex-direction:column;align-items:center;justify-content:center;gap:18px;padding:24px;text-align:center;animation:rfPulse 1s infinite}
#rfOverlay.show{display:flex}
@keyframes rfPulse{0%,100%{background:#C62828}50%{background:#8E0000}}
#rfOverlay .rf-flag{font-size:clamp(4rem,22vw,8rem);line-height:1}
#rfOverlay .rf-title{font-family:'Barlow Condensed',sans-serif;font-weight:900;font-size:clamp(2.6rem,12vw,4.5rem);letter-spacing:.06em;line-height:1}
#rfOverlay .rf-sub{font-family:'Barlow',sans-serif;font-size:1.1rem;opacity:.95;max-width:420px}
#rfOverlay button{margin-top:10px;background:#fff;color:#C62828;border:0;border-radius:14px;padding:18px 34px;font-family:'Barlow Condensed',sans-serif;font-weight:900;font-size:1.5rem;letter-spacing:.06em;text-transform:uppercase;box-shadow:0 8px 24px rgba(0,0,0,.3)}
#rcMsg{position:fixed;left:10px;right:10px;bottom:12px;z-index:1500;background:#fff;color:#111318;border-radius:16px;border:3px solid #1565C0;box-shadow:0 12px 32px rgba(0,0,0,.3);padding:16px;display:none}
#rcMsg.show{display:block}
#rcMsg .k{font-family:'Barlow Condensed',sans-serif;font-weight:800;font-size:.85rem;letter-spacing:.1em;text-transform:uppercase;color:#1565C0}
#rcMsg .t{font-family:'Barlow',sans-serif;font-size:1.25rem;font-weight:700;margin:6px 0 14px}
#rcMsg .b{display:flex;gap:10px}
#rcMsg .b button{flex:1;border:0;border-radius:12px;padding:16px;font-family:'Barlow Condensed',sans-serif;font-weight:900;font-size:1.3rem;letter-spacing:.05em;color:#fff}
</style>
<div id="rfOverlay" role="alertdialog" aria-live="assertive">
  <div class="rf-flag">🚩</div>
  <div class="rf-title">RED FLAG</div>
  <div class="rf-sub" id="rfText">Slow down and proceed with caution to the stage finish.</div>
  <button id="rfAck">Acknowledge</button>
</div>
<div id="rcMsg" role="dialog" aria-live="polite">
  <div class="k">Message from Race Control</div>
  <div class="t" id="rcText"></div>
  <div class="b"><button id="rcYes" style="background:#2E7D32">YES</button><button id="rcNo" style="background:#C62828">NO</button></div>
</div>
<script>
(function () {
  var shownFlag = null, shownMsg = null, siren = null, ctx = null;
  function sirenOn() {
    if (siren) return;
    try {
      ctx = ctx || new (window.AudioContext || window.webkitAudioContext)();
      var o = ctx.createOscillator(), g = ctx.createGain(); o.type = 'square'; g.gain.value = 0.25;
      o.connect(g); g.connect(ctx.destination); o.start();
      siren = setInterval(function () { o.frequency.setValueAtTime(o.frequency.value > 800 ? 600 : 1000, ctx.currentTime); }, 450);
      siren.osc = o;
    } catch (e) {}
    if (navigator.vibrate) navigator.vibrate([600, 300, 600, 300, 600]);
  }
  function sirenOff() { if (siren) { clearInterval(siren); try { siren.osc.stop(); } catch (e) {} siren = null; } }
  function post(data) {
    var f = new FormData(); for (var k in data) f.append(k, data[k]);
    return fetch('car_api.php', { method: 'POST', body: f, credentials: 'same-origin' });
  }
  function poll() {
    if (typeof deviceId === 'undefined' || !deviceId) return;
    fetch('car_api.php?action=poll&device_id=' + deviceId, { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.ok) return;
        var f = (d.red_flags || [])[0], ov = document.getElementById('rfOverlay');
        if (f) {
          shownFlag = f.red_flag_id;
          document.getElementById('rfText').textContent =
            (f.stage ? f.stage + ' ' : '') + (f.stage_name || '') + ' — slow down, proceed with caution to the stage finish.';
          ov.classList.add('show'); sirenOn();
        } else { ov.classList.remove('show'); sirenOff(); shownFlag = null; }
        var m = (d.messages || [])[0], box = document.getElementById('rcMsg');
        if (m) { shownMsg = m.message_id; document.getElementById('rcText').textContent = m.message; box.classList.add('show'); }
        else { box.classList.remove('show'); shownMsg = null; }
      }).catch(function () {});
  }
  document.getElementById('rfAck').onclick = function () {
    if (!shownFlag) return;
    post({ action: 'ack_flag', device_id: deviceId, red_flag_id: shownFlag }).then(function () {
      document.getElementById('rfOverlay').classList.remove('show'); sirenOff(); shownFlag = null; poll();
    });
  };
  function reply(ans) {
    if (!shownMsg) return;
    post({ action: 'reply', device_id: deviceId, message_id: shownMsg, response: ans }).then(function () {
      document.getElementById('rcMsg').classList.remove('show'); shownMsg = null; poll();
    });
  }
  document.getElementById('rcYes').onclick = function () { reply('yes'); };
  document.getElementById('rcNo').onclick  = function () { reply('no'); };
  poll(); setInterval(poll, 4000);
})();
</script>
</body>
</html>