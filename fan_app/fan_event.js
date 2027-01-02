/*
 * Featured event on fan.rally-hub.app: BOXING DAY CHAMPIONS SPRINT 2026.
 * Loaded by fan_app.js. On the fan site's front page (no ?rally= chosen) it replaces the
 * previous rally's sections with this event: details, countdown, the two sprint lanes,
 * directions to Festino City and the live results. Picking an older rally from the
 * "Select event" list still shows that rally as before.
 */
(function () {
  'use strict';
  var EV = {
    key: 'boxing_day_2026',
    name: 'BOXING DAY CHAMPIONS SPRINT 2026',
    tagline: 'The Boxing Day racing tradition',
    start: new Date('2026-12-26T11:00:00+03:00'),     // Saturday 26 December 2026, 11:00 Kampala time
    endOfDay: new Date('2026-12-26T18:00:00+03:00'),
    dayStart: new Date('2026-12-26T06:00:00+03:00'),  // test times entered before this don't switch the page to LIVE
    showUntil: new Date('2027-01-10T00:00:00+03:00'), // front page goes back to normal after this
    dateText: 'Saturday 26th December 2026',
    venue: 'Festino City, Mukono',
    round: 'Round 4',
    organiser: 'Federation of Motorsport Clubs of Uganda',
    about: 'The traditional season-ending event on the motorsport calendar. As the final sprint of the year it brings drivers and co-drivers together for one last competitive outing, and fans together to celebrate another season of competition, skill and sportsmanship.',
    stages: [
      {code: 'SS1A', name: 'Loop 1', loop: 1},
      {code: 'SS1B', name: 'Loop 1', loop: 1},
      {code: 'SS2A', name: 'Loop 2', loop: 2, cancelled: true},
      {code: 'SS2B', name: 'Loop 2', loop: 2, cancelled: true}
    ],
    notice: 'Loop 2 (SS2A and SS2B) was red-flagged and cancelled. The final classification is after Loop 1.',
    results: 'https://tracking.rally-hub.app/results_public.php?event_id=15',
    eventId: 15,
    startListConfirmed: true,    // false: the start list shows 'Upcoming' only. true once the entry list is final.
    mapQuery: 'Festino City, Mukono, Uganda',
    // event sponsors (logos in fan_app/sponsors/), shown sliding along the bottom of the app
    sponsors: [
      ['ncs', 'National Council of Sports', 211], ['kcb', 'KCB Bank', 199], ['sting', 'Sting', 99], ['cbs', 'CBS Radio 88.1 / 88.2 / 106.1 FM', 103],
      ['momo', 'MoMo from MTN', 203], ['luba', 'Luba Properties Ltd', 140], ['plascon', 'Plascon', 215],
      ['bondstar', 'Bond Star', 101], ['smk', 'SMK Tyres', 105], ['roma', 'Roma Motors (U) Ltd', 259]
    ]
  };

  var params = new URLSearchParams(location.search);
  var chosen = params.get('rally');
  if (chosen && chosen !== EV.key) return;            // an older rally was picked: leave the page as it is
  if (new Date() > EV.showUntil && chosen !== EV.key) return;

  var base = (document.currentScript && document.currentScript.src) ? document.currentScript.src.replace(/[^\/]*$/, '') : 'https://tracking.rally-hub.app/fan_app/';
  var statusUrl = base.replace(/fan_app\/$/, '') + 'api/fan_results_status.php?event_id=' + EV.eventId;
  var startListUrl = base.replace(/fan_app\/$/, '') + 'api/fan_start_list.php?event_id=' + EV.eventId;
  var mapsDir = 'https://www.google.com/maps/dir/?api=1&destination=' + encodeURIComponent(EV.mapQuery);
  var mapsEmbed = 'https://maps.google.com/maps?q=' + encodeURIComponent(EV.mapQuery) + '&z=14&output=embed';

  var css = '' +
    '.bd-wrap{--bd-card:#fff;--bd-line:#e2e8f0;--bd-text:#0f172a;--bd-mute:#64748b;--bd-soft:#f1f5f9;margin:0 0 2rem}' +
    'body.dark .bd-wrap{--bd-card:#111a2e;--bd-line:#1f2b44;--bd-text:#f1f5f9;--bd-mute:#94a3b8;--bd-soft:#0f172a}' +
    '.bd-hero{position:relative;border-radius:22px;overflow:hidden;background:var(--bd-card);border:1px solid var(--bd-line);box-shadow:0 20px 50px -20px rgba(225,6,0,.35)}' +
    '.bd-hero::before{content:"";position:absolute;inset:0 0 auto 0;height:6px;background:linear-gradient(90deg,#e10600,#f59e0b,#facc15,#111);z-index:2}' +
    '.bd-hero-grid{display:grid;grid-template-columns:minmax(0,430px) 1fr;gap:0;align-items:stretch}' +
    '.bd-poster{display:flex;align-items:center;justify-content:center;background:#0b0f19}.bd-poster img{display:block;width:100%;height:auto}' +
    '.bd-info{padding:1.6rem 1.6rem 1.4rem;color:var(--bd-text);min-width:0}' +
    '.bd-tag{display:inline-flex;align-items:center;gap:.45rem;font:800 .66rem/1 Inter,sans-serif;letter-spacing:2px;text-transform:uppercase;color:#b45309;background:#fff5db;border:1px solid #fde4a5;padding:.42rem .75rem;border-radius:999px}' +
    '.bd-tag i{width:8px;height:8px;border-radius:50%;background:#f59e0b;animation:bdPing 1.6s infinite}' +
    '@keyframes bdPing{0%{box-shadow:0 0 0 0 rgba(245,158,11,.6)}70%{box-shadow:0 0 0 8px rgba(245,158,11,0)}100%{box-shadow:0 0 0 0 rgba(245,158,11,0)}}' +
    '.bd-info h2{font:900 clamp(1.45rem,3.4vw,2.4rem)/1.08 Inter,sans-serif;margin:.8rem 0 .3rem;letter-spacing:-.3px;overflow-wrap:anywhere;hyphens:auto}' +
    '.bd-info .bd-line{color:#e10600;font-weight:700;font-style:italic;margin:0 0 .9rem}' +
    '.bd-info p.bd-about{color:var(--bd-mute);font-size:.92rem;line-height:1.6;margin:0 0 1rem}' +
    '.bd-facts{display:grid;gap:.55rem;margin:0 0 1rem;padding:0;list-style:none}' +
    '.bd-facts li{display:flex;align-items:center;gap:.75rem;font-size:.95rem}' +
    '.bd-facts li>i{flex:0 0 38px;height:38px;border-radius:11px;display:grid;place-items:center;color:#fff;background:linear-gradient(135deg,#e10600,#ff7a3d);font-size:.95rem}' +
    '.bd-facts b{display:block}.bd-facts small{color:var(--bd-mute);font-size:.78rem}' +
    '.bd-org{display:flex;align-items:center;gap:.8rem;padding:.7rem .9rem;border-radius:14px;background:var(--bd-soft);border:1px solid var(--bd-line)}' +
    '.bd-org img{height:42px;width:auto;background:#fff;border-radius:8px;padding:3px}' +
    '.bd-org small{display:block;color:var(--bd-mute);font-size:.72rem}.bd-org b{font-size:.92rem}' +
    '.bd-btns{display:flex;flex-wrap:wrap;gap:.6rem;margin-top:1rem}' +
    '.bd-btn{display:inline-flex;align-items:center;gap:.5rem;border-radius:999px;padding:.7rem 1.2rem;font:700 .88rem Inter,sans-serif;text-decoration:none;cursor:pointer;border:0}' +
    '.bd-btn.red{background:linear-gradient(135deg,#e10600,#ff4d3d);color:#fff;box-shadow:0 8px 20px -6px rgba(225,6,0,.55)}' +
    '.bd-btn.ghost{background:var(--bd-card);color:var(--bd-text);border:1px solid var(--bd-line)}' +
    '.bd-count{margin-top:1.4rem;border-radius:22px;padding:1.4rem 1rem;text-align:center;color:#fff;background:radial-gradient(ellipse at 80% 0%,rgba(250,204,21,.35),transparent 60%),linear-gradient(135deg,#b30000,#e10600 55%,#ff5a1f)}' +
    '.bd-count h3{margin:0 0 .3rem;font:800 .78rem Inter,sans-serif;letter-spacing:3px;text-transform:uppercase;opacity:.9}' +
    '.bd-count .bd-when{font-size:.9rem;opacity:.95;margin-bottom:.9rem}' +
    '.bd-segs{display:flex;justify-content:center;gap:.6rem}' +
    '.bd-seg{min-width:74px;background:rgba(255,255,255,.14);border:1px solid rgba(255,255,255,.25);border-radius:16px;padding:.7rem .4rem;backdrop-filter:blur(4px)}' +
    '.bd-seg b{display:block;font:900 2.3rem/1 Inter,monospace;font-variant-numeric:tabular-nums}' +
    '.bd-seg span{font:700 .62rem Inter,sans-serif;letter-spacing:2px;text-transform:uppercase;opacity:.85}' +
    '.bd-live{font:900 1.6rem Inter,sans-serif;letter-spacing:1px}' +
    '.bd-stages{display:grid;grid-template-columns:1fr 1fr;gap:1rem;margin-top:1rem}' +
    '.bd-stage{background:var(--bd-card);border:1px solid var(--bd-line);border-radius:18px;padding:1.1rem;color:var(--bd-text);display:flex;gap:.9rem;align-items:center}' +
    '.bd-stage .bd-code{flex:0 0 58px;height:58px;border-radius:14px;display:grid;place-items:center;font:900 .95rem Inter,sans-serif;color:#fff;background:#0f172a}' +
    '.bd-stage.lane-b .bd-code{background:#e10600}' +
    '.bd-tick{background:var(--bd-card);border:1px solid var(--bd-line);border-radius:18px;padding:1rem 1.1rem;margin:1rem 0;color:var(--bd-text)}' +
    '.bd-tick-h{display:flex;justify-content:space-between;align-items:center;gap:.6rem;flex-wrap:wrap;margin-bottom:.5rem}.bd-tick-h b{font:800 .95rem Inter,sans-serif}.bd-tick-h b i{color:#e10600}' +
    '.bd-tick-h span{display:flex;gap:.4rem;flex-wrap:wrap}' +
    '.bd-tick-btn{border:1px solid var(--bd-line);background:transparent;color:var(--bd-text);border-radius:999px;padding:.35rem .75rem;font:700 .75rem Inter,sans-serif;cursor:pointer;text-decoration:none;display:inline-flex;gap:.35rem;align-items:center}' +
    '.bd-tick-btn.on{background:#e10600;border-color:#e10600;color:#fff}' +
    '#bdTickList{list-style:none;margin:0;padding:0}#bdTickList li{display:flex;align-items:center;gap:.6rem;padding:.55rem 0;border-top:1px solid var(--bd-line)}' +
    '#bdTickList .tm{font:700 .72rem ui-monospace,Menlo,monospace;color:var(--bd-mute);min-width:62px}#bdTickList .ic{font-size:1.1rem}' +
    '#bdTickList b{display:block;font:700 .88rem Inter,sans-serif}#bdTickList small{color:var(--bd-mute);font-size:.78rem}#bdTickList li.finish b{color:#16a34a}#bdTickList li.dnf b{color:#d7263d}' +
    '#bdToasts{position:fixed;top:calc(12px + env(safe-area-inset-top));left:50%;transform:translateX(-50%);z-index:2147482000;display:flex;flex-direction:column;gap:8px;width:min(92vw,420px);pointer-events:none}' +
    '.bd-toast{pointer-events:auto;cursor:pointer;display:flex;align-items:center;gap:.7rem;background:#0f172a;color:#fff;border-radius:14px;padding:.75rem .95rem;box-shadow:0 10px 30px rgba(0,0,0,.35);border-left:5px solid #f59e0b;animation:bdIn .35s ease;transition:opacity .4s,transform .4s}' +
    '.bd-toast.finish{border-left-color:#16a34a}.bd-toast.dnf{border-left-color:#d7263d}.bd-toast.out{opacity:0;transform:translateY(-10px)}' +
    '.bd-toast .ic{font-size:1.4rem}.bd-toast b{display:block;font:800 .92rem Inter,sans-serif}.bd-toast small{color:#cbd5e1;font-size:.8rem}' +
    '@keyframes bdIn{from{opacity:0;transform:translateY(-14px)}to{opacity:1;transform:none}}' +
    '.bd-loop{grid-column:1/-1;display:flex;align-items:center;gap:.6rem;margin:.4rem 0 -.3rem;font:900 .8rem Inter,sans-serif;letter-spacing:2px;color:var(--bd-mute)}' +
    '.bd-loop:after{content:"";flex:1;height:1px;background:var(--bd-line)}.bd-loop:first-child{margin-top:0}' +
    '.bd-stage h4{margin:0;font:800 1.1rem Inter,sans-serif}.bd-stage p{margin:.2rem 0 0;color:var(--bd-mute);font-size:.82rem}' +
    '.bd-stage .bd-st{margin-left:auto;font:800 .62rem Inter,sans-serif;letter-spacing:1.5px;padding:.35rem .6rem;border-radius:999px;background:#fff5db;color:#b45309;white-space:nowrap}' +
    '.bd-stage .bd-st.live{background:#e10600;color:#fff}.bd-stage .bd-st.done{background:#dcfce7;color:#166534}.bd-stage .bd-st.cancel{background:#fee2e2;color:#b91c1c}' +
    '.bd-note{margin:.8rem 0 0;font-size:.82rem;color:var(--bd-mute);text-align:center}' +
    '.bd-sl{display:grid;grid-template-columns:repeat(auto-fill,minmax(320px,1fr));gap:.8rem}' +
    '.bd-start{background:var(--bd-card);border:1px solid var(--bd-line);border-radius:16px;overflow:hidden;color:var(--bd-text)}' +
    '.bd-start-h{display:flex;justify-content:space-between;align-items:center;padding:.55rem .9rem;background:var(--bd-soft);border-bottom:1px solid var(--bd-line);font:800 .72rem Inter,sans-serif;letter-spacing:1.5px;text-transform:uppercase;color:var(--bd-mute)}' +
    '.bd-start-h b{color:#e10600;font-size:.85rem;letter-spacing:.5px}' +
    '.bd-crew{display:grid;grid-template-columns:auto 54px 1fr;gap:.7rem;align-items:center;padding:.65rem .9rem}' +
    '.bd-crew+.bd-crew{border-top:1px dashed var(--bd-line)}' +
    '.bd-lane{font:800 .62rem Inter,sans-serif;letter-spacing:1px;padding:.3rem .5rem;border-radius:8px;background:#0f172a;color:#fff;white-space:nowrap}' +
    '.bd-crew:nth-child(3) .bd-lane{background:#e10600}' +
    '.bd-no{font:900 1.15rem Inter,sans-serif;color:#e10600;text-align:center}' +
    '.bd-crew b{display:block;font-size:.92rem}.bd-crew small{display:block;color:var(--bd-mute);font-size:.76rem;line-height:1.35}' +
    '.bd-empty{background:var(--bd-card);border:1px dashed var(--bd-line);border-radius:16px;padding:1.4rem;text-align:center;color:var(--bd-mute)}' +
    '.bd-empty i{font-size:1.6rem;color:#e10600;display:block;margin-bottom:.5rem}' +
    '.bd-pill{font:800 .62rem/1 Inter,sans-serif;letter-spacing:1.5px;text-transform:uppercase;font-style:normal;color:#b45309;background:#fff5db;border:1px solid #fde4a5;padding:.38rem .65rem;border-radius:999px;margin-left:.6rem;white-space:nowrap;order:1}' +
    '.bd-pill.live{color:#fff;background:#e10600;border-color:#e10600}.bd-pill.done{color:#166534;background:#dcfce7;border-color:#bbf7d0}' +
    '.bd-soon{display:flex;align-items:center;gap:1rem;background:var(--bd-card);border:1px solid var(--bd-line);border-radius:18px;padding:1.1rem 1.2rem;color:var(--bd-text)}' +
    '.bd-soon>i{flex:0 0 52px;height:52px;border-radius:14px;display:grid;place-items:center;font-size:1.3rem;color:#fff;background:linear-gradient(135deg,#e10600,#ff7a3d)}' +
    '.bd-soon b{display:block;font-size:1.02rem;margin-bottom:.2rem}.bd-soon p{margin:0;color:var(--bd-mute);font-size:.88rem;line-height:1.5}' +
    '.bd-soon .bd-pill{margin:0 0 .45rem;display:inline-block}' +
    '.bd-map{border-radius:18px;overflow:hidden;border:1px solid var(--bd-line);background:var(--bd-card)}' +
    '.bd-map iframe{display:block;width:100%;height:320px;border:0}' +
    '.bd-map .bd-map-foot{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:.6rem;padding:.9rem 1rem;color:var(--bd-text)}' +
    '.bd-map .bd-map-foot b{display:block}.bd-map .bd-map-foot small{color:var(--bd-mute)}' +
    '.bd-res{border-radius:18px;overflow:hidden;border:1px solid var(--bd-line);background:#fff}' +
    '.bd-res iframe{display:block;width:100%;height:820px;border:0}' +
    '.bd-res-bar{display:flex;flex-wrap:wrap;gap:.6rem;align-items:center;justify-content:space-between;margin:0 0 .8rem;color:var(--bd-mute);font-size:.85rem}' +
    '@media(max-width:820px){.bd-hero-grid{grid-template-columns:1fr}.bd-poster img{height:auto;max-width:520px;margin:0 auto}.bd-info{padding:1.2rem}}' +
    '@media(max-width:520px){.bd-stages{grid-template-columns:1fr}.bd-seg{min-width:62px}.bd-seg b{font-size:1.8rem}.bd-btn{flex:1 1 100%;justify-content:center}.bd-res iframe{height:700px}.bd-map iframe{height:260px}}';

  // Phones: app-style bottom tab bar, countdown first, no floating buttons over the content
  var mcss = '' +
    '#bdTabs{display:none}.bd-tiles{display:none}' +
    '.bd-past{margin:2rem 0 0}.bd-past>summary{list-style:none;cursor:pointer;text-align:center;font:700 .85rem Inter,sans-serif;color:var(--bd-mute,#64748b);padding:.8rem;border:1px dashed #cbd5e1;border-radius:14px}' +
    '.bd-past>summary::-webkit-details-marker{display:none}.bd-past[open]>summary{margin-bottom:1rem}' +
    '.bd-res iframe{transition:height .2s}' +
    '#bdSpons{background:#fff;border-top:1px solid #e2e8f0;overflow:hidden;position:relative}' +
    'body.dark #bdSpons{background:#f8fafc}' +
    '#bdSpons .lbl{position:absolute;left:0;top:0;bottom:0;z-index:2;display:flex;align-items:center;padding:0 10px 0 12px;background:#fff;box-shadow:10px 0 12px 2px #fff;font:800 9px/1.15 Inter,system-ui,sans-serif;letter-spacing:1.2px;text-transform:uppercase;color:#94a3b8}' +
    'body.dark #bdSpons .lbl{background:#f8fafc;box-shadow:10px 0 12px 2px #f8fafc}' +
    '#bdSpons .trk{display:flex;align-items:center;gap:34px;width:max-content;padding:8px 0 8px 34px;animation:bdSlide var(--bd-dur,40s) linear infinite}' +
    '#bdSpons:hover .trk{animation-play-state:paused}' +
    '#bdSpons img{display:block;height:38px;width:auto;flex:0 0 auto}' +
    '@keyframes bdSlide{from{transform:translateX(0)}to{transform:translateX(-50%)}}' +
    '@media(prefers-reduced-motion:reduce){#bdSpons .trk{animation:none}#bdSpons{overflow-x:auto}}' +
    '@media(min-width:821px){#bdSpons{margin:2rem 0 0;border-radius:16px;border:1px solid #e2e8f0}#bdSpons img{height:54px}#bdSpons .trk{gap:52px;padding:14px 0 14px 52px}#bdSpons .lbl{font-size:10px}}' +
    '@media(max-width:820px){' +
      'body.bd-m{padding-bottom:calc(120px + env(safe-area-inset-bottom))}' +
      '#bdSpons{position:fixed;left:0;right:0;bottom:calc(63px + env(safe-area-inset-bottom));z-index:2147479999;box-shadow:0 -4px 14px -10px rgba(0,0,0,.3)}' +
      'body.bd-m .section-nav,body.bd-m .notif-toggle,body.bd-m #notifToggle,body.bd-m .scroll-top{display:none!important}' +
      'body.bd-m .hero{padding:1rem 1rem .9rem}body.bd-m .hero-logo{max-width:210px}body.bd-m .hero .tagline{font-size:.8rem;margin:.2rem 0 .5rem}' +
      'body.bd-m .theme-toggle{position:fixed;top:calc(6px + env(safe-area-inset-top));right:10px;bottom:auto;z-index:1000}' +
      'body.bd-m .theme-btn{width:34px;height:34px;font-size:.95rem;box-shadow:none;background:rgba(255,255,255,.22);border:1px solid rgba(255,255,255,.35)}' +
      'body.bd-m .stage-status-bar{padding-right:56px;font-size:.82rem}' +
      'body.bd-m .stage-status-bar.upcoming .theme-btn,body.bd-m .stage-status-bar.complete .theme-btn{color:inherit}' +
      'body.bd-m #rhPremium{display:none!important}' +
      '.bd-btn.pkg{background:#0f172a;color:#fff}.bd-btn.pkg b{color:#facc15}' +
      '.bd-wrap{display:flex;flex-direction:column}.bd-wrap>#bd-countdown{display:none}' +
      '.bd-wrap>.bd-count{order:-1;margin:0 0 1rem;padding:1.1rem .8rem}.bd-count .bd-when{margin-bottom:.7rem;font-size:.82rem}' +
      '.bd-hero-grid{display:flex;flex-direction:column}.bd-info{order:-1}' +
      '.bd-info p.bd-about{font-size:.88rem}' +
      '.bd-res{border-radius:14px}' +
      '#bdTabs{display:flex;position:fixed;left:0;right:0;bottom:0;z-index:2147480000;background:rgba(255,255,255,.97);border-top:1px solid #e2e8f0;padding:4px 4px calc(4px + env(safe-area-inset-bottom));backdrop-filter:blur(12px);-webkit-backdrop-filter:blur(12px);box-shadow:0 -6px 20px -12px rgba(0,0,0,.25)}' +
      'body.dark #bdTabs{background:rgba(11,17,32,.97);border-top-color:#1e293b}' +
      '#bdTabs a{flex:1 1 0;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:3px;min-height:54px;border-radius:12px;color:#64748b;text-decoration:none;font:700 .66rem/1.1 Inter,system-ui,sans-serif;-webkit-tap-highlight-color:transparent}' +
      '#bdTabs a i{font-size:1.15rem}#bdTabs a.on{color:#e10600}#bdTabs a.on i{transform:translateY(-1px)}' +
      'body.dark #bdTabs a{color:#94a3b8}body.dark #bdTabs a.on{color:#ff4d3d}' +
      '#bdTabs a:active{background:rgba(225,6,0,.08)}' +
      'body[data-bdtab=home] [data-tab]:not([data-tab=home]),body[data-bdtab=start] [data-tab]:not([data-tab=start]),' +
      'body[data-bdtab=results] [data-tab]:not([data-tab=results]),body[data-bdtab=map] [data-tab]:not([data-tab=map]),body[data-bdtab=hub] [data-tab]:not([data-tab=hub]){display:none!important}' +
      'body[data-bdtab]:not([data-bdtab=home]) .bd-wrap>.section-header:first-of-type{margin-top:.4rem}' +
      '.bd-tiles{display:grid;grid-template-columns:1fr 1fr;gap:.7rem;margin:0 0 1.2rem;order:-1}' +
      '.bd-tiles a{display:flex;flex-direction:column;gap:.2rem;padding:1rem .9rem;border-radius:18px;background:var(--bd-card);border:1px solid var(--bd-line);color:var(--bd-text);text-decoration:none;box-shadow:0 6px 18px -12px rgba(15,23,42,.35);-webkit-tap-highlight-color:transparent}' +
      '.bd-tiles a:active{transform:scale(.98)}' +
      '.bd-tiles i{width:42px;height:42px;border-radius:12px;display:grid;place-items:center;color:#fff;background:linear-gradient(135deg,#e10600,#ff7a3d);font-size:1.1rem;margin-bottom:.35rem}' +
      '.bd-tiles a:nth-child(2) i{background:linear-gradient(135deg,#0f172a,#334155)}.bd-tiles a:nth-child(3) i{background:linear-gradient(135deg,#047857,#10b981)}.bd-tiles a:nth-child(4) i{background:linear-gradient(135deg,#b45309,#f59e0b)}' +
      '.bd-tiles b{font:800 1rem Inter,sans-serif}.bd-tiles small{color:var(--bd-mute);font-size:.78rem}' +
      'body.bd-m .bd-info p.bd-about,body.bd-m .bd-btns a.bd-btn{display:none}' +
      'body.bd-m .hero .rally-badge{display:none}body.bd-m .hero{padding:.8rem 1rem .5rem}body.bd-m .hero-logo{max-width:170px}' +
      'body[data-bdtab=start] .bd-wrap>#bd-startlist{order:-3}body[data-bdtab=start] .bd-wrap>#bdStartList{order:-2}body[data-bdtab=start] .bd-wrap>#bd-stages{margin-top:1.6rem}' +
    '}';

  function esc(s) { return String(s).replace(/[&<>"]/g, function (c) { return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;'}[c]; }); }
  function header(id, icon, text, pill) { return '<div class="section-header" id="' + id + '"><i class="fas ' + icon + '"></i> <span>' + text + '</span>' + (pill ? '<em class="bd-pill" data-bd-pill>' + pill + '</em>' : '') + '</div>'; }

  function build() {
    var container = document.querySelector('.container');
    if (!container || document.getElementById('bdEvent')) return;
    var st = document.createElement('style'); st.textContent = css + mcss; document.head.appendChild(st);
    document.body.classList.add('bd-m');

    // Title and badge
    document.title = 'Rally Hub | ' + EV.name;
    document.querySelectorAll('.rally-badge').forEach(function (b) { b.textContent = EV.name; });
    document.querySelectorAll('.hero .tagline').forEach(function (t) { t.textContent = 'The Home of Live Motorsport. From live rally timing & results'; });

    // Hide the previous rally's own sections (its countdown, map, viewing points, start list, itinerary)
    var hideSel = ['.stats-grid', '#liveNowBanner', '#countdownContainer', '#nextStageBanner', '.map-container',
                   '.filter-buttons', '#viewingPointsList', '#startListContainer', '.schedule-table'];
    hideSel.forEach(function (s) { document.querySelectorAll(s).forEach(function (el) { el.style.display = 'none'; }); });
    document.querySelectorAll('.container > .section-header').forEach(function (h) {
      if (h.id !== 'sec-fankit' && h.id !== 'sec-fanhub') h.style.display = 'none';
    });
    document.querySelectorAll('.tip-box p').forEach(function (p) { if (/#\w+Rally|#KCB|#NRC/.test(p.textContent)) p.textContent = '#BoxingDaySprint #FMU #RallyHub'; });

    // Top status bar: show this event instead of the previous rally's schedule
    var bar = document.getElementById('stageStatusBar');
    if (bar) {
      bar.id = 'bdStatusBar';                          // the page's own updater no longer finds it
      statusBar = {bar: bar, text: document.getElementById('stageStatusText'), clock: document.getElementById('stageStatusTime')};
      if (statusBar.text) statusBar.text.id = 'bdStatusText';
      if (statusBar.clock) statusBar.clock.id = 'bdStatusTime';
    }

    // Section links
    var nav = document.getElementById('sectionNav');
    if (nav) nav.innerHTML =
      '<a href="#bd-countdown"><i class="fas fa-hourglass-half"></i> Countdown</a>' +
      '<a href="#bd-stages"><i class="fas fa-flag-checkered"></i> Stages</a>' +
      '<a href="#bd-startlist"><i class="fas fa-list-ol"></i> Start List</a>' +
      '<a href="#bd-directions"><i class="fas fa-diamond-turn-right"></i> Directions</a>' +
      '<a href="#bd-results"><i class="fas fa-trophy"></i> Results</a>' +
      '<a href="#sec-fanhub"><i class="fas fa-bolt"></i> Fan Hub</a>' +
      '<a href="#sec-fankit"><i class="fas fa-backpack"></i> Fan Kit</a>';

    // Event selector: this event first; choosing it shows the front page
    var sel = document.getElementById('rallySelect');
    if (sel && !sel.querySelector('option[value="' + EV.key + '"]')) {
      var o = document.createElement('option'); o.value = EV.key; o.textContent = EV.name;
      sel.insertBefore(o, sel.firstChild); sel.value = EV.key;
    }
    var loadBtn = document.getElementById('loadEventBtn');
    if (loadBtn) loadBtn.addEventListener('click', function (e) {
      if (sel && sel.value === EV.key) { e.stopImmediatePropagation(); location.href = location.pathname; }
    }, true);

    var lastLoop = null;
    var stagesHtml = EV.stages.map(function (s) {
      var head = s.loop !== lastLoop ? '<div class="bd-loop">LOOP ' + s.loop + '</div>' : ''; lastLoop = s.loop;
      return head + '<div class="bd-stage' + (/B$/i.test(s.code) ? ' lane-b' : '') + '"><div class="bd-code">' + esc(s.code) + '</div><div><h4>' + esc(s.name) + '</h4>' +
        '<p><i class="fas fa-clock"></i> ' + (s.loop === 1 ? 'Start 11:00' : 'After Loop 1') + ' &nbsp;·&nbsp; two cars per start</p></div>' +
        (s.cancelled ? '<span class="bd-st cancel">CANCELLED</span>' : '<span class="bd-st" data-bd-st>UPCOMING</span>') + '</div>';
    }).join('');

    var wrap = document.createElement('div'); wrap.className = 'bd-wrap'; wrap.id = 'bdEvent';
    wrap.innerHTML =
      '<div class="bd-hero"><div class="bd-hero-grid">' +
        '<a class="bd-poster" href="' + base + 'boxing-day-2026.webp?v=2" target="_blank" rel="noopener"><img src="' + base + 'boxing-day-2026.webp?v=2" alt="' + esc(EV.name) + ' poster" width="1073" height="1466"></a>' +
        '<div class="bd-info">' +
          '<span class="bd-tag"><i></i>Upcoming event</span>' +
          '<h2>' + esc(EV.name) + '</h2><p class="bd-line">' + esc(EV.tagline) + '</p>' +
          '<p class="bd-about">' + esc(EV.about) + '</p>' +
          '<ul class="bd-facts">' +
            '<li><i class="far fa-calendar-alt"></i><div><b>' + esc(EV.dateText) + '</b><small>First start 11:00 · one-day sprint</small></div></li>' +
            '<li><i class="fas fa-location-dot"></i><div><b>' + esc(EV.venue) + '</b><small>Venue and spectator area</small></div></li>' +
            '<li><i class="fas fa-trophy"></i><div><b>' + esc(EV.round) + '</b><small>4 stages: SS1A and SS1B (Loop 1), SS2A and SS2B (Loop 2)</small></div></li>' +
          '</ul>' +
          '<div class="bd-org"><img src="' + base + 'fmu-logo.png" alt="FMU logo"><div><small>Organised under the</small><b>' + esc(EV.organiser) + '</b></div></div>' +
          '<div class="bd-btns"><a class="bd-btn red" href="' + mapsDir + '" target="_blank" rel="noopener"><i class="fas fa-diamond-turn-right"></i> Get directions</a>' +
          '<a class="bd-btn ghost" href="#bd-results"><i class="fas fa-trophy"></i> Live results</a>' +
          '<button type="button" class="bd-btn pkg" id="bdPkg" hidden><b>&#9733;</b> Fan packages</button></div>' +
        '</div>' +
      '</div></div>' +

      header('bd-countdown', 'fa-hourglass-half', 'COUNTDOWN TO THE START') +
      '<div class="bd-count"><h3>Boxing Day Champions Sprint</h3><div class="bd-when">' + esc(EV.dateText) + ' · 11:00 AM · ' + esc(EV.venue) + '</div>' +
        '<div id="bdCountBody"><div class="bd-segs">' +
          '<div class="bd-seg"><b data-u="d">-</b><span>Days</span></div><div class="bd-seg"><b data-u="h">-</b><span>Hrs</span></div>' +
          '<div class="bd-seg"><b data-u="m">-</b><span>Min</span></div><div class="bd-seg"><b data-u="s">-</b><span>Sec</span></div>' +
        '</div></div></div>' +

      header('bd-stages', 'fa-flag-checkered', 'STAGES') +
      '<div class="bd-stages">' + stagesHtml + '</div>' +
      '<p class="bd-note">Sprint format: two cars start simultaneously, side by side. Each crew drives SS1A and SS1B in Loop 1, then SS2A and SS2B in Loop 2.' +
        (EV.notice ? ' <b>' + esc(EV.notice) + '</b>' : '') + '</p>' +

      header('bd-startlist', 'fa-list-ol', 'START LIST', 'Upcoming') +
      '<div id="bdStartList"><div class="bd-empty"><i class="fas fa-list-ol"></i>Loading the start list&hellip;</div></div>' +

      header('bd-directions', 'fa-diamond-turn-right', 'DIRECTIONS · FESTINO CITY, MUKONO') +
      '<div class="bd-map"><iframe loading="lazy" referrerpolicy="no-referrer-when-downgrade" title="Map of Festino City, Mukono" src="' + mapsEmbed + '"></iframe>' +
        '<div class="bd-map-foot"><div><b>' + esc(EV.venue) + '</b><small>On the day, please follow the event signage and the marshals&rsquo; instructions</small></div>' +
        '<a class="bd-btn red" href="' + mapsDir + '" target="_blank" rel="noopener"><i class="fas fa-location-arrow"></i> Open in Google Maps</a></div></div>' +

      header('bd-results', 'fa-trophy', 'LIVE RESULTS') +
      '<div id="bdTicker" class="bd-tick" hidden><div class="bd-tick-h"><b><i class="fas fa-bolt"></i> Latest on the stages</b>' +
        '<span><button type="button" id="bdSound" class="bd-tick-btn" aria-pressed="false">\ud83d\udd14 Sound off</button>' +
        '<a class="bd-tick-btn" href="' + EV.results + '&alerts=1"><i class="fas fa-mobile-screen"></i> Phone alerts</a></span></div>' +
        '<ul id="bdTickList"></ul></div>' +
      '<div id="bdResBox"><div class="bd-soon"><i class="fas fa-stopwatch"></i><div><span class="bd-pill">Upcoming</span>' +
        '<b>Live results will appear here</b><p>Follow every stage time as it happens, from the first start at 11:00 on Saturday 26 December. Check back here to catch up on the action.</p></div></div></div>';

    container.insertBefore(wrap, container.firstChild);

    // Fan packages: on phones a button in the event card instead of the floating pill (it covered the page)
    var pkg = document.getElementById('bdPkg');
    if (pkg) {
      pkg.addEventListener('click', function () { if (window.RHFan) window.RHFan.open(); });
      var inApp = !!window.RHNative || /RallyHubFanApp\//.test(navigator.userAgent || '');
      var showPkg = function () { pkg.hidden = inApp || !window.RHFan || window.RHFan.member(); };
      showPkg(); setTimeout(showPkg, 1500); setTimeout(showPkg, 5000);
    }

    // Past events: the event picker moves from the top of the page to the bottom
    var selSec = document.querySelector('.selector-section');
    if (selSec) {
      var past = document.createElement('details'); past.className = 'bd-past';
      past.innerHTML = '<summary><i class="fas fa-clock-rotate-left"></i> Past events</summary>';
      past.appendChild(selSec); container.appendChild(past);
    }

    // Phones: each tab is its own screen (Home, Start list, Results, Map), not one long page
    var wrapEl = document.getElementById('bdEvent');
    var over = new Date() >= EV.endOfDay;   // the event has finished
    var tiles = document.createElement('div'); tiles.className = 'bd-tiles';
    tiles.innerHTML =
      (over ? '<a href="#start"><i class="fas fa-list-ol"></i><b>Entry list</b><small>Crews and stages</small></a>' +
              '<a href="#results"><i class="fas fa-trophy"></i><b>Results</b><small>Final times</small></a>'
            : '<a href="#start"><i class="fas fa-list-ol"></i><b>Start list</b><small>Who is racing</small></a>' +
              '<a href="#results"><i class="fas fa-trophy"></i><b>Live results</b><small>Stage times</small></a>') +
      '<a href="#map"><i class="fas fa-location-dot"></i><b>Directions</b><small>Get to Festino City</small></a>' +
      '<a href="' + EV.results + '&alerts=1"><i class="fas fa-bell"></i><b>Alerts</b><small>Stage starts, finishes, leaders</small></a>';
    var countEl = wrapEl.querySelector('.bd-count'); countEl.parentNode.insertBefore(tiles, countEl.nextSibling);
    function tag(el, t) { if (el) el.setAttribute('data-tab', t); }
    tag(document.querySelector('.hero'), 'home'); tag(wrapEl.querySelector('.bd-hero'), 'home');
    tag(document.getElementById('bd-countdown'), 'home'); tag(countEl, 'home'); tag(tiles, 'home');
    ['bd-stages', 'bd-startlist', 'bdStartList'].forEach(function (id) { tag(document.getElementById(id), 'start'); });
    tag(wrapEl.querySelector('.bd-stages'), 'start'); tag(wrapEl.querySelector('.bd-note'), 'start');
    tag(document.getElementById('bd-directions'), 'map'); tag(wrapEl.querySelector('.bd-map'), 'map');
    tag(document.getElementById('bd-results'), 'results'); tag(document.getElementById('bdResBox'), 'results'); tag(document.getElementById('bdTicker'), 'results');
    liveAlerts();
    var fk = document.getElementById('sec-fankit');                 // fan survival kit goes with the map
    for (var el = fk; el; el = el.nextElementSibling) { if (el.classList.contains('bd-past')) { tag(el, 'home'); break; } tag(el, 'map'); }
    tag(document.querySelector('footer'), 'home');
    tag(document.getElementById('sec-fanhub'), 'hub'); tag(document.getElementById('rhHub'), 'hub');   // fan hub (fan_hub.js), if it is already on the page

    var tabs = document.createElement('nav'); tabs.id = 'bdTabs'; tabs.setAttribute('aria-label', 'Sections');
    tabs.innerHTML =
      '<a href="#home" data-t="home"><i class="fas fa-house"></i>Home</a>' +
      '<a href="#start" data-t="start"><i class="fas fa-list-ol"></i>' + (over ? 'Entry list' : 'Start list') + '</a>' +
      '<a href="#results" data-t="results"><i class="fas fa-trophy"></i>Results</a>' +
      '<a href="#hub" data-t="hub"><i class="fas fa-bolt"></i>Live</a>' +
      '<a href="#map" data-t="map"><i class="fas fa-map-location-dot"></i>Map</a>' +
      '<a href="' + EV.results + '&alerts=1" data-t="alerts"><i class="fas fa-bell"></i>Alerts</a>';
    document.body.appendChild(tabs);

    // Sponsors: their logos slide along the bottom (phones: just above the tabs; computers: above the footer)
    if (EV.sponsors && EV.sponsors.length) {
      var sp = document.createElement('div'); sp.id = 'bdSpons'; sp.setAttribute('aria-label', 'Event sponsors');
      var one = EV.sponsors.map(function (x) { return '<img src="' + base + 'sponsors/' + x[0] + '.webp?v=1" alt="' + esc(x[1]) + '" width="' + x[2] + '" height="96" loading="lazy" decoding="async">'; }).join('');
      sp.innerHTML = '<span class="lbl">Event<br>sponsors</span><div class="trk">' + one + one.replace(/alt="[^"]*"/g, 'alt="" aria-hidden="true"') + '</div>';
      sp.style.setProperty('--bd-dur', (EV.sponsors.length * 4.5) + 's');
      var foot = document.querySelector('footer');
      if (window.matchMedia('(max-width: 820px)').matches || !foot) document.body.appendChild(sp); else foot.parentNode.insertBefore(sp, foot);
    }

    var phone = window.matchMedia('(max-width: 820px)');
    var ALIAS = {'': 'home', home: 'home', top: 'home', 'bd-countdown': 'home', start: 'start', 'bd-startlist': 'start', 'bd-stages': 'start',
                 results: 'results', 'bd-results': 'results', map: 'map', 'bd-directions': 'map', 'sec-fankit': 'map', hub: 'hub', 'sec-fanhub': 'hub'};
    function showTab(fromHash) {
      var h = location.hash.replace('#', ''), t = ALIAS[h];
      if (!t) return;                                               // some other link on the page: leave it
      if (!phone.matches) {                                         // computers: one page as before, jump to the section
        document.body.removeAttribute('data-bdtab');
        var target = document.getElementById({home: 'bdEvent', start: 'bd-startlist', results: 'bd-results', map: 'bd-directions', hub: 'sec-fanhub'}[t]);
        if (fromHash && target && h !== '' ) target.scrollIntoView({behavior: 'smooth', block: 'start'});
        return;
      }
      document.body.setAttribute('data-bdtab', t);
      tabs.querySelectorAll('a').forEach(function (a) { a.classList.toggle('on', a.getAttribute('data-t') === t); });
      window.scrollTo(0, 0);
    }
    window.addEventListener('hashchange', function () { showTab(true); });
    if (phone.addEventListener) phone.addEventListener('change', function () { showTab(false); });
    showTab(false);
    if (!location.hash && phone.matches) document.body.setAttribute('data-bdtab', 'home'), tabs.querySelector('[data-t=home]').classList.add('on');

    // The results page inside tells us its height: show it whole, no scroll box inside the page
    window.addEventListener('message', function (e) {
      if (!/^https:\/\/([a-z0-9-]+\.)*rally-hub\.app$/.test(e.origin) && e.origin !== location.origin) return;
      var d = e.data; if (!d || d.rhResultsHeight == null) return;
      var f = document.getElementById('bdResults'); if (!f) return;
      var h = Math.max(400, Math.min(20000, Math.ceil(+d.rhResultsHeight) || 0));
      if (Math.abs(f.offsetHeight - h) > 4) f.style.height = h + 'px';
    });
    tick(); setInterval(tick, 1000);
    loadStartList(); if (EV.startListConfirmed) setInterval(loadStartList, 300000);
    checkTimes(); setInterval(checkTimes, 60000);
  }

  function showResults(done) {
    var box = document.getElementById('bdResBox'); if (!box || box.getAttribute('data-on')) return;
    box.setAttribute('data-on', '1');
    box.innerHTML = '<div class="bd-res-bar"><span id="bdResNote">' + (done ? 'Final results after Loop 1. Open the full results page for every stage and class.' : 'Live: times appear as soon as the marshals record them.') + '</span>' +
      '<a class="bd-btn ghost" href="' + EV.results + '" target="_blank" rel="noopener"><i class="fas fa-up-right-from-square"></i> Full results page</a></div>' +
      '<div class="bd-res"><iframe id="bdResults" title="Live results" src="' + EV.results + '&embed=1"></iframe></div>';
  }

  var SOON_START = '<div class="bd-soon"><i class="fas fa-list-ol"></i><div><span class="bd-pill">Upcoming</span><b>Official start list</b><p>The crews and their start order will be published here ahead of the event.</p></div></div>';

  function loadStartList() {
    var box = document.getElementById('bdStartList'); if (!box) return;
    if (!EV.startListConfirmed) { box.innerHTML = SOON_START; return; }
    fetch(startListUrl, {cache: 'no-store'}).then(function (r) { return r.json(); }).then(function (d) {
      if (!d || !d.published || !d.entries || !d.entries.length) {
        box.innerHTML = '<div class="bd-soon"><i class="fas fa-list-ol"></i><div><span class="bd-pill">Upcoming</span><b>Official start list</b><p>The crews and their start order will be published here ahead of the event.</p></div></div>';
        return;
      }
      var groups = [], byG = {};
      d.entries.forEach(function (e) { if (!byG[e.group]) { byG[e.group] = {g: e.group, time: e.time, crews: []}; groups.push(byG[e.group]); } byG[e.group].crews.push(e); });
      box.innerHTML = '<div class="bd-sl">' + groups.map(function (g) {
        return '<div class="bd-start"><div class="bd-start-h"><span>Start ' + g.g + '</span>' + (g.time ? '<b><i class="fas fa-clock"></i> ' + esc(g.time) + '</b>' : '') + '</div>' +
          g.crews.map(function (c) {
            var sub = [c.co_driver, c.vehicle, [c.class, c.division].filter(Boolean).join(' · ')].filter(function (x) { return x && x !== 'TBA'; });
            return '<div class="bd-crew">' + (c.lane ? '<span class="bd-lane">SS1' + esc(c.lane) + '</span>' : '<span></span>') +
              '<span class="bd-no">#' + esc(c.car) + '</span><div><b>' + esc(c.driver) + '</b><small>' + sub.map(esc).join('<br>') + '</small></div></div>';
          }).join('') + '</div>';
      }).join('') + '</div><p class="bd-note">' + d.entries.length + ' crews · first start ' + esc(d.first_start) + '</p>';
    }).catch(function () {
      if (!box.querySelector('.bd-sl')) box.innerHTML = '<div class="bd-soon"><i class="fas fa-list-ol"></i><div><span class="bd-pill">Upcoming</span><b>Official start list</b><p>The crews and their start order will be published here ahead of the event.</p></div></div>';
    });
  }

  // Live results show as soon as the first stage time is captured, even before the scheduled start
  var hasTimes = false;
  function checkTimes() {
    if (hasTimes || new Date() >= EV.endOfDay || new Date() < EV.dayStart) return;
    fetch(statusUrl, {cache: 'no-store'}).then(function (r) { return r.json(); })
      .then(function (d) { if (d && d.times > 0) { hasTimes = true; tick(); } }).catch(function () {});
  }

  var statusBar = null;
  function tick() {
    var now = new Date(), body = document.getElementById('bdCountBody');
    if (!body) return;
    var diff = EV.start - now, done = now >= EV.endOfDay, live = (diff <= 0 || (hasTimes && now >= EV.dayStart)) && !done;
    if (diff > 0 && !live) {
      var s = Math.floor(diff / 1000), v = {d: Math.floor(s / 86400), h: Math.floor(s % 86400 / 3600), m: Math.floor(s % 3600 / 60), s: s % 60};
      body.querySelectorAll('[data-u]').forEach(function (el) { var n = v[el.getAttribute('data-u')]; el.textContent = el.getAttribute('data-u') === 'd' ? n : String(n).padStart(2, '0'); });
    } else if (!body.getAttribute('data-state') || body.getAttribute('data-state') !== (done ? 'done' : 'live')) {
      body.setAttribute('data-state', done ? 'done' : 'live');
      body.innerHTML = done
        ? '<div class="bd-live"><i class="fas fa-flag-checkered"></i> FINISHED</div><a class="bd-btn ghost" style="margin-top:.8rem" href="#bd-results">View the results</a>'
        : '<div class="bd-live"><i class="fas fa-broadcast-tower"></i> LIVE NOW</div><a class="bd-btn ghost" style="margin-top:.8rem" href="#bd-results">Live results</a>';
      document.querySelectorAll('[data-bd-st]').forEach(function (el) { el.textContent = done ? 'FINISHED' : 'LIVE'; el.className = 'bd-st ' + (done ? 'done' : 'live'); });
      var tag = document.querySelector('.bd-tag'); if (tag) tag.lastChild.textContent = done ? 'Finished' : 'Live now';
      if (done) {
        [['bd-countdown', 'EVENT STATUS'], ['bd-results', 'RESULTS'], ['bd-startlist', 'ENTRY LIST']].forEach(function (h) {
          var el = document.querySelector('#' + h[0] + ' > span'); if (el) el.textContent = h[1]; });
        document.querySelectorAll('.bd-btns a[href="#bd-results"]').forEach(function (a) { a.innerHTML = '<i class="fas fa-trophy"></i> Results'; });
      }
      showResults(done);
      var note = document.getElementById('bdResNote'); if (note) note.textContent = done ? 'Final results after Loop 1. Open the full results page for every stage and class.' : 'Live: times appear as soon as the marshals record them.';
      document.querySelectorAll('[data-bd-pill]').forEach(function (el) { el.textContent = done ? 'Finished' : 'Live'; el.className = 'bd-pill ' + (done ? 'done' : 'live'); });
    }
    if (statusBar && statusBar.text) {
      var label = done ? 'Finished: Boxing Day Champions Sprint' : live ? 'LIVE: Boxing Day Champions Sprint' : 'Next: Boxing Day Champions Sprint';
      if (diff > 0 && !live) { var dd = Math.floor(diff / 864e5), hh = Math.floor(diff % 864e5 / 36e5), mm = Math.floor(diff % 36e5 / 6e4);
        label += ' \u2014 in ' + (dd ? dd + 'd ' : '') + hh + 'h ' + mm + 'm'; }
      statusBar.bar.className = 'stage-status-bar ' + (done ? 'complete' : live ? 'live' : 'upcoming');
      if (statusBar.text.textContent !== label) statusBar.text.textContent = label;
      if (statusBar.clock) statusBar.clock.textContent = done || live ? '' : 'Sat 26 Dec 11:00';
    }
  }

  // ── Live alerts: a pop-up for every start and finish while the page is open, plus the "Latest on the stages" list ──
  function liveAlerts() {
    var feedUrl = base.replace(/fan_app\/$/, '') + 'api/fan_live_feed.php?event_id=' + EV.eventId;
    var seen = {}, first = true, box = document.getElementById('bdTicker'), list = document.getElementById('bdTickList');
    var snd = document.getElementById('bdSound'), soundOn = false;
    try { soundOn = localStorage.getItem('rhFanSound') === '1'; } catch (e) {}
    function paintSound() { if (snd) { snd.textContent = soundOn ? '\ud83d\udd14 Sound on' : '\ud83d\udd15 Sound off'; snd.setAttribute('aria-pressed', soundOn ? 'true' : 'false'); snd.className = 'bd-tick-btn' + (soundOn ? ' on' : ''); } }
    paintSound();
    if (snd) snd.addEventListener('click', function () { soundOn = !soundOn; try { localStorage.setItem('rhFanSound', soundOn ? '1' : '0'); } catch (e) {} paintSound(); if (soundOn) beep('start'); });
    var actx = null;
    function beep(kind) {
      try {
        actx = actx || new (window.AudioContext || window.webkitAudioContext)();
        var tones = kind === 'start' ? [660, 660, 990] : [990, 1320];          // start signal: two short, one long
        tones.forEach(function (f, i) { var o = actx.createOscillator(), g = actx.createGain(); o.frequency.value = f; o.connect(g); g.connect(actx.destination);
          var t0 = actx.currentTime + i * 0.28, len = (kind === 'start' && i === 2) ? 0.45 : 0.16;
          g.gain.setValueAtTime(0.18, t0); g.gain.exponentialRampToValueAtTime(0.001, t0 + len); o.start(t0); o.stop(t0 + len); });
      } catch (e) {}
    }
    function fmt(t) { var m = Math.floor(t / 60), r = t - m * 60; return m + ':' + (r < 10 ? '0' : '') + r.toFixed(2); }
    function text(it) {
      var nm = String(it.stage || '').replace(/\blane\s*[A-Z]\b/ig, '').replace(/[()]/g, '').replace(/\s+/g, ' ').trim();   // no "Lane" on the fan site
      var who = '#' + it.car + (it.driver ? ' ' + it.driver : ''), st = it.code + (nm ? ' ' + nm : '');
      return it.kind === 'start' ? {i: '\ud83d\udea6', h: who + ' is away', b: 'Started ' + st}
           : it.kind === 'dnf' ? {i: '\u26a0\ufe0f', h: who + ' did not finish', b: st}
           : {i: '\ud83c\udfc1', h: who + ' finished', b: st + (it.time != null ? ' \u2014 ' + fmt(it.time) : '')};
    }
    var stack = null;
    function toast(it) {
      if (!stack) { stack = document.createElement('div'); stack.id = 'bdToasts'; document.body.appendChild(stack); }
      var t = text(it), el = document.createElement('div'); el.className = 'bd-toast ' + it.kind;
      el.innerHTML = '<span class="ic">' + t.i + '</span><div><b>' + esc(t.h) + '</b><small>' + esc(t.b) + '</small></div>';
      el.addEventListener('click', function () { location.hash = 'results'; el.remove(); });
      stack.insertBefore(el, stack.firstChild);
      while (stack.children.length > 3) stack.lastChild.remove();
      setTimeout(function () { el.classList.add('out'); setTimeout(function () { el.remove(); }, 400); }, 7000);
      if (soundOn) beep(it.kind === 'start' ? 'start' : 'finish');
      try { if (navigator.vibrate) navigator.vibrate(it.kind === 'start' ? [80, 60, 80] : 150); } catch (e) {}
    }
    function poll() {
      fetch(feedUrl, {cache: 'no-store'}).then(function (r) { return r.json(); }).then(function (d) {
        var items = (d && d.items) || [];
        if (box) box.hidden = !items.length;
        if (list) list.innerHTML = items.slice(0, 10).map(function (it) { var t = text(it);
          return '<li class="' + it.kind + '"><span class="tm">' + esc(String(it.at).substr(11, 8)) + '</span><span class="ic">' + t.i + '</span><div><b>' + esc(t.h) + '</b><small>' + esc(t.b) + '</small></div></li>'; }).join('');
        var fresh = items.filter(function (it) { return !seen[it.id]; });
        items.forEach(function (it) { seen[it.id] = 1; });
        if (!first && !document.hidden) fresh.slice(0, 3).reverse().forEach(toast);   // nothing pops up for what happened before the page was opened
        first = false;
      }).catch(function () {}).finally(function () { setTimeout(poll, document.hidden ? 20000 : 5000); });
    }
    poll();
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', build); else build();
})();
