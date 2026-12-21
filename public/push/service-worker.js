'use strict';

self.addEventListener('push', event => {
  let payload;
  try { payload = event.data?.json(); }
  catch { return; }
  if (!payload?.notification || payload.data?.inbox !== 'true') return;
  const { title, body } = payload.notification;
  event.waitUntil(self.registration.showNotification(title, {
    body, data: { smartId: payload.data.smart_id },
    ...(payload.data.smart_id && { tag: 'smart-' + payload.data.smart_id }), icon: '/icons/icon-192.png?v=bc2', badge: '/icons/bosh-badge.png?v=bc2'
  }));
});

self.addEventListener('notificationclick', event => {
  event.notification.close();
  const smartId = String(event.notification.data?.smartId ?? '');
  const inbox = /^\d+$/.test(smartId) ? '/?smart=' + smartId : '/account.html#notifications';
  event.waitUntil((async () => {
    const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    const account = windows.find(client => new URL(client.url).pathname === new URL(inbox, self.location.origin).pathname);
    if (account) {
      const result = await account.navigate(inbox);
      if (result) return result.focus();
    }
    return self.clients.openWindow(inbox);
  })());
});
