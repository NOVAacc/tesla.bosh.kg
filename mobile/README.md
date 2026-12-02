# TESLA.BOSH for iOS and Android

The Capacitor package uses the same map screen and components as the website. Station data, comments, favorites and Tesla navigation use the existing TESLA.BOSH services. The map is bundled locally. Live station data and map tiles need internet access.

From the repository root:

1. Change to `mobile` and run `npm ci` with Node 22 or newer.
2. Run `npm test` and `npm run build`.
3. If the iOS project already exists, run `npm run ios:sync` and `npm run ios:open`. For a fresh checkout, run `npm run ios:add` once after building and then sync and open. Select a device or simulator in Xcode and run.
4. On Android, run `npm run android:add` once if the project does not exist, then `npm run android:sync` and `npm run android:open`. Run from Android Studio with an emulator or a device.

Xcode 27 requires an iOS project with the UIScene lifecycle. The pinned Capacitor 8.5 template creates it. If you generated `ios/` with an older template, back up your project before regenerating it with `npm run ios:add`, or migrate an existing customized project using the [Capacitor 8.5 instructions](https://capacitorjs.com/docs/v8/updating/8-5). Run `npm run ios:sync` afterward.

Sync adds foreground location permissions to the generated native projects. The map asks for location when you use the location button or request distance sorting.

To sign in, open **Кабинет → Войти в приложение**. Confirm the displayed code in the browser and return to the app. You can also scan the QR from another device. The in-app session supports station favorites, account filter preferences, compatible connectors and sending routes to Tesla. Account management, authorization for Tesla commands, station comments and the other site sections open in the system browser. Confirm Tesla access with the same TESLA.BOSH account.

The mobile branch does not trigger the production site's deploy workflow.
