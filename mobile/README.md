# Bosh Charge for iOS and Android

The Capacitor package uses the same map screen and components as the website. Station data, comments, favorites and Tesla navigation use the existing Bosh Charge services. The map is bundled locally. Live station data and map tiles need internet access.

From the repository root:

1. Change to `mobile` and run `npm ci` with Node 22 or newer.
2. Run `npm test` and `npm run build`.
3. If the iOS project already exists, run `npm run ios:sync` and `npm run ios:open`. For a fresh checkout, run `npm run ios:add` once after building and then sync and open. Select a device or simulator in Xcode and run.
4. On Android, run `npm run android:add` once if the project does not exist, then `npm run android:sync` and `npm run android:open`. Run from Android Studio with an emulator or a device.

Xcode 27 requires an iOS project with the UIScene lifecycle. The pinned Capacitor 8.5 template creates it. If you generated `ios/` with an older template, back up your project before regenerating it with `npm run ios:add`, or migrate an existing customized project using the [Capacitor 8.5 instructions](https://capacitorjs.com/docs/v8/updating/8-5). Run `npm run ios:sync` afterward.

On first launch, iOS offers separate controls for location while using the app and push notifications. Verify the native dialogs on a fresh installation and confirm that Continue dismisses the setup across launches. The map and Smart Search use the native location API on iOS. If setup is skipped, the location button and Smart Search can still request access.

To sign in, open **Кабинет → Продолжить с Google**. On iOS, confirm the displayed code in the system sign-in sheet. Bosh Charge reopens the signed-in cabinet when approval completes. On Android, confirm the code in the browser and return to the app. The in-app session supports station favorites, account filter preferences, compatible connectors and sending routes to Tesla. The app includes the shared garage, account preferences and Tesla dashboard. Tesla authorization, order history, station comments and sections outside the map and account open in the system browser. Confirm Tesla access with the same Bosh Charge account.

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

The Apple button appears after the server reports it is enabled. The
iOS app uses native Sign in with Apple. Google on iOS uses the approval sheet. Deploy the updated
`public/drive/confirm.html` and `public/drive/confirm.js` before testing the iOS
build so the approval page can close the sign-in sheet. Apple email
addresses are never used to automatically link existing accounts.
Test first-time and repeat Apple sign-in, private relay email, cancellation,
deletion and sign-in again with a disposable test account before distributing.


For native Sign in with Apple, enable **Sign in with Apple** under **Signing &
Capabilities** for the iOS App target and enable it for the App ID
`kg.bosh.tesla` in Apple Developer. Keep the web Services ID grouped with this
app so both flows resolve the same Apple identity. In the private server
configuration set `APPLE_IOS_CLIENT_SECRET` to a separate Apple-signed JWT with
`sub` equal to `kg.bosh.tesla`. Keep the existing Services ID secret for web
and Android. Deploy `public/api/apple-native.php` and the updated Apple API
before testing native sign-in. First-time login, repeat login and account
deletion should be tested on a signed physical iPhone.


## Internal iOS TestFlight build

Run `npm run ios:sync` to update the existing iOS project's display name to
Bosh Charge, then `npm run ios:open`. In Xcode, select your paid Apple Developer team
with automatic signing. The Bundle ID stays `kg.bosh.tesla`.

Create the Bosh Charge iOS app record in App Store Connect with that Bundle ID if it
does not exist. Select a generic iOS device in Xcode and choose **Product →
Archive**. In Organizer choose **Distribute App → TestFlight Internal Only**.
Use a higher build number if that version and build number have already been
uploaded. After processing, answer any export compliance prompts, add the
build to an internal testing group, and install it through TestFlight.

## Submit an iOS update to the App Store

Sync the native projects with the locked dependencies (`npm ci`, then
`npm run ios:sync` and `npm run android:sync` for the platforms you build).
For an App Store update, set the Xcode marketing version to the new App Store
Connect version and increment the build number. Select a generic iOS device
and use **Product → Archive**, then **Distribute App → App Store Connect**
in Organizer. Choose the uploaded build for the version in App Store Connect.
An Internal Only upload is limited to internal testing.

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

For token-based APNs setup, set `APNS_PRIVATE_KEY` (full APNs .p8 file),
`APNS_KEY_ID` and `APNS_TEAM_ID` in the GitHub `production` environment
secrets. Set `APNS_ENVIRONMENT` to `production` or `sandbox` if the key
is restricted to that environment. Run the production deployment after
saving the secrets. The deploy validates the key and installs it in the
private Fornex push configuration.

For certificate-based authentication on the PHP host, use cURL with HTTP/2 and configure an Apple Push Services
certificate for the app. Set `APNS_CERT_FILE` and `APNS_KEY_FILE` in
`EV_PRIVATE_ENV` to the absolute paths of its PEM certificate and private
key. Set `APNS_KEY_PASSWORD` for an encrypted private key. Keep the files
outside the webroot. TestFlight uses production APNs. A development device
token rejected by production is retried against APNs sandbox.

Install the build on an iPhone, enable push in the first-launch setup and sign in. The cabinet registers the device automatically when iOS has granted permission. The bell also lets you enable push if you skipped setup.
Change one of that account's orders in the admin panel. Check the iOS
notification, tap it to open the history, then sign out and change the
status again to verify that the signed-out device receives no new alert.

## Admin push campaigns

Apply `database/015_push_campaigns.sql` after migration 014 and deploy the
updated assets and API. The **Уведомления** admin page accepts a title, text
and any combination of configured iOS, web and Android destinations. A
campaign snapshots signed-in devices that opted in. The history shows
queued, provider-accepted, failed and skipped device counts. Provider
acceptance does not indicate that the person opened or saw the alert.
Keep campaign text suitable for lock screens.

The production deploy applies migrations before publishing and installs the
private Fornex push worker with a once-per-minute cron entry. The deploy log
reports credential availability for each platform. The page records campaigns
before dispatch, and the worker processes a bounded batch each run.

Use the iOS configuration above for APNs. For Android and web, enable
Firebase Cloud Messaging HTTP v1 and configure `FCM_SERVICE_ACCOUNT_FILE`
in `EV_PRIVATE_ENV` as the absolute path to a service account JSON kept
outside the webroot, with permission to send FCM messages. Alternatively,
set `FCM_SERVICE_ACCOUNT_JSON`, `FCM_WEB_CONFIG` and `FCM_WEB_VAPID_KEY`
as GitHub `production` environment secrets and run the production deploy. Register the
Android app `kg.bosh.tesla` in the same Firebase project and put its
`google-services.json` in `mobile/android/app/` before syncing Android.
For web, set `FCM_WEB_CONFIG` to the web app's public Firebase config as
one line of JSON and set `FCM_WEB_VAPID_KEY` to the public Web Push
certificate key from Firebase. Serve the site over HTTPS. The dedicated
push service worker has scope `/push/`, allowing the existing PWA
service worker to keep handling site navigation.

On each platform sign in, open the bell, enable notifications and grant
permission. Queue a test campaign from the admin page. Verify the journal,
system push and tap to open the account inbox.

### iOS commerce policy
The iOS app keeps commerce disabled: the shared navigation omits Shop, the account omits order history, and native outbound links to commerce routes are blocked. Web and Android behavior are unchanged. Shop pages are not included in the native bundle.

## App update reminders
Before every release, set the mobile package version (including the lockfile, e.g. npm version 1.1.0 --no-git-tag-version) to match the Xcode Marketing Version and Android versionName, or pass BOSH_APP_VERSION=1.1.0 to the sync command. The bundle embeds this version for comparison. After the store release is live, configure /root?page=updates separately for iOS and Android, including the official store URL. Reminders are opt-in by admin, not push messages, and can be postponed for 24 hours. Older builds without this feature cannot display it.

## iOS analytics

Open **Аналитика → iOS** in the Bosh Charge admin. The app dashboard uses
calendar days in Bishkek. Activity includes installations that opted in through
first-launch setup or **Файлы куки и настройки**. Account counts use the existing
signed-in session. A session expires after 30 minutes of inactivity. Device model
labels use Apple's hardware identifiers such as `iPhone16,1`. Version breakdowns
can count an installation under more than one version if it updated in the period.

App Store counts come from Apple's standard daily downloads report. Configure
`ASC_ISSUER_ID`, `ASC_KEY_ID` and `ASC_PRIVATE_KEY_PATH` in the private server
configuration. Use a dedicated App Store Connect team API key and keep the
`.p8` file outside webroot with mode 0600. The first ongoing report request
requires an Admin key. If an ongoing request already exists, a Sales and Reports
or Finance key can read the reports with the appropriate access.

The production deployment installs a daily sync and activity retention job.
To trigger an import on Fornex, run
`/opt/cpanel/ea-php83/root/usr/bin/php ~/.tesla-push-worker/current/sync-ios-downloads.php`.
Apple usually takes one to two days to generate the first report. The sync imports
the available complete daily reports and updates daily totals without adding
duplicates on rerun. It does not request historic snapshots automatically.
Review the updated privacy disclosure and the App Store Connect App Privacy
answers with the next iOS release.

## Direct Android downloads

The verified website BoshCharge.apk matched BoshCharge(2).apk byte for byte
(SHA-256 10aea2d6c4521a03526dfac9cac2350ce386b069fead86d7bc051962332d3698).
Package kg.bosh.tesla, versionCode 2, versionName 2. The site build checks
the signing certificate against that release before copying the signed file.
Build from a committed revision with Node 22+, JDK 21, SDK 36, build tools
and cmdline-tools on PATH. Choose an unused code above all previous releases.

```bash
export PATH="$ANDROID_HOME/build-tools/36.0.0:$ANDROID_HOME/cmdline-tools/latest/bin:$PATH"
export BOSH_FIREBASE="$HOME/.bosh/google-services.json"
export BOSH_SITE_KEYSTORE="$HOME/.bosh/original-site.jks"
export BOSH_SITE_ALIAS="original-alias"
bash mobile/google-play.sh "$VERSION_NAME" "$VERSION_CODE" site-apk
```

Use the original site's key and alias. Passwords are prompted locally.
The two-argument command remains the Play build and never registers the site plugin.
Check the accepted AAB with bundletool dump manifest and keytool -printcert -jarfile.
Confirm the Play app signing fingerprint separately in Play Console. The AAB
upload certificate alone cannot establish compatibility between channels.

Test on a device with the original APK and an existing session. Install the
new APK through the browser without uninstalling, verify saved data, then
test the next higher build, deferral and cancellation. The first upgrade
requires a manual download. Only after these checks publish the verified
file and set /root?page=updates → Android / APK с сайта to its exact code,
version, release notes and https://charge.bosh.kg/BoshCharge-<code>.apk.
Check the hosted hash before enabling. Disable the checkbox to stop prompts.
