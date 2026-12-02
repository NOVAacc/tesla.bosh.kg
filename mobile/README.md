# Mobile bootstrap

Node 22+, compatible Xcode (see Capacitor v8 environment setup). From repository root: `cd mobile`, `npm install`, `npm test`, `npm run build`, `npm run ios:add`, `npm run ios:sync`, `npm run ios:open`. Select a simulator in Xcode and Run. For Android: `npm run android:add`, `npm run android:sync`, `npm run android:open`.

This is a local-bundle connectivity prototype, not the production UI. The existing web frontend remains untouched. Public station API only; native HTTP avoids browser CORS for this public request. Browser preview on a different origin may fail due to CORS. No account, location, background tracking or Tesla credentials are included. Next: extract shared station model and UI from public/index.html, native auth, platform navigation and device testing. Generate and commit lockfile and native projects after installation; do not ship this prototype.
