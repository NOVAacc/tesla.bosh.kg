# TESLA.BOSH for iOS and Android

The Capacitor package uses the same map screen and components as the website. Station data, comments, favorites and Tesla navigation use the existing TESLA.BOSH services. The map is bundled locally. Live station data and map tiles need internet access.

From the repository root:

1. Change to `mobile` and run `npm ci` with Node 22 or newer.
2. Run `npm test` and `npm run build`.
3. If the iOS project already exists, run `npm run ios:sync` and `npm run ios:open`. For a fresh checkout, run `npm run ios:add` once after building and then sync and open. Select a device or simulator in Xcode and run.
4. On Android, run `npm run android:add` once if the project does not exist, then `npm run android:sync` and `npm run android:open`. Run from Android Studio with an emulator or a device.

Xcode 27 requires an iOS project with the UIScene lifecycle. The pinned Capacitor 8.5 template creates it. If you generated `ios/` with an older template, back up your project before regenerating it with `npm run ios:add`, or migrate an existing customized project using the [Capacitor 8.5 instructions](https://capacitorjs.com/docs/v8/updating/8-5). Run `npm run ios:sync` afterward.

Sync adds foreground location permissions to the generated native projects. The map asks for location when you use the location button or request distance sorting.

To sign in, open **Кабинет → Продолжить с Google**. Confirm the displayed code in the browser and return to the app. The in-app session supports station favorites, account filter preferences, compatible connectors and sending routes to Tesla. The app includes the shared garage, account preferences and Tesla dashboard. Tesla authorization, order history, station comments and sections outside the map and account open in the system browser. Confirm Tesla access with the same TESLA.BOSH account.

The mobile branch does not trigger the production site's deploy workflow.

## Apple sign-in and account deletion

Deploy the API and browser approval page together, and apply database migration
`013_apple_identity.sql` before enabling the features. Configure an Apple
Services ID linked to the primary Sign in with Apple App ID, register domain
`tesla.bosh.kg` and return URL
`https://tesla.bosh.kg/api/apple-callback.php`. In the server's private
`EV_PRIVATE_ENV` file set `APPLE_SERVICES_ID`, `APPLE_CLIENT_SECRET` (the signed
Apple client-secret JWT, rotate it before expiry), and `APPLE_TOKEN_KEY` (64
random hex characters, kept stable to decrypt saved refresh tokens).

The Apple button appears after the server reports it is enabled. The native
app opens the same browser approval flow it uses for Google. Apple email
addresses are never used to automatically link existing accounts.
Test first-time and repeat Apple sign-in, private relay email, cancellation,
deletion and sign-in again with a disposable test account before distributing.


## Internal iOS TestFlight build

Run `npm run ios:sync` to update the existing iOS project's display name to
T.Bosh, then `npm run ios:open`. In Xcode, select your paid Apple Developer team
with automatic signing. The Bundle ID stays `kg.bosh.tesla`.

Create the T.Bosh iOS app record in App Store Connect with that Bundle ID if it
does not exist. Select a generic iOS device in Xcode and choose **Product →
Archive**. In Organizer choose **Distribute App → TestFlight Internal Only**.
Use a higher build number if that version and build number have already been
uploaded. After processing, answer any export compliance prompts, add the
build to an internal testing group, and install it through TestFlight.

## iOS push notifications

Apply `database/014_notifications.sql` and deploy the updated API and shared
account assets before testing the app. The bell next to the avatar opens the
account's notification history. Changing a registered customer's order status
creates an inbox entry and sends a push to registered iPhones when APNs is
configured.

Enable **Push Notifications** for `kg.bosh.tesla` in Apple Developer and
under **Signing & Capabilities** for the App target in Xcode. Refresh the
provisioning profile if using manual signing. `npm run ios:sync` adds the
Capacitor callbacks to the generated AppDelegate.

On the PHP host, use cURL with HTTP/2 and configure an Apple Push Services
certificate for the app. Set `APNS_CERT_FILE` and `APNS_KEY_FILE` in
`EV_PRIVATE_ENV` to the absolute paths of its PEM certificate and private
key. Set `APNS_KEY_PASSWORD` for an encrypted private key. Keep the files
outside the webroot. TestFlight uses production APNs. A development device
token rejected by production is retried against APNs sandbox.

Install the build on an iPhone, sign in, open the bell and enable push.
Change one of that account's orders in the admin panel. Check the iOS
notification, tap it to open the history, then sign out and change the
status again to verify that the signed-out device receives no new alert.
