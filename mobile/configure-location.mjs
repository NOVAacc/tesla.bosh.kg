import { copyFile, readFile, writeFile } from 'node:fs/promises';

const platform = process.env.CAPACITOR_PLATFORM_NAME;
const locationPurpose = 'Bosh Charge использует местоположение для поиска ближайших зарядных станций.';
const androidPermissions = ['ACCESS_COARSE_LOCATION', 'ACCESS_FINE_LOCATION'];

async function insertMissing(file, closingTag, entries) {
  const xml = await readFile(file, 'utf8');
  const missing = entries.filter(([name]) => !xml.includes(name));
  if (!missing.length) return;
  if (!xml.includes(closingTag)) throw new Error('Unexpected XML structure in ' + file);
  await writeFile(file, xml.replace(closingTag, missing.map(([, entry]) => entry).join('\n') + '\n' + closingTag));
}

if (platform === 'ios') {
  const directory = 'ios/App/App/Assets.xcassets/AppIcon.appiconset';
  const catalog = JSON.parse(await readFile(directory + '/Contents.json', 'utf8'));
  // A single universal source lets Xcode generate every size, including
  // notification icons. Legacy size or appearance slots can override it.
  const images = [{ filename: 'AppIcon.png', idiom: 'universal', platform: 'ios', size: '1024x1024' }];
  await copyFile(new URL('./ios-assets/AppIcon.png', import.meta.url), directory + '/AppIcon.png');
  if (JSON.stringify(catalog.images) !== JSON.stringify(images)) {
    await writeFile(directory + '/Contents.json', JSON.stringify({ ...catalog, images }, null, 2) + '\n');
  }

  const delegate = 'ios/App/App/AppDelegate.swift';
  let swift = await readFile(delegate, 'utf8');
  const appDelegate = /class AppDelegate: UIResponder, UIApplicationDelegate\s*\{/;
  if (!swift.includes('didRegisterForRemoteNotificationsWithDeviceToken') &&
      !swift.includes('didFailToRegisterForRemoteNotificationsWithError')) {
    if (!appDelegate.test(swift)) throw new Error('Unexpected AppDelegate structure in ' + delegate);
    swift = swift.replace(appDelegate, match => match + `
    func application(_ application: UIApplication, didRegisterForRemoteNotificationsWithDeviceToken deviceToken: Data) {
        NotificationCenter.default.post(name: .capacitorDidRegisterForRemoteNotifications, object: deviceToken)
    }

    func application(_ application: UIApplication, didFailToRegisterForRemoteNotificationsWithError error: Error) {
        NotificationCenter.default.post(name: .capacitorDidFailToRegisterForRemoteNotifications, object: error)
    }
`);
  }
  const signIn = await readFile(new URL('./ios-auth/BoshSignIn.swift', import.meta.url), 'utf8');
  const signInBlock = /\n*\/\/ BEGIN BOSH SIGN IN[\s\S]*?\/\/ END BOSH SIGN IN\s*$/;
  await writeFile(delegate, swift.replace(signInBlock, '').trimEnd() + '\n\n' + signIn);

  const storyboard = 'ios/App/App/Base.lproj/Main.storyboard';
  const main = await readFile(storyboard, 'utf8');
  const defaultBridge = 'customClass="CAPBridgeViewController" customModule="Capacitor"';
  const boshBridge = 'customClass="BoshBridgeViewController" customModuleProvider="target"';
  if (!main.includes(boshBridge)) {
    if (!main.includes(defaultBridge)) throw new Error('Unexpected bridge controller in ' + storyboard);
    await writeFile(storyboard, main.replace(defaultBridge, boshBridge));
  }

  // The UIScene template creates its own root controller after loading Main.
  const sceneDelegate = 'ios/App/App/SceneDelegate.swift';
  const scene = await readFile(sceneDelegate, 'utf8').catch(error => {
    if (error.code !== 'ENOENT') throw error;
    return null;
  });
  if (scene !== null) {
    const updated = scene.replace(/\bCAPBridgeViewController(?=\s*\()/g, 'BoshBridgeViewController');
    if (updated !== scene) await writeFile(sceneDelegate, updated);
  }

  const plist = 'ios/App/App/Info.plist';
  const displayName = /(<key>CFBundleDisplayName<\/key>\s*<string>)[^<]*(<\/string>)/;
  const xml = await readFile(plist, 'utf8');
  if (displayName.test(xml)) {
    const updated = xml.replace(displayName, '$1Bosh Charge$2');
    if (updated !== xml) await writeFile(plist, updated);
  } else {
    await insertMissing(plist, '</dict>\n</plist>', [
      ['<key>CFBundleDisplayName</key>', '\t<key>CFBundleDisplayName</key>\n\t<string>Bosh Charge</string>']
    ]);
  }
  const locationKeys = ['NSLocationWhenInUseUsageDescription', 'NSLocationAlwaysAndWhenInUseUsageDescription'];
  await insertMissing(plist, '</dict>\n</plist>', locationKeys.map(key => [
    '<key>' + key + '</key>', '\t<key>' + key + '</key>\n\t<string>' + locationPurpose + '</string>'
  ]));
  const currentPlist = await readFile(plist, 'utf8');
  const updatedPurpose = currentPlist.replace(/(<key>NSLocationWhenInUseUsageDescription<\/key>\s*<string>)[^<]*(<\/string>)/, (_, start, end) => start + locationPurpose + end);
  if (updatedPurpose !== currentPlist) await writeFile(plist, updatedPurpose);
} else if (platform === 'android') {
  const strings = 'android/app/src/main/res/values/strings.xml';
  const xml = await readFile(strings, 'utf8');
  const renamed = xml.replace(/(<string name="(?:app_name|title_activity_main)">)[^<]*(<\/string>)/g, '$1Bosh Charge$2');
  if (renamed !== xml) await writeFile(strings, renamed);
  await insertMissing('android/app/src/main/AndroidManifest.xml', '</manifest>',
    androidPermissions.map(permission => {
      const name = 'android.permission.' + permission;
      return ['"' + name + '"', '    <uses-permission android:name="' + name + '" />'];
    }));
}
