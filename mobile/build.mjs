import { copyFile, mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = dirname(fileURLToPath(import.meta.url));
const leaflet = resolve(root, 'node_modules/leaflet/dist');
const leafletUrl = 'https://unpkg.com/leaflet@1.9.4/dist/';

export const pages = ['index.html', 'account.html'];
export const assets = [
  'notifications.js', 'map-platform.js', 'map-config.js', 'mobile-nav.js', 'mobile-nav.css',
  'native-google-sign-in.js', 'tesla-connect.js', 'tesla-dashboard.css', 'account.css',
  'tesla-model3-threequarter.svg', 'fonts/manrope-latin.woff2', 'fonts/manrope-cyrillic.woff2',
  'fonts/manrope-cyrillic-ext.woff2', 'fonts/manrope-OFL.txt',
  'donation.js', 'donation.css', 'drive/qr.js',
  'icons/icon-180.png', 'icons/icon-192.png', 'icons/icon-512.png'
];
export const leafletAssets = [
  'leaflet.js', 'leaflet.css', 'images/layers.png', 'images/layers-2x.png',
  'images/marker-icon.png', 'images/marker-icon-2x.png', 'images/marker-shadow.png'
];

export function nativePage(webPage) {
  return webPage
    .replaceAll(leafletUrl, '/leaflet/')
    .replace(/<script src="\/(?:pwa|analytics)\.js(?:\?[^"]*)?" defer><\/script>/g, '')
    .replace(/<link rel="(?:manifest|stylesheet)" href="\/(?:manifest\.webmanifest|pwa\.css)">/g, '');
}

export async function build(source = resolve(root, '../public'), output = resolve(root, 'dist')) {
  await rm(output, { recursive: true, force: true });
  await mkdir(output, { recursive: true });

  const files = [
    ...assets.map(file => [resolve(source, file), file]),
    ...leafletAssets.map(file => [resolve(leaflet, file), 'leaflet/' + file])
  ];
  await Promise.all(files.map(async ([input, file]) => {
    const target = resolve(output, file);
    await mkdir(dirname(target), { recursive: true });
    await copyFile(input, target);
  }));
  await Promise.all(pages.map(async file => {
    const page = await readFile(resolve(source, file), 'utf8');
    await writeFile(resolve(output, file), nativePage(page));
  }));
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  await build();
}
