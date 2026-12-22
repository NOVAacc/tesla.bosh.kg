(() => {
  const platform = window.TeslaMapPlatform;
  if(platform?.native&&!platform.ios){
    const section=document.querySelector('[data-android-business-analytics-settings]');
    const control=document.querySelector('[data-android-business-analytics-opt-in]');
    if(section&&control){
      const key='bosh:android-business-analytics-opt-in';
      try{control.checked=localStorage.getItem(key)==='1'}catch{}
      control.addEventListener('change',()=>{
        try{
          if(control.checked)localStorage.setItem(key,'1');
          else{localStorage.removeItem(key);localStorage.removeItem('bosh:business-analytics-visitor')}
        }catch{control.checked=false}
      });
      section.hidden=false;
    }
    return;
  }
  if (!platform?.ios) return;
  const preference = 'bosh:ios-analytics-opt-in';
  const installKey = 'bosh:analytics-installation';
  const sessionKey = 'bosh:analytics-session';
  const timeout = 30 * 60 * 1000;
  const appVersion = document.querySelector('meta[name="bosh-app-version"]')?.content;
  const plugins = window.Capacitor.Plugins;
  const randomId = () => Array.from(crypto.getRandomValues(new Uint8Array(16)),
    byte => byte.toString(16).padStart(2, '0')).join('');
  let device;
  let lastAttempt = 0;

  async function record(event = 'foreground', force = false) {
    try {
      if (localStorage.getItem(preference) !== '1') return;
      const now = Date.now();
      if (!force && event === 'foreground' && now - lastAttempt < 60000) return;
      if (event === 'foreground') lastAttempt = now;
      let installation = localStorage.getItem(installKey);
      if (!installation) {
        installation = randomId();
        localStorage.setItem(installKey, installation);
      }
      const previous = JSON.parse(localStorage.getItem(sessionKey) || 'null');
      const session = previous && now - previous.at < timeout ? previous.id : randomId();
      localStorage.setItem(sessionKey, JSON.stringify({ id: session, at: now }));
      device ??= await plugins.Device.getInfo();
      let push = null;
      try { push = (await plugins.PushNotifications.checkPermissions()).receive === 'granted'; } catch {}
      if (localStorage.getItem(preference) !== '1') return;
      const model = device.model.replace(/[^A-Za-z0-9 .,()-]/g, '').slice(0, 40) || 'iOS';
      const osVersion = device.osVersion.match(/^\d+(?:\.\d+){0,2}/)?.[0];
      if (!appVersion || !osVersion) return;
      await platform.fetchData('/api/ios-analytics.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ installation, session, event, model, osVersion, appVersion, push })
      });
    } catch {
      // Analytics is optional and does not block app functions.
    }
  }

  for (const control of document.querySelectorAll('[data-ios-analytics-opt-in]')) {
    try { control.checked = localStorage.getItem(preference) === '1'; } catch {}
    control.addEventListener('change', () => {
      try {
        if (control.checked) {
          localStorage.setItem(preference, '1');
          void record('foreground', true);
        } else {
          localStorage.removeItem(preference);
          localStorage.removeItem(installKey);
          localStorage.removeItem(sessionKey);
          localStorage.removeItem('bosh:business-analytics-visitor');
        }
      } catch { control.checked = false; }
    });
  }

  const settings = document.querySelector('[data-ios-analytics-settings]');
  if (settings) settings.hidden = false;
  window.addEventListener('bosh:smart-search-started', () => void record('smart_search'));
  document.addEventListener('visibilitychange', () => {
    if (!document.hidden) void record('foreground', true);
  });
  window.addEventListener('pageshow', () => void record());
  const heartbeat = () => { if (!document.hidden) void record(); };
  setInterval(heartbeat, 5 * 60 * 1000);
  heartbeat();
})();
