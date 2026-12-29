(async () => {
  'use strict';

  const android = window.Capacitor?.getPlatform?.() === 'android';
  if (!window.TeslaMapPlatform?.ios && !android) return;
  const capacitor = window.Capacitor;
  const storageKey = android ? 'bosh:android-permissions-intro-seen' : 'bosh:ios-permissions-intro-seen';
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

  if (android) {
    rows.shift();
    dialog.querySelector('[data-permission="Geolocation"]').hidden = true;
    dialog.querySelector('label').hidden = true;
  }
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
      : permission === 'denied' ? 'Можно включить в настройках устройства.'
      : permission ? '' : 'Проверьте настройки устройства.';
    if (permission === 'granted') row.granted?.();
  }

  await Promise.all(rows.map(async row => {
    try { showStatus(row, (await row.api?.checkPermissions())?.[row.key]); }
    catch { showStatus(row); }
  }));
  if (android && rows[0].permission === 'granted' && window.BoshPush) {
    try { showStatus(rows[0], await window.BoshPush.permission()); }
    catch { showStatus(rows[0]); }
  }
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
        if (row.key === 'receive') void window.BoshPush?.refresh();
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
