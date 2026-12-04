(() => {
  'use strict';

  const origin = 'https://tesla.bosh.kg';
  const capacitor = window.Capacitor;
  const native = capacitor?.isNativePlatform?.() === true;
  // Keep commerce disabled in the iOS app independently of the web and Android.
  const ios = native && capacitor?.getPlatform?.() === 'ios';
  const commerceEnabled = !ios;
  function commerceDestination(path) {
    const url = new URL(siteUrl(path));
    return url.origin === origin && /^\/(?:shop(?:\.html)?|orders(?:\.html)?|api\/(?:shop(?:-lead|-photo)?|orders|order-qr)\.php)(?:\/|$)/i.test(url.pathname);
  }
  const publicDataPaths = new Set([
    '/api/stations', '/api/map-services.php', '/api/donation.php'
  ]);

  const sessionActions = new Map([
    ['/api/account.php', { GET: ['connector_alerts', 'station_favorites', 'map_preferences', 'me', 'vehicles', 'vehicle_catalog', 'notifications'], POST: ['connector_alerts', 'notification_dismiss', 'notification_read', 'push_device', 'fcm_push_device', 'station_favorites', 'map_preferences', 'vehicle_add', 'vehicle_update', 'vehicle_delete', 'logout', 'delete_account'] }],
    ['/api/drive.php', { GET: ['state'], POST: ['start', 'poll', 'cancel'] }],
    ['/api/tesla.php', { GET: ['drive_vehicles', 'status', 'connectors'], POST: ['drive_navigate', 'connectors', 'disconnect'] }]
  ]);

  function siteUrl(path) {
    return new URL(path, native ? origin : location.origin).href;
  }

  async function fetchData(path, options) {
    if (!native) return fetch(path, options);

    const url = new URL(siteUrl(path));
    const method = options?.method ?? 'GET';
    const publicRead = method === 'GET' && publicDataPaths.has(url.pathname);
    const sessionRequest = sessionActions.get(url.pathname)?.[method]?.includes(url.searchParams.get('action'));
    if (url.origin !== origin || (!publicRead && !sessionRequest)) {
      throw new TypeError('Unsupported map API request');
    }

    // The native cookie store handles the site's session. Mutations still
    // require the same server-side CSRF token as the Web client.
    // The transport cannot cancel an in-flight request, so the caller's
    // signal still governs when the UI stops waiting for it.
    const signal = options?.signal;
    signal?.throwIfAborted();
    const request = capacitor.Plugins.CapacitorHttp.request({
      url: url.href,
      method,
      headers: { Accept: 'application/json', ...options?.headers },
      data: options?.body,
      disableRedirects: true,
      responseType: 'json',
      connectTimeout: url.pathname === '/api/stations' && url.searchParams.get('view') === 'map' ? 45000 : 12000,
      readTimeout: 45000
    }).then(result => ({
      ok: result.status >= 200 && result.status < 300,
      status: result.status,
      json: async () => typeof result.data === 'string' ? JSON.parse(result.data) : result.data
    }));
    if (!signal) return request;

    return new Promise((resolve, reject) => {
      const abort = () => reject(signal.reason);
      signal.addEventListener('abort', abort, { once: true });
      request.then(resolve, reject).finally(() => signal.removeEventListener('abort', abort));
    });
  }

  function openSite(path) {
    if (!commerceEnabled && commerceDestination(path)) return;
    location.assign(siteUrl(path));
  }

  if (native) {
    document.documentElement.classList.add('native-map');
    if (ios) document.documentElement.classList.add('ios-no-commerce');
    document.addEventListener('click', event => {
      const link = event.target.closest('a[href]');
      if (!link || event.defaultPrevented) return;
      const path = link.getAttribute('href');
      if (/^\/(?!\/)|^https:\/\/|^tel:/i.test(path)) {
        const destination = new URL(path, location.href);
        if (destination.protocol === location.protocol && destination.host === location.host &&
            ['/', '/account.html'].includes(destination.pathname)) return;
        event.preventDefault();
        // Capacitor hands external top-level navigation to the OS.
        openSite(path);
      }
    });
  }

  window.TeslaMapPlatform = { native, ios, commerceEnabled, fetchData, siteUrl, openSite };
})();
