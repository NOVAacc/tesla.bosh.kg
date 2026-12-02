import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { runInNewContext } from 'node:vm';

const script = await readFile(new URL('../public/native-google-sign-in.js', import.meta.url), 'utf8');

for (const provider of ['Google', 'Apple']) {
  test(provider + ' starts browser approval and reloads the cabinet after pairing', async () => {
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
      siteUrl: path => origin + path,
      openSite: url => calls.push(url),
      async fetchData(url, options) {
        assert.equal(options.method, 'POST');
        assert.equal(JSON.parse(options.body).csrf, 'account-csrf');
        calls.push(url);
        return {
          ok: true,
          json: async () => url.endsWith('start')
            ? { token: 'a'.repeat(64), code: '123456' }
            : { signedIn: true }
        };
      }
    };
    let reload;
    const reloaded = new Promise(resolve => { reload = resolve; });
    runInNewContext(script, {
      window: { TeslaMapPlatform: platform },
      document,
      location: { reload },
      csrf: 'account-csrf',
      setTimeout() {},
      clearTimeout() {}
    });
    await (provider === 'Apple' ? apple : google).handlers.click({ preventDefault() {} });
    document.handlers.visibilitychange();
    await reloaded;
    assert.deepEqual(calls, [
      '/api/drive.php?action=start',
      origin + '/drive-confirm#' + (provider === 'Apple' ? 'apple:' : '') + 'a'.repeat(64),
      '/api/drive.php?action=poll'
    ]);
  });
}
