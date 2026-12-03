'use strict';

self.addEventListener('push', event => {
  let payload;
  try { payload = event.data?.json(); }
  catch { return; }
  if (!payload?.notification || payload.data?.inbox !== 'true') return;
  const { title, body } = payload.notification;
  event.waitUntil(self.registration.showNotification(title, {
    body, icon: '/icons/icon-192.png'
  }));
});

self.addEventListener('notificationclick', event => {
  event.notification.close();
  const inbox = '/account.html#notifications';
  event.waitUntil((async () => {
    const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    const account = windows.find(client => new URL(client.url).pathname === '/account.html');
    if (account) {
      const result = await account.navigate(inbox);
      if (result) return result.focus();
    }
    return self.clients.openWindow(inbox);
  })());
});
