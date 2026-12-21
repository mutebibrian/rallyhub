/**
 * car_link.js — the car's live link to Race Control (used by driver_panel.php and the driver
 * view of rally_hub_live.php).
 *
 * Polls car_api.php every 4 s and shows, full screen with an alarm:
 *   - RED FLAG (until the crew acknowledges)                        FIA 2.4.3
 *   - car-to-car warnings: a car stopped / SOS / crash / danger up to 500 m AHEAD,
 *     or a car up to 500 m BEHIND asking to overtake (rh_car2car.php)
 *   - messages from Race Control with YES / NO answer                FIA 2.4.5
 * Sends the phone's position with each poll so cars without a tracker are counted too.
 *
 *   RHCarLink.start({ device: () => ({device_id: 7}) | ({car: '12'}) | null,
 *                     pos:    () => [lat, lng] | null });
 */
(function () {
  var CSS = "\
#rfOverlay{position:fixed;inset:0;z-index:2000;background:#C62828;color:#fff;display:none;flex-direction:column;align-items:center;justify-content:center;gap:18px;padding:24px;text-align:center;animation:rfPulse 1s infinite}\
#rfOverlay.show{display:flex}\
@keyframes rfPulse{0%,100%{background:#C62828}50%{background:#8E0000}}\
#rfOverlay .rf-flag{font-size:clamp(4rem,22vw,8rem);line-height:1}\
#rfOverlay .rf-title,#cwOverlay .cw-title{font-family:'Barlow Condensed',sans-serif;font-weight:900;font-size:clamp(2.6rem,12vw,4.5rem);letter-spacing:.06em;line-height:1}\
#rfOverlay .rf-sub{font-family:'Barlow',sans-serif;font-size:1.1rem;opacity:.95;max-width:420px}\
#rfOverlay button,#cwOverlay button{margin-top:10px;background:#fff;color:#C62828;border:0;border-radius:14px;padding:18px 34px;font-family:'Barlow Condensed',sans-serif;font-weight:900;font-size:1.5rem;letter-spacing:.06em;text-transform:uppercase;box-shadow:0 8px 24px rgba(0,0,0,.3)}\
#cwOverlay{position:fixed;inset:0;z-index:1900;color:#111318;display:none;flex-direction:column;align-items:center;justify-content:center;gap:16px;padding:24px;text-align:center;background:#F2C200;animation:cwPulse .8s infinite}\
#cwOverlay.show{display:flex}\
#cwOverlay.pass{background:#1565C0;color:#fff;animation:cwPass .8s infinite}\
@keyframes cwPulse{0%,100%{background:#F2C200}50%{background:#FF8F00}}\
@keyframes cwPass{0%,100%{background:#1565C0}50%{background:#0D3C78}}\
#cwOverlay .cw-icon{font-size:clamp(3.5rem,20vw,7rem);line-height:1}\
#cwOverlay .cw-sub{font-family:'Barlow Condensed',sans-serif;font-weight:800;font-size:clamp(1.4rem,6.5vw,2.2rem);max-width:520px;line-height:1.15}\
#cwOverlay .cw-m{font-family:'Barlow Condensed',sans-serif;font-weight:900;font-size:clamp(3rem,16vw,6rem);line-height:1}\
#cwOverlay button{color:#111318}\
#rcMsg{position:fixed;left:10px;right:10px;bottom:12px;z-index:1500;background:#fff;color:#111318;border-radius:16px;border:3px solid #1565C0;box-shadow:0 12px 32px rgba(0,0,0,.3);padding:16px;display:none}\
#rcMsg.show{display:block}\
#rcMsg .k{font-family:'Barlow Condensed',sans-serif;font-weight:800;font-size:.85rem;letter-spacing:.1em;text-transform:uppercase;color:#1565C0}\
#rcMsg .t{font-family:'Barlow',sans-serif;font-size:1.25rem;font-weight:700;margin:6px 0 14px}\
#rcMsg .b{display:flex;gap:10px}\
#rcMsg .b button{flex:1;border:0;border-radius:12px;padding:16px;font-family:'Barlow Condensed',sans-serif;font-weight:900;font-size:1.3rem;letter-spacing:.05em;color:#fff}";

  var HTML = '\
<div id="rfOverlay" role="alertdialog" aria-live="assertive">\
  <div class="rf-flag">&#x1F6A9;</div><div class="rf-title">RED FLAG</div>\
  <div class="rf-sub" id="rfText">Slow down and proceed with caution to the stage finish.</div>\
  <button id="rfAck">Acknowledge</button></div>\
<div id="cwOverlay" role="alertdialog" aria-live="assertive">\
  <div class="cw-icon" id="cwIcon">&#x26A0;</div><div class="cw-title" id="cwTitle">SLOW DOWN</div>\
  <div class="cw-m" id="cwM"></div><div class="cw-sub" id="cwText"></div>\
  <button id="cwAck">OK, seen</button></div>\
<div id="rcMsg" role="dialog" aria-live="polite">\
  <div class="k">Message from Race Control</div><div class="t" id="rcText"></div>\
  <div class="b"><button id="rcYes" style="background:#2E7D32">YES</button><button id="rcNo" style="background:#C62828">NO</button></div></div>';

  var cfg, shownFlag = null, shownMsg = null, shownWarn = null, siren = null, ctx = null, timer = null;
  function $(id) { return document.getElementById(id); }

  function sirenOn(kind) {
    if (siren) return;
    try {
      ctx = ctx || new (window.AudioContext || window.webkitAudioContext)();
      if (ctx.state === 'suspended') ctx.resume();
      var o = ctx.createOscillator(), g = ctx.createGain(); o.type = 'square'; g.gain.value = 0.25;
      o.connect(g); g.connect(ctx.destination); o.start();
      var hi = kind === 'pass' ? 880 : 1000, lo = kind === 'pass' ? 660 : 600;
      siren = setInterval(function () { o.frequency.setValueAtTime(o.frequency.value > (hi + lo) / 2 ? lo : hi, ctx.currentTime); }, kind === 'pass' ? 300 : 450);
      siren.osc = o;
    } catch (e) {}
    if (navigator.vibrate) navigator.vibrate([600, 300, 600, 300, 600, 300, 600]);
  }
  function sirenOff() { if (siren) { clearInterval(siren); try { siren.osc.stop(); } catch (e) {} siren = null; } }
  // browsers only allow sound after a tap: unlock audio on the first touch
  function unlock() { try { ctx = ctx || new (window.AudioContext || window.webkitAudioContext)(); ctx.resume(); } catch (e) {} }
  document.addEventListener('touchstart', unlock, { once: true, passive: true });
  document.addEventListener('click', unlock, { once: true });

  function ident() { var d = cfg.device && cfg.device(); return d && (d.device_id || d.car) ? d : null; }
  function qs(o) { return Object.keys(o).map(function (k) { return encodeURIComponent(k) + '=' + encodeURIComponent(o[k]); }).join('&'); }
  function post(data) {
    var id = ident(); if (!id) return Promise.resolve();
    var f = new FormData(), k; for (k in id) f.append(k, id[k]); for (k in data) f.append(k, data[k]);
    return fetch('car_api.php', { method: 'POST', body: f, credentials: 'same-origin' });
  }

  function render(d) {
    var f = (d.red_flags || [])[0];
    if (f) {
      shownFlag = f.red_flag_id;
      $('rfText').textContent = (f.stage ? f.stage + ' ' : '') + (f.stage_name || '') + ' — slow down, proceed with caution to the stage finish.';
      $('rfOverlay').classList.add('show');
    } else { $('rfOverlay').classList.remove('show'); shownFlag = null; }

    var w = (d.car_warnings || [])[0], cw = $('cwOverlay');
    if (w && !f) {
      shownWarn = w.warning_id;
      var pass = w.kind === 'overtake';
      cw.classList.toggle('pass', pass);
      $('cwIcon').innerHTML = pass ? '&#x23E9;' : (w.kind === 'sos' ? '&#x1F198;' : '&#x26A0;');
      $('cwTitle').textContent = pass ? 'LET IT PASS' : 'SLOW DOWN';
      $('cwM').textContent = (w.distance_m != null ? w.distance_m + ' m' : '');
      $('cwText').textContent = w.message;
      cw.classList.add('show');
    } else { cw.classList.remove('show'); shownWarn = null; }

    if (f || w) sirenOn(f ? 'flag' : (w.kind === 'overtake' ? 'pass' : 'warn')); else sirenOff();

    var m = (d.messages || [])[0], box = $('rcMsg');
    if (m) { shownMsg = m.message_id; $('rcText').textContent = m.message; box.classList.add('show'); }
    else { box.classList.remove('show'); shownMsg = null; }
    if (cfg.onData) try { cfg.onData(d); } catch (e) {}
  }

  function poll() {
    var id = ident(); if (!id) return;
    var q = Object.assign({ action: 'poll' }, id), p = cfg.pos && cfg.pos();
    if (p && p[0] && p[1]) { q.lat = (+p[0]).toFixed(6); q.lng = (+p[1]).toFixed(6); }
    fetch('car_api.php?' + qs(q), { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(function (d) { if (d && d.ok) render(d); })
      .catch(function () {});
  }

  window.RHCarLink = {
    start: function (c) {
      cfg = c || {};
      if (!$('rfOverlay')) {
        var st = document.createElement('style'); st.textContent = CSS; document.head.appendChild(st);
        var wrap = document.createElement('div'); wrap.innerHTML = HTML; document.body.appendChild(wrap);
      }
      $('rfAck').onclick = function () {
        if (!shownFlag) return;
        post({ action: 'ack_flag', red_flag_id: shownFlag }).then(function () { $('rfOverlay').classList.remove('show'); sirenOff(); shownFlag = null; poll(); });
      };
      $('cwAck').onclick = function () {
        if (!shownWarn) return;
        post({ action: 'ack_warning', warning_id: shownWarn }).then(function () { $('cwOverlay').classList.remove('show'); sirenOff(); shownWarn = null; poll(); });
      };
      function reply(ans) {
        if (!shownMsg) return;
        post({ action: 'reply', message_id: shownMsg, response: ans }).then(function () { $('rcMsg').classList.remove('show'); shownMsg = null; poll(); });
      }
      $('rcYes').onclick = function () { reply('yes'); };
      $('rcNo').onclick = function () { reply('no'); };
      if (timer) clearInterval(timer);
      poll(); timer = setInterval(poll, 4000);
    },
    poll: function () { poll(); },
    stop: function () { if (timer) clearInterval(timer); timer = null; sirenOff(); }
  };
})();
