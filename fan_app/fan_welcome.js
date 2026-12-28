/*
 * Welcome screen and fan packages on fan.rally-hub.app (loaded by fan_app.js).
 *   1. after the splash: a welcome screen (once per device, until the fan starts a free trial or subscribes)
 *   2. packages: Per Rally 2,000/=, Monthly 5,000/=, Yearly 20,000/= with their benefits
 *   3. subscribe: name + mobile-money number → api/fan_pay.php
 *   4. done → the main page
 * window.RHFan: member() → true while a package is active; open() shows the packages again;
 * the page gets a "rhfan:member" event when a package becomes active.
 */
(function () {
  'use strict';
  var me = document.currentScript && document.currentScript.src;
  var BASE = me ? me.replace(/[^\/?#]*([?#].*)?$/, '') : 'https://tracking.rally-hub.app/fan_app/';
  var API = BASE.replace(/fan_app\/$/, '') + 'api/fan_pay.php';
  var LOGO = BASE + 'rallyhub-logo.png?v=1';
  var KCB_LOGO = BASE + 'kcb-logo.png?v=1';
  var EVENT_ID = 15;                       // featured event (fan_event.js) for the Per Rally package
  var EVENT_NAME = 'Boxing Day Champions Sprint 2026';
  var TRIAL_DAYS = 10;                      // free trial length (server: FP_TRIAL_DAYS)
  function eatStamp(d) {                     // Date → 'YYYY-MM-DD HH:MM:SS' in EAT (UTC+3)
    var e = new Date(d.getTime() + 3 * 3600e3); return e.toISOString().slice(0, 19).replace('T', ' ');
  }
  function trialUsed() { return !!ls.get('rhFanTrialUsed') || !!(state.member && state.member.trial); }
  function trialEnded() { return !!(state.member && state.member.trial && !isMember()); }
  function daysLeft() { if (!state.member || !state.member.expires) return 0; return Math.max(0, Math.ceil((new Date(String(state.member.expires).replace(' ', 'T') + '+03:00') - new Date()) / 864e5)); }

  var ls = {get: function (k) { try { return localStorage.getItem(k); } catch (e) { return null; } },
            set: function (k, v) { try { localStorage.setItem(k, v); } catch (e) {} }};
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]; }); }
  function ugx(n) { return Number(n).toLocaleString('en-US') + '/='; }
  function fmtDate(s) { var d = new Date(String(s).replace(' ', 'T') + '+03:00'); return isNaN(d) ? s : d.toLocaleDateString('en-GB', {day: 'numeric', month: 'long', year: 'numeric'}); }

  var METHOD_KEYS = ['kcb'];   // payments: KCB Pay only
  function methods() { return state.methods || {kcb: {name: 'KCB Pay', color: '#0b7a3e', ink: '#fff'}}; }
  // Inside the App Store / Play Store app the packages are not offered: Apple and Google only allow
  // their own in-app purchase for digital subscriptions, so the app shows the free features only.
  var IN_APP = !!window.RHNative || /RallyHubFanApp\//.test(navigator.userAgent || '');
  var state = {plans: null, methods: null, free: [], test: false, member: null};
  try { state.member = JSON.parse(ls.get('rhFanMember') || 'null'); } catch (e) {}
  function isMember() { return !!(state.member && state.member.expires && new Date(String(state.member.expires).replace(' ', 'T') + '+03:00') > new Date()); }

  // Everyone goes through the new sign-up steps once (welcome -> packages -> free trial with name + phone),
  // also fans who skipped the welcome or started a trial before names and numbers were asked.
  // Fans with a paid package are left alone. Bump FLOW to send everyone through again.
  var FLOW = '2';
  if (ls.get('rhFanFlow') !== FLOW) {
    var paidMember = isMember() && !state.member.trial && !state.member.test;
    if (!paidMember) {
      ['rhFanWelcomeDone', 'rhFanMember', 'rhFanTrialUsed', 'rhFanTrialEndSeen', 'rhFanTrialBar', 'rhFanToken', 'rhFanPending'].forEach(function (k) { try { localStorage.removeItem(k); } catch (e) {} });
      state.member = null;   // the same number gets the same trial back when it is entered again
    }
    ls.set('rhFanFlow', FLOW);
  }

  // ── Styles ──
  var css = '' +
    '#rhW{position:fixed;inset:0;z-index:2147482900;background:#f4f6fa;color:#0f172a;font:15px/1.45 Inter,system-ui,-apple-system,Segoe UI,Roboto,sans-serif;overflow-y:auto;-webkit-overflow-scrolling:touch;opacity:0;transition:opacity .35s}' +
    '#rhW.on{opacity:1}#rhW *{box-sizing:border-box}' +
    '#rhW .w{max-width:1040px;margin:0 auto;padding:28px 16px 40px;min-height:100%;display:flex;flex-direction:column}' +
    '#rhW .top{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:18px}' +
    '#rhW .top img{height:42px;width:auto}' +
    '#rhW .skip{background:none;border:0;color:#475569;font-weight:600;font-size:14px;cursor:pointer;padding:8px 4px;text-decoration:underline;text-underline-offset:3px}' +
    '#rhW .flag{height:8px;border-radius:4px;background:repeating-conic-gradient(#111 0 25%,#fff 0 50%) 0 0/8px 8px;margin:6px 0 22px;opacity:.85}' +
    '#rhW h1{font-weight:900;font-size:clamp(1.7rem,5vw,2.6rem);line-height:1.1;margin:0 0 8px;letter-spacing:-.4px}' +
    '#rhW h1:focus,#rhW h2:focus{outline:none}#rhW h1 em{font-style:normal;color:#e10600}' +
    '#rhW .lead{color:#475569;margin:0 0 22px;max-width:640px}' +
    '#rhW .ev{display:flex;align-items:center;gap:12px;background:#fff;border:1px solid #e2e8f0;border-radius:14px;padding:12px 14px;margin:0 0 22px;max-width:640px}' +
    '#rhW .ev i{flex:0 0 40px;height:40px;border-radius:11px;display:grid;place-items:center;background:linear-gradient(135deg,#e10600,#ff7a3d);color:#fff;font-style:normal;font-weight:900}' +
    '#rhW .ev b{display:block}#rhW .ev small{color:#64748b}' +
    '#rhW .free{list-style:none;padding:0;margin:0 0 26px;display:grid;gap:8px;max-width:640px}' +
    '#rhW .free li{display:flex;gap:10px;align-items:flex-start}#rhW .free li::before{content:"";flex:0 0 18px;height:18px;margin-top:2px;border-radius:50%;background:#16a34a url("data:image/svg+xml,%3Csvg xmlns=%27http://www.w3.org/2000/svg%27 viewBox=%270 0 24 24%27 fill=%27none%27 stroke=%27white%27 stroke-width=%273.5%27%3E%3Cpath d=%27M5 12l5 5L19 7%27/%3E%3C/svg%3E") center/11px no-repeat}' +
    '#rhW .btns{display:flex;gap:10px;flex-wrap:wrap;margin-top:auto;padding-top:8px}' +
    '#rhW .pri{background:#e10600;color:#fff;border:0;border-radius:12px;padding:14px 22px;font-weight:800;font-size:16px;cursor:pointer;min-height:48px}' +
    '#rhW .pri:disabled{opacity:.6;cursor:wait}' +
    '#rhW .sec{background:#fff;color:#0f172a;border:1px solid #cbd5e1;border-radius:12px;padding:14px 22px;font-weight:700;font-size:16px;cursor:pointer;min-height:48px}' +
    '#rhW .plans{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px;margin:0 0 18px}' +
    '@media (max-width:820px){#rhW .plans{grid-template-columns:1fr}}' +
    '#rhW .plan{position:relative;background:#fff;border:1px solid #e2e8f0;border-radius:18px;padding:20px 18px 18px;display:flex;flex-direction:column}' +
    '#rhW .plan.hi{border:2px solid #e10600;box-shadow:0 14px 34px -18px rgba(225,6,0,.55)}' +
    '#rhW .badge{position:absolute;top:-11px;left:18px;background:#e10600;color:#fff;font-weight:800;font-size:11px;line-height:1;letter-spacing:.6px;text-transform:uppercase;padding:6px 10px;border-radius:999px}' +
    '#rhW .plan.best .badge{background:#0f172a}' +
    '#rhW .plan h3{margin:4px 0 2px;font-weight:800;font-size:18px}' +
    '#rhW .price{font-weight:900;font-size:30px;line-height:1.1;margin:4px 0 0}#rhW .price small{font-weight:600;font-size:14px;color:#64748b}' +
    '#rhW .plan ul{list-style:none;padding:0;margin:14px 0 18px;display:grid;gap:9px;flex:1}' +
    '#rhW .plan li{display:flex;gap:9px;align-items:flex-start;font-size:14px}#rhW .plan li::before{content:"";flex:0 0 18px;height:18px;margin-top:1px;border-radius:50%;background:#e10600 url("data:image/svg+xml,%3Csvg xmlns=%27http://www.w3.org/2000/svg%27 viewBox=%270 0 24 24%27 fill=%27none%27 stroke=%27white%27 stroke-width=%273.5%27%3E%3Cpath d=%27M5 12l5 5L19 7%27/%3E%3C/svg%3E") center/11px no-repeat}' +
    '#rhW .plan .pri{width:100%}' +
    '#rhW .note{color:#64748b;font-size:13px;margin:0}' +
    '#rhW .test{background:#fff7e6;border:1px solid #fcd34d;color:#92400e;border-radius:10px;padding:10px 12px;font-size:13px;margin:0 0 16px}' +
    '#rhW form{background:#fff;border:1px solid #e2e8f0;border-radius:18px;padding:20px 18px;max-width:520px;width:100%}' +
    '#rhW .sum{display:flex;justify-content:space-between;align-items:center;gap:10px;padding:0 0 14px;margin:0 0 14px;border-bottom:1px solid #e2e8f0}' +
    '#rhW .sum b{font-size:17px}#rhW .sum span{font-weight:900;font-size:22px}' +
    '#rhW label{display:block;font-weight:700;font-size:14px;margin:0 0 6px}' +
    '#rhW input{width:100%;font-size:16px;font-family:inherit;padding:13px 12px;border:1px solid #cbd5e1;border-radius:10px;margin:0 0 14px;background:#fff;color:#0f172a}' +
    '#rhW input:focus{outline:2px solid #1d4ed8;outline-offset:1px;border-color:#1d4ed8}' +
    '#rhW .net{font-size:13px;color:#475569;margin:-8px 0 14px;min-height:18px}' +
    '#rhW .wh{position:relative;overflow:hidden;border-radius:22px;padding:22px 20px 18px;margin:0 0 24px;color:#fff;background:radial-gradient(120% 140% at 100% 0,#e10600 0,#7a0a0a 38%,#0f172a 75%)}' +
    '#rhW .wh:after{content:"";position:absolute;right:-30px;top:-30px;width:180px;height:180px;background:repeating-conic-gradient(#fff 0 25%,transparent 0 50%) 0 0/22px 22px;opacity:.07;transform:rotate(12deg)}' +
    '#rhW .wh-tag{display:inline-block;font-size:11px;font-weight:800;letter-spacing:1.4px;text-transform:uppercase;background:rgba(255,255,255,.14);border:1px solid rgba(255,255,255,.22);border-radius:999px;padding:5px 10px;margin:0 0 12px}' +
    '#rhW .wh h1{color:#fff;margin:0 0 8px}#rhW .wh h1 em{color:#ff6b57}' +
    '#rhW .wh-lead{color:rgba(255,255,255,.82);margin:0 0 18px;max-width:560px;font-size:15.5px}' +
    '#rhW .wh-ev{position:relative;z-index:1;display:flex;align-items:center;gap:12px;flex-wrap:wrap;background:rgba(255,255,255,.1);border:1px solid rgba(255,255,255,.18);border-radius:16px;padding:12px;-webkit-backdrop-filter:blur(6px);backdrop-filter:blur(6px)}' +
    '#rhW .wh-date{flex:0 0 52px;height:56px;border-radius:12px;background:#fff;color:#0f172a;display:flex;flex-direction:column;align-items:center;justify-content:center;line-height:1}' +
    '#rhW .wh-date small{font-size:10px;font-weight:800;color:#e10600;letter-spacing:1px}#rhW .wh-date b{font-size:24px;font-weight:900}' +
    '#rhW .wh-evt{flex:1 1 180px;min-width:0}#rhW .wh-evt b{display:block;font-size:15.5px}#rhW .wh-evt small{color:rgba(255,255,255,.75);font-size:13px}' +
    '#rhW .wh-cd{display:flex;gap:6px}#rhW .wh-cd span{min-width:50px;text-align:center;background:rgba(0,0,0,.28);border-radius:10px;padding:6px 4px}' +
    '#rhW .wh-cd b{display:block;font-size:20px;font-weight:900;font-variant-numeric:tabular-nums;line-height:1.1}#rhW .wh-cd small{font-size:10px;text-transform:uppercase;letter-spacing:.8px;color:rgba(255,255,255,.7)}' +
    '#rhW .wh-live{background:#e10600;border-radius:999px;padding:6px 12px;font-weight:900;font-size:13px;letter-spacing:1px}#rhW .wh-live.done{background:#16a34a}' +
    '#rhW .wf{display:grid;grid-template-columns:1fr;gap:10px;margin:0 0 20px}' +
    '@media (min-width:560px){#rhW .wf{grid-template-columns:repeat(2,minmax(0,1fr))}}@media (min-width:900px){#rhW .wf{grid-template-columns:repeat(3,minmax(0,1fr))}}' +
    '#rhW .wf-c{display:flex;align-items:flex-start;gap:12px;background:#fff;border:1px solid #e8edf3;border-radius:16px;padding:14px;box-shadow:0 1px 2px rgba(15,23,42,.04);transition:transform .15s,box-shadow .15s}' +
    '#rhW .wf-c:hover{transform:translateY(-2px);box-shadow:0 10px 24px -14px rgba(15,23,42,.35)}' +
    '#rhW .wf-c i{flex:0 0 42px;height:42px;border-radius:12px;display:grid;place-items:center}' +
    '#rhW .wf-c b{display:block;font-size:15px;line-height:1.25}#rhW .wf-c small{display:block;color:#64748b;font-size:13px;line-height:1.4;margin-top:2px}' +
    '#rhW .wt{display:flex;flex-direction:column;gap:2px;border:1.5px dashed #fca5a5;background:#fff5f5;border-radius:14px;padding:12px 14px;margin:0 0 16px}' +
    '#rhW .wt b{color:#b91c1c;font-size:15px}#rhW .wt span{color:#475569;font-size:13.5px}' +
    '#rhW .wb{margin-top:0}#rhW .wb .pri{min-width:260px}' +
    '#rhW .wi{display:block;background:none;border:0;color:#1d4ed8;font-weight:700;font-size:14.5px;padding:2px 0 14px;cursor:pointer;text-decoration:underline;text-underline-offset:3px}' +
    '@media (max-width:420px){#rhW .wh-tag{font-size:9.5px;letter-spacing:1px}}' +
    '@media (max-width:559px){#rhW .wb{position:sticky;bottom:0;margin:0 -16px -40px;padding:12px 16px calc(14px + env(safe-area-inset-bottom));background:linear-gradient(180deg,rgba(244,246,250,0),#f4f6fa 30%)}#rhW .wb button{flex:1 1 100%}}' +
    '#rhW .fh{font-size:13px;font-weight:800;letter-spacing:1.2px;text-transform:uppercase;color:#64748b;margin:0 0 10px}' +
    '#rhW .feat{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px;margin:0 0 18px}' +
    '@media (min-width:760px){#rhW .feat{grid-template-columns:repeat(3,minmax(0,1fr))}}' +
    '#rhW .feat div{background:#fff;border:1px solid #e2e8f0;border-radius:14px;padding:14px 12px}' +
    '#rhW .feat i{display:grid;place-items:center;width:38px;height:38px;border-radius:11px;font-style:normal;font-size:19px;margin:0 0 8px}' +
    '#rhW .feat b{display:block;font-size:14px;line-height:1.25}#rhW .feat small{display:block;color:#64748b;font-size:12.5px;line-height:1.35;margin-top:3px}' +
    '#rhW .pm{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:8px;margin:0 0 16px;border:0;padding:0}' +
    '#rhW .pm label{margin:0;cursor:pointer;position:relative}#rhW .pm input{position:absolute;opacity:0;width:1px;height:1px;margin:0}' +
    '#rhW .pm span{display:flex;flex-direction:column;align-items:center;gap:6px;border:2px solid #e2e8f0;border-radius:12px;padding:10px 4px;font-size:12.5px;font-weight:700;text-align:center;background:#fff}' +
    '#rhW .pm span i{display:grid;place-items:center;width:44px;height:28px;border-radius:7px;font-style:normal;font-weight:900;font-size:11px;letter-spacing:.3px}' +
    '#rhW .pm input:checked+span{border-color:#e10600;box-shadow:0 0 0 3px rgba(225,6,0,.12)}#rhW .pm input:focus-visible+span{outline:2px solid #1d4ed8;outline-offset:2px}' +
    '#rhW .kcbm{display:flex;align-items:center;gap:14px;border:2px solid #0b7a3e;border-radius:14px;padding:12px 14px;margin:0 0 16px;background:#f3faf5}' +
    '#rhW .kcbm img{display:block;height:45px;width:auto;border-radius:6px}#rhW .kcbm b{display:block;font-size:15px;color:#0f172a}#rhW .kcbm small{display:block;color:#475569;font-size:12.5px;margin-top:2px}' +
    '#rhW .kcbl{display:block;height:53px;width:auto;border-radius:8px;margin:0 0 10px}' +
    '#rhW .kcb{background:#fff;border:1px solid #e2e8f0;border-radius:18px;padding:20px 18px;max-width:520px}' +
    '#rhW .kcb ol{margin:10px 0 16px;padding-left:22px;display:grid;gap:8px}#rhW .kcb code{font:800 17px ui-monospace,Menlo,monospace;background:#f1f5f9;border-radius:6px;padding:2px 7px;letter-spacing:.5px}' +
    '#rhW .err{color:#b91c1c;font-weight:600;font-size:14px;margin:0 0 12px;min-height:0}' +
    '#rhW .ok{text-align:center;max-width:520px;margin:40px auto 0}' +
    '#rhW .ok .tick{width:76px;height:76px;border-radius:50%;margin:0 auto 16px;background:#16a34a url("data:image/svg+xml,%3Csvg xmlns=%27http://www.w3.org/2000/svg%27 viewBox=%270 0 24 24%27 fill=%27none%27 stroke=%27white%27 stroke-width=%273%27%3E%3Cpath d=%27M5 12l5 5L19 7%27/%3E%3C/svg%3E") center/40px no-repeat}' +
    '#rhW .ok .btns{justify-content:center}' +
    '#rhW .back{background:none;border:0;color:#1d4ed8;font-weight:700;font-size:14px;cursor:pointer;padding:6px 0;margin:0 0 12px;align-self:flex-start}' +
    '#rhTrialBar{position:fixed;left:10px;right:10px;top:calc(10px + env(safe-area-inset-top));z-index:2147481500;display:flex;align-items:center;gap:10px;background:#0f172a;color:#fff;border-radius:14px;padding:10px 12px;font:600 13.5px/1.3 Inter,system-ui,sans-serif;box-shadow:0 10px 30px -10px rgba(0,0,0,.5);max-width:560px;margin:0 auto}' +
    '#rhTrialBar span{flex:1}#rhTrialBar button{border:0;border-radius:10px;font:800 13px Inter,system-ui,sans-serif;padding:9px 12px;cursor:pointer}#rhTrialBar .up{background:#e10600;color:#fff}#rhTrialBar .x{background:transparent;color:#94a3b8;padding:9px 6px;font-size:18px;line-height:1}' +
    '#rhPremium{position:fixed;left:14px;bottom:14px;z-index:2147481000;background:#0f172a;color:#fff;border:0;border-radius:999px;padding:10px 14px;font:800 13px Inter,system-ui,sans-serif;box-shadow:0 8px 22px -8px rgba(0,0,0,.5);cursor:pointer}' +
    '#rhPremium b{color:#facc15}' +
    '@media (prefers-reduced-motion:reduce){#rhW{transition:none}}';
  var st = document.createElement('style'); st.textContent = css;
  (document.head || document.documentElement).appendChild(st);

  var root = null;
  function shell(inner) {
    if (!root) {
      root = document.createElement('div'); root.id = 'rhW';
      root.setAttribute('role', 'dialog'); root.setAttribute('aria-modal', 'true'); root.setAttribute('aria-label', 'Welcome to Rally Hub');
      document.body.appendChild(root);
      document.documentElement.style.overflow = 'hidden';
      requestAnimationFrame(function () { root.classList.add('on'); });
    }
    root.innerHTML = '<div class="w"><div class="top"><img src="' + LOGO + '" alt="Rally Hub">' + (IN_APP ? '<button type="button" class="skip" data-act="free">Skip</button>' : '') + '</div><div class="flag"></div>' + inner + '</div>';
    root.scrollTop = 0;
    var f = root.querySelector('h1, h2'); if (f) { f.setAttribute('tabindex', '-1'); f.focus({preventScroll: true}); }
  }
  function close() {
    if (!root) return;
    root.classList.remove('on');
    var r = root; root = null;
    setTimeout(function () { r.remove(); }, 350);
    document.documentElement.style.overflow = '';
    pill();
  }

  // 1. Welcome
  var EVENT_START = '2026-12-26T11:00:00+03:00';
  var EVENT_END = '2026-12-26T18:00:00+03:00';   // after this the card says FINISHED, not LIVE NOW
  var ICONS = {"clock": "<circle cx=\"12\" cy=\"13\" r=\"8\"/><path d=\"M12 9v4l2.5 2.5M9 2h6M12 2v3\"/>", "list": "<path d=\"M9 6h11M9 12h11M9 18h11\"/><circle cx=\"4.5\" cy=\"6\" r=\"1.3\"/><circle cx=\"4.5\" cy=\"12\" r=\"1.3\"/><circle cx=\"4.5\" cy=\"18\" r=\"1.3\"/>", "trophy": "<path d=\"M8 4h8v5a4 4 0 0 1-8 0V4zM8 6H5a3 3 0 0 0 3 4M16 6h3a3 3 0 0 1-3 4M12 13v4M8 21h8M9.5 17h5\"/>", "route": "<circle cx=\"6\" cy=\"19\" r=\"2.2\"/><circle cx=\"18\" cy=\"5\" r=\"2.2\"/><path d=\"M8 19h7.5a3.5 3.5 0 0 0 0-7h-7a3.5 3.5 0 0 1 0-7H16\"/>", "eye": "<path d=\"M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z\"/><circle cx=\"12\" cy=\"12\" r=\"3\"/>", "flag": "<path d=\"M5 21V4M5 4h13l-2.5 4L18 12H5\"/>"};
  function icon(n) { return '<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + ICONS[n] + '</svg>'; }
  function welcome() {
    shell('<section class="wh">' +
        '<span class="wh-tag">Official live timing &amp; spectator guide</span>' +
        '<h1>Welcome to <em>Rally Hub</em></h1>' +
        '<p class="wh-lead">Your live rally companion: follow every car, every stage and every result as it happens.</p>' +
        '<div class="wh-ev"><div class="wh-date"><small>DEC</small><b>26</b></div><div class="wh-evt"><b>' + esc(EVENT_NAME) + '</b><small>Saturday 26 December &middot; Festino City, Mukono</small></div>' +
        '<div class="wh-cd" id="rhWcd" aria-label="Time to the start"></div></div>' +
      '</section>' +
      '<h2 class="fh">What you get</h2>' +
      '<div class="wf">' + [
        ['clock',  '#e10600', 'Stage countdown', 'Live countdown to the start of every stage'],
        ['list',   '#4f46e5', 'Start list',      'Every crew, car number and start time'],
        ['trophy', '#d97706', 'Live results',    'Stage times and positions as cars finish'],
        ['route',  '#059669', 'Directions',      'Turn-by-turn directions to the venue and stages'],
        ['eye',    '#2563eb', 'Viewing points',  'The best spectator spots on each stage'],
        ['flag',   '#db2777', 'Rally itinerary', 'Full timetable: service, regroups and stages']
      ].map(function (x) { return '<div class="wf-c"><i style="color:' + x[1] + ';background:' + x[1] + '14">' + icon(x[0]) + '</i><div><b>' + x[2] + '</b><small>' + x[3] + '</small></div></div>'; }).join('') + '</div>' +
      (window.RHInstall && window.RHInstall.available() ? '<button type="button" class="wi" data-act="install">&#128242; Install the app on your phone</button>' : '') +
      '<div class="btns wb">' + (IN_APP ? '<button type="button" class="pri" data-act="free">Get started</button>' : '<button type="button" class="pri" data-act="plans">Start my free trial &rarr;</button>') +
      '</div>');
    var cd = root.querySelector('#rhWcd'), t0 = new Date(EVENT_START).getTime();
    (function tick() {
      if (!root || !root.contains(cd)) return;
      var d = t0 - Date.now();
      if (Date.now() >= new Date(EVENT_END).getTime()) { cd.innerHTML = '<span class="wh-live done">FINISHED &middot; RESULTS</span>'; return; }
      if (d <= 0) { cd.innerHTML = '<span class="wh-live">LIVE NOW</span>'; return; }
      var D = Math.floor(d / 864e5), H = Math.floor(d / 36e5) % 24, M = Math.floor(d / 6e4) % 60;
      cd.innerHTML = [[D, 'days'], [H, 'hrs'], [M, 'min']].map(function (x) { return '<span><b>' + (x[0] < 10 ? '0' : '') + x[0] + '</b><small>' + x[1] + '</small></span>'; }).join('');
      setTimeout(tick, 20000);
    })();
  }

  // 2. Packages
  function plans() {
    if (!state.plans) { shell('<h1>Fan packages</h1><p class="lead">Loading packages…</p>'); loadPlans(plans); return; }
    var order = ['rally', 'month', 'year'], paid = trialUsed(), ended = trialEnded();
    shell((ended ? '<h1>Your free trial <em>has ended</em></h1>' : '<h1>Choose your <em>fan package</em></h1>') +
      (paid ? '<p class="lead">' + (ended ? 'Upgrade to keep live tracking, results and alerts. ' : isMember() ? 'Your free trial ends in <b>' + daysLeft() + ' day' + (daysLeft() === 1 ? '' : 's') + '</b>. Upgrade now so nothing stops. ' : '') + 'Pay securely with KCB Pay. No contract: a package simply ends when its time is up.</p>'
            : '<p class="lead">Try any package <b>free for ' + TRIAL_DAYS + ' days</b>. Just your name and phone number: no payment.</p>') +
      (state.usedMsg ? '<p class="err" role="alert" style="margin:0 0 14px">' + esc(state.usedMsg) + '</p>' : '') +
      '<div class="plans">' + order.filter(function (k) { return state.plans[k]; }).map(function (k) {
        var p = state.plans[k];
        return '<div class="plan' + (k === 'month' ? ' hi' : '') + (k === 'year' ? ' best' : '') + '">' +
          (p.badge ? '<span class="badge">' + esc(p.badge) + '</span>' : '') +
          '<h3>' + esc(p.name) + '</h3><div class="price">' + ugx(p.price) + ' <small>/ ' + esc(p.period) + '</small></div>' +
          '<ul>' + p.benefits.map(function (b) { return '<li>' + esc(b) + '</li>'; }).join('') + '</ul>' +
          (paid ? '<button type="button" class="pri" data-act="pick" data-plan="' + k + '">Upgrade &middot; ' + ugx(p.price) + '</button></div>'
                : '<button type="button" class="pri" data-act="trial" data-plan="' + k + '">Get a free trial</button></div>');
      }).join('') + '</div>' +
      '<p class="note">Free without a package: ' + esc(state.free.join(', ').toLowerCase()) + '.</p>');
  }

  // 3. Subscribe
  function checkout(k) {
    var p = state.plans[k];
    var saved = {}; try { saved = JSON.parse(ls.get('rhFanContact') || '{}'); } catch (e) {}
    shell('<button type="button" class="back" data-act="plans">&larr; All packages</button>' +
      '<h1>Subscribe: <em>' + esc(p.name) + '</em></h1>' +
      (state.test ? '<p class="test"><b>Test mode:</b> no money is taken. The package is switched on straight away.</p>' : '') +
      '<form novalidate><div class="sum"><b>' + esc(p.name) + (k === 'rally' ? ' · ' + esc(EVENT_NAME) : ' · ' + esc(p.period)) + '</b><span>' + ugx(p.price) + '</span></div>' +
      '<label for="rhWn">Your name</label><input id="rhWn" name="name" autocomplete="name" maxlength="80" value="' + esc(saved.name || '') + '">' +
      '<div class="kcbm"><input type="hidden" name="method" value="kcb"><img src="' + KCB_LOGO + '" alt="KCB" width="94" height="45"><div><b>Pay with KCB Pay</b><small>Merchant payment by USSD or the KCB app</small></div></div>' +
      '<label for="rhWp">Your phone number</label><input id="rhWp" name="phone" type="tel" inputmode="tel" autocomplete="tel" placeholder="07XX XXX XXX" value="' + esc(saved.phone || '') + '">' +
      '<div class="net" id="rhWnet"></div><p class="err" id="rhWe" role="alert"></p>' +
      '<button type="submit" class="pri" style="width:100%"></button>' +
      '<p class="note" id="rhWhow" style="margin-top:12px"></p></form>');
    var f = root.querySelector('form'), ph = f.phone, net = root.querySelector('#rhWnet'), err = root.querySelector('#rhWe');
    var how = root.querySelector('#rhWhow'), sub = f.querySelector('button[type=submit]'), picked = !!saved.method;
    function method() { return 'kcb'; }
    function payLabel() { var m = method(); return 'Pay ' + ugx(p.price) + (m ? ' with ' + methods()[m].name : ''); }
    function sync() {
      var m = method();
      sub.textContent = payLabel();
      how.textContent = 'Next you get a payment reference. Pay it on KCB Pay (USSD or the KCB app); your package starts as soon as the payment is confirmed.';
    }
    function showNet() {
      var d = ph.value.replace(/\D/g, '').replace(/^256/, '0').replace(/^7/, '07');
      var m = /^0(7\d)/.exec(d); var n = m ? +m[1] : 0;
      net.textContent = '';
      sync();
    }
    ph.addEventListener('input', showNet); showNet();
    f.addEventListener('submit', function (e) {
      e.preventDefault(); err.textContent = '';
      if (!method()) { err.textContent = 'Choose how you want to pay.'; return; }
      var b = sub; b.disabled = true; b.textContent = 'Processing…';
      ls.set('rhFanContact', JSON.stringify({name: f.name.value.trim(), phone: ph.value.trim(), method: method()}));
      fetch(API + '?a=subscribe', {method: 'POST', headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({plan: k, method: method(), name: f.name.value, phone: ph.value, event_id: EVENT_ID, token: ls.get('rhFanToken') || ''})})
        .then(function (r) { return r.json(); })
        .then(function (j) {
          if (!j.ok) throw new Error(j.error || 'Payment could not be started.');
          ls.set('rhFanToken', j.token);
          if (j.pending && j.kcb) { kcbPay(k, j.ref, j.kcb); return; }
          remember(j.subscriptions);
          done(k);
        })
        .catch(function (x) { err.textContent = x && x.message && !/fetch|network/i.test(x.message) ? x.message : 'No connection. Check your internet and try again.'; b.disabled = false; b.textContent = payLabel(); });
    });
  }

  // 3b. KCB Pay: how to pay with the reference, then check
  function kcbPay(k, ref, x) {
    var p = state.plans[k];
    shell('<img class="kcbl" src="' + KCB_LOGO + '" alt="KCB" width="110" height="53"><h1>Pay with <em>KCB Pay</em></h1><p class="lead">' + esc(p.name) + ' package · <b>' + ugx(x.amount) + '</b></p>' +
      '<div class="kcb"><b>How to pay</b><ol>' +
      '<li>Dial <code>' + esc(x.ussd) + '</code> or open the KCB app and choose <b>KCB Pay / Merchant payment</b>.</li>' +
      '<li>Merchant code: <code>' + esc(x.merchant_code) + '</code></li>' +
      '<li>Amount: <code>' + Number(x.amount).toLocaleString('en-US') + '</code></li>' +
      '<li>Reference: <code>' + esc(ref) + '</code></li></ol>' +
      '<p class="note" style="margin:0 0 14px">Your package starts as soon as Rally Hub sees your payment. Keep the reference.</p>' +
      '<p class="err" id="rhWe" role="alert"></p>' +
      '<div class="btns" style="padding-top:0"><button type="button" class="pri" id="rhWchk">I have paid</button><button type="button" class="sec" data-act="free">Pay later</button></div></div>');
    ls.set('rhFanPending', JSON.stringify({ref: ref, plan: k}));
    root.querySelector('#rhWchk').onclick = function () {
      var b = this, err = root.querySelector('#rhWe'); b.disabled = true; b.textContent = 'Checking…'; err.textContent = '';
      fetch(API + '?a=status&token=' + encodeURIComponent(ls.get('rhFanToken') || '') + '&ref=' + encodeURIComponent(ref))
        .then(function (r) { return r.json(); })
        .then(function (j) {
          if (j.payment === 'paid') { ls.set('rhFanPending', ''); remember(j.subscriptions); done(k); return; }
          err.textContent = 'We have not seen this payment yet. It can take a few minutes; try again shortly.';
          b.disabled = false; b.textContent = 'I have paid';
        }).catch(function () { err.textContent = 'No connection. Try again.'; b.disabled = false; b.textContent = 'I have paid'; });
    };
  }

  // Free trial: name + phone, then the whole package free until the end of rally day
  function trial(k) {
    var p = state.plans[k];
    var saved = {}; try { saved = JSON.parse(ls.get('rhFanContact') || '{}'); } catch (e) {}
    shell('<button type="button" class="back" data-act="plans">&larr; All packages</button>' +
      '<h1>Free trial: <em>' + esc(p.name) + '</em></h1>' +
      '<p class="lead">Free for ' + TRIAL_DAYS + ' days, until ' + esc(fmtDate(eatStamp(new Date(Date.now() + TRIAL_DAYS * 864e5)))) + '. No payment.</p>' +
      '<form novalidate><label for="rhWn">Your name</label><input id="rhWn" name="name" autocomplete="name" maxlength="80" required value="' + esc(saved.name || '') + '">' +
      '<label for="rhWp">Your phone number</label><input id="rhWp" name="phone" type="tel" inputmode="tel" autocomplete="tel" placeholder="07XX XXX XXX" required value="' + esc(saved.phone || '') + '">' +
      '<p class="err" id="rhWe" role="alert"></p>' +
      '<button type="submit" class="pri" style="width:100%">Start my free trial</button>' +
      '<p class="note" style="margin-top:12px">We use your number only for Rally Hub race updates and offers. We never share it.</p></form>');
    var f = root.querySelector('form'), err = root.querySelector('#rhWe'), b = f.querySelector('button[type=submit]');
    f.addEventListener('input', function () { err.textContent = ''; });
    f.addEventListener('submit', function (e) {
      e.preventDefault(); err.textContent = '';
      var name = f.name.value.trim(), phone = f.phone.value.trim();
      if (name.length < 2) { err.textContent = 'Enter your name.'; f.name.focus(); return; }
      if (!/^(\+?256|0)?7\d{8}$/.test(phone.replace(/[\s-]/g, ''))) { err.textContent = 'Enter a Ugandan mobile number, e.g. 0772 123456.'; f.phone.focus(); return; }
      ls.set('rhFanContact', JSON.stringify({name: name, phone: phone}));
      b.disabled = true; b.textContent = 'Starting…';
      var body = {plan: k, name: name, phone: phone, event_id: EVENT_ID, token: ls.get('rhFanToken') || ''};
      fetch(API + '?a=trial', {method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify(body)})
        .then(function (r) { return r.json(); })
        .then(function (j) {
          if (!j.ok) { if (j.used) { ls.set('rhFanTrialUsed', '1'); state.usedMsg = j.error; plans(); return; } var x = new Error(j.error || 'The trial could not be started.'); x.server = true; throw x; }
          ls.set('rhFanToken', j.token); ls.set('rhFanTrialQueue', '');
          var t = (j.subscriptions || []).filter(function (s) { return s.provider === 'trial'; })[0];
          trialOn(k, t && t.expires_at);
        })
        .catch(function (x) {
          if (x && x.server) { err.textContent = x.message; b.disabled = false; b.textContent = 'Start my free trial'; return; }
          ls.set('rhFanTrialQueue', JSON.stringify(body));   // no signal (rally day!): start it now, send the details later
          trialOn(k);
        });
    });
  }
  function trialOn(k, until) {
    var p = state.plans[k];
    until = until || eatStamp(new Date(Date.now() + TRIAL_DAYS * 864e5));
    state.member = {plan: k, expires: until, trial: true};
    ls.set('rhFanMember', JSON.stringify(state.member)); ls.set('rhFanWelcomeDone', '1'); ls.set('rhFanTrialUsed', '1');
    try { window.dispatchEvent(new CustomEvent('rhfan:member', {detail: state.member})); } catch (e) {}
    shell('<div class="ok"><div class="tick" aria-hidden="true"></div><h1>Your free trial is on!</h1>' +
      '<p class="lead" style="margin:0 auto 22px">Everything in the <b>' + esc(p.name) + '</b> package is yours free for ' + TRIAL_DAYS + ' days, until <b>' + esc(fmtDate(until)) + '</b>. We will remind you by SMS before it ends. Enjoy the rally!</p>' +
      '<div class="btns"><button type="button" class="pri" data-act="main">Go to Rally Hub</button></div></div>');
  }
  function sendQueuedTrial() {   // details saved while offline
    var q = ls.get('rhFanTrialQueue'); if (!q) return;
    fetch(API + '?a=trial', {method: 'POST', headers: {'Content-Type': 'application/json'}, body: q})
      .then(function (r) { return r.json(); })
      .then(function (j) { if (j && (j.ok || j.error)) ls.set('rhFanTrialQueue', ''); if (j && j.ok) ls.set('rhFanToken', j.token); }).catch(function () {});
  }

  // 4. Done
  function done(k) {
    var p = state.plans[k];
    shell('<div class="ok"><div class="tick" aria-hidden="true"></div><h1>You\'re subscribed!</h1>' +
      '<p class="lead" style="margin:0 auto 22px">' + esc(p.name) + ' package is active' + (state.member && state.member.expires ? ' until <b>' + esc(fmtDate(state.member.expires)) + '</b>' : '') + '. Enjoy the rally!</p>' +
      '<div class="btns"><button type="button" class="pri" data-act="main">Go to Rally Hub</button></div></div>');
  }

  function remember(subs) {
    if (!subs || !subs.length) { if (!(state.member && state.member.trial)) { state.member = null; ls.set('rhFanMember', 'null'); } return; }
    var top = subs[0];
    state.member = {plan: top.plan, expires: top.expires_at, test: top.provider === 'test', trial: top.provider === 'trial'};
    if (state.member.trial) ls.set('rhFanTrialUsed', '1');
    ls.set('rhFanMember', JSON.stringify(state.member));
    ls.set('rhFanWelcomeDone', '1');
    try { window.dispatchEvent(new CustomEvent('rhfan:member', {detail: state.member})); } catch (e) {}
  }
  function loadPlans(cb) {
    fetch(API + '?a=plans').then(function (r) { return r.json(); }).then(function (j) {
      state.plans = j.plans; state.methods = j.methods || null; state.free = j.free || []; state.test = !!j.test; cb && cb();
    }).catch(function () { if (root) root.querySelector('.lead').textContent = 'Packages could not be loaded. Check your internet and try again.'; });
  }
  function refresh() {           // re-check the membership on the server (ended, or renewed on another visit)
    var t = ls.get('rhFanToken'); if (!t) return;
    fetch(API + '?a=status&token=' + encodeURIComponent(t)).then(function (r) { return r.json(); })
      .then(function (j) { if (j && j.ok) { remember(j.subscriptions); pill(); } }).catch(function () {});
  }

  // Small button to come back to the packages later (hidden while a package is active)
  var pillEl = null;
  function pill() {
    if (IN_APP || isMember() || root) { if (pillEl) pillEl.remove(); pillEl = null; return; }
    if (pillEl || !document.body) return;
    pillEl = document.createElement('button'); pillEl.type = 'button'; pillEl.id = 'rhPremium';
    pillEl.innerHTML = '<b>&#9733;</b> Fan packages';
    pillEl.onclick = function () { window.RHFan.open(); };
    document.body.appendChild(pillEl);
  }

  document.addEventListener('click', function (e) {
    var t = e.target.closest && e.target.closest('#rhW [data-act]'); if (!t) return;
    var a = t.getAttribute('data-act');
    if (a === 'plans' && !IN_APP) plans();
    else if (a === 'pick') checkout(t.getAttribute('data-plan'));
    else if (a === 'trial') trial(t.getAttribute('data-plan'));
    else if (a === 'free') { ls.set('rhFanWelcomeDone', '1'); close(); }
    else if (a === 'main') close();
    else if (a === 'install' && window.RHInstall) window.RHInstall.install();
  });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && root) { ls.set('rhFanWelcomeDone', '1'); close(); } });

  window.RHFan = {member: isMember, info: function () { return state.member; }, open: function () { if (IN_APP) return; if (state.plans) plans(); else { shell('<h1>Fan packages</h1><p class="lead">Loading packages…</p>'); loadPlans(plans); } }};

  // Upgrade reminder in the app: 2 days before a trial ends (once a day), and once when it has ended
  function trialNotice() {
    if (IN_APP || !state.member || !state.member.trial) return;
    var today = eatStamp(new Date()).slice(0, 10);
    if (trialEnded()) {
      if (ls.get('rhFanTrialEndSeen')) return;
      ls.set('rhFanTrialEndSeen', '1');
      var tries = 0;
      (function wait() { if (document.getElementById('rhSplash') && tries++ < 40) return setTimeout(wait, 200); setTimeout(plans, 250); })();
      return;
    }
    var d = daysLeft(); if (d > 2 || ls.get('rhFanTrialBar') === today) return;
    var bar = document.createElement('div'); bar.id = 'rhTrialBar'; bar.setAttribute('role', 'status');
    bar.innerHTML = '<span>Your free trial ends ' + (d <= 1 ? '<b>tomorrow</b>' : 'in <b>' + d + ' days</b>') + '. Upgrade to keep everything.</span><button type="button" class="up">Upgrade</button><button type="button" class="x" aria-label="Close">&times;</button>';
    bar.querySelector('.up').onclick = function () { bar.remove(); window.RHFan.open(); };
    bar.querySelector('.x').onclick = function () { bar.remove(); ls.set('rhFanTrialBar', today); };
    setTimeout(function () { if (document.body && !root) document.body.appendChild(bar); }, 4500);
  }

  function start() {
    loadPlans(null);
    sendQueuedTrial();
    refresh();
    if (!IN_APP && /[?&]upgrade=1/.test(location.search)) { ls.set('rhFanTrialEndSeen', '1'); setTimeout(function () { window.RHFan.open(); }, 300); return; }   // link in the SMS
    var show = !isMember() && !ls.get('rhFanWelcomeDone') && !/[?&]rally=/.test(location.search);
    if (!show) { pill(); trialNotice(); return; }
    // after the splash (fan_app.js shows it for 2–5 s on phones)
    var tries = 0;
    (function wait() { if (document.getElementById('rhSplash') && tries++ < 40) return setTimeout(wait, 200); setTimeout(welcome, 250); })();
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
