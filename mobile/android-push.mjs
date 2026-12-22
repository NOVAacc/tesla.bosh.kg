import { readFile, writeFile, copyFile } from 'node:fs/promises';
import { homedir } from 'node:os';
import { join } from 'node:path';

async function optional(path) {
  try { return await readFile(path, 'utf8'); }
  catch (error) { if (error.code !== 'ENOENT') throw error; }
}

export async function configurePush(manifest) {
  const target = 'android/app/google-services.json';
  const external = process.env.BOSH_FIREBASE || join(homedir(), '.bosh', 'google-services.json');
  const local = await optional(target);
  const source = process.env.BOSH_FIREBASE || !local ? external : target;
  const raw = await optional(source);
  if (!raw && process.env.BOSH_FIREBASE) throw Error('BOSH_FIREBASE file missing');
  if (raw) {
    const config = JSON.parse(raw);
    const gradle = await optional('android/app/build.gradle');
    const packageId = gradle?.match(/applicationId\s*=?\s*["']([^"']+)["']/)?.[1] || 'kg.bosh.tesla';
    const app = config.client?.find(c=>c.client_info?.android_client_info?.package_name === packageId);
    if (config.private_key || !app?.client_info?.mobilesdk_app_id ||
        !app.api_key?.some(key=>key.current_key) || !config.project_info?.project_number)
      throw Error('Expected Android google-services.json for '+packageId);
    if (source !== target && raw !== local) {
      if (local) throw Error('Firebase files differ. Check android/app/google-services.json before replacing it.');
      await copyFile(source, target);
    }
    console.info('[BoshPush] Firebase project:', config.project_info.project_id);
  } else console.warn('[BoshPush] No google-services.json. Android push disabled.');
  const page = await optional('dist/account.html');
  if (page) {
    const tag = '<meta name="bosh-firebase" content="ready">';
    const clean = page.replaceAll(tag,'');
    await writeFile('dist/account.html', raw ? clean.replace('</head>',tag+'</head>') : clean);
  }
  const xml = await readFile(manifest,'utf8');
  if (!xml.includes('com.google.firebase.messaging.default_notification_icon'))
    await writeFile(manifest,xml.replace('</application>',
      '<meta-data android:name="com.google.firebase.messaging.default_notification_icon" android:resource="@drawable/bosh_bolt"/>\n    </application>'));
}
