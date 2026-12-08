import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { runInNewContext } from 'node:vm';

const source = await readFile(new URL('./ios-first-launch.js', import.meta.url), 'utf8');

async function launch(storage, permissions, ios = true) {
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
    querySelector(selector) { return options[selector.split('"')[1]]; }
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
    Capacitor: { Plugins, isPluginAvailable: name => Boolean(Plugins[name]) },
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
