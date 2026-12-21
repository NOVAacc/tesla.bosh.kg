import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';

const read = path => readFile(new URL(path, import.meta.url));
async function checkPng(path, size, alpha) {
  const file = await read(path);
  assert.equal(file.subarray(0,8).toString('hex'), '89504e470d0a1a0a', path);
  assert.equal(file.readUInt32BE(16), size, path);
  assert.equal(file.readUInt32BE(20), size, path);
  assert.equal(file[24], 8, path);
  assert.equal(file[25], alpha ? 6 : 2, path);
}

test('Bosh Charge brand: web and native raster dimensions and alpha', async () => {
  for (const size of [180,192,512]) await checkPng('../public/icons/icon-'+size+'.png',size,false);
  for (const size of [192,512]) await checkPng('../public/icons/maskable-'+size+'.png',size,false);
  await checkPng('../public/icons/bosh-badge.png',96,true);
  assert.deepEqual(await read('../public/apple-touch-icon.png'),await read('../public/icons/icon-180.png'));
  await checkPng('./ios-assets/AppIcon.png',1024,false);
  await checkPng('./ios-assets/Splash.png',2732,false);
  for (const [density,scale] of Object.entries({mdpi:1,hdpi:1.5,xhdpi:2,xxhdpi:3,xxxhdpi:4})) {
    const base = './android-assets/mipmap-'+density+'/';
    await checkPng(base+'ic_launcher.png',48*scale,false);
    await checkPng(base+'ic_launcher_round.png',48*scale,true);
    await checkPng(base+'ic_launcher_foreground.png',108*scale,true);
    await checkPng(base+'ic_launcher_monochrome.png',108*scale,true);
    await checkPng('./android-assets/drawable-'+density+'/ic_stat_bosh.png',24*scale,true);
  }
});

test('Bosh Charge brand: one yellow, vector master and cache revision', async () => {
  const master = (await read('../public/icons/bosh-charge.svg')).toString();
  assert.match(master, /#FFBB00/);
  assert.match(master, /fill-rule="evenodd"/);
  assert.doesNotMatch(master, /<image|data:image/);
  assert.match((await read('./android-assets/values/bosh_icon.xml')).toString(), /#FFBB00/);
  const manifest = JSON.parse((await read('../public/manifest.webmanifest')).toString());
  assert.equal(manifest.icons.length,4);
  for (const icon of manifest.icons) assert.match(icon.src,/\?v=bc2$/);
  const worker = (await read('../public/sw.js')).toString();
  assert.match(worker,/ev-map-pwa-v21/);
  for (const icon of manifest.icons) assert.ok(worker.includes(icon.src));
  assert.doesNotMatch((await read('../public/push/service-worker.js')).toString(),/v=bc1/);
});
