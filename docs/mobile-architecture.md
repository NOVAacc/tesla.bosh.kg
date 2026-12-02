# TESLA.BOSH cross-platform map

Web serves `public/index.html` with the original map, station model and rendering, station list, filters, donation card and shared navigation. Both Capacitor platforms package that same page with its allowlisted assets. The build localizes Leaflet and omits the Web install, service worker and analytics scripts. Change map UI and station behavior at the Web source to update all three clients.

`public/map-platform.js` keeps same-origin Web requests and adapts the map's existing production endpoints to Capacitor HTTP. Native requests are restricted to an explicit origin, paths, API actions and methods. Native cookies stay in the platform HTTP store and write operations use the original PHP CSRF tokens. The browser handles OAuth, using the existing Drive one-time approval flow to link a native app session. Account management and pages outside the packaged map continue to use the website.

The native map follows the system appearance by default, uses safe area insets and respects reduced motion. Location is requested only when the user asks to center the map or sort by distance. Signed-out filter preferences are stored locally. Signed-in filters and favorites use the account APIs.

Before distributing, verify pairing with Google, login persistence after restarting, favorites, Tesla authorization and route delivery, location permission, system browser handoffs, and safe areas on physical iOS and Android devices. Review store policies for sign-in and donation flows before submission.
