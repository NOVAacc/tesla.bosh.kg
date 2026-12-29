import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { runInNewContext } from 'node:vm';

const source = await readFile(new URL('./ios-first-launch.js', import.meta.url), 'utf8');

async function launch(storage, permissions, ios = true, android = false) {
  const requests = [];
  const events = [];
  function control() {
    return {
      addEventListener(type, listener) { this[type] = listener; },
      focus() {}
    };
  }
  const finish = control();
  const options = Object.fromEntries(Object.keys(permissions).map(name => [name, {
    button: control(),
    status: {},
    querySelector(selector) { return selector === 'button' ? this.button : this.status; }
  }]));
  const dialog = {
    ...control(),
    open: false,
    showModal() { this.open = true; },
    close() { this.open = false; },
    querySelector(selector) { if (selector === 'label') return {}; return options[selector.split('"')[1]]; }
  };
  const document = {
    getElementById: id => id === 'iosPermissions' ? dialog : finish
  };
  const Plugins = Object.fromEntries(Object.entries(permissions).map(([name, value]) => {
    const key = name === 'Geolocation' ? 'location' : 'receive';
    return [name, {
      checkPermissions: async () => ({ [key]: value }),
      requestPermissions: async () => {
        requests.push(name);
        return { [key]: name === 'Geolocation' ? 'granted' : 'denied' };
      }
    }];
  }));
  const window = {
    TeslaMapPlatform: { ios },
    Capacitor: { getPlatform: () => android ? 'android' : 'ios', Plugins, isPluginAvailable: name => Boolean(Plugins[name]) },
    dispatchEvent: event => events.push(event.type)
  };
  const localStorage = { getItem: key => storage.get(key), setItem: (key, value) => storage.set(key, value) };
  await runInNewContext(source, { window, document, localStorage, Event });
  return { dialog, finish, options, requests, events };
}

test('iOS offers per-permission controls once and saves the setup dismissal', async () => {
  const storage = new Map();
  const initial = { Geolocation: 'prompt', PushNotifications: 'prompt' };
  const first = await launch(storage, initial);
  assert.equal(first.dialog.open, true);
  assert.deepEqual(first.requests, []);
  await first.options.Geolocation.button.click();
  assert.deepEqual(first.requests, ['Geolocation']);
  assert.deepEqual(first.events, ['bosh:location-granted']);
  assert.equal(first.options.Geolocation.button.hidden, true);
  assert.equal(first.options.PushNotifications.button.hidden, false);
  first.finish.click();
  assert.equal(first.dialog.open, false);

  const next = await launch(storage, { ...initial, Geolocation: 'granted' });
  assert.equal(next.dialog.open, false);
  assert.deepEqual(next.requests, []);
  assert.deepEqual(next.events, ['bosh:location-granted']);
  assert.equal((await launch(new Map(), initial, false)).dialog.open, false);
});

test('Android offers push once without requesting location', async () => {
  const storage = new Map();
  const permissions = { Geolocation: 'prompt', PushNotifications: 'prompt' };
  const first = await launch(storage, permissions, false, true);
  assert.equal(first.dialog.open, true);
  assert.equal(first.options.Geolocation.hidden, true);
  await first.options.PushNotifications.button.click();
  assert.deepEqual(first.requests, ['PushNotifications']);
  first.finish.click();
  assert.equal((await launch(storage, permissions, false, true)).dialog.open, false);
});

test('map reminder follows Android settings, including pre-13 system blocks', async () => {
  const source = await readFile(new URL('../public/notifications.js', import.meta.url), 'utf8');
  let enabled = false, opened = 0, registered = 0;
  const reminder = { addEventListener(type, fn) { this[type] = fn; } };
  const document = {
    getElementById: id => id === 'pushReminder' ? reminder : null,
    addEventListener() {}
  };
  const Plugins = {
    PushNotifications: {
      addListener() {}, checkPermissions: async () => ({ receive: 'granted' }),
      register: async () => { registered++; }
    },
    BoshOperatorLauncher: {
      notificationStatus: async () => ({ enabled }),
      notificationSettings: async () => { opened++; }
    }
  };
  const window = { addEventListener() {}, Capacitor: {
    getPlatform: () => 'android', isPluginAvailable: () => true, Plugins
  } };
  runInNewContext(source, { window, document });
  await window.BoshPush.refresh();
  assert.equal(reminder.hidden, false);
  await reminder.click();
  assert.equal(opened, 1);
  enabled = true;
  window.BoshPush.mapSession('test');
  await window.BoshPush.refresh();
  assert.equal(reminder.hidden, true);
  assert.equal(registered, 1);
});

test('iOS profile opt-out persists and can be reversed on this device', async () => {
  const source = await readFile(new URL('../public/notifications.js', import.meta.url), 'utf8');
  const storage = new Map();
  const localStorage = {
    getItem: key => storage.get(key), setItem: (key, value) => storage.set(key, value),
    removeItem: key => storage.delete(key)
  };
  let stopped = 0;
  async function openProfile() {
    const toggle = { addEventListener(type, fn) { this[type] = fn; } };
    const document = {
      getElementById: id => id === 'devicePush' ? toggle : null,
      addEventListener() {}
    };
    const Plugins = { PushNotifications: {
      addListener() {}, checkPermissions: async () => ({ receive: 'granted' }),
      unregister: async () => { stopped++; }
    } };
    const window = { addEventListener() {}, Capacitor: {
      getPlatform: () => 'ios', isPluginAvailable: () => true, Plugins
    } };
    runInNewContext(source, { window, document, localStorage });
    await window.BoshPush.refresh();
    return toggle;
  }
  const first = await openProfile();
  assert.equal(first.checked, true);
  first.checked = false;
  await first.change();
  assert.equal(stopped, 1);
  const next = await openProfile();
  assert.equal(next.checked, false);
  next.checked = true;
  await next.change();
  assert.equal((await openProfile()).checked, true);
});
