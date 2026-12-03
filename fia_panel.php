<?php
/**
 * FIA Race Control Panel
 * Include in index.php after the map div:
 *   <?php if (fia_logged_in()) { require_once 'fia_panel.php'; } ?>
 *
 * This outputs the full RCS sidebar with:
 *   - Vehicle Safety Status (SOS/OK alerts)
 *   - Red Flag Management (COC only)
 *   - Slow Zone Manager
 *   - Bi-directional Messaging
 *   - Inactivity Alerts
 */

$fia_user = fia_user();
$fia_role = fia_role();
?>

<!-- ═══════════════════════════════════════════════════════════════
     FIA RACE CONTROL SYSTEM PANEL
     ═══════════════════════════════════════════════════════════════ -->

<!-- SOS Alert Banner (shown when active SOS) -->
<div id="fiaSosBanner" class="fia-sos-banner" hidden>
    <div class="fia-sos-banner-inner">
        <span class="fia-sos-icon">🚨</span>
        <span id="fiaSosBannerText">SOS ALERT — Vehicle #?? — Action required</span>
        <button onclick="document.getElementById('fiaSosBanner').hidden=true" class="fia-sos-close">✕</button>
    </div>
</div>

<!-- Red Flag Banner (shown when red flag active) -->
<div id="fiaRedFlagBanner" class="fia-redflag-banner" hidden>
    <div class="fia-redflag-banner-inner">
        🚩 <strong>RED FLAG ACTIVE</strong> — <span id="fiaRedFlagBannerText"></span>
    </div>
</div>

<!-- FIA Control Panel Toggle Button -->
<button id="fiaPanelToggle" class="fia-panel-toggle" onclick="fiaPanelToggle()" title="FIA Race Control Panel">
    🏁 RCS
    <span id="fiaBadge" class="fia-badge" hidden>0</span>
</button>

<!-- FIA Panel Sidebar -->
<div id="fiaPanel" class="fia-panel" hidden>
    <div class="fia-panel-header">
        <div class="fia-panel-title">🏁 Race Control System</div>
        <div class="fia-panel-user">
            <?= htmlspecialchars($fia_user['full_name']) ?>
            <span class="fia-role-badge fia-role-<?= $fia_role ?>"><?= strtoupper($fia_role) ?></span>
        </div>
        <button class="fia-panel-close" onclick="fiaPanelToggle()">✕</button>
    </div>

    <!-- Tab Bar -->
    <div class="fia-tabs">
        <button class="fia-tab active" onclick="fiaTab('safety')" id="tabSafety">Safety</button>
        <button class="fia-tab" onclick="fiaTab('redflag')" id="tabRedflag">Red Flags</button>
        <button class="fia-tab" onclick="fiaTab('slowzone')" id="tabSlowzone">Slow Zones</button>
        <button class="fia-tab" onclick="fiaTab('messages')" id="tabMessages">Messages
            <span id="msgBadge" class="fia-badge" hidden>0</span>
        </button>
    </div>

    <!-- ─── SAFETY TAB ─────────────────────────────────────────── -->
    <div id="fiaTabSafety" class="fia-tab-content active">
        <div class="fia-section-header">Vehicle Safety Status</div>
        <div id="fiaVehicleList" class="fia-vehicle-list">
            <div class="fia-loading">Loading…</div>
        </div>
    </div>

    <!-- ─── RED FLAG TAB ───────────────────────────────────────── -->
    <div id="fiaTabRedflag" class="fia-tab-content" hidden>
        <?php if ($fia_role === 'coc'): ?>
        <div class="fia-section-header">Issue Red Flag</div>
        <div class="fia-form">
            <select id="rfSection" class="fia-select">
                <option value="">Select stage…</option>
            </select>
            <input type="number" id="rfDistance" class="fia-input" placeholder="Distance (km) from start" step="0.1" min="0">
            <button class="fia-btn fia-btn-danger" onclick="fiaIssueRedFlag()">🚩 Issue Red Flag</button>
        </div>
        <?php else: ?>
        <div class="fia-info">Only COC can issue red flags.</div>
        <?php endif; ?>

        <div class="fia-section-header" style="margin-top:12px">Active Red Flags</div>
        <div id="fiaRedFlagList" class="fia-redflag-list">
            <div class="fia-loading">Loading…</div>
        </div>
    </div>

    <!-- ─── SLOW ZONE TAB ──────────────────────────────────────── -->
    <div id="fiaTabSlowzone" class="fia-tab-content" hidden>
        <?php if (fia_is_admin()): ?>
        <div class="fia-section-header">Add Slow Zone</div>
        <div class="fia-form">
            <select id="szSection" class="fia-select">
                <option value="">Select stage…</option>
            </select>
            <input type="text" id="szName" class="fia-input" placeholder="Zone name (e.g. SZ-1)">
            <div class="fia-coord-row">
                <input type="number" id="szEntryLat" class="fia-input" placeholder="Entry lat" step="0.000001">
                <input type="number" id="szEntryLon" class="fia-input" placeholder="Entry lon" step="0.000001">
            </div>
            <div class="fia-coord-row">
                <input type="number" id="szExitLat" class="fia-input" placeholder="Exit lat" step="0.000001">
                <input type="number" id="szExitLon" class="fia-input" placeholder="Exit lon" step="0.000001">
            </div>
            <input type="number" id="szLimit" class="fia-input" placeholder="Speed limit kph (default 50)" value="50">
            <button class="fia-btn fia-btn-primary" onclick="fiaSaveSlowZone()">Add Slow Zone</button>
        </div>
        <?php endif; ?>

        <div class="fia-section-header" style="margin-top:12px">Active Slow Zones</div>
        <div id="fiaSlowZoneList" class="fia-sz-list">
            <div class="fia-loading">Loading…</div>
        </div>

        <div class="fia-section-header" style="margin-top:12px">Infringement Reports</div>
        <div id="fiaInfractionList" class="fia-infraction-list">
            <div class="fia-loading">Loading…</div>
        </div>
    </div>

    <!-- ─── MESSAGES TAB ───────────────────────────────────────── -->
    <div id="fiaTabMessages" class="fia-tab-content" hidden>
        <?php if (fia_is_admin()): ?>
        <div class="fia-section-header">Send Message to Car</div>
        <div class="fia-form">
            <select id="msgDevice" class="fia-select">
                <option value="">Select car…</option>
            </select>
            <textarea id="msgText" class="fia-textarea" placeholder="Message (max 255 chars — car will see Yes/No buttons)" maxlength="255" rows="2"></textarea>
            <button class="fia-btn fia-btn-primary" onclick="fiaSendMessage()">📨 Send</button>
        </div>
        <?php endif; ?>

        <div class="fia-section-header" style="margin-top:12px">Message Log</div>
        <div id="fiaMessageList" class="fia-message-list">
            <div class="fia-loading">Loading…</div>
        </div>
    </div>

    <div class="fia-panel-footer">
        FIA Regional Rally Compliance v1.1 &nbsp;|&nbsp;
        <form method="POST" style="display:inline">
            <input type="hidden" name="fia_action" value="logout">
            <button type="submit" class="fia-logout-btn">Logout</button>
        </form>
    </div>
</div>

<!-- ═══════════════════════════════════════════════════════════════
     FIA CSS
     ═══════════════════════════════════════════════════════════════ -->
<style>
/* ── Variables ───────────────────────────────────────────────── */
:root {
    --fia-bg: #1a1a2e;
    --fia-bg2: #16213e;
    --fia-bg3: #0f3460;
    --fia-fg: #e0e0e0;
    --fia-fg2: #a0a0b0;
    --fia-accent: #e94560;
    --fia-green: #00b894;
    --fia-red: #d63031;
    --fia-yellow: #fdcb6e;
    --fia-blue: #0984e3;
    --fia-orange: #e17055;
    --fia-radius: 6px;
    --fia-panel-w: 340px;
}

/* ── SOS Banner ──────────────────────────────────────────────── */
.fia-sos-banner {
    position: fixed; top: 0; left: 0; right: 0; z-index: 10000;
    animation: fiaPulse 1s ease-in-out infinite;
}
.fia-sos-banner-inner {
    background: var(--fia-red); color: #fff; font-weight: 700;
    padding: 12px 20px; display: flex; align-items: center; gap: 12px;
    font-size: 15px; text-transform: uppercase; letter-spacing: 1px;
    box-shadow: 0 4px 20px rgba(214,48,49,.6);
}
.fia-sos-icon { font-size: 20px; }
.fia-sos-banner-inner span { flex: 1; }
.fia-sos-close { background: none; border: 2px solid #fff; color: #fff;
    border-radius: 4px; padding: 2px 8px; cursor: pointer; font-size: 14px; }

/* ── Red Flag Banner ─────────────────────────────────────────── */
.fia-redflag-banner {
    position: fixed; top: 0; left: 0; right: 0; z-index: 9999;
    background: var(--fia-accent); color: #fff; text-align: center;
    padding: 10px 20px; font-weight: 700; font-size: 14px;
    letter-spacing: 1px; box-shadow: 0 2px 12px rgba(233,69,96,.5);
}

/* ── Panel Toggle Button ─────────────────────────────────────── */
.fia-panel-toggle {
    position: fixed; bottom: 24px; right: 24px; z-index: 9000;
    background: var(--fia-bg3); color: #fff; border: 2px solid var(--fia-accent);
    border-radius: 30px; padding: 10px 18px; cursor: pointer;
    font-size: 14px; font-weight: 700; display: flex; align-items: center; gap: 8px;
    box-shadow: 0 4px 16px rgba(0,0,0,.4); transition: transform .15s;
}
.fia-panel-toggle:hover { transform: scale(1.05); }

/* ── Badge ───────────────────────────────────────────────────── */
.fia-badge {
    background: var(--fia-red); color: #fff; border-radius: 10px;
    padding: 1px 6px; font-size: 11px; font-weight: 700; min-width: 18px; text-align: center;
}

/* ── Panel ───────────────────────────────────────────────────── */
.fia-panel {
    position: fixed; right: 0; top: 0; bottom: 0; width: var(--fia-panel-w);
    background: var(--fia-bg); color: var(--fia-fg); z-index: 8500;
    display: flex; flex-direction: column; box-shadow: -4px 0 24px rgba(0,0,0,.5);
    font-family: 'Segoe UI', system-ui, sans-serif; font-size: 13px;
    overflow: hidden;
}
.fia-panel-header {
    background: var(--fia-bg2); padding: 14px 16px; border-bottom: 2px solid var(--fia-accent);
    display: flex; flex-wrap: wrap; align-items: center; gap: 8px;
}
.fia-panel-title { font-size: 15px; font-weight: 700; flex: 1; color: #fff; }
.fia-panel-user { font-size: 11px; color: var(--fia-fg2); }
.fia-panel-close { background: none; border: none; color: var(--fia-fg2); cursor: pointer; font-size: 18px; }
.fia-panel-close:hover { color: var(--fia-accent); }

/* ── Role Badge ──────────────────────────────────────────────── */
.fia-role-badge {
    display: inline-block; padding: 2px 7px; border-radius: 4px; font-size: 10px;
    font-weight: 700; text-transform: uppercase; letter-spacing: .5px; margin-left: 4px;
}
.fia-role-coc     { background: var(--fia-accent); color: #fff; }
.fia-role-admin   { background: var(--fia-blue);   color: #fff; }
.fia-role-viewer  { background: #555; color: #ccc; }

/* ── Tabs ────────────────────────────────────────────────────── */
.fia-tabs { display: flex; border-bottom: 1px solid #333; background: var(--fia-bg2); }
.fia-tab {
    flex: 1; padding: 9px 4px; background: none; border: none; color: var(--fia-fg2);
    cursor: pointer; font-size: 12px; font-weight: 600; border-bottom: 2px solid transparent;
    transition: color .15s, border-color .15s;
}
.fia-tab:hover { color: #fff; }
.fia-tab.active { color: var(--fia-accent); border-bottom-color: var(--fia-accent); }

/* ── Tab Content ─────────────────────────────────────────────── */
.fia-tab-content { flex: 1; overflow-y: auto; padding: 12px; }
.fia-tab-content.active { display: block; }
.fia-tab-content[hidden] { display: none; }

/* ── Section Header ──────────────────────────────────────────── */
.fia-section-header {
    font-size: 11px; font-weight: 700; color: var(--fia-fg2); text-transform: uppercase;
    letter-spacing: .8px; padding: 4px 0; border-bottom: 1px solid #333; margin-bottom: 8px;
}

/* ── Forms ───────────────────────────────────────────────────── */
.fia-form { display: flex; flex-direction: column; gap: 6px; margin-bottom: 10px; }
.fia-select, .fia-input, .fia-textarea {
    background: var(--fia-bg2); border: 1px solid #444; color: var(--fia-fg);
    border-radius: var(--fia-radius); padding: 7px 10px; font-size: 12px; width: 100%;
    box-sizing: border-box;
}
.fia-textarea { resize: vertical; min-height: 56px; }
.fia-coord-row { display: flex; gap: 6px; }
.fia-coord-row .fia-input { flex: 1; }

/* ── Buttons ─────────────────────────────────────────────────── */
.fia-btn {
    padding: 8px 14px; border: none; border-radius: var(--fia-radius); cursor: pointer;
    font-size: 12px; font-weight: 700; transition: opacity .15s;
}
.fia-btn:hover { opacity: .85; }
.fia-btn-primary { background: var(--fia-blue); color: #fff; }
.fia-btn-danger  { background: var(--fia-red);  color: #fff; }
.fia-btn-success { background: var(--fia-green); color: #fff; }
.fia-btn-sm { padding: 4px 8px; font-size: 11px; }

/* ── Vehicle List ────────────────────────────────────────────── */
.fia-vehicle-card {
    background: var(--fia-bg2); border-radius: var(--fia-radius); padding: 10px;
    margin-bottom: 8px; border-left: 4px solid #555; transition: border-color .3s;
}
.fia-vehicle-card.status-sos, .fia-vehicle-card.status-sos_fire, .fia-vehicle-card.status-sos_medical {
    border-left-color: var(--fia-red); animation: fiaPulse 1.5s ease-in-out infinite;
}
.fia-vehicle-card.status-ok, .fia-vehicle-card.status-ok_road_blocked, .fia-vehicle-card.status-ok_road_clear {
    border-left-color: var(--fia-green);
}
.fia-vehicle-card.status-inactive { border-left-color: var(--fia-yellow); opacity: .8; }
.fia-vehicle-top { display: flex; justify-content: space-between; align-items: center; margin-bottom: 4px; }
.fia-car-num { font-size: 16px; font-weight: 700; color: #fff; }
.fia-status-pill {
    font-size: 10px; font-weight: 700; padding: 2px 8px; border-radius: 10px; text-transform: uppercase;
}
.fia-status-pill.sos, .fia-status-pill.sos_fire, .fia-status-pill.sos_medical
    { background: var(--fia-red); color: #fff; }
.fia-status-pill.ok, .fia-status-pill.ok_road_clear
    { background: var(--fia-green); color: #000; }
.fia-status-pill.ok_road_blocked
    { background: var(--fia-orange); color: #fff; }
.fia-status-pill.inactive
    { background: var(--fia-yellow); color: #000; }
.fia-status-pill.unknown
    { background: #555; color: #ccc; }
.fia-vehicle-meta { font-size: 11px; color: var(--fia-fg2); }
.fia-vehicle-actions { margin-top: 6px; display: flex; gap: 6px; flex-wrap: wrap; }

/* ── Red Flag List ───────────────────────────────────────────── */
.fia-redflag-card {
    background: var(--fia-bg2); border-left: 4px solid var(--fia-accent);
    border-radius: var(--fia-radius); padding: 10px; margin-bottom: 8px;
}
.fia-redflag-card.cancelled { border-left-color: #555; opacity: .6; }
.fia-redflag-title { font-weight: 700; color: #fff; font-size: 13px; }
.fia-redflag-meta { font-size: 11px; color: var(--fia-fg2); margin: 4px 0; }
.fia-ack-row { display: flex; flex-wrap: wrap; gap: 4px; margin-top: 6px; }
.fia-ack-pill {
    font-size: 10px; padding: 2px 7px; border-radius: 10px;
    background: #333; color: var(--fia-fg2);
}
.fia-ack-pill.sent       { background: #6B7280; color: #fff; }
.fia-ack-pill.received   { background: var(--fia-blue);   color: #fff; }
.fia-ack-pill.showing    { background: var(--fia-orange);  color: #fff; }
.fia-ack-pill.confirmed  { background: var(--fia-green);   color: #000; }

/* ── Slow Zone List ──────────────────────────────────────────── */
.fia-sz-card {
    background: var(--fia-bg2); border-left: 4px solid var(--fia-yellow);
    border-radius: var(--fia-radius); padding: 8px 10px; margin-bottom: 6px;
    display: flex; justify-content: space-between; align-items: flex-start;
}
.fia-sz-info { font-size: 12px; }
.fia-sz-name { font-weight: 700; color: #fff; }
.fia-sz-meta { color: var(--fia-fg2); font-size: 11px; }
.fia-infraction-card {
    background: var(--fia-bg2); border-left: 4px solid var(--fia-orange);
    border-radius: var(--fia-radius); padding: 8px 10px; margin-bottom: 6px;
}
.fia-infraction-title { font-weight: 700; color: var(--fia-orange); }
.fia-infraction-meta  { font-size: 11px; color: var(--fia-fg2); margin-top: 2px; }

/* ── Message List ────────────────────────────────────────────── */
.fia-msg-card {
    background: var(--fia-bg2); border-radius: var(--fia-radius);
    padding: 8px 10px; margin-bottom: 6px; border-left: 4px solid var(--fia-blue);
}
.fia-msg-card.responded { border-left-color: var(--fia-green); }
.fia-msg-header { display: flex; justify-content: space-between; margin-bottom: 4px; }
.fia-msg-car  { font-weight: 700; color: #fff; }
.fia-msg-time { font-size: 10px; color: var(--fia-fg2); }
.fia-msg-text { font-size: 12px; }
.fia-msg-response {
    font-size: 11px; margin-top: 4px; padding: 3px 8px; display: inline-block;
    border-radius: 4px; font-weight: 700;
    background: var(--fia-green); color: #000;
}

/* ── Misc ────────────────────────────────────────────────────── */
.fia-loading { text-align: center; color: var(--fia-fg2); padding: 20px; }
.fia-info    { color: var(--fia-fg2); font-size: 12px; padding: 8px 0; }
.fia-panel-footer {
    border-top: 1px solid #333; padding: 10px 16px;
    font-size: 10px; color: var(--fia-fg2); background: var(--fia-bg2);
    display: flex; align-items: center; justify-content: space-between;
}
.fia-logout-btn {
    background: none; border: 1px solid #555; color: var(--fia-fg2);
    border-radius: 4px; padding: 3px 10px; cursor: pointer; font-size: 11px;
}
.fia-logout-btn:hover { border-color: var(--fia-accent); color: var(--fia-accent); }

/* ── Login Overlay ───────────────────────────────────────────── */
.fia-login-overlay {
    position: fixed; inset: 0; background: rgba(0,0,0,.85); z-index: 20000;
    display: flex; align-items: center; justify-content: center;
}
.fia-login-box {
    background: var(--fia-bg); border: 1px solid var(--fia-accent);
    border-radius: 10px; padding: 36px 32px; width: 320px; max-width: 94vw;
    box-shadow: 0 8px 40px rgba(0,0,0,.7);
}
.fia-login-logo   { text-align: center; font-size: 32px; margin-bottom: 6px; }
.fia-login-title  { text-align: center; font-size: 18px; font-weight: 700; color: #fff; }
.fia-login-subtitle { text-align: center; font-size: 12px; color: var(--fia-fg2); margin-bottom: 20px; }
.fia-login-error  { background: #d6303122; border: 1px solid var(--fia-red); color: var(--fia-red);
    border-radius: 4px; padding: 8px; margin-bottom: 12px; font-size: 12px; }
.fia-field        { margin-bottom: 12px; }
.fia-field label  { display: block; font-size: 11px; color: var(--fia-fg2); margin-bottom: 4px; font-weight: 600; }
.fia-login-btn {
    width: 100%; padding: 11px; background: var(--fia-accent); color: #fff;
    border: none; border-radius: var(--fia-radius); cursor: pointer;
    font-size: 14px; font-weight: 700; transition: opacity .15s;
}
.fia-login-btn:hover { opacity: .9; }
.fia-roles-hint { text-align: center; font-size: 10px; color: var(--fia-fg2); margin-top: 14px; }

/* ── Animations ──────────────────────────────────────────────── */
@keyframes fiaPulse {
    0%, 100% { opacity: 1; }
    50% { opacity: .7; }
}

/* ── Responsive ──────────────────────────────────────────────── */
@media (max-width: 400px) {
    .fia-panel { width: 100vw; }
    .fia-panel-toggle { bottom: 16px; right: 16px; }
}
</style>

<!-- ═══════════════════════════════════════════════════════════════
     FIA JAVASCRIPT
     ═══════════════════════════════════════════════════════════════ -->
<script>
// ── State ──────────────────────────────────────────────────────
const FIA = {
    eventId: 0,       // Will be set from the existing app's current event
    sections: [],
    devices: [],
    pollTimer: null,
    lastMsgCount: 0,
    lastSosDevices: [],
};

// ── Helpers ────────────────────────────────────────────────────
function fiaAjax(params, callback) {
    const qs = Object.entries(params).map(([k,v]) => encodeURIComponent(k)+'='+encodeURIComponent(v)).join('&');
    fetch('fia_ajax.php?' + qs, { credentials: 'same-origin' })
        .then(r => r.json()).then(callback)
        .catch(e => console.error('FIA AJAX error', e));
}

function fiaPost(params, callback) {
    fetch('fia_ajax.php', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: Object.entries(params).map(([k,v]) => encodeURIComponent(k)+'='+encodeURIComponent(v)).join('&')
    }).then(r => r.json()).then(callback)
      .catch(e => console.error('FIA POST error', e));
}

function fiaStatusLabel(s) {
    const map = {
        'unknown': 'Unknown', 'ok': 'OK', 'sos': 'SOS',
        'ok_road_blocked': 'OK — Blocked', 'ok_road_clear': 'OK — Clear',
        'sos_fire': 'SOS FIRE', 'sos_medical': 'SOS MEDICAL',
        'inactive': 'INACTIVE (60s+)'
    };
    return map[s] || s;
}

function fiaIsSos(s) { return s && (s === 'sos' || s.startsWith('sos_')); }

function fiaFormatTime(ts) {
    if (!ts) return '—';
    return new Date(ts.replace(' ', 'T')).toLocaleTimeString();
}

function fiaElapsed(secs) {
    if (!secs) return '';
    const m = Math.floor(secs/60), s = secs%60;
    return m ? `${m}m ${s}s` : `${s}s`;
}

// ── Panel Toggle ───────────────────────────────────────────────
function fiaPanelToggle() {
    const p = document.getElementById('fiaPanel');
    p.hidden = !p.hidden;
    if (!p.hidden) fiaRefreshAll();
}

// ── Tab Switch ─────────────────────────────────────────────────
function fiaTab(name) {
    ['safety','redflag','slowzone','messages'].forEach(t => {
        document.getElementById('fiaTab'+t.charAt(0).toUpperCase()+t.slice(1)).hidden = t !== name;
        document.getElementById('tab'+t.charAt(0).toUpperCase()+t.slice(1)).classList.toggle('active', t === name);
    });
    if (name === 'redflag')   fiaLoadRedFlags();
    if (name === 'slowzone')  { fiaLoadSlowZones(); fiaLoadInfractions(); }
    if (name === 'messages')  fiaLoadMessages();
}

// ── Safety / Vehicle Status ────────────────────────────────────
function fiaLoadSafetyStatus() {
    fiaAjax({ action: 'get_safety_status', event_id: FIA.eventId }, data => {
        if (!data.ok) return;
        FIA.devices = data.vehicles || [];
        fiaPopulateSelects();   // keep the Messages car list in sync

        const list = document.getElementById('fiaVehicleList');
        if (!FIA.devices.length) { list.innerHTML = '<div class="fia-info">No vehicles found.</div>'; return; }

        const sosCars = [], inactiveCars = [];

        list.innerHTML = FIA.devices.map(v => {
            const inactive = v.seconds_silent > 60;
            let statusClass = inactive ? 'inactive' : (v.safety_status || 'unknown');
            if (fiaIsSos(v.safety_status)) sosCars.push(v);
            if (inactive) inactiveCars.push(v);

            const speedText = v.last_speed != null ? `${parseFloat(v.last_speed).toFixed(1)} kph` : '—';
            const lastSeen  = v.seconds_silent != null ? fiaElapsed(v.seconds_silent) + ' ago' : 'never';

            return `<div class="fia-vehicle-card status-${statusClass}">
                <div class="fia-vehicle-top">
                    <span class="fia-car-num">#${v.car_number || v.id}</span>
                    <span class="fia-status-pill ${statusClass}">${fiaStatusLabel(inactive ? 'inactive' : v.safety_status)}</span>
                </div>
                <div class="fia-vehicle-meta">
                    ${v.driver_name || ''} &nbsp;|&nbsp; ${speedText} &nbsp;|&nbsp; Last: ${lastSeen}
                </div>
                <div class="fia-vehicle-actions">
                    ${fiaIsSos(v.safety_status) ? `<button class="fia-btn fia-btn-success fia-btn-sm" onclick="fiaAckSos(${v.id})">✔ Acknowledge SOS</button>` : ''}
                    <button class="fia-btn fia-btn-sm" style="background:#333" onclick="fiaSendMsgQuick(${v.id},'#${v.car_number}')">📨 Msg</button>
                </div>
            </div>`;
        }).join('');

        // SOS Banner
        const banner = document.getElementById('fiaSosBanner');
        const bannerText = document.getElementById('fiaSosBannerText');
        if (sosCars.length) {
            bannerText.textContent = 'SOS ALERT — Car #' + sosCars.map(c=>c.car_number).join(', #') + ' — Action required!';
            banner.hidden = false;
        }

        // Inactivity Badge
        const badge = document.getElementById('fiaBadge');
        const alertCount = sosCars.length + inactiveCars.length;
        badge.hidden = !alertCount;
        badge.textContent = alertCount;
    });
}

function fiaAckSos(deviceId) {
    fiaPost({ action: 'set_vehicle_status', device_id: deviceId, status: 'ok' }, d => {
        if (d.ok) fiaLoadSafetyStatus();
        else alert('Error: ' + d.error);
    });
}

function fiaSendMsgQuick(deviceId, label) {
    fiaTab('messages');
    const sel = document.getElementById('msgDevice');
    sel.value = deviceId;
}

// ── Red Flags ──────────────────────────────────────────────────
function fiaLoadRedFlags() {
    fiaAjax({ action: 'get_red_flags', event_id: FIA.eventId }, data => {
        const list = document.getElementById('fiaRedFlagList');
        const rfBanner = document.getElementById('fiaRedFlagBanner');
        const rfBannerText = document.getElementById('fiaRedFlagBannerText');
        if (!data.ok) { list.innerHTML = '<div class="fia-info">Error loading red flags.</div>'; return; }

        const flags = data.flags || [];
        const activeFlags = flags.filter(f => f.active == 1);

        if (activeFlags.length) {
            rfBannerText.textContent = activeFlags.map(f => f.distance_km != null ? `${f.section_name} (${parseFloat(f.distance_km).toFixed(1)} km)` : f.section_name).join(', ');
            rfBanner.hidden = false;
        } else {
            rfBanner.hidden = true;
        }

        if (!flags.length) { list.innerHTML = '<div class="fia-info">No red flags issued.</div>'; return; }

        list.innerHTML = flags.map(f => {
            const acks = f.acks || [];
            const ackHtml = acks.map(a => {
                // FIA 2.4.3: show which cars were sent the flag, received it and acknowledged it
                const st = a.delivery || 'sent';
                const cls = st === 'acknowledged' ? 'confirmed' : (st === 'received' ? 'received' : 'sent');
                const when = st === 'acknowledged' ? a.acknowledged_at : (st === 'received' ? a.received_at : a.sent_at);
                return `<span class="fia-ack-pill ${cls}" title="${(a.driver_name || ('Device ' + a.device_id))} - ${st}${when ? ' at ' + when : ''}">#${a.car_number} ${st}</span>`;
            }).join('');

            const cancelBtn = (f.active == 1 && <?= $fia_role === 'coc' ? 'true' : 'false' ?>) ?
                `<button class="fia-btn fia-btn-sm" style="background:#555;margin-top:6px" onclick="fiaCancelRedFlag(${f.id})">Cancel Flag</button>` : '';

            return `<div class="fia-redflag-card ${f.active==1?'':'cancelled'}">
                <div class="fia-redflag-title">🚩 ${f.section_name}${f.distance_km != null ? ' — ' + parseFloat(f.distance_km).toFixed(1) + ' km' : ''}</div>
                <div class="fia-redflag-meta">
                    By: ${f.issued_by_name} at ${fiaFormatTime(f.issued_at)}
                    ${f.active!=1 ? ' — <em>Cancelled</em>' : ''}
                </div>
                <div class="fia-ack-row">${ackHtml || '<span style="font-size:11px;color:#777">No acks yet</span>'}</div>
                ${cancelBtn}
            </div>`;
        }).join('');
    });
}

function fiaIssueRedFlag() {
    const section = document.getElementById('rfSection').value;
    const dist    = document.getElementById('rfDistance').value || 999;
    if (!section) { alert('Select a stage first'); return; }
    if (!confirm('Issue RED FLAG for this stage?')) return;
    fiaPost({ action: 'issue_red_flag', event_id: FIA.eventId, section_id: section, distance_km: dist }, d => {
        if (d.ok) {
            const beyond = (d.not_sent_beyond_distance || []).length;
            alert(`Red Flag issued. Sent to ${d.vehicles_notified} car(s) on the stage before ${dist == 999 ? 'the finish' : dist + ' km'}.` +
                  (beyond ? `\n${beyond} car(s) already past that point were not sent it.` : '') +
                  (d.vehicles_notified === 0 ? '\nNo cars are currently on this stage.' : ''));
            fiaLoadRedFlags();
        }
        else alert('Error: ' + d.error);
    });
}

function fiaCancelRedFlag(flagId) {
    if (!confirm('Cancel this red flag?')) return;
    fiaPost({ action: 'cancel_red_flag', red_flag_id: flagId }, d => {
        if (d.ok) fiaLoadRedFlags();
        else alert('Error: ' + d.error);
    });
}

// ── Slow Zones ─────────────────────────────────────────────────
function fiaLoadSlowZones() {
    fiaAjax({ action: 'get_slow_zones', event_id: FIA.eventId }, data => {
        const list = document.getElementById('fiaSlowZoneList');
        if (!data.ok || !data.zones.length) { list.innerHTML = '<div class="fia-info">No slow zones configured.</div>'; return; }
        list.innerHTML = data.zones.map(z => `
            <div class="fia-sz-card">
                <div class="fia-sz-info">
                    <div class="fia-sz-name">${z.name}</div>
                    <div class="fia-sz-meta">${z.section_name} — Limit: ${z.speed_limit_kph} kph</div>
                </div>
                <?php if (fia_is_admin()): ?>
                <button class="fia-btn fia-btn-sm" style="background:#c0392b" onclick="fiaDeleteSz(${z.id})">✕</button>
                <?php endif; ?>
            </div>`
        ).join('');
    });
}

function fiaLoadInfractions() {
    fiaAjax({ action: 'get_infractions', event_id: FIA.eventId }, data => {
        const list = document.getElementById('fiaInfractionList');
        if (!data.ok || !data.infractions.length) { list.innerHTML = '<div class="fia-info">No infringements recorded.</div>'; return; }
        list.innerHTML = data.infractions.map(i => `
            <div class="fia-infraction-card">
                <div class="fia-infraction-title">⚠ Car #${i.car_number} — ${i.zone_name}</div>
                <div class="fia-infraction-meta">
                    Max: ${parseFloat(i.max_speed_kph).toFixed(1)} kph (limit ${i.speed_limit_kph} kph)
                    &nbsp;|&nbsp; Overspeeding: ${i.time_overspeeding_sec}s
                    &nbsp;|&nbsp; ${fiaFormatTime(i.entry_time)}
                </div>
            </div>`
        ).join('');
    });
}

function fiaSaveSlowZone() {
    const params = {
        action: 'save_slow_zone',
        event_id: FIA.eventId,
        section_id: document.getElementById('szSection').value,
        name: document.getElementById('szName').value,
        entry_lat: document.getElementById('szEntryLat').value,
        entry_lon: document.getElementById('szEntryLon').value,
        exit_lat: document.getElementById('szExitLat').value,
        exit_lon: document.getElementById('szExitLon').value,
        speed_limit_kph: document.getElementById('szLimit').value || 50,
    };
    if (!params.section_id || !params.name || !params.entry_lat || !params.exit_lat) {
        alert('Fill in stage, name and all coordinates'); return;
    }
    fiaPost(params, d => {
        if (d.ok) { alert('Slow zone saved!'); fiaLoadSlowZones(); }
        else alert('Error: ' + d.error);
    });
}

function fiaDeleteSz(id) {
    if (!confirm('Remove this slow zone?')) return;
    fiaPost({ action: 'delete_slow_zone', id }, d => { if (d.ok) fiaLoadSlowZones(); });
}

// ── Messages ───────────────────────────────────────────────────
function fiaLoadMessages() {
    fiaAjax({ action: 'get_messages', event_id: FIA.eventId }, data => {
        const list = document.getElementById('fiaMessageList');
        if (!data.ok || !data.messages.length) { list.innerHTML = '<div class="fia-info">No messages.</div>'; return; }
        list.innerHTML = data.messages.map(m => `
            <div class="fia-msg-card ${m.responded_at ? 'responded' : ''}">
                <div class="fia-msg-header">
                    <span class="fia-msg-car">#${m.car_number} ${m.driver_name||''}</span>
                    <span class="fia-msg-time">${fiaFormatTime(m.sent_at)}</span>
                </div>
                <div class="fia-msg-text">${m.message}</div>
                ${m.response ? `<span class="fia-msg-response">↩ ${m.response.toUpperCase()}</span>` : ''}
                ${m.delivered_at ? `<div style="font-size:10px;color:#666;margin-top:4px">Delivered ${fiaFormatTime(m.delivered_at)}</div>` : ''}
            </div>`
        ).join('');
    });
}

function fiaSendMessage() {
    const device = document.getElementById('msgDevice').value;
    const msg    = document.getElementById('msgText').value.trim();
    if (!device) { alert('Select a car'); return; }
    if (!msg)    { alert('Enter a message'); return; }
    fiaPost({ action: 'send_message', event_id: FIA.eventId, device_id: device, message: msg }, d => {
        if (d.ok) { document.getElementById('msgText').value = ''; fiaLoadMessages(); }
        else alert('Error: ' + d.error);
    });
}

// ── Populate selects from loaded data ─────────────────────────
function fiaPopulateSelects() {
    // Sections
    const secOpts = FIA.sections.map(s => `<option value="${s.id}">${s.section_code||s.id}: ${s.section_name}</option>`).join('');
    ['rfSection','szSection'].forEach(id => {
        const el = document.getElementById(id);
        if (el) el.innerHTML = '<option value="">Select stage…</option>' + secOpts;
    });

    // Devices
    const devOpts = FIA.devices.map(d => `<option value="${d.id}">#${d.car_number} ${d.driver_name||''}</option>`).join('');
    const msgDev = document.getElementById('msgDevice');
    if (msgDev) msgDev.innerHTML = '<option value="">Select car…</option>' + devOpts;
}

// ── Current event + its stages ────────────────────────────────
function fiaCurrentEventId() {
    const sel = document.getElementById('eventSelector');
    if (sel && sel.value) return parseInt(sel.value, 10) || 0;
    if (typeof currentEventId !== 'undefined' && currentEventId) return parseInt(currentEventId, 10) || 0;
    if (typeof window.selectedEventId !== 'undefined') return parseInt(window.selectedEventId, 10) || 0;
    return 0;
}

function fiaLoadSections() {
    FIA.eventId = fiaCurrentEventId();
    if (!FIA.eventId) { FIA.sections = []; fiaPopulateSelects(); return; }
    fetch('api_sections.php?event_id=' + encodeURIComponent(FIA.eventId), { credentials: 'same-origin' })
        .then(r => r.json())
        .then(d => { FIA.sections = Array.isArray(d) ? d : []; fiaPopulateSelects(); })
        .catch(err => console.error('FIA: could not load stages', err));
}

// ── Refresh All ────────────────────────────────────────────────
function fiaRefreshAll() {
    fiaLoadSafetyStatus();
    // Refresh whichever tab is active
    if (!document.getElementById('fiaTabRedflag').hidden)  fiaLoadRedFlags();
    if (!document.getElementById('fiaTabSlowzone').hidden) { fiaLoadSlowZones(); fiaLoadInfractions(); }
    if (!document.getElementById('fiaTabMessages').hidden) fiaLoadMessages();
}

// ── Bootstrap ─────────────────────────────────────────────────
document.addEventListener('DOMContentLoaded', () => {
    // Load the stages for the event chosen in the dashboard's event selector,
    // and reload them whenever that selection changes.
    fiaLoadSections();
    const evSel = document.getElementById('eventSelector');
    if (evSel) evSel.addEventListener('change', () => { fiaLoadSections(); fiaRefreshAll(); });

    // Auto-poll every 15 seconds
    FIA.pollTimer = setInterval(() => {
        if (!document.getElementById('fiaPanel').hidden) fiaRefreshAll();
        // Always check SOS even when panel is closed
        fiaAjax({ action: 'get_safety_status', event_id: FIA.eventId }, data => {
            if (!data.ok) return;
            const sosCars = (data.vehicles||[]).filter(v => v.safety_status && v.safety_status.startsWith('sos'));
            const badge = document.getElementById('fiaBadge');
            if (sosCars.length) {
                badge.hidden = false;
                badge.textContent = sosCars.length;
                // Show banner even if panel is closed
                document.getElementById('fiaSosBanner').hidden = false;
                document.getElementById('fiaSosBannerText').textContent =
                    'SOS ALERT — Car #' + sosCars.map(c=>c.car_number).join(', #') + ' — Action required!';
            }
        });
    }, 15000);
});
</script>
