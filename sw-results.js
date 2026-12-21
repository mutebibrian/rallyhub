/*
 * Service worker for the public results page (scope: results_public.php only).
 * Shows the "car finished a stage" alerts sent by results_push_lib.php; tapping one opens that stage's results.
 */
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', e => e.waitUntil(self.clients.claim()));

self.addEventListener('push', e => {
  let m = {};
  try { m = e.data ? e.data.json() : {}; } catch (err) { m = { title: 'Rally Hub', body: e.data ? e.data.text() : '' }; }
  e.waitUntil(self.registration.showNotification(m.title || 'Rally Hub results', {
    body: m.body || '',
    icon: 'assets/icons/track-192.png',
    badge: 'assets/icons/track-192.png',
    tag: m.tag || 'rh-res',
    renotify: true,
    vibrate: [300, 120, 300],
    data: { url: m.url || 'results_public.php' }
  }));
});

self.addEventListener('notificationclick', e => {
  e.notification.close();
  const url = new URL((e.notification.data && e.notification.data.url) || 'results_public.php', self.registration.scope).href;
  e.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(list => {
    for (const c of list) if (new URL(c.url).pathname.endsWith('/results_public.php')) return c.navigate(url).then(w => (w || c).focus());
    return self.clients.openWindow(url);
  }));
});
