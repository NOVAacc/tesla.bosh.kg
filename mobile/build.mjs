import { copyFile, mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = dirname(fileURLToPath(import.meta.url));
const leaflet = resolve(root, 'node_modules/leaflet/dist');
const leafletUrl = 'https://unpkg.com/leaflet@1.9.4/dist/';

const informationPages = [
  'faq.html', 'about.html', 'terms/index.html', 'privacy/index.html',
  'cookies/index.html', 'support/index.html'
];
export const pages = ['index.html', 'account.html', ...informationPages];
export const assets = [
  'appearance.js', 'appearance.css', 'icons/2gis.png',
  'context-help.js', 'context-help.css', 'app-update.js', 'notifications.js', 'share-format.js', 'smart-search.js', 'smart-search.css', 'map-platform.js', 'business-map.js', 'business-card.css', 'map-config.js', 'mobile-nav.js', 'mobile-nav.css',
  'native-google-sign-in.js', 'tesla-connect.js', 'tesla-dashboard.css', 'account.css', 'garage.css', 'garage.js', 'account-news.js',
  'tesla-model3-threequarter.svg', 'tesla-models-threequarter.svg',
  'tesla-modelx-threequarter.svg', 'tesla-modely-threequarter.svg',
  'faq.css', 'faq.js', 'legal.css', 'account-model-x.jpg', 'fonts/manrope-latin.woff2', 'fonts/manrope-cyrillic.woff2',
  'fonts/manrope-cyrillic-ext.woff2', 'fonts/manrope-OFL.txt',
  'map-promos.js', 'donation.js', 'donation.css', 'drive/qr.js',
  'icons/icon-180.png', 'icons/icon-192.png', 'icons/icon-512.png'
];
export const leafletAssets = [
  'leaflet.js', 'leaflet.css', 'images/layers.png', 'images/layers-2x.png',
  'images/marker-icon.png', 'images/marker-icon-2x.png', 'images/marker-shadow.png'
];

export function nativePage(webPage) {
  return webPage
    .replaceAll(leafletUrl, '/leaflet/')
    .replace(/("\/leaflet\/leaflet\.(?:js|css)") integrity="[^"]+" crossorigin="anonymous"/g, '$1')
    .replace(/<script src="\/(?:pwa|analytics)\.js(?:\?[^"]*)?" defer><\/script>/g, '')
    .replace(/<link rel="(?:manifest|stylesheet)" href="\/(?:manifest\.webmanifest|pwa\.css)">/g, '');
}

export async function build(source = resolve(root, '../public'), output = resolve(root, 'dist')) {
  const releaseVersion=process.env.BOSH_APP_VERSION || JSON.parse(await readFile(resolve(root,'package.json'),'utf8')).version;
  if(!/^\d{1,6}(\.\d{1,6}){0,2}$/.test(releaseVersion))throw new Error('Invalid BOSH_APP_VERSION');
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
  for (const script of ['ios-first-launch.js', 'ios-analytics.js']) {
    await copyFile(resolve(root, script), resolve(output, script));
  }
  await Promise.all(pages.map(async file => {
    const page = await readFile(resolve(source, file), 'utf8');
    let document = nativePage(page);
    if (file === 'account.html') {
      document = document.replace('<h2 id="settingsTitle">Настройки</h2>',
        `$&
 <style>
 #devicePush { appearance:none; width:44px; height:26px; padding:3px; border:0; border-radius:16px; background:#80858c; cursor:pointer }
 #devicePush:checked { background:#198754 }
 #devicePush::before { content:""; display:block; width:20px; height:20px; background:white; border-radius:50% }
 #devicePush:checked::before { transform:translateX(18px) }
 </style>
 <label class="connector-setting"><input type="checkbox" role="switch" id="devicePush" disabled>Push-уведомления на этом устройстве</label>
 <small id="devicePushStatus" role="status"></small>`);
    }
    if (file === 'index.html') {
      document = document.replace('</head>', '<style>#pushReminder[hidden]{display:none!important}</style></head>')
        .replace('id="chargingActions">', `id="chargingActions">
 <button type="button" class="chip" id="pushReminder" hidden style="background:#ffbb00;color:#161616;border:0;white-space:normal">Включить уведомления</button>`);
      document = document.replace('</body>', `<dialog class="drive-dialog" id="iosPermissions" aria-labelledby="iosPermissionsTitle">
  <h2 id="iosPermissionsTitle">Включить уведомления?</h2>
  <section data-permission="Geolocation">
    <h3>Геолокация</h3>
    <p>Показывает ближайшие зарядки и помогает «Умному поиску» найти свободную станцию.</p>
    <button type="button" aria-label="Разрешить геолокацию">Разрешить</button>
    <span role="status"></span>
  </section>
  <section data-permission="PushNotifications">
    <h3>Push-уведомления</h3>
    <p>Сообщают об освободившихся разъёмах и результатах «Умного поиска». Для доставки войдите в кабинет.</p>
    <button type="button" aria-label="Разрешить push-уведомления">Разрешить</button>
    <span role="status"></span>
  </section>
  <label><input type="checkbox" data-ios-analytics-opt-in> Разрешить аналитику использования приложения</label>
  <button id="iosPermissionsFinish" type="button" autofocus>Продолжить</button>
</dialog><script src="/ios-first-launch.js" defer></script></body>`);
    }
    if (informationPages.includes(file)) {
      document = document.replace('</head>', '<script src="/map-platform.js"></script></head>');
    }
    if (file === 'about.html') {
      document = document.replace('<p id="appVersion" class="app-version">Веб-версия</p>', '<p id="appVersion" class="app-version">Версия приложения '+releaseVersion+'</p>');
    }
    if (file === 'cookies/index.html') {
      document = document.replace(/<section data-web-analytics>[\s\S]*?<\/section>/,
        '<section><h2>Аналитика карты</h2><p>В приложении Bosh Charge веб-аналитика карты отключена. Настройки аналитики сайта действуют в браузере.</p></section>');
    }
    if (file === 'cookies/index.html') {
      document = document.replace('</main>', `<section data-ios-analytics-settings hidden>
        <h2>Аналитика iOS</h2>
        <p>Если разрешить, приложение отправляет случайный идентификатор установки, модель устройства, версии и события использования, включая переходы в Instagram компаний. При входе в аккаунт активность учитывается в статистике аккаунтов.</p>
        <label><input type="checkbox" data-ios-analytics-opt-in> Разрешить аналитику использования приложения</label>
      </section><section data-android-business-analytics-settings hidden>
        <h2>Аналитика компаний</h2>
        <p>При разрешении учитываются нажатия Instagram в карточках компаний и случайный идентификатор установки.</p>
        <label><input type="checkbox" data-android-business-analytics-opt-in> Разрешить аналитику компаний</label>
      </section></main>`);
    }
    document = document.replace('</body>', '<script src="/ios-analytics.js" defer></script></body>');
    document=document.replace('</head>','<meta name="bosh-app-version" content="'+releaseVersion+'"><script src="/app-update.js" defer></script></head>');
    const target = resolve(output, file);
    await mkdir(dirname(target), { recursive: true });
    await writeFile(target, document);
  }));
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  await build();
}
