import test from 'node:test';
import assert from 'node:assert/strict';
import { mkdtemp, readFile, readdir, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { Script } from 'node:vm';
import { build, pages, assets, leafletAssets } from './build.mjs';

test('mobile packages the original map and only its allowlisted dependencies', async () => {
  const output = await mkdtemp(join(tmpdir(), 'bosh-mobile-'));
  try {
    await build(undefined, output);
    const files = (await readdir(output, { recursive: true, withFileTypes: true }))
      .filter(entry => entry.isFile())
      .map(entry => join(entry.parentPath.slice(output.length), entry.name).replace(/^\//, ''));
    assert.deepEqual(files.sort(), [
      ...pages, ...assets, ...leafletAssets.map(file => 'leaflet/' + file)
    ].sort());

    const page = await readFile(join(output, 'index.html'), 'utf8');
    for (const id of ['map', 'stationPanel', 'filterSheet', 'stationListView', 'mapLayers']) {
      assert.ok(page.includes('id="' + id + '"'), id);
    }
    const account = await readFile(join(output, 'account.html'), 'utf8');
    assert.match(account, /id="googleSignIn"/);
    assert.match(account, /id="vehicleList"/);
    for (const document of [page, account]) {
      assert.doesNotMatch(document, /unpkg\.com|pwa\.js|pwa\.css|manifest\.webmanifest|analytics\.js/);
      for (const [, url] of document.matchAll(/<(?:script|link) [^>]*?(?:src|href)="([^"]+)"/g)) {
        const file = url.split('?')[0].slice(1);
        assert.ok(files.includes(file), url);
      }
      for (const [, script] of document.matchAll(/<script>([\s\S]*?)<\/script>/g)) {
        new Script(script);
      }
    }
  } finally {
    await rm(output, { recursive: true, force: true });
  }
});
