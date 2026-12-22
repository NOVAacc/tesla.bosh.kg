import { cp, readFile, writeFile } from 'node:fs/promises';
import { configureIosAppIcon } from './ios-app-icon.mjs';

import { configureIosLiveActivity } from './configure-ios-live-activity.mjs';

const platform = process.env.CAPACITOR_PLATFORM_NAME;
const locationPurpose = 'Bosh Charge использует местоположение для поиска ближайших зарядных станций.';
const androidPermissions = ['ACCESS_COARSE_LOCATION', 'ACCESS_FINE_LOCATION', 'POST_NOTIFICATIONS'];

async function insertMissing(file, closingTag, entries) {
  const xml = await readFile(file, 'utf8');
  const missing = entries.filter(([name]) => !xml.includes(name));
  if (!missing.length) return;
  if (!xml.includes(closingTag)) throw new Error('Unexpected XML structure in ' + file);
  await writeFile(file, xml.replace(closingTag, missing.map(([, entry]) => entry).join('\n') + '\n' + closingTag));
}

if (platform === 'ios') {
  await configureIosAppIcon();
  await configureIosLiveActivity();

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
  if (!swift.includes('BoshConnectorActivityPlugin.handle(url)')) {
    swift = swift.replace(/(func application\([^)]*open url: URL[^)]*\)\s*->\s*Bool\s*\{)/,
      '$1\n        if BoshConnectorActivityPlugin.handle(url) { return true }');
  }
  const signIn = await readFile(new URL('./ios-auth/BoshSignIn.swift', import.meta.url), 'utf8');
  const signInBlock = /\n*\/\/ BEGIN BOSH SIGN IN[\s\S]*?\/\/ END BOSH SIGN IN\s*$/;
  const activity = await readFile(new URL('./ios-live-activity/BoshConnectorActivity.swift', import.meta.url), 'utf8');
  const activityBlock = /\n*\/\/ BEGIN BOSH CONNECTOR ACTIVITY[\s\S]*?\/\/ END BOSH CONNECTOR ACTIVITY/g;
  await writeFile(delegate, swift.replace(signInBlock, '').replace(activityBlock, '').trimEnd() +
    '\n\n' + activity.trimEnd() + '\n\n' + signIn);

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
    let updated = scene.replace(/\bCAPBridgeViewController(?=\s*\()/g, 'BoshBridgeViewController');
    if (!updated.includes('BoshConnectorActivityPlugin.handle')) {
      updated = updated.replace(/(SceneDelegateProxy\.shared\.scene\(scene, willConnectTo: session, options: connectionOptions\))/, '$1\n        BoshConnectorActivityPlugin.handle(connectionOptions.urlContexts)');
      updated = updated.replace(/(SceneDelegateProxy\.shared\.scene\(scene, openURLContexts: URLContexts\))/, '$1\n        BoshConnectorActivityPlugin.handle(URLContexts)');
    }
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
  await cp(new URL('./android-assets/', import.meta.url), 'android/app/src/main/res', { recursive: true });
  const styles = 'android/app/src/main/res/values/styles.xml';
  const theme = await readFile(styles, 'utf8');
  if (theme.includes('@drawable/splash')) await writeFile(styles, theme.replace('@drawable/splash', '@drawable/bosh_launch'));
  // Register the small native launcher in generated Capacitor projects.
  const packages = ['kg.spark.main', 'tech.weway.app.kg', 'kg.evion.app', 'com.aits.tazatok', 'kg.redpay'];
  const manifest = 'android/app/src/main/AndroidManifest.xml';
  let manifestXml = await readFile(manifest, 'utf8');
  if (!manifestXml.includes('com.google.firebase.messaging.default_notification_icon')) {
    manifestXml = manifestXml.replace('</application>', '    <meta-data android:name="com.google.firebase.messaging.default_notification_icon" android:resource="@drawable/ic_stat_bosh" />\n    </application>');
    await writeFile(manifest, manifestXml);
  }
  const missingPackages = packages.filter(name => !manifestXml.includes('android:name="' + name + '"'));
  if (missingPackages.length) {
    const entries = missingPackages.map(name => '        <package android:name="' + name + '" />').join('\n');
    if (manifestXml.includes('</queries>')) {
      manifestXml = manifestXml.replace('</queries>', entries + '\n    </queries>');
    } else {
      manifestXml = manifestXml.replace('</manifest>', '    <queries>\n' + entries + '\n    </queries>\n</manifest>');
    }
    await writeFile(manifest, manifestXml);
  }
  const javaDir = 'android/app/src/main/java/kg/bosh/tesla';
  const activityFile = javaDir + '/MainActivity.java';
  let activityJava = await readFile(activityFile, 'utf8');
  if (!activityJava.includes('registerPlugin(BoshOperatorLauncherPlugin.class)')) {
    const existing = /(void\s+onCreate\s*\(\s*(?:android\.os\.)?Bundle\s+\w+\s*\)\s*\{)/;
    const classBody = /(class\s+MainActivity\s+extends\s+BridgeActivity\s*\{)/;
    if (existing.test(activityJava)) {
      activityJava = activityJava.replace(existing, '$1\n        registerPlugin(BoshOperatorLauncherPlugin.class);');
    } else if (classBody.test(activityJava)) {
      activityJava = activityJava.replace(classBody, '$1\n    @Override\n    public void onCreate(android.os.Bundle savedInstanceState) {\n        registerPlugin(BoshOperatorLauncherPlugin.class);\n        super.onCreate(savedInstanceState);\n    }\n');
    } else {
      throw new Error('Unexpected MainActivity structure');
    }
    await writeFile(activityFile, activityJava);
  }
  const launcher = await readFile(new URL('./android-operator-apps/BoshOperatorLauncherPlugin.java', import.meta.url), 'utf8');
  await writeFile(javaDir + '/BoshOperatorLauncherPlugin.java', launcher);
  const strings = 'android/app/src/main/res/values/strings.xml';
  const xml = await readFile(strings, 'utf8');
  const renamed = xml.replace(/(<string name="(?:app_name|title_activity_main)">)[^<]*(<\/string>)/g, '$1Bosh Charge$2');
  if (renamed !== xml) await writeFile(strings, renamed);
  await insertMissing('android/app/src/main/AndroidManifest.xml', '</manifest>',
    androidPermissions.map(permission => {
      const name = 'android.permission.' + permission;
      return ['"' + name + '"', '    <uses-permission android:name="' + name + '" />'];
    }));
  const {configureWaits} = await import('./android-waits.mjs');
  await configureWaits(javaDir, manifest);
  const {configurePush} = await import('./android-push.mjs');
}
