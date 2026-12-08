(async () => {
  'use strict';

  if (!window.TeslaMapPlatform?.ios) return;
  const capacitor = window.Capacitor;
  const storageKey = 'bosh:ios-permissions-intro-seen';
  const dialog = document.getElementById('iosPermissions');
  const finish = document.getElementById('iosPermissionsFinish');
  const rows = [
    {
      plugin: 'Geolocation',
      key: 'location',
      granted: () => window.dispatchEvent(new Event('bosh:location-granted'))
    },
    { plugin: 'PushNotifications', key: 'receive' }
  ];

  let seen = false;
  try { seen = localStorage.getItem(storageKey) === '1'; } catch {}
  for (const row of rows) {
    row.container = dialog.querySelector('[data-permission="' + row.plugin + '"]');
    row.button = row.container.querySelector('button');
    row.status = row.container.querySelector('[role="status"]');
    row.api = capacitor.isPluginAvailable(row.plugin) ? capacitor.Plugins[row.plugin] : null;
  }

  function showStatus(row, permission) {
    row.permission = permission;
    row.button.hidden = !permission?.startsWith('prompt');
    row.status.textContent = permission === 'granted' ? 'Включено'
      : permission === 'denied' ? 'Можно включить в настройках iOS.'
      : permission ? '' : 'Проверьте настройки iOS.';
    if (permission === 'granted') row.granted?.();
  }

  await Promise.all(rows.map(async row => {
    try { showStatus(row, (await row.api?.checkPermissions())?.[row.key]); }
    catch { showStatus(row); }
  }));
  if (seen || rows.every(row => row.permission === 'granted')) return;

  function complete() {
    try { localStorage.setItem(storageKey, '1'); } catch {}
    dialog.close();
  }

  for (const row of rows) {
    row.button.addEventListener('click', async () => {
      for (const option of rows) option.button.disabled = true;
      finish.disabled = true;
      try { showStatus(row, (await row.api.requestPermissions())[row.key]); }
      catch { row.status.textContent = 'Не удалось запросить доступ. Попробуйте ещё раз.'; }
      finally {
        for (const option of rows) option.button.disabled = false;
        finish.disabled = false;
        if (row.button.hidden) (rows.find(option => !option.button.hidden)?.button ?? finish).focus();
      }
    });
  }
  finish.addEventListener('click', complete);
  dialog.addEventListener('cancel', event => {
    event.preventDefault();
    if (!finish.disabled) complete();
  });
  dialog.showModal();
})();
