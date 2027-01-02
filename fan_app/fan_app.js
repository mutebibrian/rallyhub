/*
 * Rally Hub fan app extras for fan.rally-hub.app (loaded in the page's <head>):
 *   - Rally Hub logo in the header
 *   - splash screen while the app loads (phones, and when opened from the home screen)
 *   - "Install now" banner right after the splash (window.RHInstall.install()):
 *       Android Chrome/Edge: one tap (the browser's install window)
 *       iPhone / iPad: a guide with an arrow to Share, then Add to Home Screen (Apple allows no one-tap install)
 *       inside WhatsApp / Facebook / Instagram: one tap to open in Chrome / Safari first
 * Images (rallyhub-logo.png, icon-*.png) are in the fan site's own folder.
 */
(function () {
  'use strict';
  // Featured event (fan_event.js, next to this file): currently the Boxing Day Champions Sprint 2026
  try {
    var me = document.currentScript && document.currentScript.src;
    if (me) {
      var dir = me.replace(/[^\/?#]*([?#].*)?$/, '');
      var fe = document.createElement('script'); fe.src = dir + 'fan_event.js?v=20270102a'; (document.head || document.documentElement).appendChild(fe);
      var fw = document.createElement('script'); fw.src = dir + 'fan_welcome.js?v=20261228a'; (document.head || document.documentElement).appendChild(fw);   // welcome screen + fan packages
      var fh = document.createElement('script'); fh.src = dir + 'fan_hub.js?v=20270102a'; (document.head || document.documentElement).appendChild(fh);   // fan hub: live feed, crews, compare, guide, safety, championship, fan zone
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
  var inNativeApp = !!window.RHNative || /RallyHubFanApp\//.test(navigator.userAgent || '');   // the Rally Hub app from the App Store / Play Store
  var standalone = inNativeApp || (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches) || navigator.standalone === true;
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
    // install banner: slides down from the top right after the splash
    '#rhInstall{position:fixed;left:10px;right:10px;top:calc(10px + env(safe-area-inset-top));z-index:2147482950;max-width:480px;margin:0 auto;' +
      'display:flex;align-items:center;gap:12px;padding:12px 12px 12px 12px;border-radius:18px;background:#0f172a;color:#fff;font:14px/1.35 Inter,system-ui,sans-serif;' +
      'box-shadow:0 18px 40px -12px rgba(0,0,0,.55);transform:translateY(-140%);opacity:0;transition:transform .45s cubic-bezier(.2,1.2,.4,1),opacity .3s}' +
    '#rhInstall.on{transform:none;opacity:1}' +
    '#rhInstall img{width:50px;height:50px;border-radius:13px;background:#fff;flex:0 0 50px;object-fit:contain;animation:rhNudge 2.4s ease-in-out 1s infinite}' +
    '#rhInstall b{display:block;font-size:15px}#rhInstall span{display:block;color:#cbd5e1;font-size:12.5px}' +
    '#rhInstall .go{margin-left:auto;flex:0 0 auto;border:0;border-radius:999px;background:#e10600;color:#fff;font:800 14px Inter,system-ui,sans-serif;padding:11px 16px;cursor:pointer;box-shadow:0 0 0 0 rgba(225,6,0,.6);animation:rhPulse 1.8s infinite}' +
    '#rhInstall .x{flex:0 0 auto;border:0;background:transparent;color:#94a3b8;font-size:22px;line-height:1;padding:4px 2px 4px 4px;cursor:pointer}' +
    '@keyframes rhPulse{0%{box-shadow:0 0 0 0 rgba(225,6,0,.55)}70%{box-shadow:0 0 0 12px rgba(225,6,0,0)}100%{box-shadow:0 0 0 0 rgba(225,6,0,0)}}' +
    '@keyframes rhNudge{0%,80%,100%{transform:none}85%{transform:rotate(-8deg)}90%{transform:rotate(8deg)}95%{transform:rotate(-4deg)}}' +
    // install guide sheet (iPhone, in-app browsers, browsers without one-tap install)
    '#rhGuide{position:fixed;inset:0;z-index:2147483100;background:rgba(15,23,42,.55);display:flex;align-items:flex-end;justify-content:center;font:15px/1.45 Inter,system-ui,sans-serif;opacity:0;transition:opacity .25s}' +
    '#rhGuide.on{opacity:1}#rhGuide.top{align-items:flex-start}' +
    '#rhGuide .sh{position:relative;background:#fff;color:#0f172a;width:100%;max-width:480px;border-radius:22px 22px 0 0;padding:22px 20px calc(96px + env(safe-area-inset-bottom));transform:translateY(30px);transition:transform .3s}' +
    '#rhGuide.top .sh{border-radius:0 0 22px 22px;padding:calc(84px + env(safe-area-inset-top)) 20px 22px}' +
    '#rhGuide.on .sh{transform:none}' +
    '#rhGuide .hd{display:flex;align-items:center;gap:12px;margin:0 0 14px}#rhGuide .hd img{width:52px;height:52px;border-radius:13px;border:1px solid #e2e8f0}' +
    '#rhGuide h2{margin:0;font-size:19px;font-weight:900}#rhGuide .hd small{display:block;color:#64748b;font-size:13px}' +
    '#rhGuide ol{list-style:none;margin:0;padding:0;display:grid;gap:10px}' +
    '#rhGuide li{display:flex;align-items:center;gap:12px;background:#f1f5f9;border-radius:14px;padding:11px 12px}' +
    '#rhGuide li>em{flex:0 0 28px;height:28px;border-radius:50%;background:#e10600;color:#fff;font-style:normal;font-weight:900;display:grid;place-items:center;font-size:14px}' +
    '#rhGuide li svg{width:22px;height:22px;vertical-align:-5px;margin:0 2px}' +
    '#rhGuide .tip{color:#64748b;font-size:12.5px;margin:12px 0 0}' +
    '#rhGuide *{box-sizing:border-box}#rhGuide .btn{display:block;width:100%;border:0;border-radius:13px;background:#e10600;color:#fff;font:800 16px Inter,system-ui,sans-serif;padding:14px;margin:14px 0 0;cursor:pointer;text-align:center;text-decoration:none}' +
    '#rhGuide .btn.sec{background:#fff;color:#0f172a;border:1px solid #cbd5e1;margin-top:8px}' +
    '#rhGuide .cl{position:absolute;right:10px;top:10px;border:0;background:#f1f5f9;border-radius:50%;width:34px;height:34px;font-size:20px;color:#475569;cursor:pointer}#rhGuide.top .cl{top:auto;bottom:10px}' +
    '#rhGuide .arr{position:fixed;z-index:2;width:58px;height:58px;color:#e10600;filter:drop-shadow(0 0 2px #fff) drop-shadow(0 4px 10px rgba(0,0,0,.35));pointer-events:none}' +
    '#rhGuide .arr.dn{bottom:calc(14px + env(safe-area-inset-bottom));left:50%;margin-left:-27px;animation:rhBounceD 1s ease-in-out infinite}' +
    '#rhGuide .arr.dnr{bottom:calc(14px + env(safe-area-inset-bottom));right:14px;animation:rhBounceD 1s ease-in-out infinite}' +
    '#rhGuide .arr.upr{top:calc(10px + env(safe-area-inset-top));right:12px;animation:rhBounceU 1s ease-in-out infinite}' +
    '@keyframes rhBounceD{0%,100%{transform:translateY(-8px)}50%{transform:translateY(4px)}}' +
    '@keyframes rhBounceU{0%,100%{transform:translateY(8px) rotate(180deg)}50%{transform:translateY(-4px) rotate(180deg)}}' +
    '@media (prefers-reduced-motion:reduce){#rhSplash .lgw,#rhSplash .lgw img,#rhSplash .shine,#rhSplash .spd i,#rhSplash .bar i{animation:none}#rhSplash .spd{display:none}#rhInstall,#rhInstall img,#rhInstall .go,#rhGuide .arr{transition:none;animation:none}}';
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

  // ── Install: one tap where the browser allows it (Android Chrome, Edge, desktop Chrome);
  //    elsewhere a guide that points at the right button. iPhone/iPad: Apple allows no one-tap
  //    install from a website, so the guide shows Share → Add to Home Screen with an arrow.
  //    Inside WhatsApp / Facebook / Instagram nothing can be installed: one tap opens the
  //    page in Chrome (Android) or Safari (iPhone) first.
  // Store apps: fill these in once the app is live. Then iPhone Safari shows Apple's own
  // "GET" banner, and "Install now" opens the App Store / Play Store (one tap to install).
  var APP_STORE_ID = '';                       // e.g. '6741234567' (App Store Connect › App Information › Apple ID)
  var PLAY_PACKAGE = '';                       // 'app.rallyhub.fan' once it is live on Google Play
  if (APP_STORE_ID && isIOS) { var sab = document.createElement('meta'); sab.name = 'apple-itunes-app'; sab.content = 'app-id=' + APP_STORE_ID; (document.head || document.documentElement).appendChild(sab); }
  var deferred = null;
  var inApp = /FBAN|FBAV|FB_IAB|Instagram|WhatsApp|Line\/|TikTok|musical_ly|Snapchat|Twitter|LinkedInApp|GSA\/|; wv\)/i.test(ua);
  var iosOther = isIOS && /CriOS|EdgiOS|FxiOS|OPiOS/i.test(ua);           // Chrome / Edge / Firefox on iPhone (share is top right)
  var iPad = isIOS && (/iPad/.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1));
  // Chrome only offers install when the app is NOT installed: so an old 'installed' mark is wrong (app removed)
  window.addEventListener('beforeinstallprompt', function (e) { e.preventDefault(); deferred = e; window.rhDeferredInstall = e; try { localStorage.removeItem('rhInstalled'); } catch (x) {} });
  // ?install in the address: show the install banner/guide now (for testing and for links "install the app")
  var forceInstall = /[?&]install\b/.test(location.search);
  if (forceInstall) { try { localStorage.removeItem('rhInstallSnooze2'); localStorage.removeItem('rhInstalled'); } catch (x) {} }
  window.addEventListener('appinstalled', function () { ls.set('rhInstalled', '1'); hideBanner(); closeGuide(); deferred = null; });

  // iPhone can't report an install, so only 'opened from the Home Screen' (standalone) hides it there
  function available() { return !standalone && (isIOS || !ls.get('rhInstalled')) && (!!deferred || isIOS || isAndroid); }

  var SHARE = '<svg viewBox="0 0 24 24" fill="none" stroke="#1d4ed8" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3v12M7 8l5-5 5 5"/><path d="M5 12v7a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-7"/></svg>';
  var ADD = '<svg viewBox="0 0 24 24" fill="none" stroke="#0f172a" stroke-width="2.2" stroke-linecap="round"><rect x="3" y="3" width="18" height="18" rx="4"/><path d="M12 8v8M8 12h8"/></svg>';
  var DOTS = '<svg viewBox="0 0 24 24" fill="#0f172a"><circle cx="12" cy="5" r="2"/><circle cx="12" cy="12" r="2"/><circle cx="12" cy="19" r="2"/></svg>';
  var ARROW = '<svg class="arr" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3v17M5 13l7 7 7-7"/></svg>';

  var guide = null;
  function closeGuide() { if (!guide) return; var g = guide; guide = null; g.classList.remove('on'); setTimeout(function () { g.remove(); }, 260); }
  function openGuide(body, arrowCls, atTop) {
    closeGuide();
    guide = document.createElement('div'); guide.id = 'rhGuide'; if (atTop) guide.className = 'top';
    guide.setAttribute('role', 'dialog'); guide.setAttribute('aria-modal', 'true'); guide.setAttribute('aria-label', 'Install Rally Hub');
    guide.innerHTML = (arrowCls ? ARROW.replace('class="arr"', 'class="arr ' + arrowCls + '"') : '') +
      '<div class="sh"><button type="button" class="cl" aria-label="Close">&times;</button>' +
      '<div class="hd"><img src="' + ICON + '" alt=""><div><h2>Install Rally Hub</h2><small>Free · opens full screen like an app</small></div></div>' + body + '</div>';
    document.body.appendChild(guide);
    guide.addEventListener('click', function (e) { if (e.target === guide || (e.target.closest && e.target.closest('.cl'))) closeGuide(); });
    requestAnimationFrame(function () { guide && guide.classList.add('on'); });
  }
  function install() {
    hideBanner();
    if (isIOS && APP_STORE_ID) { location.href = 'https://apps.apple.com/app/id' + APP_STORE_ID; return; }
    if (isAndroid && PLAY_PACKAGE && !deferred) { location.href = 'https://play.google.com/store/apps/details?id=' + PLAY_PACKAGE; return; }
    if (deferred) {                                           // one tap: the browser's own install window
      var d = deferred; deferred = null;
      d.prompt();
      d.userChoice.then(function (c) { if (c && c.outcome === 'accepted') ls.set('rhInstalled', '1'); });
      return;
    }
    var url = location.href.split('#')[0];
    if (inApp && isAndroid) {                                 // WhatsApp / Facebook on Android → Chrome
      openGuide('<p style="margin:0 0 4px">This page is open inside another app, which can\'t install apps.</p>' +
        '<a class="btn" href="intent://' + url.replace(/^https?:\/\//, '') + '#Intent;scheme=https;package=com.android.chrome;S.browser_fallback_url=' + encodeURIComponent(url) + ';end">Open in Chrome to install</a>' +
        '<p class="tip">Then tap <b>Install</b> when Rally Hub asks.</p>');
      return;
    }
    if (inApp && isIOS) {                                     // in-app browser on iPhone → Safari
      openGuide('<p style="margin:0 0 4px">This page is open inside another app. Open it in <b>Safari</b> to add Rally Hub to your Home Screen.</p>' +
        '<a class="btn" href="x-safari-' + url + '">Open in Safari</a>' +
        '<button type="button" class="btn sec" id="rhCopy">Copy link</button>' +
        '<p class="tip">If Safari doesn\'t open: tap ••• or the compass icon and choose <b>Open in Safari</b>, or paste the link in Safari.</p>');
      var cp = guide.querySelector('#rhCopy');
      cp.onclick = function () { (navigator.clipboard ? navigator.clipboard.writeText(url) : Promise.reject()).then(function () { cp.textContent = 'Link copied ✓'; }, function () { prompt('Copy this link', url); }); };
      return;
    }
    if (isIOS) {                                              // Safari / Chrome on iPhone and iPad
      var top = iPad || iosOther;
      openGuide('<ol>' +
        '<li><em>1</em><div>Tap ' + SHARE + ' <b>Share</b> ' + (iosOther ? 'in the address bar (top right)' : iPad ? 'at the top of Safari' : 'at the bottom of Safari') +
          (iosOther || iPad ? '' : '<br><small style="color:#64748b">New iPhones: tap <b>•••</b> first, then Share</small>') + '</div></li>' +
        '<li><em>2</em><div>Scroll down and tap ' + ADD + ' <b>Add to Home Screen</b></div></li>' +
        '<li><em>3</em><div>Tap <b>Add</b>. Rally Hub is now on your Home Screen</div></li></ol>' +
        '<p class="tip">Apple does not let websites install with one tap, so it takes these 3 taps. You only do it once.</p>',
        top ? 'upr' : 'dn', top);
      return;
    }
    // Android browser without one-tap install yet (Samsung Internet, Firefox, Chrome still deciding)
    openGuide('<ol>' +
      '<li><em>1</em><div>Tap the browser menu ' + DOTS + ' (top right' + (/SamsungBrowser/i.test(ua) ? ', or ☰ at the bottom' : '') + ')</div></li>' +
      '<li><em>2</em><div>Tap <b>Install app</b> or <b>Add to Home screen</b></div></li>' +
      '<li><em>3</em><div>Tap <b>Install</b></div></li></ol>', /SamsungBrowser/i.test(ua) ? 'dnr' : 'upr', !/SamsungBrowser/i.test(ua));
  }
  window.RHInstall = {available: available, install: install};

  // Banner: right after the splash, on every visit until installed. Close = not again for a day.
  var banner = null, shown = 0, timer = null, hideTimer = null;
  function canOffer() { return available() && +(ls.get('rhInstallSnooze2') || 0) < Date.now(); }
  function build() {
    if (banner) return banner;
    banner = document.createElement('div'); banner.id = 'rhInstall'; banner.setAttribute('role', 'status');
    banner.innerHTML = '<img src="' + ICON + '" alt=""><div><b>Install Rally Hub</b><span>Free app · live times, map &amp; alerts</span></div>' +
      '<button class="go" type="button">Install now</button><button class="x" type="button" aria-label="Not now">&times;</button>';
    document.body.appendChild(banner);
    banner.querySelector('.go').onclick = install;
    banner.querySelector('.x').onclick = function () { ls.set('rhInstallSnooze2', String(Date.now() + 864e5)); hideBanner(); clearTimeout(timer); };
    return banner;
  }
  function showBanner() {
    if (!canOffer() || !document.body || guide) return;
    build(); shown++;
    requestAnimationFrame(function () { banner.classList.add('on'); });
    clearTimeout(hideTimer);
    hideTimer = setTimeout(function () { hideBanner(); if (shown < 3) { clearTimeout(timer); timer = setTimeout(showBanner, shown === 1 ? 45000 : 120000); } }, 15000);
  }
  function hideBanner() { if (banner) banner.classList.remove('on'); clearTimeout(hideTimer); }
  function afterSplash(cb) {                                   // the splash stays 2–5 s; the banner comes as it leaves
    var n = 0;
    (function w() { if (document.getElementById('rhSplash') && n++ < 40) return setTimeout(w, 150); setTimeout(cb, splash ? 350 : 1200); })();
  }

  // ── After the page is built: logo, the page's own install button ──
  function onReady() {
    document.querySelectorAll('.hero-logo').forEach(function (img) {
      img.src = LOGO; img.removeAttribute('srcset'); img.style.display = ''; img.alt = 'Rally Hub';
    });
    var own = document.getElementById('installAppBtn');
    if (own && !standalone) own.addEventListener('click', function (e) { e.stopImmediatePropagation(); e.preventDefault(); install(); }, true);
    if (phone || deferred) afterSplash(showBanner);
    else window.addEventListener('beforeinstallprompt', function () { afterSplash(showBanner); }, {once: true});   // desktop: only where one-tap works
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', onReady); else onReady();
})();
