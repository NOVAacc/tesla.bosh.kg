(() => {
  'use strict';

  const plugin = window.Capacitor?.getPlatform?.() === 'ios' &&
    window.Capacitor?.isPluginAvailable?.('PushNotifications') &&
    window.Capacitor.Plugins.PushNotifications;
  const byId = id => document.getElementById(id);
  const bell = byId('notificationBell');
  const dialog = byId('notificationDialog');
  const enable = byId('enableIosPush');
  const more = byId('moreNotifications');
  const list = byId('notificationList');
  const status = byId('notificationStatus');
  const pushStatus = byId('pushStatus');
  let accountApi;
  let before;
  let loadVersion = 0;

  function showInbox() {
    if (bell && accountApi) {
      if (!dialog.open) bell.click();
    } else if (!bell) {
      location.assign('/account.html#notifications');
    }
  }

  const listeners = plugin ? Promise.all([
    plugin.addListener('pushNotificationActionPerformed', ({ notification }) => {
      if (!notification?.data?.inbox) return;
      if (bell) location.hash = 'notifications';
      showInbox();
    }),
    plugin.addListener('pushNotificationReceived', () => {
      if (dialog?.open && accountApi) void loadInbox();
    }),
    plugin.addListener('registration', async ({ value }) => {
      if (!accountApi) return;
      try {
        await accountApi('push_device', { token: value.toLowerCase() });
        enable.hidden = true;
        pushStatus.textContent = 'Push-уведомления включены на этом iPhone.';
      } catch {
        pushStatus.textContent = 'Не удалось подключить push-уведомления. Попробуйте ещё раз.';
        enable.hidden = false;
      }
    }),
    plugin.addListener('registrationError', () => {
      if (!accountApi) return;
      pushStatus.textContent = 'iPhone не удалось зарегистрировать для push-уведомлений.';
      enable.hidden = false;
    })
  ]).then(() => true, () => false) : Promise.resolve(false);

  if (!bell) return;

  async function register(requestPermission) {
    if (!await listeners || !accountApi) return;
    try {
      let { receive } = await plugin.checkPermissions();
      if (requestPermission && receive.startsWith('prompt')) {
        ({ receive } = await plugin.requestPermissions());
      }
      if (receive === 'granted') await plugin.register();
      if (requestPermission && receive === 'denied') {
        pushStatus.textContent = 'Разрешите уведомления для T.Bosh в настройках iPhone.';
      }
    } catch {
      pushStatus.textContent = 'Не удалось подключить push-уведомления. Попробуйте ещё раз.';
    }
  }

  async function loadInbox(append = false) {
    const version = ++loadVersion;
    if (!append) {
      list.replaceChildren();
      before = undefined;
    }
    more.hidden = true;
    status.textContent = 'Загрузка…';
    try {
      const url = '/api/account.php?action=notifications' +
        (append ? '&before=' + encodeURIComponent(before) : '');
      const response = await window.TeslaMapPlatform.fetchData(url, { cache: 'no-store' });
      if (!response.ok) throw new Error('Inbox request failed');
      const data = await response.json();
      if (version !== loadVersion) return;
      for (const item of data.items) {
        const row = document.createElement('li');
        const title = document.createElement('strong');
        const body = document.createElement('p');
        const time = document.createElement('time');
        const date = new Date(Number(item.created_at) * 1000);
        title.textContent = item.title;
        body.textContent = item.body;
        time.dateTime = date.toISOString();
        time.textContent = date.toLocaleString('ru-KG', { dateStyle: 'medium', timeStyle: 'short' });
        row.append(title, body, time);
        list.append(row);
      }
      before = data.items.at(-1)?.id;
      more.hidden = !data.more;
      status.textContent = list.childElementCount ? '' : 'Уведомлений пока нет.';
      if (plugin && !data.pushAvailable) enable.hidden = true;
    } catch {
      if (version !== loadVersion) return;
      status.textContent = 'Не удалось загрузить уведомления.';
      more.hidden = !append;
    }
  }

  bell.addEventListener('click', () => {
    byId('accountMenu').open = false;
    dialog.showModal();
    void loadInbox();
  });
  dialog.addEventListener('close', () => {
    if (location.hash === '#notifications') history.replaceState(null, '', location.pathname + location.search);
  });
  more.addEventListener('click', () => void loadInbox(true));
  enable.addEventListener('click', () => void register(true));

  window.TeslaNotifications = {
    setUser(user, api) {
      ++loadVersion;
      accountApi = user ? api : undefined;
      bell.classList.toggle('hidden', !user);
      list.replaceChildren();
      pushStatus.textContent = '';
      enable.hidden = !plugin || !user;
      if (!user && dialog.open) dialog.close();
      if (user && location.hash === '#notifications') showInbox();
      if (user && plugin) void register(false);
    }
  };
})();
