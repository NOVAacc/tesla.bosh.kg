import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { runInNewContext } from 'node:vm';
import { webcrypto } from 'node:crypto';

const source = await readFile(new URL('./ios-analytics.js', import.meta.url), 'utf8');
const flush = () => new Promise(setImmediate);

test('the iOS app sends analytics only while opted in', async () => {
  const requests = [];
  const events = {};
  const preference = {};
  const storage = new Map();
  const control = { addEventListener(type, action) { preference[type] = action; } };
  const context = {
    window: {
      TeslaMapPlatform: { ios: true, async fetchData(_, options) {
        requests.push(JSON.parse(options.body));
        return { ok: true };
      } },
      Capacitor: { Plugins: {
        Device: { async getInfo() { return { model: 'iPhone16,1', osVersion: '26.1', name: 'Private name' }; } },
        PushNotifications: { async checkPermissions() { return { receive: 'granted' }; } }
      } },
      addEventListener(type, action) { events[type] = action; }
    },
    document: {
      querySelector: selector => selector.startsWith('meta') ? { content: '0.2.1' } : null,
      querySelectorAll: () => [control],
      addEventListener() {},
      hidden: false
    },
    localStorage: {
      getItem: key => storage.get(key), setItem: (key, value) => storage.set(key, value),
      removeItem: key => storage.delete(key)
    },
    crypto: webcrypto,
    setInterval() {}
  };
  runInNewContext(source, context);
  await flush();
  assert.equal(requests.length, 0);
  control.checked = true;
  preference.change();
  await flush();
  assert.equal(requests.length, 1);
  assert.equal(requests[0].model, 'iPhone16,1');
  assert.equal(requests[0].push, true);
  assert.equal(Object.hasOwn(requests[0], 'name'), false);
  events['bosh:smart-search-started']();
  await flush();
  assert.equal(requests[1].event, 'smart_search');
  assert.equal(requests[1].session, requests[0].session);
  control.checked = false;
  preference.change();
  events['bosh:smart-search-started']();
  await flush();
  assert.equal(requests.length, 2);
  assert.equal(storage.size, 0);
});
