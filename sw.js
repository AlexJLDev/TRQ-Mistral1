/* TRQ — service worker : notifications push Web (iOS ≥ 16.4 en PWA installée + navigateurs de bureau).
   Push sans payload : à la réception, on va chercher les notifications non lues côté serveur. */
const TRQ_ICON = 'assets/logo-192.png';

self.addEventListener('install', (e) => self.skipWaiting());

self.addEventListener('activate', (e) => e.waitUntil(self.clients.claim()));

self.addEventListener('push', (event) => {
  event.waitUntil((async () => {
    let items = [];
    try {
      const r = await fetch('sync.php?action=push_get', { credentials: 'include' });
      const j = await r.json();
      items = (j && j.items) || [];
    } catch (e) { /* hors ligne ou session expirée */ }
    if (!items.length) {
      /* Fallback (payload vide + contenu introuvable) : on affiche quelque chose — obligatoire côté Chrome. */
      return self.registration.showNotification('TRQ', { body: 'Nouvelles notifications — appuyez pour ouvrir.', icon: TRQ_ICON, data: { link: 'index.php' } });
    }
    const shown = [];
    for (const n of items.slice(0, 3)) {
      shown.push(self.registration.showNotification(n.title || 'TRQ', {
        body: n.body || '',
        tag: 'trq-' + n.id,
        renotify: false,
        icon: TRQ_ICON,
        data: { link: n.link || 'index.php' }
      }));
    }
    await Promise.all(shown);
  })());
});

self.addEventListener('notificationclick', (event) => {
  event.notification.close();
  const link = (event.notification.data && event.notification.data.link) || 'index.php';
  event.waitUntil((async () => {
    const ws = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    for (const w of ws) {
      try {
        await w.focus();
        if ('navigate' in w) await w.navigate(link);
        return;
      } catch (e) { /* fenêtre suivante */ }
    }
    return self.clients.openWindow(link);
  })());
});
