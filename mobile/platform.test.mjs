import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { runInNewContext } from 'node:vm';

const source = await readFile(new URL('../public/map-platform.js', import.meta.url), 'utf8');

function platform(request, os='android') {
  const calls = [];
  const window = request ? {
    Capacitor: { isNativePlatform: () => true, getPlatform: () => os, Plugins: { CapacitorHttp: { request } } }
  } : {};
  const listeners = {};
  const document = {
    documentElement: { classList: { add() {} } },
    addEventListener: (type, listener) => { listeners[type] = listener; }
  };
  const origin = request && os === 'ios' ? 'capacitor://localhost' : 'https://localhost';
  const location = {
    origin,
    href: origin + '/index.html',
    protocol: new URL(origin).protocol,
    host: 'localhost',
    assign: url => calls.push(url)
  };
  const fetch = (...args) => calls.push(args);
  runInNewContext(source, { window, document, location, fetch, URL });
  return { ...window.TeslaMapPlatform, calls, listeners };
}

test('Web requests and links retain the host origin and fetch options', async () => {
  const web = platform();
  const options = { credentials: 'same-origin' };
  await web.fetchData('/api/stations?view=map', options);
  web.openSite('/account.html');
  assert.deepEqual(web.calls, [
    ['/api/stations?view=map', options], 'https://localhost/account.html'
  ]);
});

test('native requests preserve the API query, HTTP status and JSON CSRF body', async () => {
  const native = platform(async options => {
    assert.equal(options.url, 'https://tesla.bosh.kg/api/account.php?action=station_favorites');
    assert.equal(options.method, 'POST');
    assert.equal(options.headers['Content-Type'], 'application/json');
    assert.equal(options.data, '{"csrf":"test","stationId":"spark:1","favorite":true}');
    assert.equal(options.disableRedirects, true);
    return { status: 401, data: '{"error":"sign_in_required"}' };
  });
  const response = await native.fetchData('/api/account.php?action=station_favorites', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ csrf: 'test', stationId: 'spark:1', favorite: true })
  });
  assert.equal(response.ok, false);
  assert.equal(response.status, 401);
  assert.equal((await response.json()).error, 'sign_in_required');
});

test('native transport refuses other origins, endpoints and mutation methods', async () => {
  const native = platform(() => assert.fail('Unexpected native request'));
  await assert.rejects(native.fetchData('https://example.com/api/stations'), /Unsupported/);
  await assert.rejects(native.fetchData('/api/tesla.php?action=start'), /Unsupported/);
  await assert.rejects(native.fetchData('/api/stations', { method: 'POST' }), /Unsupported/);
});

test('aborting a station detail request stops delivery of its result', async () => {
  let finish;
  const native = platform(() => new Promise(resolve => { finish = resolve; }));
  const controller = new AbortController();
  const response = native.fetchData('/api/stations?sparkCard=1', { signal: controller.signal });
  controller.abort();
  await assert.rejects(response, { name: 'AbortError' });
  finish({ status: 200, data: {} });
});

 test('iOS blocks commerce destinations without affecting web or Android',()=>{const ios=platform(()=>{},'ios');assert.equal(ios.commerceEnabled,false);for(const path of ['/shop','/shop.html','/orders.html','https://tesla.bosh.kg/shop/','/api/orders.php'])ios.openSite(path);assert.equal(ios.calls.length,0);const android=platform(()=>{},'android');assert.equal(android.commerceEnabled,true);android.openSite('/shop');assert.equal(android.calls[0],'https://tesla.bosh.kg/shop');assert.equal(platform().commerceEnabled,true);});


test('iOS opens information links from menus and documents in the app', () => {
  const ios = platform(() => {}, 'ios');
  for (const [href, file] of [
    ['/faq', '/faq.html'],
    ['/company', '/account.html?section=company'],
    ['/terms/', '/terms/index.html'],
    ['/privacy/', '/privacy/index.html'],
    ['/cookies/', '/cookies/index.html'],
    ['/support/', '/support/index.html'],
    ['https://tesla.bosh.kg/about#contact', '/about.html#contact'],
    ['https://dpa.gov.kg/', 'https://dpa.gov.kg/']
  ]) {
    let prevented = false;
    ios.listeners.click({
      target: { closest: () => ({ getAttribute: () => href }) },
      preventDefault: () => { prevented = true; }
    });
    assert.equal(prevented, true);
    assert.equal(ios.calls.pop(), file.startsWith('/') ? 'capacitor://localhost' + file : file);
  }
  const android = platform(() => {});
  android.openSite('/support/');
  assert.equal(android.calls.pop(), 'https://tesla.bosh.kg/support/');
});

test('iOS can read published FAQ and use the company application API', async () => {
  const requests = [];
  const ios = platform(async options => {
    requests.push(options);
    return { status: 200, data: {} };
  }, 'ios');
  await ios.fetchData('/api/faq.php');
  await ios.fetchData('/api/account.php?action=categories');
  await ios.fetchData('/api/account.php?action=my_businesses');
  await ios.fetchData('/api/account.php?action=business_apply', { method: 'POST', body: '{"csrf":"test"}' });
  assert.deepEqual(requests.map(({ url, method }) => [new URL(url).pathname + new URL(url).search, method]), [
    ['/api/faq.php', 'GET'],
    ['/api/account.php?action=categories', 'GET'],
    ['/api/account.php?action=my_businesses', 'GET'],
    ['/api/account.php?action=business_apply', 'POST']
  ]);
  assert.equal(requests.at(-1).data, '{"csrf":"test"}');
  await assert.rejects(ios.fetchData('/api/faq.php?admin'), /Unsupported/);
});

test('iOS and Android can read news pages through the native transport', async () => {
  for (const os of ['ios', 'android']) {
    const native = platform(async ({ url, method }) => {
      assert.equal(url, 'https://tesla.bosh.kg/api/news.php?page=2');
      assert.equal(method, 'GET');
      return { status: 200, data: { items: [], has_more: false } };
    }, os);
    const response = await native.fetchData('/api/news.php?page=2');
    assert.equal(response.ok, true);
    assert.equal((await response.json()).has_more, false);
    await assert.rejects(native.fetchData('/api/news.php', { method: 'POST' }), /Unsupported/);
  }
});
