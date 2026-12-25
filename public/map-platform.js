(() => {
  'use strict';

  const origin = 'https://tesla.bosh.kg';
  const capacitor = window.Capacitor;
  const native = capacitor?.isNativePlatform?.() === true;
  // Keep commerce disabled in the iOS app independently of the web and Android.
  const ios = native && capacitor?.getPlatform?.() === 'ios';
  const commerceEnabled = !ios;
  const android = native && capacitor?.getPlatform?.() === 'android';
  // Official storefront identifiers, independent of station identifiers.
  const operatorApps = Object.freeze({
    'SPARK KG': { name: 'SPARK KG', appStoreId: '1616519803', packageName: 'kg.spark.main', iosScheme: 'spark://' },
    'WeWay': { name: 'WeWay', appStoreId: '6502956216', packageName: 'tech.weway.app.kg', iosUniversal: 'https://users.weway.tech/' },
    'EVION': { name: 'EVION', appStoreId: '6477153670', packageName: 'kg.evion.app', iosScheme: 'evion://' },
    'TazaTok': { name: 'TazaTok', appStoreId: '6769729889', packageName: 'com.aits.tazatok', iosScheme: 'tazatok://' },
    'RedPay': { name: 'RedPay', appStoreId: '1645905176', packageName: 'kg.redpay', iosUniversal: 'https://pay.namba.kg/' }
  });

  const iosBrowser = !native && (/iPad|iPhone|iPod/.test(navigator.userAgent || '') ||
    (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1));

  function operatorApp(operator) {
    if (!Object.hasOwn(operatorApps, operator)) return null;
    const { name, appStoreId, packageName, iosScheme, iosUniversal } = operatorApps[operator];
    const storeHref = android ? 'https://play.google.com/store/apps/details?id=' + packageName
      : 'https://apps.apple.com/kg/app/id' + appStoreId;
    // Universal-link root candidates are attempted only by the native OS,
    // without opening the websites if their association/path is not supported.
    const direct = !!iosScheme && (ios || iosBrowser);
    const nativeUniversal = ios && !!iosUniversal && capacitor.isPluginAvailable?.('BoshIOSOperatorLauncher');
    return { name, packageName, iosScheme, iosUniversal, storeHref,
      href: direct ? iosScheme : storeHref,
      label: android || direct || nativeUniversal ? 'Открыть ' + name : name + ' в App Store',
      showStoreLink: direct && iosBrowser
    };
  }

  async function openOperatorApp(operator) {
    const app = operatorApp(operator);
    if (!app) return;
    if (ios && (app.iosScheme || app.iosUniversal)) {
      if (capacitor.isPluginAvailable?.('BoshIOSOperatorLauncher')) {
        try {
          const result = await capacitor.Plugins.BoshIOSOperatorLauncher.open({ scheme: app.iosScheme || app.iosUniversal });
          if (result?.opened) return;
        } catch (error) {
          console.warn('iOS operator launcher unavailable', error);
        }
      } else if (app.iosScheme) {
        // Older native bundles lack the launcher; try the registered scheme.
        location.assign(app.iosScheme);
        return;
      }
    }
    if (android && capacitor.isPluginAvailable?.('BoshOperatorLauncher')) {
      try {
        const result = await capacitor.Plugins.BoshOperatorLauncher.open({ packageName: app.packageName });
        if (result?.opened) return;
      } catch (error) {
        console.warn('Operator app launcher unavailable', error);
      }
    }
    openSite(ios ? app.storeHref : app.href);
  }
  const nativePages = new Map([
    ['/faq', '/faq.html'],
    ['/faq.html', '/faq.html'],
    ['/company', '/account.html'],
    ['/about', '/about.html'],
    ['/about.html', '/about.html'],
    ...['terms', 'privacy', 'cookies', 'support'].flatMap(page => [
      ['/' + page, '/' + page + '/index.html'],
      ['/' + page + '/index.html', '/' + page + '/index.html']
    ])
  ]);

  function localInformationPage(url) {
    if (!native || (url.origin !== origin &&
        (url.protocol !== location.protocol || url.host !== location.host))) return null;
    const route = url.pathname.replace(/\/$/, '');
    const file = nativePages.get(route);
    if (!file) return null;
    const local = new URL(file + url.search + url.hash, location.href);
    if (route === '/company') local.searchParams.set('section', 'company');
    return local.href;
  }

  function commerceDestination(path) {
    const url = new URL(siteUrl(path));
    return url.origin === origin && /^\/(?:shop(?:\.html)?|orders(?:\.html)?|api\/(?:shop(?:-lead|-photo)?|orders|order-qr)\.php)(?:\/|$)/i.test(url.pathname);
  }
  const publicDataPaths = new Set([
    '/api/stations', '/api/station-usage.php', '/api/map-services.php', '/api/map-promos.php', '/api/donation.php', '/api/faq.php', '/api/app-update.php', '/api/share.php', '/api/news.php'
  ]);

  const sessionActions = new Map([
    ['/api/map-promos.php', {POST:['report']}],
    ['/api/analytics.php', {POST:[null]}],
    ['/api/account.php', { GET: ['smart_search', 'connector_alerts', 'station_favorites', 'map_preferences', 'me', 'categories', 'my_businesses', 'vehicles', 'vehicle_catalog', 'notifications'], POST: ['smart_search', 'connector_alerts', 'notification_dismiss', 'notification_read', 'push_device', 'fcm_push_device', 'station_favorites', 'map_preferences', 'business_apply', 'business_instagram', 'vehicle_add', 'vehicle_update', 'vehicle_delete', 'logout', 'delete_account'] }],
    ...(ios ? [
      ['/api/apple-native.php', { POST: ['start', 'finish'] }],
      ['/api/ios-analytics.php', { POST: [null] }]
    ] : []),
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
    const publicRead = method === 'GET' && publicDataPaths.has(url.pathname) &&
      !(url.pathname === '/api/faq.php' && url.search);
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

  // Native analytics is opt-in; do not change the Web privacy preference.
  function trackBusinessInstagram(id) {
    if (!native || !/^[1-9][0-9]{0,18}$/.test(String(id))) return;
    try {
      const preference=ios?'bosh:ios-analytics-opt-in':'bosh:android-business-analytics-opt-in';
      if(localStorage.getItem(preference)!=='1'||navigator.globalPrivacyControl===true||navigator.doNotTrack==='1')return;
      const key='bosh:business-analytics-visitor';
      let visitor=localStorage.getItem(key);
      if(!/^[a-f0-9]{32}$/.test(visitor||'')){
        visitor=Array.from(crypto.getRandomValues(new Uint8Array(16)),v=>v.toString(16).padStart(2,'0')).join('');
        localStorage.setItem(key,visitor);
      }
      void fetchData('/api/analytics.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({visitor,events:[{name:'business_instagram',label:String(id)}]})}).catch(()=>{});
    }catch{}
  }

  function openSite(path) {
    if (!commerceEnabled && commerceDestination(path)) return;
    const url = new URL(siteUrl(path));
    location.assign(localInformationPage(url) ?? url.href);
  }

  if (native) {
    document.documentElement.classList.add('native-map');
    if (ios) document.documentElement.classList.add('ios-no-commerce');
    document.addEventListener('click', event => {
      const link = event.target.closest('a[href]');
      if (!link || event.defaultPrevented) return;
      if (link.hasAttribute('data-operator-app')) {
        event.preventDefault();
        void openOperatorApp(link.dataset.operatorApp);
        return;
      }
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

  const nativeLocation = ios && capacitor.isPluginAvailable?.('Geolocation')
    ? capacitor.Plugins.Geolocation
    : null;
  const browserLocation = ios ? null : navigator.geolocation;
  const geolocation = browserLocation || (nativeLocation && {
    getCurrentPosition(success, failure, options) {
      nativeLocation.getCurrentPosition(options).then(success, error => {
        const denied = ['OS-PLUG-GLOC-0003', 'OS-PLUG-GLOC-0008'].includes(error.code);
        failure({ code: denied ? 1 : 2 });
      });
    },
    watchPosition(success, failure, options) {
      return nativeLocation.watchPosition(options, (position, error) => {
        if (position) success(position);
        else if (error) failure(error);
      });
    },
    clearWatch(id) {
      return nativeLocation.clearWatch({ id });
    }
  });

  function watchLocation(success, options) {
    if (!geolocation) return;
    let stopped = false;
    const update = position => { if (!stopped) success(position); };
    const watch = async () => {
      if (nativeLocation && (await nativeLocation.checkPermissions()).location !== 'granted') return;
      if (!stopped) return geolocation.watchPosition(update, () => {}, options);
    };
    const id = watch().catch(() => undefined);
    return () => {
      stopped = true;
      void id.then(value => {
        if (value !== undefined) return geolocation.clearWatch(value);
      }).catch(() => {});
    };
  }

  window.TeslaMapPlatform = { native, ios, commerceEnabled, fetchData, siteUrl, openSite, geolocation, watchLocation, operatorApp, openOperatorApp, trackBusinessInstagram };

  if (ios || android) void connectLiveActivity().catch(console.warn);

  async function connectLiveActivity() {
    if (!capacitor.isPluginAvailable?.('BoshConnectorActivity')) return;
    const activity = capacitor.Plugins.BoshConnectorActivity;
    const openStation = async () => {
      const { station } = await activity.takeStation();
      if (station) location.assign('/index.html?' + new URLSearchParams({ station }));
    };
    await activity.addListener('openStation', () => void openStation().catch(console.warn));
    await openStation();
  }
})();
