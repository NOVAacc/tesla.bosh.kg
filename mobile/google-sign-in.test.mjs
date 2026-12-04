import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { runInNewContext } from 'node:vm';

const script = await readFile(new URL('../public/native-google-sign-in.js', import.meta.url), 'utf8');

for (const [provider, ios, cancelled] of [
  ['Google', false, false],
  ['Apple', false, false],
  ['Google', true, false],
  ['Apple', true, false],
  ['Apple', true, true]
]) {
  test(provider + (ios ? (provider === 'Apple' ? ' uses native Sign in with Apple' : ' uses the iOS sheet') : ' uses browser approval') +
    (cancelled ? ' and ends the cancelled sign-in' : ' and reloads the cabinet'), async () => {
    const calls = [];
    function element() {
      return {
        handlers: {},
        addEventListener(event, handler) { this.handlers[event] = handler; },
        setAttribute() {},
        removeAttribute() {},
        after() {}
      };
    }
    const google = element();
    const apple = element();
    const document = {
      ...element(),
      getElementById: id => id === 'appleSignIn' ? apple : google,
      createElement: element,
      hidden: false
    };
    const origin = 'https://tesla.bosh.kg';
    const platform = {
      native: true,
      ios,
      siteUrl: path => origin + path,
      openSite: url => calls.push(url),
      async fetchData(url, options) {
        assert.equal(options.method, 'POST');
        const data = JSON.parse(options.body);
        assert.equal(data.csrf, 'account-csrf');
        if (url === '/api/apple-native.php?action=finish') assert.equal(data.code, 'apple-code');
        calls.push(url);
        return {
          ok: true,
          json: async () => url.endsWith('start')
            ? { token: 'a'.repeat(64), code: '123456', nonce: 'b'.repeat(64) }
            : { signedIn: !cancelled }
        };
      }
    };
    let reload;
    const reloaded = new Promise(resolve => { reload = resolve; });
    runInNewContext(script, {
      window: {
        TeslaMapPlatform: platform,
        Capacitor: { Plugins: { BoshSignIn: {
          async open(options) {
            calls.push([options.provider, options.token]);
            return { cancelled };
          },
          async signInWithApple(options) {
            calls.push(['native Apple', options.nonce]);
            return cancelled ? { cancelled: true } : { code: 'apple-code' };
          }
        } } }
      },
      document,
      location: { reload },
      csrf: 'account-csrf',
      setTimeout() {},
      clearTimeout() {}
    });
    await (provider === 'Apple' ? apple : google).handlers.click({ preventDefault() {} });
    if (!ios) document.handlers.visibilitychange();
    if (!cancelled) await reloaded;
    assert.deepEqual(calls, ios && provider === 'Apple' ? [
      '/api/apple-native.php?action=start',
      ['native Apple', 'b'.repeat(64)],
      ...(cancelled ? [] : ['/api/apple-native.php?action=finish'])
    ] : [
      '/api/drive.php?action=start',
      ios ? [provider.toLowerCase(), 'a'.repeat(64)] :
        origin + '/drive-confirm#' + (provider === 'Apple' ? 'apple:' : '') + 'a'.repeat(64),
      '/api/drive.php?action=poll',
      ...(cancelled ? ['/api/drive.php?action=cancel'] : [])
    ]);
  });
}
