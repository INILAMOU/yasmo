/* Yesmou : service worker.
   - Notifications : l'appareil est réveillé par un push vide ; on va chercher ses notifications auprès de l'application.
   - Hors connexion : une page simple au lieu de l'erreur du navigateur. Aucune donnée personnelle n'est mise en cache. */
const OFFLINE = 'yesmou-offline-v2';
self.addEventListener('install', e => {
  e.waitUntil(caches.open(OFFLINE).then(c => c.addAll(['offline.html', 'assets/yesmou/yesmou-icone-app-192.png'])).then(() => self.skipWaiting()));
});
self.addEventListener('activate', e => {
  e.waitUntil(caches.keys().then(ks => Promise.all(ks.filter(k => k !== OFFLINE).map(k => caches.delete(k)))).then(() => self.clients.claim()));
});
self.addEventListener('fetch', e => {
  if (e.request.mode !== 'navigate') return;
  e.respondWith(fetch(e.request).catch(() => caches.match('offline.html')));
});
self.addEventListener('push', e => {
  e.waitUntil((async () => {
    let list = [];
    try {
      const sub = await self.registration.pushManager.getSubscription();
      if (sub) {
        const r = await fetch('index.php?p=push/pull', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ endpoint: sub.endpoint }), credentials: 'omit', cache: 'no-store' });
        list = (await r.json()).notifications || [];
      }
    } catch (err) { list = []; }
    if (!list.length) list = [{ title: 'Notification', body: 'Vous avez une nouvelle notification.', url: 'index.php', tag: 'yasmo' }];
    await Promise.all(list.map(n => self.registration.showNotification(n.title, {
      body: n.body, tag: n.tag, icon: 'assets/yesmou/yesmou-icone-app-192.png', badge: 'assets/yesmou/yesmou-icone-app-32.png', data: { url: n.url }, lang: 'fr'
    })));
  })());
});
self.addEventListener('notificationclick', e => {
  e.notification.close();
  const url = new URL((e.notification.data && e.notification.data.url) || 'index.php', self.registration.scope).href;
  e.waitUntil((async () => {
    const all = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    for (const c of all) if (c.url.startsWith(self.registration.scope) && 'focus' in c) { await c.focus(); if ('navigate' in c) return c.navigate(url); return; }
    return self.clients.openWindow(url);
  })());
});
