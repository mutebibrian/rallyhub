/* Rally Hub website: chat assistant with WhatsApp hand-off.
   Answers come from https://tracking.rally-hub.app/site_chat.php (Claude). When a visitor needs a
   person (quote, booking, prices), a WhatsApp button opens a chat with their questions filled in.
   The conversation is kept for the browser tab only (sessionStorage). */
(function () {
  'use strict';
  if (window.__rhChat) return; window.__rhChat = true;
  var API = window.RH_CHAT_ENDPOINT || 'https://tracking.rally-hub.app/site_chat.php';
  var WA = '256754665613', WA_SHOW = '+256 754 665613';
  var KEY = 'rh_chat_v1';
  var GREET = "Hi! I'm the Rally Hub assistant. Ask me about timing, GPS tracking, live results, packages or the events we've run. For a quote or to book, I'll connect you to our team on WhatsApp.";
  var SUGGEST = ['What do your packages include?', 'How does live tracking work?', 'I need a quote for my event'];

  var css = '' +
    '#rhc-btn{position:fixed;right:18px;bottom:18px;z-index:9998;display:flex;align-items:center;gap:.5rem;border:0;border-radius:999px;padding:.8rem 1.1rem .8rem .95rem;background:#E8192C;color:#fff;font:600 .95rem/1 Barlow,Inter,system-ui,sans-serif;box-shadow:0 10px 28px rgba(232,25,44,.35);cursor:pointer}' +
    '#rhc-btn:hover{background:#FF3347}#rhc-btn svg{width:22px;height:22px}#rhc-btn[hidden]{display:none}' +
    '#rhc{position:fixed;right:18px;bottom:18px;z-index:9999;width:380px;max-width:calc(100vw - 24px);height:560px;max-height:calc(100vh - 36px);display:flex;flex-direction:column;background:#fff;color:#0C1018;border:1px solid #D5DAE6;border-radius:16px;box-shadow:0 24px 60px rgba(9,11,14,.28);overflow:hidden;font:15px/1.5 Inter,system-ui,sans-serif}' +
    '#rhc[hidden]{display:none}' +
    '#rhc .h{display:flex;align-items:center;gap:.65rem;padding:.8rem 1rem;background:#090B0E;color:#fff}' +
    '#rhc .h img{width:34px;height:34px;border-radius:50%;background:#fff}#rhc .h b{display:block;font:700 1rem/1.1 Barlow,Inter,sans-serif;letter-spacing:.02em}#rhc .h small{color:#A0AABF;font-size:.76rem}' +
    '#rhc .h button{margin-left:auto;background:none;border:0;color:#fff;font-size:1.5rem;line-height:1;cursor:pointer;padding:.2rem .4rem}' +
    '#rhc .log{flex:1;overflow-y:auto;padding:1rem;background:#F4F6FA;display:flex;flex-direction:column;gap:.6rem}' +
    '#rhc .m{max-width:86%;padding:.6rem .8rem;border-radius:14px;white-space:normal;word-wrap:break-word}' +
    '#rhc .m a{color:inherit;font-weight:600}' +
    '#rhc .bot{align-self:flex-start;background:#fff;border:1px solid #E1E5EE;border-bottom-left-radius:4px}' +
    '#rhc .me{align-self:flex-end;background:#E8192C;color:#fff;border-bottom-right-radius:4px}' +
    '#rhc .typing{display:inline-flex;gap:4px}#rhc .typing i{width:7px;height:7px;border-radius:50%;background:#8893A6;animation:rhcB 1s infinite}#rhc .typing i:nth-child(2){animation-delay:.15s}#rhc .typing i:nth-child(3){animation-delay:.3s}' +
    '@keyframes rhcB{0%,80%,100%{opacity:.3;transform:translateY(0)}40%{opacity:1;transform:translateY(-3px)}}' +
    '#rhc .wa{align-self:flex-start;display:inline-flex;align-items:center;gap:.5rem;background:#1fa855;color:#fff;text-decoration:none;font-weight:600;padding:.65rem 1rem;border-radius:999px}' +
    '#rhc .wa:hover{background:#18924a}#rhc .wa svg{width:18px;height:18px}' +
    '#rhc .sug{display:flex;flex-wrap:wrap;gap:.4rem}#rhc .sug button{border:1px solid #D5DAE6;background:#fff;color:#0C1018;border-radius:999px;padding:.4rem .75rem;font:inherit;font-size:.85rem;cursor:pointer}#rhc .sug button:hover{border-color:#E8192C;color:#E8192C}' +
    '#rhc form{display:flex;gap:.5rem;padding:.7rem;border-top:1px solid #E1E5EE;background:#fff}' +
    '#rhc textarea{flex:1;resize:none;border:1px solid #D5DAE6;border-radius:10px;padding:.6rem .7rem;font:inherit;font-size:.95rem;max-height:110px;min-height:42px;color:#0C1018;background:#fff}' +
    '#rhc textarea:focus{outline:2px solid #E8192C;outline-offset:0;border-color:transparent}' +
    '#rhc form button{border:0;border-radius:10px;background:#E8192C;color:#fff;padding:0 .9rem;cursor:pointer;font-weight:600}#rhc form button:disabled{opacity:.5;cursor:default}' +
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
    '<div class="h"><img src="/assets/img/rallyhub-logo-round.webp" alt="" width="34" height="34"><div><b>RALLY HUB</b><small>Assistant · team on WhatsApp</small></div>' +
    '<button type="button" class="x" aria-label="Close the chat">&times;</button></div>' +
    '<div class="log" aria-live="polite"></div>' +
    '<form><label for="rhc-in" style="position:absolute;left:-9999px">Your message</label><textarea id="rhc-in" rows="1" maxlength="1500" placeholder="Type your question..."></textarea><button type="submit" aria-label="Send">Send</button></form>' +
    '<div class="ft"><span>Answered by AI. A person replies on WhatsApp.</span><a target="_blank" rel="noopener" class="ftwa" href="https://wa.me/' + WA + '">Talk to a person</a></div>';

  var log = box.querySelector('.log'), form = box.querySelector('form'), input = box.querySelector('textarea'), send = form.querySelector('button');
  var msgs = []; try { msgs = JSON.parse(sessionStorage.getItem(KEY) || '[]') || []; } catch (e) { msgs = []; }
  var busy = false;

  function mount() { document.body.appendChild(btn); document.body.appendChild(box); render(); }
  if (document.body) mount(); else document.addEventListener('DOMContentLoaded', mount);

  function save() { try { sessionStorage.setItem(KEY, JSON.stringify(msgs.slice(-30))); } catch (e) {} }
  function esc(s) { return String(s).replace(/[&<>"']/g, function (c) { return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]; }); }
  function fmt(s) {
    var h = esc(s);
    h = h.replace(/\b(https?:\/\/[^\s<]+[^\s<.,;:!?)])/g, '<a href="$1" target="_blank" rel="noopener">$1</a>');
    h = h.replace(/(^|[\s(])((?:www\.)?(?:rally-hub\.app|fan\.rally-hub\.app|tracking\.rally-hub\.app)(?:\/[^\s<]*[^\s<.,;:!?)])?)/g, '$1<a href="https://$2" target="_blank" rel="noopener">$2</a>');
    h = h.replace(/\b(info@rally-hub\.app)\b/g, '<a href="mailto:$1">$1</a>');
    return h.replace(/\n/g, '<br>');
  }
  function waLink() {
    var asked = msgs.filter(function (m) { return m.role === 'user'; }).slice(-3).map(function (m) { return '- ' + m.content.slice(0, 400); });
    var t = 'Hello Rally Hub, I was chatting with the assistant on your website.' + (asked.length ? '\n\nMy questions:\n' + asked.join('\n') : '');
    return 'https://wa.me/' + WA + '?text=' + encodeURIComponent(t);
  }
  function add(cls, html) { var d = document.createElement('div'); d.className = cls; d.innerHTML = html; log.appendChild(d); log.scrollTop = log.scrollHeight; return d; }
  function waButton() {
    var a = document.createElement('a'); a.className = 'wa'; a.target = '_blank'; a.rel = 'noopener'; a.href = waLink();
    a.innerHTML = WA_ICON + 'Continue on WhatsApp'; log.appendChild(a); log.scrollTop = log.scrollHeight;
  }
  function render() {
    log.innerHTML = '';
    add('m bot', fmt(GREET));
    msgs.forEach(function (m) { add('m ' + (m.role === 'user' ? 'me' : 'bot'), fmt(m.content)); if (m.handoff) waButton(); });
    if (!msgs.length) {
      var s = document.createElement('div'); s.className = 'sug';
      SUGGEST.forEach(function (q) { var b = document.createElement('button'); b.type = 'button'; b.textContent = q; b.onclick = function () { ask(q); }; s.appendChild(b); });
      log.appendChild(s);
    }
    box.querySelector('.ftwa').href = waLink();
  }
  function open() { box.hidden = false; btn.hidden = true; setTimeout(function () { input.focus(); }, 50); log.scrollTop = log.scrollHeight; }
  function close() { box.hidden = true; btn.hidden = false; btn.focus(); }
  btn.addEventListener('click', open);
  box.querySelector('.x').addEventListener('click', close);
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !box.hidden) close(); });
  input.addEventListener('keydown', function (e) { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); form.requestSubmit ? form.requestSubmit() : form.dispatchEvent(new Event('submit', {cancelable: true})); } });
  input.addEventListener('input', function () { input.style.height = 'auto'; input.style.height = Math.min(110, input.scrollHeight) + 'px'; });
  form.addEventListener('submit', function (e) { e.preventDefault(); var q = input.value.trim(); if (q) ask(q); });

  function ask(q) {
    if (busy) return;
    busy = true; send.disabled = true; input.value = ''; input.style.height = '';
    var sug = log.querySelector('.sug'); if (sug) sug.remove();
    msgs.push({role: 'user', content: q}); save();
    add('m me', fmt(q));
    var t = add('m bot', '<span class="typing" aria-label="Typing"><i></i><i></i><i></i></span>');
    var payload = {messages: msgs.map(function (m) { return {role: m.role, content: m.content}; }).slice(-20)};
    var ctl = window.AbortController ? new AbortController() : null;
    var timer = setTimeout(function () { if (ctl) ctl.abort(); }, 60000);
    fetch(API, {method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify(payload), signal: ctl ? ctl.signal : undefined})
      .then(function (r) { return r.json().catch(function () { return {}; }); })
      .then(function (d) {
        var reply = d && d.reply ? String(d.reply) : "Sorry, I can't answer right now. Our team will help you on WhatsApp at " + WA_SHOW + '.';
        var hand = !!(d && (d.handoff || !d.reply));
        msgs.push({role: 'assistant', content: reply, handoff: hand}); save();
        t.innerHTML = fmt(reply); if (hand) waButton();
      })
      .catch(function () {
        var reply = "Sorry, I can't connect right now. Our team will help you on WhatsApp at " + WA_SHOW + '.';
        msgs.push({role: 'assistant', content: reply, handoff: true}); save();
        t.innerHTML = fmt(reply); waButton();
      })
      .then(function () {
        clearTimeout(timer); busy = false; send.disabled = false; box.querySelector('.ftwa').href = waLink(); log.scrollTop = log.scrollHeight;
        if (!box.hidden) input.focus();
      });
  }
})();
