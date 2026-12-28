/* Rally Hub website: "Chat with us" on WhatsApp.
   A floating button opens a small panel; the visitor picks a topic (or types a message)
   and WhatsApp opens a chat with Rally Hub with that message filled in. No server needed. */
(function () {
  'use strict';
  if (window.__rhChat) return; window.__rhChat = true;
  var WA = '256754665613';
  var TOPICS = [
    ['Get a quote for my event', 'Hello Rally Hub, I would like a quote for my event.\nEvent name:\nDate:\nLocation:\nType (rally / sprint / autocross / hill climb):\nNumber of crews:'],
    ['Check a date / book', 'Hello Rally Hub, I would like to check if you are available for my event on (date):'],
    ['Packages and services', 'Hello Rally Hub, I would like to know more about your packages and services.'],
    ['Results or timing question', 'Hello Rally Hub, I have a question about results / timing for the event:']
  ];

  var css = '' +
    '#rhc-btn{position:fixed;right:18px;bottom:18px;z-index:9998;display:flex;align-items:center;gap:.5rem;border:0;border-radius:999px;padding:.8rem 1.1rem .8rem .95rem;background:#1fa855;color:#fff;font:600 .95rem/1 Barlow,Inter,system-ui,sans-serif;box-shadow:0 10px 28px rgba(31,168,85,.35);cursor:pointer}' +
    '#rhc-btn:hover{background:#18924a}#rhc-btn svg{width:22px;height:22px}#rhc-btn[hidden]{display:none}' +
    '#rhc{position:fixed;right:18px;bottom:18px;z-index:9999;width:360px;max-width:calc(100vw - 24px);display:flex;flex-direction:column;background:#fff;color:#0C1018;border:1px solid #D5DAE6;border-radius:16px;box-shadow:0 24px 60px rgba(9,11,14,.28);overflow:hidden;font:15px/1.5 Inter,system-ui,sans-serif}' +
    '#rhc[hidden]{display:none}' +
    '#rhc .h{display:flex;align-items:center;gap:.65rem;padding:.8rem 1rem;background:#090B0E;color:#fff}' +
    '#rhc .h img{width:34px;height:34px;border-radius:50%;background:#fff}#rhc .h b{display:block;font:700 1rem/1.1 Barlow,Inter,sans-serif;letter-spacing:.02em}#rhc .h small{color:#A0AABF;font-size:.76rem}' +
    '#rhc .h button{margin-left:auto;background:none;border:0;color:#fff;font-size:1.5rem;line-height:1;cursor:pointer;padding:.2rem .4rem}' +
    '#rhc .b{padding:1rem;background:#F4F6FA;display:flex;flex-direction:column;gap:.55rem}' +
    '#rhc .m{align-self:flex-start;max-width:92%;padding:.6rem .8rem;border-radius:14px;border-bottom-left-radius:4px;background:#fff;border:1px solid #E1E5EE}' +
    '#rhc .t{display:block;width:100%;text-align:left;border:1px solid #D5DAE6;background:#fff;color:#0C1018;border-radius:10px;padding:.6rem .8rem;font:inherit;font-size:.92rem;text-decoration:none;cursor:pointer}' +
    '#rhc .t:hover{border-color:#1fa855;color:#18924a}' +
    '#rhc form{display:flex;gap:.5rem;padding:.7rem;border-top:1px solid #E1E5EE;background:#fff}' +
    '#rhc textarea{flex:1;resize:none;border:1px solid #D5DAE6;border-radius:10px;padding:.6rem .7rem;font:inherit;font-size:.95rem;min-height:42px;max-height:110px;color:#0C1018;background:#fff}' +
    '#rhc textarea:focus{outline:2px solid #1fa855;outline-offset:0;border-color:transparent}' +
    '#rhc form button{display:flex;align-items:center;gap:.35rem;border:0;border-radius:10px;background:#1fa855;color:#fff;padding:0 .9rem;cursor:pointer;font-weight:600}#rhc form button svg{width:18px;height:18px}' +
    '#rhc .ft{padding:.4rem .8rem .6rem;font-size:.72rem;color:#8893A6;background:#fff;text-align:center}' +
    '@media (max-width:520px){#rhc{right:0;bottom:0;width:100vw;max-width:100vw;border-radius:16px 16px 0 0}#rhc-btn{right:12px;bottom:12px}}';

  var WA_ICON = '<svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2a10 10 0 0 0-8.6 15.1L2 22l5-1.3A10 10 0 1 0 12 2zm0 18.2c-1.5 0-3-.4-4.3-1.2l-.3-.2-3 .8.8-2.9-.2-.3A8.2 8.2 0 1 1 12 20.2zm4.5-6.1c-.2-.1-1.5-.7-1.7-.8-.2-.1-.4-.1-.6.1l-.8 1c-.1.2-.3.2-.5.1a6.7 6.7 0 0 1-3.3-2.9c-.2-.4.3-.4.8-1.3.1-.2 0-.3 0-.4l-.8-1.8c-.2-.5-.4-.4-.6-.4h-.5c-.2 0-.4.1-.7.3-.2.3-.9.9-.9 2.2s.9 2.5 1 2.7c.1.2 1.8 2.8 4.4 3.9 1.6.7 2.3.8 3.1.6.5-.1 1.5-.6 1.7-1.2.2-.6.2-1.1.2-1.2-.1-.2-.3-.3-.5-.4z"/></svg>';
  function link(text) { return 'https://wa.me/' + WA + '?text=' + encodeURIComponent(text); }

  var st = document.createElement('style'); st.textContent = css; document.head.appendChild(st);
  var btn = document.createElement('button');
  btn.id = 'rhc-btn'; btn.type = 'button'; btn.setAttribute('aria-label', 'Chat with Rally Hub on WhatsApp'); btn.setAttribute('aria-controls', 'rhc');
  btn.innerHTML = WA_ICON + '<span>Chat with us</span>';
  var box = document.createElement('div');
  box.id = 'rhc'; box.hidden = true; box.setAttribute('role', 'dialog'); box.setAttribute('aria-label', 'Chat with Rally Hub on WhatsApp');
  var topics = TOPICS.map(function (t) { return '<a class="t" target="_blank" rel="noopener" href="' + link(t[1]) + '">' + t[0] + '</a>'; }).join('');
  box.innerHTML =
    '<div class="h"><img src="/assets/img/rallyhub-logo-round.webp" alt="" width="34" height="34"><div><b>RALLY HUB</b><small>We reply on WhatsApp · +256 754 665613</small></div>' +
    '<button type="button" class="x" aria-label="Close">&times;</button></div>' +
    '<div class="b"><div class="m">Hi! 👋 How can we help? Pick a topic or type your message, and WhatsApp will open a chat with our team.</div>' + topics + '</div>' +
    '<form><label for="rhc-in" style="position:absolute;left:-9999px">Your message</label><textarea id="rhc-in" rows="1" maxlength="1000" placeholder="Type your message..."></textarea><button type="submit">' + WA_ICON + 'Send</button></form>' +
    '<div class="ft">Opens WhatsApp on your phone or computer</div>';

  function mount() { document.body.appendChild(btn); document.body.appendChild(box); }
  if (document.body) mount(); else document.addEventListener('DOMContentLoaded', mount);
  var input = box.querySelector('textarea');
  function open() { box.hidden = false; btn.hidden = true; setTimeout(function () { input.focus(); }, 50); }
  function close() { box.hidden = true; btn.hidden = false; btn.focus(); }
  btn.addEventListener('click', open);
  box.querySelector('.x').addEventListener('click', close);
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !box.hidden) close(); });
  input.addEventListener('keydown', function (e) { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); box.querySelector('form button').click(); } });
  box.querySelector('form').addEventListener('submit', function (e) {
    e.preventDefault();
    var q = input.value.trim();
    window.open(link(q ? 'Hello Rally Hub, ' + q : 'Hello Rally Hub,'), '_blank', 'noopener');
    input.value = '';
  });
})();
