(() => {
  'use strict';

  const platform = window.Capacitor?.getPlatform?.() ?? 'web';
  const nativePush = platform === 'ios' || platform === 'android';
  const plugin = nativePush && window.Capacitor?.isPluginAvailable?.('PushNotifications') &&
    window.Capacitor.Plugins.PushNotifications;
  const webSupported = platform === 'web' && 'Notification' in window && 'serviceWorker' in navigator && 'PushManager' in window;
  const android = platform === 'android';
  let connecting = false;
  let generation = 0;
  async function connectAndroid(ask, available) {
    if (!accountApi || !android || connecting || nativeRegistered) return;
    const current = generation;
    connecting = true;
    try {
      if (!plugin || !document.querySelector('meta[name="bosh-firebase"]')) {
        pushStatus.textContent = 'В этой сборке Android не настроен Firebase. Обновите приложение.';
        enable.hidden = true;
        return;
      }
      if (available === undefined) {
        const result = await accountApi('notifications');
        if (generation !== current) return;
        available = result.androidPushAvailable;
      }
      if (!available) {
        pushStatus.textContent = 'Сервер Bosh Charge пока не подключён к Firebase.';
        enable.hidden = true;
        return;
      }
      enable.hidden = false;
      await register(ask);
    } catch {
      if (generation === current) {
        pushStatus.textContent = 'Не удалось проверить подключение к Firebase. Повторите попытку.';
        enable.hidden = false;
      }
    } finally { if (generation === current) connecting = false; }
  }
  let webConfig;
  let webRegistered = false;
  let nativeRegistered = false;
  let webRegistration;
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

  if (bell) window.addEventListener('hashchange', () => {
    if (location.hash === '#notifications') showInbox();
  });

  const listeners = plugin ? Promise.all([
    plugin.addListener('pushNotificationActionPerformed', ({ notification }) => {
      if (!notification?.data?.inbox) return;
      if (/^\d+$/.test(notification.data.smart_id ?? '')) {
        location.assign('/index.html?smart=' + notification.data.smart_id);
        return;
      }
      if (bell) location.hash = 'notifications';
      showInbox();
    }),
    plugin.addListener('pushNotificationReceived', () => {
      if (dialog?.open && accountApi) void loadInbox();
    }),
    plugin.addListener('registration', async ({ value }) => {
      if (!accountApi) return;
      try {
        if (platform === 'ios') await accountApi('push_device', { token: value.toLowerCase() });
        else await accountApi('fcm_push_device', { token: value, platform });
        nativeRegistered = true;
        enable.hidden = true;
        pushStatus.textContent = 'Push-уведомления включены на этом устройстве.';
      } catch {
        pushStatus.textContent = 'Не удалось подключить push-уведомления. Попробуйте ещё раз.';
        enable.hidden = false;
      }
    }),
    plugin.addListener('registrationError', ({ error }) => {
      if (!accountApi) return;
      const reason = typeof error === 'string' ? error.trim() : '';
      pushStatus.textContent = platform === 'ios' && /aps-environment/i.test(reason)
        ? 'В подписи приложения отсутствует разрешение aps-environment. Включите Push Notifications в Signing & Capabilities и пересоберите приложение.'
        : reason || 'Устройство не удалось зарегистрировать для push-уведомлений.';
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
      if (receive === 'granted') {
        if (android) pushStatus.textContent = 'Регистрация устройства в Firebase…';
        await plugin.register();
      }
      if ((requestPermission || android) && receive === 'denied') {
        pushStatus.textContent = 'Разрешите уведомления для Bosh Charge в настройках устройства.';
      }
    } catch {
      pushStatus.textContent = 'Не удалось подключить push-уведомления. Попробуйте ещё раз.';
    }
  }

  async function registerWeb(requestPermission) {
    if (!webConfig || !accountApi || webRegistered || webRegistration) return;
    const api = accountApi;
    webRegistration = (async () => {
      let permission = Notification.permission;
      if (requestPermission && permission === 'default') permission = await Notification.requestPermission();
      if (permission !== 'granted') {
        if (requestPermission && permission === 'denied') pushStatus.textContent = 'Разрешите уведомления для сайта в настройках браузера.';
        return;
      }
      const [{ initializeApp, getApps }, { getMessaging, getToken, isSupported }] = await Promise.all([
        import('https://www.gstatic.com/firebasejs/12.7.0/firebase-app.js'),
        import('https://www.gstatic.com/firebasejs/12.7.0/firebase-messaging.js')
      ]);
      if (!await isSupported()) {
        enable.hidden = true;
        pushStatus.textContent = 'Этот браузер не поддерживает push-уведомления.';
        return;
      }
      const registration = await navigator.serviceWorker.register('/push/service-worker.js');
      if (!registration.active) {
        const worker = registration.installing || registration.waiting;
        if (!worker) throw new Error('Push worker unavailable');
        await new Promise((resolve,reject) => {
          function check() {
            if (worker.state === 'activated' || worker.state === 'redundant') {
              worker.removeEventListener('statechange',check);
              if (worker.state === 'activated') resolve();
              else reject(new Error('Push worker installation failed'));
            }
          }
          worker.addEventListener('statechange',check);
          check();
        });
      }
      const firebase = getApps().find(app => app.name === 'tesla-bosh-push') ??
        initializeApp(webConfig.config,'tesla-bosh-push');
      const token = await getToken(getMessaging(firebase), {
        vapidKey: webConfig.vapidKey, serviceWorkerRegistration: registration
      });
      if (api !== accountApi) return;
      await api('fcm_push_device', { platform: 'web', token });
      if (api !== accountApi) return;
      webRegistered = true;
      enable.hidden = true;
      pushStatus.textContent = 'Push-уведомления включены в этом браузере.';
    })();
    try { await webRegistration; }
    catch { pushStatus.textContent = 'Не удалось подключить push-уведомления. Попробуйте ещё раз.'; }
    finally { webRegistration = undefined; }
  }

  let dismissed = new Set();
  let readItems = new Set();
  let unreadVersion = 0;
  function renderUnread(count) {
    const bellBadge = byId('notificationBellCount');
    if (bellBadge) {
      bellBadge.hidden = count === 0;
      bellBadge.textContent = count > 99 ? '99+' : String(count);
    }
    bell.setAttribute('aria-label', count ? 'Уведомления, непрочитанных: ' + count : 'Уведомления');
    const inboxBadge = byId('notificationUnread');
    inboxBadge.hidden = count === 0;
    inboxBadge.textContent = String(count);
    inboxBadge.setAttribute('aria-label', 'Непрочитанных: ' + count);
  }

  async function refreshUnread() {
    if (!accountApi) return;
    const version = ++unreadVersion;
    try {
      const response = await window.TeslaMapPlatform.fetchData(
        '/api/account.php?action=notifications&count=unread', {cache: 'no-store'});
      if (!response.ok) return;
      const {unread} = await response.json();
      if (version === unreadVersion && Number.isInteger(unread) && unread >= 0) renderUnread(unread);
    } catch {
      // Keep the last known count until the next successful refresh.
    }
  }

  function updateGroups() {
    let previous = '';
    for (const row of list.children) {
      const group = row.dataset.group;
      const heading = row.querySelector('.notification-group');
      heading.hidden = previous === group;
      previous = group;
    }
  }
  function groupFor(date) {
    const today = new Date();
    today.setHours(0,0,0,0);
    const week = new Date(today);
    week.setDate(today.getDate()-((today.getDay()+6)%7));
    return date >= today ? 'Сегодня' : date >= week ? 'На этой неделе' : 'Ранее';
  }
  const icons = {
    smart: '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><path d="m12 12 7-7"/>',
    connector: '<path d="m13 2-9 12h7l-1 8 10-12h-7l1-8Z"/>',
    order: '<path d="m3 7 9-5 9 5v10l-9 5-9-5Z"/><path d="m3 7 9 5 9-5M12 12v10"/>',
    news: '<path d="M5 4h14v16H5zM8 8h8M8 12h8M8 16h5"/>'
  };
  async function markRead(id, row, control) {
    if (row.dataset.unread !== 'true') return true;
    if (!accountApi || control.disabled) return false;
    const session = readItems;
    control.disabled = true;
    try {
      await accountApi('notification_read', {id});
      if (session !== readItems) return false;
      session.add(id);
      row.dataset.unread = 'false';
      control.setAttribute('aria-label', 'Прочитано: ' + control.dataset.title);
      const current = byId('notification-' + id);
      if (current && current !== row) {
        current.dataset.unread = 'false';
        current.querySelector('.notification-open').setAttribute('aria-label', 'Прочитано: ' + control.dataset.title);
      }
      void refreshUnread();
      return true;
    } catch {
      if (session === readItems) status.textContent = 'Не удалось отметить уведомление прочитанным. Попробуйте ещё раз.';
      return false;
    } finally { control.disabled = false; }
  }

  async function dismissNotification(id, button) {
    const session = dismissed;
    const api = accountApi;
    if (!api) return;
    button.disabled = true;
    if (status.dataset.dismissError) {
      status.textContent = '';
      delete status.dataset.dismissError;
    }
    try {
      await api('notification_dismiss', { id });
      if (session !== dismissed) return;
      session.add(id);
      void refreshUnread();
      const row = byId('notification-' + id);
      if (row) {
        const next = row.nextElementSibling?.querySelector('button') ??
          row.previousElementSibling?.querySelector('button');
        if (row.contains(document.activeElement)) {
          (next ?? dialog.querySelector('form button'))?.focus();
        }
        row.remove();
        updateGroups();
      }
      if (!list.childElementCount) {
        if (!more.hidden) void loadInbox(true);
        else status.textContent = 'Уведомлений пока нет.';
      }
    } catch {
      if (session === dismissed) {
        button.disabled = false;
        status.dataset.dismissError = 'true';
        status.textContent = 'Не удалось удалить уведомление. Попробуйте ещё раз.';
      }
    }
  }

  async function loadInbox(append = false) {
    const version = ++loadVersion;
    if (!append) {
      list.replaceChildren();
      before = undefined;
    }
    more.hidden = true;
    delete status.dataset.dismissError;
    status.textContent = 'Загрузка…';
    try {
      const url = '/api/account.php?action=notifications' +
        (append ? '&before=' + encodeURIComponent(before) : '');
      const response = await window.TeslaMapPlatform.fetchData(url, { cache: 'no-store' });
      if (!response.ok) throw new Error('Inbox request failed');
      const data = await response.json();
      if (version !== loadVersion) return;
      for (const item of data.items) {
        const id = String(item.id);
        if (dismissed.has(id)) continue;
        const row = document.createElement('li');
        row.id = 'notification-' + id;
        row.dataset.unread = String(!item.read_at && !readItems.has(id));
        const title = document.createElement('strong');
        const body = document.createElement('p');
        const time = document.createElement('time');
        const date = new Date(Number(item.created_at) * 1000);
        title.textContent = item.title;
        body.textContent = item.body;
        time.dateTime = date.toISOString();
        time.textContent = date.toLocaleString('ru-KG', { dateStyle: 'medium', timeStyle: 'short' });
        row.dataset.group = groupFor(date);
        const heading = document.createElement('div');
        heading.className = 'notification-group';
        heading.textContent = row.dataset.group;
        const content = document.createElement('button');
        content.type = 'button';
        content.className = 'secondary notification-open';
        content.dataset.title = item.title;
        content.setAttribute('aria-label', (row.dataset.unread === 'true' ? 'Непрочитано: ' : 'Прочитано: ') + item.title);
        const type = item.type === 'smart' ? 'smart' : item.type === 'connector' ? 'connector' : item.type === 'order' ? 'order' : 'news';
        const icon = document.createElement('span');
        icon.className = 'notification-icon notification-icon-' + type;
        icon.innerHTML = '<svg viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" stroke-linecap="round" aria-hidden="true">' + icons[type] + '</svg>';
        const copy = document.createElement('span');
        copy.className = 'notification-copy';
        copy.append(title, body, time);
        const dot = document.createElement('span');
        dot.className = 'notification-dot';
        dot.setAttribute('aria-hidden','true');
        content.append(icon, copy, dot);
        content.addEventListener('click', async () => {
          if (!await markRead(id, row, content)) return;
          if (type === 'news' && /^[1-9]\d*$/.test(item.news_id ?? '') && window.TeslaAccountNews) {
            dialog.close();
            void window.TeslaAccountNews.open(item.news_id);
          }
          if (type === 'smart' && /^\d+$/.test(item.smart_id ?? '')) location.assign('/index.html?smart=' + item.smart_id);
          if (type === 'connector') {
            const target = item.station_id ? {station:item.station_id} : {stationLabel:item.body.split(' · ').slice(1).join(' · ')};
            location.assign('/index.html?' + new URLSearchParams(target));
          }
        });
        const actions = document.createElement('div');
        actions.className = 'notification-line';
        const remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'secondary notification-remove';
        remove.textContent = '×';
        remove.setAttribute('aria-label', 'Удалить уведомление: ' + item.title);
        remove.addEventListener('click', () => void dismissNotification(id, remove));
        actions.append(content, remove);
        row.append(heading, actions);
        list.append(row);
      }
      updateGroups();
      before = data.items.at(-1)?.id;
      more.hidden = !data.more;
      status.textContent = list.childElementCount ? '' : 'Уведомлений пока нет.';
      if (!append) {
        webConfig = webSupported ? data.webPush : undefined;
        const nativeAvailable = plugin && (platform === 'ios' ? data.pushAvailable : data.androidPushAvailable);
        enable.hidden = !(nativeAvailable || webConfig) || webRegistered || nativeRegistered;
        if (android) void connectAndroid(false, data.androidPushAvailable);
        else if (nativeAvailable && !nativeRegistered) void register(false);
        if (webConfig) void registerWeb(false);
      }
    } catch {
      if (version !== loadVersion) return;
      status.textContent = 'Не удалось загрузить уведомления.';
      more.hidden = !append;
    }
  }

  bell.addEventListener('click', () => {
    byId('accountMenu').open = false;
    dialog.showModal();
    void refreshUnread();
    void loadInbox();
  });
  dialog.addEventListener('close', () => {
    if (location.hash === '#notifications') history.replaceState(null, '', location.pathname + location.search);
  });
  more.addEventListener('click', () => void loadInbox(true));
  enable.addEventListener('click', () => {
    if (webConfig) void registerWeb(true);
    else if (android) void connectAndroid(true);
    else void register(true);
  });

  window.addEventListener('focus', refreshUnread);
  setInterval(() => {
    if (!document.hidden) void refreshUnread();
  }, 30_000);
  document.addEventListener('visibilitychange', () => {
    if (!document.hidden) {
      void refreshUnread();
      if (android) void connectAndroid(false);
    }
  });

  window.TeslaNotifications = {
    setUser(user, api) {
      ++loadVersion;
      dismissed = new Set();
      readItems = new Set();
      generation++;
      connecting = false;
      accountApi = user ? api : undefined;
      bell.classList.toggle('hidden', !user);
      list.replaceChildren();
      ++unreadVersion;
      renderUnread(0);
      pushStatus.textContent = '';
      webConfig = undefined;
      webRegistered = false;
      nativeRegistered = false;
      enable.hidden = true;
      if (!user && dialog.open) dialog.close();
      if (user && android) void connectAndroid(true);
      if (user && platform === 'ios' && plugin) void register(false);
      if (user && location.hash === '#notifications') showInbox();
      else if (user) void refreshUnread();
    }
  };
})();
