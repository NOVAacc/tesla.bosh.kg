import test from 'node:test';
import assert from 'node:assert/strict';
import { mkdtemp, readFile, readdir, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { Script, createContext, runInContext } from 'node:vm';
import { createHash } from 'node:crypto';
import { build, pages, assets, leafletAssets } from './build.mjs';

test('mobile packages the map, information pages and their allowlisted dependencies', async () => {
  const output = await mkdtemp(join(tmpdir(), 'bosh-mobile-'));
  try {
    await build(undefined, output);
    const files = (await readdir(output, { recursive: true, withFileTypes: true }))
      .filter(entry => entry.isFile())
      .map(entry => join(entry.parentPath.slice(output.length), entry.name).replace(/^\//, ''));
    assert.deepEqual(files.sort(), [
      ...pages, ...assets, 'ios-first-launch.js', 'ios-analytics.js', ...leafletAssets.map(file => 'leaflet/' + file)
    ].sort());

    const page = await readFile(join(output, 'index.html'), 'utf8');
    for (const id of ['map', 'stationPanel', 'filterSheet', 'stationListView', 'mapLayers', 'iosPermissions']) {
      assert.ok(page.includes('id="' + id + '"'), id);
    }
    assert.match(page, /data-ios-analytics-opt-in/);
    assert.match(page, /src="\/ios-analytics\.js"/);
    assert.match(page, /map\.attributionControl\.setPrefix\(false\)/);
    assert.match(page, /id="mapLoadingPin"/);
    // The map must extend under the native status bar in both appearance modes.
    assert.match(page, /html\.native-map \.app:not\(:has\(\.station-list-view\.is-open\)\)::after\{display:none\}/);
    assert.match(page, /\.nearby-header\{padding-top:calc\(17px \+ var\(--safe-area-inset-top,env\(safe-area-inset-top,0px\)\)\)\}/);
    assert.match(page, /\/api\/stations\?view=map/);
    assert.match(page, /\.station-panel\{[^}]*bottom:0;[^}]*padding-bottom:var\(--dock-clearance\)/);
    assert.match(page, /body:has\([^\n]+\.station-panel\.is-open[^\n]+\.leaflet-control-attribution\{visibility:hidden/);
    assert.match(page, /enableSheetDrag\(\$\('stationPanel'\),closeStationPanel\)/);
    assert.match(page, /enableSheetDrag\(\$\('filterSheet'\),closeSheet\)/);
    assert.match(page, /aria-label="Свернуть фильтры"/);

    const sheetNavigation = page.slice(
      page.indexOf('function closeSheet()'),
      page.indexOf('function syncMobileLayout()')
    );
    const activeFilters = new Set();
    const sheet = {
      classList: {
        toggle: (name, enabled) => enabled ? activeFilters.add(name) : activeFilters.delete(name),
        remove: name => activeFilters.delete(name),
      },
      setAttribute() {},
    };
    const mapContext = createContext({
      $: id => id === 'filterSheet' ? sheet : { ...sheet, classList: { toggle() {}, remove() {} } },
      activeSheet: null,
      mobileMQ: { matches: true },
      closeStationPanel() {},
      resetFilterDrag() {},
      syncDockActions() {},
      setTimeout() {},
      mode: 'list',
      setListMode: showList => { mapContext.mode = showList ? 'list' : 'map'; },
    });
    for (const mode of ['list', 'map']) {
      runInContext(sheetNavigation + `openSheet('${mode}'); openSheet('filters');`, mapContext);
      assert.ok(activeFilters.has('is-open'));
      runInContext('closeSheet();', mapContext);
      assert.ok(!activeFilters.has('is-open'));
      assert.equal(mapContext.activeSheet, null);
      assert.equal(mapContext.mode, mode);
    }
    const about = await readFile(join(output, 'about.html'), 'utf8');
    const version = about.match(/name="bosh-app-version" content="([^"]+)"/)?.[1];
    assert.ok(version);
    assert.ok(about.includes('Версия приложения '+version));
    const account = await readFile(join(output, 'account.html'), 'utf8');
    assert.match(account, /id="googleSignIn"/);
    assert.match(account, /id="appleSignIn"/);
    assert.match(account, /appleid\.cdn-apple\.com\/appleid\/button\?/);
    assert.match(account, /developers\.google\.com\/static\/identity\/images\/g-logo\.png/);
    assert.match(account, /id="vehicleList"/);
    const plugs = account.match(/<dialog id="plugDialog"[\s\S]*?<\/dialog>/)?.[0];
    assert.ok(plugs);
    assert.equal((plugs.match(/role="switch"/g) || []).length, 5);
    assert.doesNotMatch(plugs, /teslaVehicleName|teslaGauge|teslaDisconnect/);
    assert.match(account, /id="accountNewsTitle"[^>]*autofocus/);
    for (const asset of ['garage.js', 'garage.css']) {
      assert.ok(account.includes('/' + asset + '?v='));
      assert.equal(await readFile(join(output, asset), 'utf8'), await readFile(new URL('../public/' + asset, import.meta.url), 'utf8'));
    }
    assert.match(account, /businessMap\.attributionControl\.setPrefix\(false\)/);
    for (const [file, native] of [['index.html', page], ['account.html', account]]) {
      const web = await readFile(new URL('../public/' + file, import.meta.url), 'utf8');
      for (const extension of ['css', 'js']) {
        const asset = 'leaflet/leaflet.' + extension;
        const hash = createHash('sha256').update(await readFile(join(output, asset))).digest('base64');
        assert.ok(web.includes('leaflet.' + extension + '" integrity="sha256-' + hash + '" crossorigin="anonymous"'));
        assert.ok(native.includes('/' + asset + '"'));
      }
      assert.doesNotMatch(native, /integrity="sha256-/);
    }
    const support = await readFile(join(output, "support/index.html"), "utf8");
    assert.ok(support.includes('src="/icons/icon-192.png?v=bc1"'));
    for (const size of [180, 192, 512]) {
      const icon = "icons/icon-" + size + ".png";
      assert.deepEqual(await readFile(join(output, icon)), await readFile(new URL("../public/" + icon, import.meta.url)));
    }
    for (const file of ['faq.html', 'about.html', 'terms/index.html', 'privacy/index.html',
      'cookies/index.html', 'support/index.html']) {
      const document = await readFile(join(output, file), 'utf8');
      assert.match(document, /<script src="\/map-platform\.js"><\/script>/);
      assert.match(document, /<script src="\/mobile-nav\.js/);
    }
    for (const file of pages) {
      const document = await readFile(join(output, file), 'utf8');
      assert.doesNotMatch(document, /unpkg\.com|pwa\.js|pwa\.css|manifest\.webmanifest|src="\/analytics\.js/);
      for (const [, url] of document.matchAll(/<(?:script|link) [^>]*?(?:src|href)="([^"]+)"/g)) {
        if (!url.startsWith('/')) continue;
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

test('every app entry point resolves its theme before rendering, including offline help', async () => {
  const read = path => readFile(new URL('../public/' + path, import.meta.url), 'utf8');
  const worker = await read('sw.js');
  for (const page of pages) {
    const html = await read(page);
    const head = html.slice(0, html.indexOf('</head>'));
    for (const [asset,version] of [['appearance.js',1], ['appearance.css',3]]) {
      assert.ok(assets.includes(asset));
      assert.ok(worker.includes('/' + asset + '?v=' + version));
      assert.ok(head.includes('/' + asset + '?v=' + version), page);
    }
    assert.ok(head.includes('<script src="/appearance.js?v=1"></script>'), page);
    assert.ok(head.includes('<link rel="stylesheet" href="/appearance.css?v=3">'), page);
  }
  const code = await read('appearance.js');
  for (const [value, matches, expected] of [[null,true,'dark'], ['dark',false,'dark'], ['light',true,'light'], ['blocked',false,'light']]) {
    const root = { dataset:{}, style:{} };
    const addEventListener = () => {};
    runInContext(code, createContext({
      window:{addEventListener}, matchMedia:()=>({matches,addEventListener}),
      document:{documentElement:root, addEventListener, getElementById:()=>null, querySelectorAll:()=>[]},
      localStorage:{getItem(){if(value==='blocked')throw new Error('blocked');return value}}
    }));
    assert.equal(root.dataset.theme,expected);
    assert.equal(root.style.colorScheme,expected);
  }
});
