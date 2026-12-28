/* Rally Hub website assistant: answers common questions from prepared answers (no AI, no server),
   and hands the visitor to WhatsApp (+256 754 665613) for quotes, bookings, or anything it can't answer.
   To change an answer, edit FAQ below. Each entry: keywords (any match scores), answer, optional wa (offer WhatsApp). */
(function () {
  'use strict';
  if (window.__rhChat) return; window.__rhChat = true;
  var WA = '256754665613', WA_SHOW = '+256 754 665613', EMAIL = 'info@rally-hub.app';
  var KEY = 'rh_chat_v2';

  var FAQ = [
    {id: 'quote', k: ['quote', 'price', 'prices', 'pricing', 'cost', 'how much', 'charge', 'fee', 'fees', 'budget', 'rate', 'rates', 'bei', 'ssente', 'shilling', 'ugx', 'usd', 'invoice', 'pay'],
     a: "Our prices depend on the event: type, number of stages and days, and number of crews. Send us the event name, date, location, type and expected number of crews on WhatsApp and our team will send you a quote.", wa: 'quote'},
    {id: 'book', k: ['book', 'booking', 'available', 'availability', 'hire', 'date', 'dates', 'schedule', 'next month', 'weekend', 'reserve', 'contract'],
     a: "We'd be glad to work with you. Send us your event date and location on WhatsApp and we'll confirm availability and the scope with you.", wa: 'book'},
    {id: 'contact', k: ['contact', 'phone', 'call', 'number', 'email', 'talk', 'person', 'human', 'someone', 'agent', 'office', 'reach', 'speak', 'manager'],
     a: "You can reach our team on WhatsApp or phone at " + WA_SHOW + ", or by email at " + EMAIL + ". Tap the WhatsApp button below and a person will reply.", wa: 'person'},
    {id: 'packages', k: ['package', 'packages', 'plan', 'plans', 'essentials', 'full event', 'championship', 'offer', 'include', 'includes', 'options'],
     a: "We have three packages, all with Rally Hub technical staff on site:\n- Essentials: marshal timing and live results for club events and single-leg rallies.\n- Full Event (most popular): adds GPS tracking for every crew, the driver safety app, Time Controls and automatic penalties, Rally Control and red flags, recce and road book, and the fan app.\n- Championship: everything in Full Event at every round of a season, plus points, standings and FMU reporting."},
    {id: 'services', k: ['service', 'services', 'what do you do', 'what you do', 'about', 'who are you', 'rally hub', 'company', 'offer'],
     a: "Rally Hub runs the technology for rallies, sprints, autocross and hill climbs in Uganda and East Africa: marshal timing, GPS car tracking and safety, live results, a fan app, and official results sheets. Our own crew runs it on site at every event."},
    {id: 'timing', k: ['timing', 'time', 'times', 'marshal', 'marshals', 'stopwatch', 'start', 'finish', 'flying finish', 'time control', 'tc', 'clock', 'accurate', 'accuracy'],
     a: "Marshals use our Rally Hub Live app at the starts, flying finishes and Time Controls. It uses network time so phone clocks don't drift, records to a thousandth of a second, and keeps times on the phone if the signal drops, sending them when it returns. Paper backup times can be checked against the system."},
    {id: 'tracking', k: ['tracking', 'track', 'gps', 'tracker', 'trackers', 'teltonika', 'map', 'location', 'position', 'speed', 'where is'],
     a: "Every car is tracked live through our driver app or a Teltonika GPS tracker. Rally Control sees each car's position, speed and state on one map, and gets alerts when a car stops on a stage or loses signal. Slow-zone speeds can be checked from the GPS data."},
    {id: 'safety', k: ['safety', 'safe', 'sos', 'emergency', 'accident', 'crash', 'red flag', 'flag', 'ok button', 'overtake', 'danger'],
     a: "Safety is built in: crews press SOS or OK in the driver app and Rally Control sees it on the map instantly. The Clerk of the Course can send a red flag to cars on the stage and see who has acknowledged it. We also have the Rally Com-Box, an in-car unit with physical SOS, OK, Danger, Overtake and Red Flag buttons."},
    {id: 'app', k: ['app', 'apps', 'android', 'iphone', 'ios', 'download', 'install', 'driver app', 'play store', 'app store'],
     a: "The Rally Hub driver app runs on Android and iPhone. It gives crews SOS, OK, Overtake and Danger buttons, red-flag alerts and their stage times, and tracks the car. Fans can follow events at fan.rally-hub.app without installing anything."},
    {id: 'combox', k: ['com-box', 'combox', 'com box', 'hardware', 'device', 'unit', 'buttons'],
     a: "The Rally Com-Box is our in-car safety unit with physical SOS, OK, Danger, Overtake and Red Flag buttons that work with gloves on, and a screen showing GPS, 4G and battery. It works alongside the driver app. Ask us on WhatsApp about using it at your event.", wa: 'combox'},
    {id: 'results', k: ['result', 'results', 'live results', 'classification', 'standings', 'leaderboard', 'winner', 'winners', 'who won', 'position', 'positions', 'overall', 'provisional', 'official', 'sheet'],
     a: "Live results are at tracking.rally-hub.app and the fan app at fan.rally-hub.app, with stage, leg and overall times by class. We also produce unofficial, provisional and final classifications, penalty lists and podiums, signed by the officials, ready to print or share as PDF."},
    {id: 'boxing', k: ['boxing day', 'boxing', 'festino', 'mukono', 'sprint', 'december 26', '26 december'],
     a: "Boxing Day Champions Sprint 2026 (26 Dec 2026, Festino City, Mukono): 33 crews on two lanes. Loop 2 was cancelled by the organisers, so the final classification is after Loop 1. Overall: 1st Isaac Mutyaba / Jaffar Lukenge 4:56.270, 2nd Peter Kalule / Urban Murindwa 5:00.141, 3rd Ramathan Mubiru 5:00.831. Full results: tracking.rally-hub.app/results_public.php?event_id=15"},
    {id: 'events', k: ['event', 'events', 'experience', 'previous', 'past', 'portfolio', 'worked', 'jinja', 'hoima', 'nrc', 'rallies', 'done before'],
     a: "Events we have run include the KCB NRC 7 Bunyoro Region Rally in Hoima, the KCB NRC 8 MOSAC IUEA Rally Jinja (25 crews, eight stages, Time Controls and live results) and the Boxing Day Champions Sprint 2026 in Mukono (33 crews). See rally-hub.app/events/"},
    {id: 'fmu', k: ['fmu', 'federation', 'sanction', 'sanctioned', 'approved', 'fia', 'certified', 'regulations', 'rules'],
     a: "Rally Hub is an FMU-sanctioned rally technology provider. Penalties follow the national rules and are approved by the Clerk of the Course, and our tracking follows the FIA rally safety tracking guidance, with logs for the stewards."},
    {id: 'recce', k: ['recce', 'route', 'routes', 'road book', 'roadbook', 'kml', 'mapping', 'map the', 'circuit', 'stage map'],
     a: "Before the event our crew drives every stage with Rally Hub Recorder, records the GPS route, exports KML files and produces the road book, marking hazards and spectator points. We map sprint circuits too."},
    {id: 'fans', k: ['fan', 'fans', 'spectator', 'spectators', 'watch', 'follow', 'viewing', 'where to watch'],
     a: "Fans can follow events live at fan.rally-hub.app: cars on the map, stage countdowns, start lists, results and safe spectator viewing points."},
    {id: 'sms', k: ['sms', 'whatsapp message', 'notification', 'notifications', 'message drivers', 'text'],
     a: "Crews can receive their stage times and messages automatically by SMS and WhatsApp on their registered phones."},
    {id: 'network', k: ['internet', 'network', 'offline', 'signal', 'no network', 'data', 'mtn', 'airtel', '4g'],
     a: "The marshal apps keep working without signal and send their times when the connection returns. At Boxing Day, when rain took a network down, we switched networks and kept the event running."},
    {id: 'where', k: ['where', 'located', 'location', 'kampala', 'uganda', 'kenya', 'tanzania', 'rwanda', 'east africa', 'country', 'countries', 'travel'],
     a: "We're based in Kampala, Uganda, and work across Uganda and East Africa. For events outside Uganda, message us on WhatsApp with the details.", wa: 'where'},
    {id: 'how', k: ['how does it work', 'how it works', 'process', 'steps', 'setup', 'set up', 'prepare', 'preparation', 'how long'],
     a: "1) You send us the event date, location and number of stages. 2) We record the routes and load the itinerary, entry list and stages. 3) We brief marshals and crews and test with real phones. 4) On the day, Rally Control runs starts, Time Controls, tracking, red flags and live results. 5) You get the provisional and final classifications, penalties and logs."},
    {id: 'hi', k: ['hi', 'hello', 'hey', 'good morning', 'good afternoon', 'good evening', 'oli otya', 'habari', 'jambo', 'mambo'],
     a: "Hello! 👋 What would you like to know? You can ask about our timing, tracking, live results, packages or the events we've run."},
    {id: 'thanks', k: ['thanks', 'thank you', 'thank', 'webale', 'asante', 'ok', 'okay', 'great', 'cool'],
     a: "You're welcome! If you need anything else, ask here, or talk to our team on WhatsApp."}
  ];
  var WA_MSG = {
    quote: 'Hello Rally Hub, I would like a quote for my event.\nEvent name:\nDate:\nLocation:\nType (rally / sprint / autocross / hill climb):\nNumber of crews:',
    book: 'Hello Rally Hub, I would like to check your availability for my event.\nDate:\nLocation:',
    person: 'Hello Rally Hub, ',
    combox: 'Hello Rally Hub, I would like to know more about the Rally Com-Box.',
    where: 'Hello Rally Hub, I am organising an event in (country / town):'
  };
  var SUGGEST = ['What do your packages include?', 'How does timing work?', 'How does GPS tracking work?', 'Get a quote'];
  var GREET = "Hi! 👋 I'm the Rally Hub assistant. Ask me about our timing, GPS tracking, live results, packages or past events. For a quote or a booking, I'll connect you to our team on WhatsApp.";
  var UNSURE = "I'm not sure about that one. Our team can answer you directly on WhatsApp.";

  function norm(s) { return ' ' + String(s).toLowerCase().replace(/[^a-z0-9@.\- ]+/g, ' ').replace(/\s+/g, ' ').trim() + ' '; }
  function find(q) {
    var t = norm(q), best = null, bestScore = 0;
    FAQ.forEach(function (f) {
      var s = 0;
      f.k.forEach(function (w) { if (t.indexOf(' ' + w + ' ') >= 0 || (w.length > 4 && t.indexOf(w) >= 0)) s += w.indexOf(' ') >= 0 ? 3 : (w.length > 3 ? 2 : 1); });
      if ((f.id === 'hi' || f.id === 'thanks') && t.split(' ').length > 6) s = Math.min(s, 0.5);   // greeting words inside a real question
      if (f.wa && s > 0) s += 0.5;                                                                   // quote/booking intent wins ties
      if (s > bestScore) { bestScore = s; best = f; }
    });
    return bestScore >= 1 ? best : null;
  }

  var css = '' +
    '#rhc-btn{position:fixed;right:18px;bottom:18px;z-index:9998;display:flex;align-items:center;gap:.5rem;border:0;border-radius:999px;padding:.8rem 1.1rem .8rem .95rem;background:#E8192C;color:#fff;font:600 .95rem/1 Barlow,Inter,system-ui,sans-serif;box-shadow:0 10px 28px rgba(232,25,44,.35);cursor:pointer}' +
    '#rhc-btn:hover{background:#FF3347}#rhc-btn svg{width:22px;height:22px}#rhc-btn[hidden]{display:none}' +
    '#rhc{position:fixed;right:18px;bottom:18px;z-index:9999;width:380px;max-width:calc(100vw - 24px);height:560px;max-height:calc(100vh - 36px);display:flex;flex-direction:column;background:#fff;color:#0C1018;border:1px solid #D5DAE6;border-radius:16px;box-shadow:0 24px 60px rgba(9,11,14,.28);overflow:hidden;font:15px/1.5 Inter,system-ui,sans-serif}' +
    '#rhc[hidden]{display:none}' +
    '#rhc .h{display:flex;align-items:center;gap:.65rem;padding:.8rem 1rem;background:#090B0E;color:#fff}' +
    '#rhc .h img{width:34px;height:34px;border-radius:50%;background:#fff}#rhc .h b{display:block;font:700 1rem/1.1 Barlow,Inter,sans-serif;letter-spacing:.02em}#rhc .h small{color:#A0AABF;font-size:.76rem}' +
    '#rhc .h button{margin-left:auto;background:none;border:0;color:#fff;font-size:1.5rem;line-height:1;cursor:pointer;padding:.2rem .4rem}' +
    '#rhc .log{flex:1;overflow-y:auto;padding:1rem;background:#F4F6FA;display:flex;flex-direction:column;gap:.6rem}' +
    '#rhc .m{max-width:86%;padding:.6rem .8rem;border-radius:14px;word-wrap:break-word}#rhc .m a{color:inherit;font-weight:600}' +
    '#rhc .bot{align-self:flex-start;background:#fff;border:1px solid #E1E5EE;border-bottom-left-radius:4px}' +
    '#rhc .me{align-self:flex-end;background:#E8192C;color:#fff;border-bottom-right-radius:4px}' +
    '#rhc .wa{align-self:flex-start;display:inline-flex;align-items:center;gap:.5rem;background:#1fa855;color:#fff;text-decoration:none;font-weight:600;padding:.6rem 1rem;border-radius:999px}' +
    '#rhc .wa:hover{background:#18924a}#rhc .wa svg{width:18px;height:18px}' +
    '#rhc .sug{display:flex;flex-wrap:wrap;gap:.4rem}#rhc .sug button{border:1px solid #D5DAE6;background:#fff;color:#0C1018;border-radius:999px;padding:.4rem .75rem;font:inherit;font-size:.85rem;cursor:pointer}#rhc .sug button:hover{border-color:#E8192C;color:#E8192C}' +
    '#rhc form{display:flex;gap:.5rem;padding:.7rem;border-top:1px solid #E1E5EE;background:#fff}' +
    '#rhc textarea{flex:1;resize:none;border:1px solid #D5DAE6;border-radius:10px;padding:.6rem .7rem;font:inherit;font-size:.95rem;max-height:110px;min-height:42px;color:#0C1018;background:#fff}' +
    '#rhc textarea:focus{outline:2px solid #E8192C;outline-offset:0;border-color:transparent}' +
    '#rhc form button{border:0;border-radius:10px;background:#E8192C;color:#fff;padding:0 .9rem;cursor:pointer;font-weight:600}' +
    '#rhc .ft{display:flex;justify-content:space-between;align-items:center;gap:.5rem;padding:.45rem .8rem .6rem;font-size:.72rem;color:#8893A6;background:#fff}#rhc .ft a{color:#1a7f45;font-weight:600;text-decoration:none;white-space:nowrap}' +
    '@media (max-width:520px){#rhc{right:0;bottom:0;width:100vw;max-width:100vw;height:100%;max-height:100%;border-radius:0}#rhc-btn{right:12px;bottom:12px}}';
  var WA_ICON = '<svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2a10 10 0 0 0-8.6 15.1L2 22l5-1.3A10 10 0 1 0 12 2zm0 18.2c-1.5 0-3-.4-4.3-1.2l-.3-.2-3 .8.8-2.9-.2-.3A8.2 8.2 0 1 1 12 20.2zm4.5-6.1c-.2-.1-1.5-.7-1.7-.8-.2-.1-.4-.1-.6.1l-.8 1c-.1.2-.3.2-.5.1a6.7 6.7 0 0 1-3.3-2.9c-.2-.4.3-.4.8-1.3.1-.2 0-.3 0-.4l-.8-1.8c-.2-.5-.4-.4-.6-.4h-.5c-.2 0-.4.1-.7.3-.2.3-.9.9-.9 2.2s.9 2.5 1 2.7c.1.2 1.8 2.8 4.4 3.9 1.6.7 2.3.8 3.1.6.5-.1 1.5-.6 1.7-1.2.2-.6.2-1.1.2-1.2-.1-.2-.3-.3-.5-.4z"/></svg>';
  var CHAT_ICON = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12a8 8 0 0 1-11.6 7.1L4 20l1-4.6A8 8 0 1 1 21 12z"/><path d="M8.5 11h.01M12 11h.01M15.5 11h.01"/></svg>';

  var st = document.createElement('style'); st.textContent = css; document.head.appendChild(st);
  var btn = document.createElement('button');
  btn.id = 'rhc-btn'; btn.type = 'button'; btn.setAttribute('aria-label', 'Open the Rally Hub chat'); btn.setAttribute('aria-controls', 'rhc');
  btn.innerHTML = CHAT_ICON + '<span>Ask Rally Hub</span>';
  var box = document.createElement('div');
  box.id = 'rhc'; box.hidden = true; box.setAttribute('role', 'dialog'); box.setAttribute('aria-label', 'Rally Hub chat');
  box.innerHTML =
    '<div class="h"><img src="/assets/img/rallyhub-logo-round.webp" alt="" width="34" height="34"><div><b>RALLY HUB</b><small>Quick answers · team on WhatsApp</small></div>' +
    '<button type="button" class="x" aria-label="Close the chat">&times;</button></div>' +
    '<div class="log" aria-live="polite"></div>' +
    '<form><label for="rhc-in" style="position:absolute;left:-9999px">Your question</label><textarea id="rhc-in" rows="1" maxlength="1000" placeholder="Type your question..."></textarea><button type="submit">Send</button></form>' +
    '<div class="ft"><span>Automatic answers. A person replies on WhatsApp.</span><a target="_blank" rel="noopener" class="ftwa" href="https://wa.me/' + WA + '">Talk to a person</a></div>';

  var log = box.querySelector('.log'), form = box.querySelector('form'), input = box.querySelector('textarea');
  var msgs = []; try { msgs = JSON.parse(sessionStorage.getItem(KEY) || '[]') || []; } catch (e) { msgs = []; }
  function save() { try { sessionStorage.setItem(KEY, JSON.stringify(msgs.slice(-40))); } catch (e) {} }
  function esc(s) { return String(s).replace(/[&<>"']/g, function (c) { return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]; }); }
  function fmt(s) {
    var h = esc(s);
    h = h.replace(/(^|[\s(])((?:fan\.|tracking\.|www\.)?rally-hub\.app(?:\/[^\s<]*[^\s<.,;:!?)])?)/g, '$1<a href="https://$2" target="_blank" rel="noopener">$2</a>');
    h = h.replace(/\b(info@rally-hub\.app)\b/g, '<a href="mailto:$1">$1</a>');
    return h.replace(/\n/g, '<br>');
  }
  function waLink(kind, q) {
    var t = WA_MSG[kind] || 'Hello Rally Hub, ';
    if (kind === 'person' || kind === 'unsure') t = 'Hello Rally Hub, ' + (q || '');
    return 'https://wa.me/' + WA + '?text=' + encodeURIComponent(t);
  }
  function add(cls, html) { var d = document.createElement('div'); d.className = cls; d.innerHTML = html; log.appendChild(d); log.scrollTop = log.scrollHeight; return d; }
  function waButton(kind, q) {
    var a = document.createElement('a'); a.className = 'wa'; a.target = '_blank'; a.rel = 'noopener'; a.href = waLink(kind, q);
    a.innerHTML = WA_ICON + (kind === 'quote' ? 'Get a quote on WhatsApp' : 'Chat with our team on WhatsApp'); log.appendChild(a); log.scrollTop = log.scrollHeight;
  }
  function suggestions() {
    var s = document.createElement('div'); s.className = 'sug';
    SUGGEST.forEach(function (q) { var b = document.createElement('button'); b.type = 'button'; b.textContent = q; b.onclick = function () { ask(q); }; s.appendChild(b); });
    log.appendChild(s);
  }
  function render() {
    log.innerHTML = ''; add('m bot', fmt(GREET));
    msgs.forEach(function (m) { add('m ' + (m.me ? 'me' : 'bot'), fmt(m.t)); if (m.wa) waButton(m.wa, m.q); });
    if (!msgs.length) suggestions();
  }
  function ask(q) {
    var sug = log.querySelector('.sug'); if (sug) sug.remove();
    msgs.push({me: true, t: q}); add('m me', fmt(q));
    var f = find(q), reply = f ? f.a : UNSURE, wa = f ? (f.wa || '') : 'unsure';
    var rec = {t: reply, wa: wa, q: q}; msgs.push(rec); save();
    setTimeout(function () { add('m bot', fmt(reply)); if (wa) waButton(wa, q); }, 350);
  }
  function mount() { document.body.appendChild(btn); document.body.appendChild(box); render(); }
  if (document.body) mount(); else document.addEventListener('DOMContentLoaded', mount);
  function open() { box.hidden = false; btn.hidden = true; setTimeout(function () { input.focus(); }, 50); log.scrollTop = log.scrollHeight; }
  function close() { box.hidden = true; btn.hidden = false; btn.focus(); }
  btn.addEventListener('click', open);
  box.querySelector('.x').addEventListener('click', close);
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !box.hidden) close(); });
  input.addEventListener('keydown', function (e) { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); form.querySelector('button').click(); } });
  form.addEventListener('submit', function (e) { e.preventDefault(); var q = input.value.trim(); if (q) { input.value = ''; ask(q); } });
})();
