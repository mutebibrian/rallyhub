/*
 * Rally Hub fan app extras for fan.rally-hub.app (loaded in the page's <head>):
 *   - Rally Hub logo in the header
 *   - splash screen while the app loads (phones, and when opened from the home screen)
 *   - "install the app" notification that comes and goes:
 *       Android: Install button (the browser's install prompt)
 *       iPhone / iPad: how to add it to the home screen (Share, then Add to Home Screen)
 * Images (rallyhub-logo.png, icon-*.png) are in the fan site's own folder.
 */
(function () {
  'use strict';
  // Featured event (fan_event.js, next to this file): currently the Boxing Day Champions Sprint 2026
  try {
    var me = document.currentScript && document.currentScript.src;
    if (me) {
      var dir = me.replace(/[^\/?#]*([?#].*)?$/, '');
      var fe = document.createElement('script'); fe.src = dir + 'fan_event.js?v=20261220a'; (document.head || document.documentElement).appendChild(fe);
      var fw = document.createElement('script'); fw.src = dir + 'fan_welcome.js?v=20261224b'; (document.head || document.documentElement).appendChild(fw);   // welcome screen + fan packages
    }
  } catch (e) {}
  var LOGO = 'rallyhub-logo.png?v=1';
  var ICON = 'icon-192.png?v=1';
  var ls = {get: function (k) { try { return localStorage.getItem(k); } catch (e) { return null; } },
            set: function (k, v) { try { localStorage.setItem(k, v); } catch (e) {} }};
  var ss = {get: function (k) { try { return sessionStorage.getItem(k); } catch (e) { return null; } },
            set: function (k, v) { try { sessionStorage.setItem(k, v); } catch (e) {} }};
  var ua = navigator.userAgent || '';
  var isIOS = /iphone|ipad|ipod/i.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
  var isAndroid = /android/i.test(ua);
  var standalone = (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches) || navigator.standalone === true;
  var phone = Math.min(window.innerWidth || 9999, screen.width || 9999) <= 820;

  // ── Styles ──
  var css = '' +
    '#rhSplash{position:fixed;inset:0;z-index:2147483000;overflow:hidden;background:#fff;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:22px;transition:opacity .45s ease,visibility .45s}' +
    '#rhSplash.out{opacity:0;visibility:hidden}' +
    // logo drives in from the left with speed lines, settles, idles like an engine, and a light sweeps across it
    '#rhSplash .lgw{position:relative;width:min(78vw,380px);animation:rhDrive 1.15s cubic-bezier(.12,.85,.25,1) both}' +
    '#rhSplash .lgw img{display:block;width:100%;height:auto;animation:rhIdle .14s linear 1.25s infinite alternate}' +
    '#rhSplash .shine{position:absolute;inset:0;pointer-events:none;background:linear-gradient(105deg,transparent 38%,rgba(255,255,255,.95) 50%,transparent 62%) 160% 0/260% 100% no-repeat;' +
      '-webkit-mask:url(' + LOGO + ') center/100% 100% no-repeat;mask:url(' + LOGO + ') center/100% 100% no-repeat;animation:rhShine 1.9s ease-in-out 1.1s infinite}' +
    '#rhSplash .spd{position:absolute;top:22%;right:96%;width:55%;height:56%;display:flex;flex-direction:column;justify-content:space-around;pointer-events:none}' +
    '#rhSplash .spd i{display:block;height:4px;border-radius:4px;transform-origin:100% 50%;opacity:0;animation:rhStreak 1.3s ease-out infinite}' +
    '#rhSplash .spd i:nth-child(1){background:linear-gradient(90deg,transparent,#1d4ed8);width:70%;margin-left:30%;animation-delay:.15s}' +
    '#rhSplash .spd i:nth-child(2){background:linear-gradient(90deg,transparent,#e10600);animation-delay:.05s}' +
    '#rhSplash .spd i:nth-child(3){background:linear-gradient(90deg,transparent,#111);width:55%;margin-left:45%;animation-delay:.25s}' +
    '@keyframes rhDrive{0%{transform:translateX(-115vw) skewX(-20deg);filter:blur(7px);opacity:0}55%{transform:translateX(5%) skewX(10deg);filter:blur(0);opacity:1}75%{transform:translateX(-2%) skewX(-4deg)}100%{transform:none}}' +
    '@keyframes rhIdle{from{transform:translateY(0)}to{transform:translateY(.7px)}}' +
    '@keyframes rhShine{0%{background-position:160% 0}60%,100%{background-position:-60% 0}}' +
    '@keyframes rhStreak{0%{transform:scaleX(0);opacity:0}25%{transform:scaleX(1);opacity:.9}100%{transform:scaleX(.15) translateX(-60%);opacity:0}}' +
    '#rhSplash .bar{width:min(60vw,240px);height:5px;border-radius:5px;background:#e9edf3;overflow:hidden;position:relative}' +
    '#rhSplash .bar i{position:absolute;inset:0;width:40%;border-radius:5px;background:linear-gradient(90deg,#1d4ed8,#e10600);animation:rhRun 1.1s ease-in-out infinite}' +
    '#rhSplash p{margin:0;font:600 13px Inter,system-ui,sans-serif;color:#64748b;letter-spacing:.3px}' +
    '#rhSplash .flag{position:absolute;bottom:0;left:0;right:0;height:14px;background:repeating-conic-gradient(#111 0 25%,#fff 0 50%) 0 0/14px 14px;opacity:.9}' +
    '@keyframes rhPop{from{transform:scale(.85);opacity:0}to{transform:none;opacity:1}}' +
    '@keyframes rhRun{0%{left:-40%}100%{left:100%}}' +
    'body.dark .hero-logo{background:#fff;border-radius:14px;padding:10px 14px;box-sizing:border-box}' +
    '#rhInstall{position:fixed;left:12px;right:12px;bottom:calc(12px + env(safe-area-inset-bottom));z-index:2147482000;max-width:460px;margin:0 auto;' +
      'background:#0f172a;color:#fff;border-radius:16px;box-shadow:0 10px 30px rgba(0,0,0,.35);padding:12px 12px 12px 12px;display:flex;gap:12px;align-items:center;' +
      'font:14px/1.35 Inter,system-ui,sans-serif;transform:translateY(140%);opacity:0;transition:transform .4s cubic-bezier(.2,1,.3,1),opacity .3s}' +
    '#rhInstall.on{transform:none;opacity:1}' +
    '#rhInstall img{width:48px;height:48px;border-radius:12px;background:#fff;flex:0 0 48px;object-fit:contain}' +
    '#rhInstall b{display:block;font-size:15px}#rhInstall span{display:block;color:#cbd5e1;font-size:12.5px}' +
    '#rhInstall .go{margin-left:auto;flex:0 0 auto;border:0;border-radius:999px;background:#e10600;color:#fff;font:700 13px Inter,system-ui,sans-serif;padding:9px 16px;cursor:pointer}' +
    '#rhInstall .x{flex:0 0 auto;border:0;background:transparent;color:#94a3b8;font-size:20px;line-height:1;padding:4px 2px 4px 6px;cursor:pointer}' +
    '#rhInstall .ios{display:inline-block;vertical-align:-3px;width:16px;height:16px}' +
    '@media (prefers-reduced-motion:reduce){#rhSplash .lgw,#rhSplash .lgw img,#rhSplash .shine,#rhSplash .spd i,#rhSplash .bar i{animation:none}#rhSplash .spd{display:none}#rhInstall{transition:none}}';
  var st = document.createElement('style'); st.textContent = css;
  (document.head || document.documentElement).appendChild(st);

  // ── Splash: every start from the home screen; in the browser once per visit, on phones ──
  var splash = null;
  if (standalone || (phone && !ss.get('rhSplashSeen'))) {
    ss.set('rhSplashSeen', '1');
    splash = document.createElement('div'); splash.id = 'rhSplash'; splash.setAttribute('aria-hidden', 'true');
    splash.innerHTML = '<div class="lgw"><div class="spd"><i></i><i></i><i></i></div><img src="' + LOGO + '" alt=""><span class="shine"></span></div><div class="bar"><i></i></div><p>Loading live rally&hellip;</p><div class="flag"></div>';
    document.documentElement.appendChild(splash);
    var t0 = Date.now(), gone = false;
    var hide = function () { if (gone) return; gone = true; splash.classList.add('out'); setTimeout(function () { splash && splash.remove(); }, 600); };
    window.addEventListener('load', function () { setTimeout(hide, Math.max(0, 2000 - (Date.now() - t0))); });
    setTimeout(hide, 5000);                       // shown at least 2 s; never longer than 5 s, even on a slow connection
  }

  // ── Install prompt (Android): keep the browser's event to show our own button ──
  var deferred = null;
  window.addEventListener('beforeinstallprompt', function (e) { e.preventDefault(); deferred = e; window.rhDeferredInstall = e; schedule(); });
  window.addEventListener('appinstalled', function () { ls.set('rhInstalled', '1'); hideToast(); deferred = null; });

  var toast = null, shown = 0, timer = null, hideTimer = null;
  function canOffer() {
    if (standalone || ls.get('rhInstalled')) return false;
    var snooze = +(ls.get('rhInstallSnooze') || 0); if (snooze > Date.now()) return false;
    if (deferred) return true;
    return isIOS;                                   // iPhone/iPad: no prompt event; show the Share steps
  }
  function build() {
    if (toast) return toast;
    toast = document.createElement('div'); toast.id = 'rhInstall'; toast.setAttribute('role', 'status');
    var shareIcon = '<svg class="ios" viewBox="0 0 24 24" fill="none" stroke="#60a5fa" stroke-width="2"><path d="M12 3v12M7 8l5-5 5 5"/><path d="M5 12v7a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-7"/></svg>';
    toast.innerHTML = '<img src="' + ICON + '" alt="">' +
      (deferred || !isIOS
        ? '<div><b>Get the Rally Hub app</b><span>Live times, stage map and alerts on your phone</span></div><button class="go" type="button">Install</button>'
        : '<div><b>Install Rally Hub</b><span>Tap ' + shareIcon + ' Share, then <b style="display:inline;font-size:inherit">Add to Home Screen</b></span></div>') +
      '<button class="x" type="button" aria-label="Close">&times;</button>';
    document.body.appendChild(toast);
    var go = toast.querySelector('.go');
    if (go) go.onclick = function () {
      if (!deferred) return;
      deferred.prompt();
      deferred.userChoice.then(function (c) { if (c && c.outcome === 'accepted') ls.set('rhInstalled', '1'); deferred = null; hideToast(); });
    };
    toast.querySelector('.x').onclick = function () { ls.set('rhInstallSnooze', String(Date.now() + 2 * 864e5)); hideToast(); clearTimeout(timer); };
    return toast;
  }
  function showToast() {
    if (!canOffer() || !document.body) return;
    build(); shown++;
    requestAnimationFrame(function () { toast.classList.add('on'); });
    clearTimeout(hideTimer);
    hideTimer = setTimeout(function () { hideToast(); if (shown < 3) { clearTimeout(timer); timer = setTimeout(showToast, shown === 1 ? 60000 : 180000); } }, 10000);
  }
  function hideToast() { if (toast) toast.classList.remove('on'); }
  var scheduled = false;
  function schedule() {
    if (scheduled || !canOffer()) return; scheduled = true;
    timer = setTimeout(showToast, splash ? 5000 : 3000);   // comes 3 s after the page is up, stays 10 s, comes back after 1 and 3 min
  }

  // ── After the page is built: logo, the page's own install button ──
  function onReady() {
    document.querySelectorAll('.hero-logo').forEach(function (img) {
      img.src = LOGO; img.removeAttribute('srcset'); img.style.display = ''; img.alt = 'Rally Hub';
    });
    var own = document.getElementById('installAppBtn');
    if (own && !standalone) own.addEventListener('click', function (e) {
      if (deferred) { e.stopImmediatePropagation(); deferred.prompt(); deferred.userChoice.then(function () { deferred = null; }); }
      else if (isIOS) { e.stopImmediatePropagation(); ls.set('rhInstallSnooze', '0'); shown = 0; showToast(); }
    }, true);
    if (isIOS) schedule();
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', onReady); else onReady();
})();
