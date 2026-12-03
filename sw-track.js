/*
 * Service worker for the installed Rally Hub tracking app (scope: track.php only,
 * so the staff pages are never touched).
 *  - Live data (track.php?api=...) always comes from the network, never the cache.
 *  - The page itself: network first, cached copy when there is no signal.
 *  - Icons, logo and the car icon script: cached.
 */
const CACHE = 'rh-track-v1';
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
