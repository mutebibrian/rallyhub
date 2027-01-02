/*
 * Fan hub on fan.rally-hub.app: the same features as the Rally Hub app, for the featured event.
 * Loaded by fan_app.js. Adds one "FAN HUB" section (and a link in the section menu) with tabs:
 *   Live feed · My crews · Compare · Itinerary · Spectator guide · Safety · Championship · Fan zone
 * Data: api/fan_hub.php and api/fan_app.php on tracking.rally-hub.app (filled in by the organisers
 * on fan_app_admin.php). Members (fan package or free trial, see fan_welcome.js) get the live feed,
 * followed crews, split times, compare and the spectator guide; announcements, itinerary, safety,
 * championship and fan zone viewing are free.
 * Offline: every answer is kept in this browser; with no signal the last copy shows with
 * "No connection · last updated HH:MM".
 */
(function () {
  'use strict';
  if (window.RHHub) return;
  var BASE = (document.currentScript && document.currentScript.src || 'https://tracking.rally-hub.app/fan_app/fan_hub.js').replace(/[^\/]*$/, '');
  var ROOT = BASE.replace(/fan_app\/$/, '');
  var HUB = ROOT + 'api/fan_hub.php?a=';
  var APP = ROOT + 'api/fan_app.php?a=';
  var LS = {
    get: function (k) { try { return localStorage.getItem(k); } catch (e) { return null; } },
    set: function (k, v) { try { localStorage.setItem(k, v); } catch (e) { /* full or blocked */ } }
  };
  var S = { id: 0, tab: LS.get('rhHubTab') || 'feed', hub: null, feedFilter: 'all', cmpA: '', cmpB: '', split: 0, busy: {} };
  var following = []; try { following = JSON.parse(LS.get('rhHubFollow') || '[]') || []; } catch (e) { following = []; }

  function member() { return !!(window.RHFan && window.RHFan.member && window.RHFan.member()); }
  function token() { return LS.get('rhFanToken') || ''; }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]; }); }
  function hm(iso) { var m = /[T ](\d{2}):(\d{2})/.exec(iso || ''); return m ? m[1] + ':' + m[2] : ''; }
  function day(iso) { var d = new Date(String(iso || '').slice(0, 10) + 'T12:00:00'); return isNaN(d) ? '' : d.toLocaleDateString('en-GB', {weekday: 'short', day: 'numeric', month: 'short'}); }
  function t(s, dp) {
    if (s == null || isNaN(s)) return '–';
    dp = dp == null ? 1 : dp; var m = Math.floor(s / 60), r = s - m * 60, rs = r.toFixed(dp);
    if (parseFloat(rs) >= 60) { m++; rs = (0).toFixed(dp); }
    return (m ? m + ':' + (parseFloat(rs) < 10 ? '0' : '') : '') + rs;
  }
  function ago(ms) { var m = Math.round((Date.now() - ms) / 60000); return m < 1 ? 'just now' : m < 60 ? m + ' min ago' : Math.round(m / 60) + ' h ago'; }

  /** Fetch JSON; keep a copy; with no connection give the last copy back (marked offline). */
  function get(key, url) {
    var ctl = window.AbortController ? new AbortController() : null;
    var timer = setTimeout(function () { if (ctl) ctl.abort(); }, 15000);
    return fetch(url + (url.indexOf('?') >= 0 ? '&' : '?') + '_=' + Date.now(), ctl ? {signal: ctl.signal} : {})
      .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
      .then(function (d) { clearTimeout(timer); var at = Date.now(); LS.set('rhHub:' + key, JSON.stringify({d: d, at: at})); return {d: d, at: at, off: false}; })
      .catch(function (e) {
        clearTimeout(timer);
        var c = null; try { c = JSON.parse(LS.get('rhHub:' + key) || 'null'); } catch (x) { c = null; }
        if (c) return {d: c.d, at: c.at, off: true};
        throw e;
      });
  }
  function post(what, body, isForm) {
    return fetch(HUB + what, isForm ? {method: 'POST', body: body} : {method: 'POST', headers: {'Content-Type': 'text/plain;charset=UTF-8'}, body: JSON.stringify(body)})
      .then(function (r) { return r.json().then(function (j) { if (!r.ok) throw new Error(j.error || 'Not sent'); return j; }); });
  }
  function offNote(r) { return r && r.off ? '<div class="rhh-off">&#9729; No connection · last updated ' + new Date(r.at).toLocaleTimeString('en-GB', {hour: '2-digit', minute: '2-digit'}) + ' (' + ago(r.at) + ')</div>' : ''; }

  // ── styles ──
  var css = [
    '#rhHub{margin:10px 0 28px;font-family:inherit;color:#0f172a}',
    '#rhHub *{box-sizing:border-box}',
    '#rhHub .rhh-tabs{display:flex;gap:6px;overflow-x:auto;padding:4px 0 10px;scrollbar-width:none}',
    '#rhHub .rhh-tabs::-webkit-scrollbar{display:none}',
    '#rhHub .rhh-tab{flex:0 0 auto;border:1px solid #e2e8f0;background:#fff;color:#0f172a;border-radius:999px;padding:8px 14px;font-weight:700;font-size:13px;cursor:pointer;white-space:nowrap}',
    '#rhHub .rhh-tab.on{background:#e10600;border-color:#e10600;color:#fff}',
    '#rhHub .rhh-tab .lk{opacity:.7;margin-left:4px;font-size:11px}',
    '#rhHub .rhh-card{background:#fff;border:1px solid #e2e8f0;border-radius:16px;padding:14px;margin-bottom:10px;box-shadow:0 2px 8px rgba(15,23,42,.05)}',
    '#rhHub .rhh-k{font-size:10.5px;font-weight:800;letter-spacing:.08em;color:#e10600;text-transform:uppercase}',
    '#rhHub .rhh-h{font-weight:800;font-size:16px;margin:2px 0 4px;color:#0f172a}',
    '#rhHub .rhh-p{font-size:13.5px;color:#475569;margin:0 0 4px;line-height:1.45}',
    '#rhHub .rhh-m{font-size:12px;color:#94a3b8}',
    '#rhHub .rhh-off{background:#fff4db;color:#92400e;border-radius:12px;padding:9px 12px;font-size:13px;font-weight:600;margin-bottom:10px}',
    '#rhHub .rhh-row{display:flex;gap:10px;align-items:flex-start}',
    '#rhHub .rhh-no{min-width:40px;height:32px;border:2.5px solid #e10600;border-radius:8px;display:flex;align-items:center;justify-content:center;font-weight:900;color:#0f172a;background:#fff}',
    '#rhHub .rhh-pill{display:inline-block;border-radius:999px;padding:3px 9px;font-size:11.5px;font-weight:800;margin:2px 4px 2px 0}',
    '#rhHub .rhh-chips{display:flex;gap:6px;flex-wrap:wrap;margin:6px 0 10px}',
    '#rhHub .rhh-chip{border:1px solid #e2e8f0;background:#fff;border-radius:999px;padding:6px 11px;font-size:12.5px;font-weight:700;cursor:pointer;color:#0f172a}',
    '#rhHub .rhh-chip.on{background:#0f172a;color:#fff;border-color:#0f172a}',
    '#rhHub table{width:100%;border-collapse:collapse;font-size:13px}',
    '#rhHub th{font-size:10px;letter-spacing:.08em;color:#94a3b8;text-align:right;padding:6px 4px;font-weight:800}',
    '#rhHub th:first-child,#rhHub td:first-child{text-align:left}',
    '#rhHub td{padding:8px 4px;border-top:1px solid #eef2f7;text-align:right;font-variant-numeric:tabular-nums;color:#0f172a}',
    '#rhHub .rhh-lock{background:#fff1f1;border:1px solid #fecaca;border-radius:16px;padding:16px;text-align:center}',
    '#rhHub .rhh-btn{display:inline-block;background:#e10600;color:#fff;border:0;border-radius:12px;padding:10px 16px;font-weight:800;font-size:14px;cursor:pointer;text-decoration:none;margin-top:6px}',
    '#rhHub .rhh-btn.l{background:#fff;color:#0f172a;border:1px solid #e2e8f0}',
    '#rhHub .rhh-st{font-size:11px;font-weight:800;border-radius:999px;padding:3px 8px}',
    '#rhHub input,#rhHub textarea,#rhHub select{width:100%;border:1px solid #e2e8f0;border-radius:10px;padding:9px;font:inherit;font-size:14px;margin:4px 0;color:#0f172a;background:#fff}',
    '#rhHub .rhh-opt{display:flex;justify-content:space-between;border:1px solid #e2e8f0;border-radius:10px;padding:9px 12px;margin:5px 0;cursor:pointer;position:relative;overflow:hidden;font-weight:600;font-size:14px}',
    '#rhHub .rhh-opt b{position:relative}',
    '#rhHub .rhh-opt i{position:absolute;left:0;top:0;bottom:0;background:#fee2e2;z-index:0}',
    '#rhHub .rhh-opt span{position:relative;z-index:1}',
    '#rhHub .rhh-opt.mine{border-color:#e10600}',
    '#rhHub .rhh-photos{display:grid;grid-template-columns:repeat(auto-fill,minmax(140px,1fr));gap:8px}',
    '#rhHub .rhh-photos img{width:100%;aspect-ratio:4/3;object-fit:cover;border-radius:12px;display:block}',
    '#rhHub .rhh-star{cursor:pointer;font-size:20px;color:#cbd5e1;background:none;border:0;padding:0 4px}',
    '#rhHub .rhh-star.on{color:#f5b400}',
    '#rhHub .rhh-grid2{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-top:8px}',
    '#rhHub .rhh-box{background:#f8fafc;border-radius:12px;padding:9px}',
    '#rhHub .rhh-lbl{font-size:10px;font-weight:800;letter-spacing:.08em;color:#94a3b8}',
    '#rhHub a{color:#e10600}'
  ].join('\n');

  function el(html) { var d = document.createElement('div'); d.innerHTML = html; return d.firstElementChild; }

  var TABS = [
    ['feed', 'Live feed', false], ['crews', 'My crews', true], ['compare', 'Compare & splits', true], ['itin', 'Itinerary', false],
    ['guide', 'Spectator guide', true], ['safety', 'Safety', false], ['season', 'Championship', false], ['zone', 'Fan zone', false]
  ];

  function mount() {
    if (document.getElementById('rhHub')) return;
    var st = document.createElement('style'); st.textContent = css; document.head.appendChild(st);
    var head = el('<div class="section-header" id="sec-fanhub"><i class="fas fa-bolt"></i> <span>FAN HUB · LIVE</span></div>');
    var box = el('<div id="rhHub"><div class="rhh-tabs" role="tablist"></div><div class="rhh-body"></div></div>');
    var anchor = document.getElementById('sec-fankit') || document.getElementById('sec-itinerary');
    var cont = document.querySelector('.container');
    if (anchor && anchor.parentNode) { anchor.parentNode.insertBefore(head, anchor); anchor.parentNode.insertBefore(box, anchor); }
    else if (cont) { cont.appendChild(head); cont.appendChild(box); }
    else { document.body.appendChild(head); document.body.appendChild(box); }
    if (document.getElementById('bdTabs')) { head.setAttribute('data-tab', 'hub'); box.setAttribute('data-tab', 'hub'); }   // featured-event page: its own "Live" tab on phones
    var nav = document.getElementById('sectionNav');
    if (nav && !nav.querySelector('a[href="#sec-fanhub"]') && !document.getElementById('bdTabs')) {
      var a = el('<a href="#sec-fanhub"><i class="fas fa-bolt"></i> Fan Hub</a>');
      nav.insertBefore(a, nav.firstChild);
    }
    renderTabs();
  }

  function renderTabs() {
    var bar = document.querySelector('#rhHub .rhh-tabs'); if (!bar) return;
    var mem = member();
    bar.innerHTML = TABS.map(function (x) {
      return '<button type="button" class="rhh-tab' + (S.tab === x[0] ? ' on' : '') + '" data-hubtab="' + x[0] + '">' + x[1] + (x[2] && !mem ? '<span class="lk">&#128274;</span>' : '') + '</button>';
    }).join('');
    bar.onclick = function (e) {
      var b = e.target.closest('[data-hubtab]'); if (!b) return;
      S.tab = b.getAttribute('data-hubtab'); LS.set('rhHubTab', S.tab); renderTabs(); show();
    };
  }
  function body(html) { var b = document.querySelector('#rhHub .rhh-body'); if (b) b.innerHTML = html; return b; }
  function loading() { body('<div class="rhh-card rhh-m">Loading…</div>'); }
  function failed(what) { body('<div class="rhh-card"><div class="rhh-h">Couldn’t load ' + what + '</div><p class="rhh-p">Check your connection and try again.</p></div>'); }
  function locked(title, text) {
    body('<div class="rhh-lock"><div class="rhh-h">' + esc(title) + '</div><p class="rhh-p">' + esc(text) + '</p>' +
      '<button type="button" class="rhh-btn" data-act="plans">Start my free trial</button><p class="rhh-m" style="margin-top:8px">10 days free, no payment. Then from a small fee per rally.</p></div>');
    var b = document.querySelector('#rhHub [data-act="plans"]'); if (b) b.onclick = function () { if (window.RHFan && window.RHFan.open) window.RHFan.open(); };
  }

  function show() {
    var tab = S.tab, mem = member();
    if (!S.id) { loading(); return; }
    if (tab === 'feed') return feed(mem);
    if (tab === 'crews') return mem ? crews() : locked('Follow your crews', 'Star your favourite crews and see their position, last stage time, next stage and championship place.');
    if (tab === 'compare') return mem ? compare() : locked('Compare two crews', 'Stage times, split times, the running gap and positions after every stage, side by side.');
    if (tab === 'itin') return itin();
    if (tab === 'guide') return mem ? guide() : locked('Spectator guide', 'Viewing points with parking, walking time, access roads, facilities, contacts and directions.');
    if (tab === 'safety') return safety();
    if (tab === 'season') return season();
    if (tab === 'zone') return zone(mem);
  }

  function hubData() { return get('hub:' + S.id, HUB + 'hub&id=' + S.id).then(function (r) { S.hub = r; return r; }); }

  // ── Live feed ──
  var ICON = {start: '&#9654;', finish: '&#127937;', retired: '&#10060;', penalty: '&#9888;', winner: '&#127942;', leader: '&#11088;', official: '&#128227;', redflag: '&#128681;', redflag_off: '&#9989;', cancelled: '&#128683;', amended: '&#9999;&#65039;'};
    var FREE = ['official', 'redflag', 'redflag_off', 'cancelled'];   // safety and official: every fan
  function feed(mem) {
    if (!S.busy.feed) loading();
    get('feed:' + S.id, HUB + 'feed&id=' + S.id).then(function (r) {
      if (S.tab !== 'feed') return;
      var items = r.d.items || [];
      if (!mem || S.feedFilter === 'official') items = items.filter(function (i) { return FREE.indexOf(i.kind) >= 0; });
      else if (S.feedFilter === 'mine') items = items.filter(function (i) { return FREE.indexOf(i.kind) >= 0 || (i.car && following.indexOf(String(i.car)) >= 0); });
      var h = offNote(r);
      if (mem) h += '<div class="rhh-chips">' + [['all', 'Everything'], ['mine', 'My crews (' + following.length + ')'], ['official', 'Official']].map(function (c) {
        return '<button type="button" class="rhh-chip' + (S.feedFilter === c[0] ? ' on' : '') + '" data-f="' + c[0] + '">' + c[1] + '</button>'; }).join('') + '</div>';
      else h += '<div class="rhh-lock" style="text-align:left;margin-bottom:10px"><p class="rhh-p" style="margin:0">&#128274; Fan members also see every start and finish, new leaders, stage winners, penalties and retirements as they happen. <a href="#" data-act="plans">Start free trial</a></p></div>';
      if (!items.length) h += '<div class="rhh-card"><div class="rhh-h">Nothing here yet</div><p class="rhh-p">During the rally, starts, finishes, new leaders and official announcements appear here the moment they happen.</p></div>';
      h += items.slice(0, 80).map(function (i) {
        var off = i.kind === 'official' || i.kind === 'redflag' || i.kind === 'cancelled';
        return '<div class="rhh-card"' + (off ? ' style="border-left:4px solid #e10600"' : '') + '><div class="rhh-row"><div style="font-size:18px;width:24px;text-align:center">' + (ICON[i.kind] || '&#8226;') + '</div><div style="flex:1">' +
          (off ? '<div class="rhh-k">' + esc(i.label || 'Announcement') + ' · ' + hm(i.at) + '</div>' : '') +
          '<div class="rhh-h" style="font-size:15px">' + esc(i.title) + (i.car && following.indexOf(String(i.car)) >= 0 ? ' <span style="color:#f5b400">&#9733;</span>' : '') + '</div>' +
          (i.body ? '<p class="rhh-p">' + esc(i.body) + '</p>' : '') + (!off ? '<div class="rhh-m">' + hm(i.at) + '</div>' : '') + '</div></div></div>';
      }).join('');
      var b = body(h); S.busy.feed = true;
      b.querySelectorAll('[data-f]').forEach(function (x) { x.onclick = function () { S.feedFilter = x.getAttribute('data-f'); feed(mem); }; });
      var pl = b.querySelector('[data-act="plans"]'); if (pl) pl.onclick = function (e) { e.preventDefault(); if (window.RHFan) window.RHFan.open(); };
    }).catch(function () { failed('the live feed'); });
  }

  // ── My crews (Follow My Driver) ──
  function saveFollow() { LS.set('rhHubFollow', JSON.stringify(following)); }
  function crews() {
    if (!S.busy.crews) loading();
    get('crews:' + S.id, HUB + 'crews&id=' + S.id).then(function (r) {
      if (S.tab !== 'crews') return;
      var all = r.d.crews || {}, list = Object.keys(all).map(function (k) { return all[k]; });
      list.sort(function (a, b) { return (a.pos || 999) - (b.pos || 999) || Number(a.car) - Number(b.car); });
      var mine = list.filter(function (c) { return following.indexOf(String(c.car)) >= 0; });
      var h = offNote(r);
      if (!mine.length) h += '<div class="rhh-card"><div class="rhh-h">Pick your crews</div><p class="rhh-p">Tap the &#9733; next to a crew below to follow it. Their live status shows here.</p></div>';
      h += mine.map(crewCard).join('');
      h += '<div class="rhh-card"><div class="rhh-k">All crews</div><table><tbody>' + list.map(function (c) {
        var on = following.indexOf(String(c.car)) >= 0;
        return '<tr><td><button type="button" class="rhh-star' + (on ? ' on' : '') + '" data-star="' + esc(c.car) + '" aria-label="Follow">&#9733;</button> <b>#' + esc(c.car) + '</b> ' + esc(c.driver) + '</td><td>' + (c.pos ? 'P' + c.pos : c.out_status ? esc(c.out_status) : '–') + '</td></tr>';
      }).join('') + '</tbody></table></div>';
      var b = body(h); S.busy.crews = true;
      b.querySelectorAll('[data-star]').forEach(function (x) {
        x.onclick = function () {
          var c = x.getAttribute('data-star'), i = following.indexOf(c);
          if (i >= 0) following.splice(i, 1); else following.push(c);
          saveFollow(); crews();
        };
      });
    }).catch(function () { failed('the crews'); });
  }
  function crewCard(c) {
    var state = {on_stage: c.on_stage ? 'On ' + c.on_stage.code + ' since ' + hm(c.on_stage.since) : 'On a stage', between: 'Between stages', finished: 'Finished', retired: c.out_status || 'Retired', not_started: 'Not started'}[c.state] || '';
    var col = {on_stage: ['#15803d', '#e8f7ee'], retired: ['#b91c1c', '#fee2e2'], finished: ['#0f172a', '#eef2f7']}[c.state] || ['#2563eb', '#eaf1ff'];
    return '<div class="rhh-card"><div class="rhh-row"><div class="rhh-no">' + esc(c.car) + '</div><div style="flex:1"><div class="rhh-h" style="margin:0">' + esc(c.driver) + '</div><div class="rhh-m">' + esc(c.co_driver || '') + '</div></div>' +
      '<div style="text-align:right"><div class="rhh-h" style="color:' + (c.pos === 1 ? '#d97706' : '#0f172a') + '">' + (c.pos ? 'P' + c.pos : '–') + '</div><div class="rhh-m">' + (c.pos === 1 ? 'Leader' : c.gap ? '+' + t(c.gap, 2) : '') + '</div></div></div>' +
      '<div style="margin-top:6px"><span class="rhh-pill" style="color:' + col[0] + ';background:' + col[1] + '">' + esc(state) + '</span>' +
      (c.champ ? '<span class="rhh-pill" style="color:#4f46e5;background:#eef2ff">' + esc(c.champ.table) + ' P' + c.champ.pos + ' · ' + c.champ.points + ' pts</span>' : '') +
      (c.penalty ? '<span class="rhh-pill" style="color:#b45309;background:#fff4db">Penalties ' + t(c.penalty, 0) + 's</span>' : '') + '</div>' +
      '<div class="rhh-grid2"><div class="rhh-box"><div class="rhh-lbl">LAST STAGE</div><b>' + (c.last ? esc(c.last.code) + ' ' + t(c.last.time, 2) : '–') + '</b><div class="rhh-m">' + (c.last && c.last.pos ? 'P' + c.last.pos + ' on the stage' : '') + '</div></div>' +
      '<div class="rhh-box"><div class="rhh-lbl">NEXT</div><b>' + (c.next ? esc(c.next.code) : '–') + '</b><div class="rhh-m">' + (c.next && c.next.at ? 'Starts ' + hm(c.next.at) : '') + '</div></div></div>' +
      (c.penalties && c.penalties.length ? '<p class="rhh-m" style="margin-top:6px">' + c.penalties.map(esc).join(' · ') + '</p>' : '') + '</div>';
  }

  // ── Compare two crews + split times ──
  function compare() {
    if (!S.busy.compare) loading();
    Promise.all([get('results:' + S.id, APP + 'results&id=' + S.id + '&cat=All'), S.hub ? Promise.resolve(S.hub) : hubData()]).then(function (rr) {
      if (S.tab !== 'compare') return;
      var res = rr[0], rows = res.d.overall || [], secs = res.d.sections || [], hub = rr[1].d;
      if (!rows.length) { body(offNote(res) + '<div class="rhh-card"><div class="rhh-h">No results yet</div><p class="rhh-p">Come back once the first stage has times.</p></div>'); return; }
      if (!S.cmpA) S.cmpA = following[0] || rows[0].car;
      if (!S.cmpB || S.cmpB === S.cmpA) S.cmpB = following.filter(function (x) { return x !== S.cmpA; })[0] || (rows[1] || rows[0]).car;
      var A = rows.filter(function (x) { return x.car === S.cmpA; })[0], B = rows.filter(function (x) { return x.car === S.cmpB; })[0];
      var opts = function (v) { return rows.map(function (x) { return '<option value="' + esc(x.car) + '"' + (x.car === v ? ' selected' : '') + '>#' + esc(x.car) + ' ' + esc(x.driver) + '</option>'; }).join(''); };
      var h = offNote(res) + '<div class="rhh-card"><div class="rhh-grid2" style="margin:0"><div><div class="rhh-lbl" style="color:#2563eb">CREW A</div><select data-c="a">' + opts(S.cmpA) + '</select></div>' +
        '<div><div class="rhh-lbl" style="color:#e10600">CREW B</div><select data-c="b">' + opts(S.cmpB) + '</select></div></div></div>';
      if (A && B) {
        // position of every crew after each stage (crews with a time on every stage so far)
        var run = {}, alive = {}, posAfter = {}; rows.forEach(function (r) { alive[r.car] = true; });
        secs.forEach(function (x) {
          var k = String(x.id), list = [];
          rows.forEach(function (r) { if (!alive[r.car]) return; var s = r.st[k]; if (!s || !s[0]) { alive[r.car] = false; return; } run[r.car] = (run[r.car] || 0) + s[0] + (s[1] || 0); list.push([r.car, run[r.car]]); });
          list.sort(function (u, v) { return u[1] - v[1]; }); posAfter[k] = {}; list.forEach(function (p, i) { posAfter[k][p[0]] = i + 1; });
        });
        var gap = 0, wa = 0, wb = 0, lines = secs.map(function (x) {
          var k = String(x.id), ta = A.st[k], tb = B.st[k];
          var va = ta && ta[0] ? ta[0] + (ta[1] || 0) : null, vb = tb && tb[0] ? tb[0] + (tb[1] || 0) : null, d = va != null && vb != null ? va - vb : null;
          if (d != null) { gap += d; if (d < 0) wa++; else if (d > 0) wb++; }
          return '<tr><td><b style="color:#e10600">' + esc(x.code) + '</b></td><td>' + t(va) + (posAfter[k][A.car] ? '<div class="rhh-m">P' + posAfter[k][A.car] + '</div>' : '') + '</td><td>' + t(vb) + (posAfter[k][B.car] ? '<div class="rhh-m">P' + posAfter[k][B.car] + '</div>' : '') + '</td>' +
            '<td>' + (d == null ? '–' : d === 0 ? 'level' : '<b style="color:' + (d < 0 ? '#2563eb' : '#e10600') + '">#' + esc(d < 0 ? A.car : B.car) + ' ' + Math.abs(d).toFixed(1) + '</b>') + '</td>' +
            '<td>' + (d == null ? '–' : gap === 0 ? 'level' : '<span style="color:' + (gap < 0 ? '#2563eb' : '#e10600') + '">#' + esc(gap < 0 ? A.car : B.car) + ' +' + Math.abs(gap).toFixed(1) + '</span>') + '</td></tr>';
        }).join('');
        if (A.total && B.total && !A.out && !B.out) h += '<div class="rhh-card" style="text-align:center"><div class="rhh-h">#' + esc(A.total < B.total ? A.car : B.car) + ' ahead by ' + Math.abs(A.total - B.total).toFixed(1) + 's</div><div class="rhh-m">Overall, penalties included</div></div>';
        h += '<div class="rhh-card"><div class="rhh-k">Stage times</div><table><thead><tr><th>Stage</th><th>#' + esc(A.car) + '</th><th>#' + esc(B.car) + '</th><th>Faster</th><th>Running</th></tr></thead><tbody>' + lines + '</tbody></table>' +
          '<div style="margin-top:8px"><span class="rhh-pill" style="color:#2563eb;background:#eaf1ff">#' + esc(A.car) + ' faster on ' + wa + ' stage' + (wa === 1 ? '' : 's') + '</span><span class="rhh-pill" style="color:#e10600;background:#fee2e2">#' + esc(B.car) + ' faster on ' + wb + ' stage' + (wb === 1 ? '' : 's') + '</span></div>' +
          '<p class="rhh-m">Times include penalties. P = overall position after that stage. Provisional until the final classification.</p></div>';
        var ss = hub.split_stages || [];
        if (ss.length) {
          if (!S.split) S.split = ss[ss.length - 1].id;
          h += '<div class="rhh-card"><div class="rhh-k">Split times</div><div class="rhh-chips">' + ss.map(function (x) { return '<button type="button" class="rhh-chip' + (x.id === S.split ? ' on' : '') + '" data-ss="' + x.id + '">' + esc(x.code) + '</button>'; }).join('') + '</div><div data-splits>Loading…</div></div>';
        }
      }
      var b = body(h); S.busy.compare = true;
      b.querySelectorAll('select[data-c]').forEach(function (s) { s.onchange = function () { if (s.getAttribute('data-c') === 'a') S.cmpA = s.value; else S.cmpB = s.value; compare(); }; });
      b.querySelectorAll('[data-ss]').forEach(function (x) { x.onclick = function () { S.split = Number(x.getAttribute('data-ss')); compare(); }; });
      var spl = b.querySelector('[data-splits]');
      if (spl && A && B) get('splits:' + S.id + ':' + S.split, HUB + 'splits&id=' + S.id + '&sid=' + S.split).then(function (r) {
        var d = r.d, sa = (d.rows || []).filter(function (x) { return x.car === A.car; })[0], sb = (d.rows || []).filter(function (x) { return x.car === B.car; })[0];
        var fast = (d.fastest || []);
        if (!sa || !sb) { spl.innerHTML = '<p class="rhh-m">No split times for both crews on this stage yet.</p>'; return; }
        var pts = (d.splits || []).map(function (x, i) { return [x.name, sa.splits[i], sb.splits[i], fast[i]]; }).concat([['Finish', sa.finish, sb.finish, fast[(d.splits || []).length]]]);
        spl.innerHTML = '<table><thead><tr><th>Point</th><th>#' + esc(A.car) + '</th><th>#' + esc(B.car) + '</th><th>Gap</th><th>Fastest</th></tr></thead><tbody>' + pts.map(function (p) {
          var g = p[1] != null && p[2] != null ? p[1] - p[2] : null;
          return '<tr><td><b>' + esc(p[0]) + '</b></td><td>' + t(p[1]) + '</td><td>' + t(p[2]) + '</td><td>' + (g == null ? '–' : g === 0 ? 'level' : '<b style="color:' + (g < 0 ? '#2563eb' : '#e10600') + '">#' + esc(g < 0 ? A.car : B.car) + ' ' + Math.abs(g).toFixed(1) + '</b>') + '</td><td class="rhh-m">' + (p[3] ? '#' + esc(p[3].car) + ' ' + t(p[3].t) : '–') + '</td></tr>';
        }).join('') + '</tbody></table><div style="margin-top:6px"><span class="rhh-pill" style="' + (d.provisional === false ? 'color:#15803d;background:#e8f7ee">OFFICIAL' : 'color:#b45309;background:#fff4db">PROVISIONAL') + '</span></div>' +
          '<p class="rhh-m">Split times come from each car’s GPS tracker crossing the split line. Official stage times are at the finish.</p>';
      }).catch(function () { spl.innerHTML = '<p class="rhh-m">Couldn’t load the split times.</p>'; });
    }).catch(function () { failed('the results'); });
  }

  // ── Itinerary ──
  var STC = {scheduled: ['#2563eb', '#eaf1ff', 'UPCOMING'], ongoing: ['#15803d', '#e8f7ee', 'ONGOING'], completed: ['#64748b', '#eef2f7', 'COMPLETED'], delayed: ['#b45309', '#fff4db', 'DELAYED'], cancelled: ['#b91c1c', '#fee2e2', 'CANCELLED']};
  function itin() {
    loading();
    hubData().then(function (r) {
      if (S.tab !== 'itin') return;
      var list = r.d.itinerary || [], h = offNote(r), lastDay = '';
      if (!list.length) h += '<div class="rhh-card"><div class="rhh-h">Itinerary coming soon</div><p class="rhh-p">The organisers publish the stage times here before the event. The full printed itinerary is further down this page.</p></div>';
      list.forEach(function (i) {
        var d = day(i.starts); if (d !== lastDay) { h += '<div class="rhh-k" style="color:#0f172a;margin:12px 0 6px">' + esc(d) + '</div>'; lastDay = d; }
        var c = STC[i.status] || STC.scheduled;
        h += '<div class="rhh-card"><div class="rhh-row"><div style="min-width:54px"><div class="rhh-h" style="margin:0' + (i.status === 'cancelled' ? ';text-decoration:line-through' : '') + '">' + hm(i.new_time || i.starts) + '</div>' + (i.new_time ? '<div class="rhh-m" style="text-decoration:line-through">' + hm(i.starts) + '</div>' : '') + '</div>' +
          '<div style="flex:1"><div class="rhh-h" style="font-size:15px;margin:0">' + esc(i.title) + '</div><div class="rhh-m">' + esc([i.kind_label, i.location].filter(Boolean).join(' · ')) + '</div>' +
          (i.note ? '<p class="rhh-p" style="margin-top:4px">' + esc(i.note) + '</p>' : '') + '<span class="rhh-st" style="color:' + c[0] + ';background:' + c[1] + '">' + c[2] + '</span></div></div></div>';
      });
      h += '<p class="rhh-m">Times are rally time (East Africa). Delays and cancellations show here as soon as rally control announces them.</p>';
      body(h);
    }).catch(function () { failed('the itinerary'); });
  }

  // ── Spectator guide ──
  function maps(lat, lng) { return 'https://www.google.com/maps/dir/?api=1&destination=' + lat + ',' + lng; }
  function guide() {
    loading();
    hubData().then(function (r) {
      if (S.tab !== 'guide') return;
      var list = r.d.spots || [], h = offNote(r);
      if (!list.length) h += '<div class="rhh-card"><div class="rhh-h">Guide coming soon</div><p class="rhh-p">The organisers add viewing points with parking and directions before the event. See the Viewing Points section on this page in the meantime.</p></div>';
      h += list.map(function (s, n) {
        return '<div class="rhh-card">' + (s.photo ? '<img src="' + esc(s.photo) + '" alt="" style="width:100%;border-radius:12px;margin-bottom:8px;max-height:220px;object-fit:cover">' : '') +
          '<div class="rhh-k">Viewing point ' + (n + 1) + (s.stages && s.stages.length ? ' · ' + esc(s.stages.join(' · ')) : '') + '</div><div class="rhh-h">' + esc(s.name) + '</div>' +
          (s.desc ? '<p class="rhh-p">' + esc(s.desc) + '</p>' : '') +
          (s.first_car ? '<p class="rhh-p"><b>First car:</b> ' + esc(s.first_car) + '</p>' : '') +
          (s.walk_min || s.walk_m ? '<p class="rhh-p"><b>Walk:</b> ' + (s.walk_min ? s.walk_min + ' min' : '') + (s.walk_m ? ' (' + s.walk_m + ' m)' : '') + ' from parking</p>' : '') +
          (s.parking && s.parking.note ? '<p class="rhh-p"><b>Parking:</b> ' + esc(s.parking.note) + '</p>' : '') +
          (s.access ? '<p class="rhh-p"><b>Access roads:</b> ' + esc(s.access) + '</p>' : '') +
          (s.area ? '<p class="rhh-p"><b>Official area:</b> ' + esc(s.area) + '</p>' : '') +
          (s.restricted ? '<p class="rhh-p" style="color:#b91c1c"><b>Restricted:</b> ' + esc(s.restricted) + '</p>' : '') +
          (s.facilities && s.facilities.length ? '<div>' + s.facilities.map(function (f) { return '<span class="rhh-pill" style="color:#15803d;background:#e8f7ee">' + esc(f.label) + '</span>'; }).join('') + '</div>' : '') +
          (s.contact && s.contact.phone ? '<p class="rhh-p"><b>Marshal contact:</b> ' + esc(s.contact.name) + ' <a href="tel:' + esc(s.contact.phone) + '">' + esc(s.contact.phone) + '</a></p>' : '') +
          '<div>' + (s.lat != null ? '<a class="rhh-btn" target="_blank" rel="noopener" href="' + maps(s.lat, s.lng) + '">Directions</a> ' : '') +
          (s.parking && s.parking.lat != null ? '<a class="rhh-btn l" target="_blank" rel="noopener" href="' + maps(s.parking.lat, s.parking.lng) + '">To the parking</a>' : '') + '</div></div>';
      }).join('');
      body(h);
    }).catch(function () { failed('the spectator guide'); });
  }

  // ── Safety ──
  function safety() {
    loading();
    hubData().then(function (r) {
      if (S.tab !== 'safety') return;
      var s = r.d.safety || {}, h = offNote(r);
      h += '<div class="rhh-card" style="background:#e10600;border-color:#e10600;color:#fff"><div class="rhh-h" style="color:#fff">Emergency</div><p style="margin:0 0 6px">Call 999 or 112, then tell the nearest marshal.</p><a class="rhh-btn l" href="tel:112">Call 112</a>' +
        (s.control && s.control.phone ? ' <a class="rhh-btn l" href="tel:' + esc(s.control.phone) + '">Rally Control · ' + esc(s.control.phone) + '</a>' : '') + '</div>';
      if (s.emergency && s.emergency.length) h += '<div class="rhh-card"><div class="rhh-k">Contacts</div><table><tbody>' + s.emergency.map(function (e) { return '<tr><td><b>' + esc(e.role) + '</b><div class="rhh-m">' + esc(e.name) + '</div></td><td><a href="tel:' + esc(e.phone) + '">' + esc(e.phone) + '</a></td></tr>'; }).join('') + '</tbody></table></div>';
      if (s.medical && s.medical.length) h += '<div class="rhh-card"><div class="rhh-k">Medical</div>' + s.medical.map(function (m) { return '<p class="rhh-p"><b>' + esc(m.name) + '</b>' + (m.note ? ' · ' + esc(m.note) : '') + (m.phone ? ' · <a href="tel:' + esc(m.phone) + '">' + esc(m.phone) + '</a>' : '') + (m.lat != null ? ' · <a target="_blank" rel="noopener" href="' + maps(m.lat, m.lng) + '">Directions</a>' : '') + '</p>'; }).join('') + '</div>';
      if (s.instructions && s.instructions.length) h += '<div class="rhh-card"><div class="rhh-k">Watching safely</div><ul style="margin:6px 0 0 18px;padding:0">' + s.instructions.map(function (x) { return '<li class="rhh-p">' + esc(x) + '</li>'; }).join('') + '</ul></div>';
      body(h);
    }).catch(function () { failed('the safety information'); });
  }

  // ── Championship ──
  function season() {
    loading();
    get('season', HUB + 'season').then(function (r) {
      if (S.tab !== 'season') return;
      var d = r.d, h = offNote(r);
      if (!(d.tables || []).length && !(d.winners || []).length) h += '<div class="rhh-card"><div class="rhh-h">Standings coming soon</div><p class="rhh-p">The championship tables show here once the organisers publish them.</p></div>';
      (d.tables || []).forEach(function (tb) {
        h += '<div class="rhh-card"><div class="rhh-k">' + esc(tb.name) + (d.season ? ' ' + d.season : '') + '</div><table><thead><tr><th>Pos</th><th>Name</th><th>Pts</th></tr></thead><tbody>' +
          tb.rows.map(function (x) { return '<tr><td><b>' + x.pos + '</b></td><td style="text-align:left">' + esc(x.name) + '<div class="rhh-m">' + esc(x.car || '') + (x.events ? ' · ' + x.events + ' events' : '') + '</div></td><td><b>' + x.points + '</b></td></tr>'; }).join('') + '</tbody></table></div>';
      });
      if ((d.winners || []).length) h += '<div class="rhh-card"><div class="rhh-k">Previous winners</div><table><tbody>' + d.winners.map(function (w) { return '<tr><td><b>' + w.year + '</b> ' + esc(w.event) + '</td><td>' + esc(w.driver) + (w.co_driver ? ' / ' + esc(w.co_driver) : '') + '</td></tr>'; }).join('') + '</tbody></table></div>';
      if (d.updated) h += '<p class="rhh-m">Updated ' + esc(day(d.updated) || d.updated) + '. Official standings are published by the championship organisers.</p>';
      body(h);
    }).catch(function () { failed('the championship'); });
  }

  // ── Fan zone ──
  function zone(mem) {
    loading();
    Promise.all([hubData(), get('polls:' + S.id, HUB + 'polls&id=' + S.id + (token() ? '&token=' + token() : ''))]).then(function (rr) {
      if (S.tab !== 'zone') return;
      var photos = rr[0].d.photos || [], polls = rr[1].d.polls || [], h = offNote(rr[1]);
      var win = photos.filter(function (p) { return p.award; });
      if (win.length) h += '<div class="rhh-card"><div class="rhh-k">Winners</div>' + win.map(function (p) { return '<img src="' + esc(p.url) + '" alt="" style="width:100%;border-radius:12px;max-height:300px;object-fit:cover"><p class="rhh-p">&#127942; <b>' + (p.award === 'photo' ? 'Photo of the event' : 'Fan of the rally') + '</b> · ' + esc(p.name) + (p.caption ? ' · ' + esc(p.caption) : '') + '</p>'; }).join('') + '</div>';
      h += polls.map(function (p) {
        var showVotes = p.votes && (p.mine != null || !p.open);
        return '<div class="rhh-card"><div class="rhh-k">' + esc(p.kind_label) + (p.open ? '' : ' · closed') + '</div><div class="rhh-h">' + esc(p.question) + '</div>' + p.options.map(function (o, i) {
          var pc = showVotes && p.total ? Math.round(100 * p.votes[i] / p.total) : 0;
          return '<div class="rhh-opt' + (p.mine === i ? ' mine' : '') + '" data-poll="' + p.id + '" data-opt="' + i + '"><i style="width:' + pc + '%"></i><span>' + (p.mine === i ? '&#10004; ' : '') + esc(o.text) + '</span><span>' + (showVotes ? pc + '%' : '') + '</span></div>';
        }).join('') + '<div class="rhh-m">' + p.total + ' vote' + (p.total === 1 ? '' : 's') + (mem ? '' : ' · fan members can vote') + '</div></div>';
      }).join('');
      h += '<div class="rhh-card"><div class="rhh-k">Fans’ photos</div>' + (photos.length ? '<div class="rhh-photos">' + photos.map(function (p) { return '<div><img src="' + esc(p.url) + '" alt="" loading="lazy"><div class="rhh-m">' + esc(p.name) + (p.caption ? ' · ' + esc(p.caption) : '') + '</div></div>'; }).join('') + '</div>' : '<p class="rhh-p">No photos yet. Be the first!</p>') +
        (mem ? '<form data-photo style="margin-top:10px"><div class="rhh-lbl">SEND YOUR PHOTO</div><input name="name" placeholder="Your name" maxlength="60" required><input name="caption" placeholder="Where, which car (optional)" maxlength="140"><input type="file" name="photo" accept="image/*" required><button class="rhh-btn" type="submit">Send photo</button><p class="rhh-m">Photos show after the organisers have checked them.</p></form>' : '<p class="rhh-m" style="margin-top:8px">Fan members can send photos. <a href="#" data-act="plans">Start free trial</a></p>') + '</div>';
      var b = body(h);
      var pl = b.querySelector('[data-act="plans"]'); if (pl) pl.onclick = function (e) { e.preventDefault(); if (window.RHFan) window.RHFan.open(); };
      b.querySelectorAll('[data-poll]').forEach(function (x) {
        x.onclick = function () {
          if (!mem) { if (window.RHFan) window.RHFan.open(); return; }
          post('vote', {token: token(), poll: Number(x.getAttribute('data-poll')), opt: Number(x.getAttribute('data-opt'))}).then(function () { zone(mem); }).catch(function (e) { alert(e.message); });
        };
      });
      var f = b.querySelector('form[data-photo]');
      if (f) f.onsubmit = function (e) {
        e.preventDefault();
        var fd = new FormData(f); fd.append('token', token()); fd.append('event', String(S.id));
        var btn = f.querySelector('button'); btn.disabled = true; btn.textContent = 'Sending…';
        post('photo', fd, true).then(function () { f.innerHTML = '<p class="rhh-p"><b>Thank you!</b> Your photo shows here after the organisers have checked it.</p>'; })
          .catch(function (er) { btn.disabled = false; btn.textContent = 'Send photo'; alert(er.message); });
      };
    }).catch(function () { failed('the fan zone'); });
  }

  // ── start ──
  function save() {   // keep a copy of everything for stages with no signal
    if (!S.id) return;
    var jobs = [get('hub:' + S.id, HUB + 'hub&id=' + S.id), get('feed:' + S.id, HUB + 'feed&id=' + S.id), get('crews:' + S.id, HUB + 'crews&id=' + S.id), get('season', HUB + 'season'), get('results:' + S.id, APP + 'results&id=' + S.id + '&cat=All')];
    Promise.all(jobs.map(function (p) { return p.catch(function () { return null; }); })).then(function (rr) {
      var h = rr[0]; if (h && !h.off) { S.hub = h; (h.d.split_stages || []).forEach(function (x) { get('splits:' + S.id + ':' + x.id, HUB + 'splits&id=' + S.id + '&sid=' + x.id).catch(function () {}); }); }
    });
  }
  function start() {
    mount();
    get('events', APP + 'events').then(function (r) {
      S.id = r.d.featured || (r.d.events && r.d.events[0] && r.d.events[0].id) || 0;
      show(); save();
      setInterval(save, 10 * 60 * 1000);
      setInterval(function () { if (document.visibilityState === 'visible' && (S.tab === 'feed' || S.tab === 'crews')) show(); }, 20000);
    }).catch(function () { body('<div class="rhh-card"><div class="rhh-h">No connection</div><p class="rhh-p">Open this page once with a connection to save the rally on this phone.</p></div>'); });
    window.addEventListener('online', function () { if (S.id) { show(); save(); } });
    // membership can change after the welcome screen: redraw the tabs
    window.addEventListener('storage', function (e) { if (e.key === 'rhFanMember') { renderTabs(); show(); } });
    setTimeout(function () { renderTabs(); }, 2500);
  }
  window.RHHub = {show: show};
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
