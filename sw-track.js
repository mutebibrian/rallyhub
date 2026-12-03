/*
 * Service worker for the installed Rally Hub tracking app (scope: track.php only,
 * so the staff pages are never touched).
 *  - Live data (track.php?api=...) always comes from the network, never the cache.
 *  - The page itself: network first, cached copy when there is no signal.
 *  - Icons, logo and the car icon script: cached.
 *  - Push alerts from the server (car stopped on stage): shown as a notification
 *    that vibrates and rings, even with the phone locked. Tapping it opens the car.
 */
const CACHE = 'rh-track-v2';
const SHELL = ['track.php', 'assets/rally-car-icon.js', 'uploads/rallyhublogo.png',
               'assets/icons/track-192.png', 'assets/icons/apple-touch-icon.png'];

self.addEventListener('install', e => {
  e.waitUntil(caches.open(CACHE).then(c => c.addAll(SHELL)).catch(() => {}).then(() => self.skipWaiting()));
});

self.addEventListener('activate', e => {
  e.waitUntil(caches.keys()
    .then(keys => Promise.all(keys.filter(k => k.startsWith('rh-track-') && k !== CACHE).map(k => caches.delete(k))))
    .then(() => self.clients.claim()));
});

self.addEventListener('fetch', e => {
  const req = e.request;
  if (req.method !== 'GET') return;
  const url = new URL(req.url);
  if (url.origin !== location.origin) return;              // Google Maps, fonts: browser handles them
  if (url.searchParams.has('api')) return;                  // live data: never cached

  if (req.mode === 'navigate') {                            // the page: network first
    e.respondWith(fetch(req).then(res => {
      const copy = res.clone();
      caches.open(CACHE).then(c => c.put('track.php', copy)).catch(() => {});
      return res;
    }).catch(() => caches.match('track.php')));
    return;
  }
  if (/\.(png|js|css|svg)$/.test(url.pathname)) {           // static files: cache first
    e.respondWith(caches.match(req).then(hit => hit || fetch(req).then(res => {
      const copy = res.clone();
      caches.open(CACHE).then(c => c.put(req, copy)).catch(() => {});
      return res;
    })));
  }
});

// ── Push alerts (sent by tools/push_worker.php) ──
self.addEventListener('push', e => {
  let m = {};
  try { m = e.data ? e.data.json() : {}; } catch (err) { m = { title: 'Rally Hub alert', body: e.data ? e.data.text() : '' }; }
  const car = m.car || '', clear = m.kind === 'clear';
  e.waitUntil(self.registration.showNotification(m.title || 'Rally Hub alert', {
    body: m.body || '',
    icon: 'assets/icons/track-192.png',
    badge: 'assets/icons/track-192.png',
    tag: 'rh-car-' + car,                 // one notification per car, replaced by reminders
    renotify: !clear,                     // ring and vibrate again for each reminder
    requireInteraction: !clear,           // stays on screen until tapped (Android/desktop)
    vibrate: clear ? [200] : [600, 200, 600, 200, 600, 200, 1200],
    data: { car, key: m.key || '' }
  }));
});

self.addEventListener('notificationclick', e => {
  e.notification.close();
  const car = (e.notification.data && e.notification.data.car) || '';
  const url = 'track.php?source=push' + (car ? '&car=' + encodeURIComponent(car) : '');
  e.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(list => {
    for (const c of list) {
      if (new URL(c.url).pathname.endsWith('/track.php')) {
        c.postMessage({ type: 'open-car', car });
        return c.focus();
      }
    }
    return self.clients.openWindow(url);
  }));
});
