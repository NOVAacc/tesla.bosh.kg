# TESLA.BOSH mobile

Use Capacitor with bundled local web assets, retaining the existing web/PWA and PHP/MySQL backend. iOS first, Android second. Proposed application identifier: `kg.bosh.tesla` (subject to availability and branding review).

## Phase 1: shared client
- Extract shared API client and platform adapters from the existing web frontend; keep same-origin requests for Web and explicit HTTPS API origin for native.
- Build a static mobile asset directory from an explicit allowlist; never package PHP, configuration secrets, admin pages or deployment data.
- Preserve station list/map, filters, tariffs, station details and navigation. Native safe areas, lifecycle, system theme, location permission and offline/stale data states.
- Use existing `public/api/stations.php` and `public/api/account.php` contracts. Account currently uses PHP session cookies and CSRF; do not bypass either. Design a native auth exchange using system browser OAuth, PKCE, one-time codes and secure platform token storage; keep Tesla credentials server-side. Restrict CORS to explicit native origins as necessary. Preserve existing user IDs and favorites.

## Release gates
- Test public station browsing before auth; test login, account linking, logout, account deletion, privacy and route links on physical devices.
- Offer Sign in with Apple or equivalent compliant option alongside Google where required. Native functionality beyond a repackaged website; review trademark rights and donation/payment flows before submission.
- Generate iOS and Android projects in isolated mobile workspace. Pin compatible Capacitor versions and commit lockfile. Build and sign with Xcode/Android tooling; use TestFlight before App Store.
- Keep production main and deployment untouched until reviewed. No remote server.url in release builds. No service worker in native shell.

## Later
Push for favorite station availability (server deduplication), optional biometrics, widgets and Live Activities with platform-specific extensions. Do not wake vehicles unnecessarily.

This is an architecture proposal, not a tested mobile build.
