# Bosh Charge v1

Production: /drive/ (also /drive). Separate interface, no changes to the main map or database schema.
Uses the existing station endpoint with the map view, refreshing every minute while visible. The upstream cache is normally five minutes. Stale/failed provider records are shown as unknown, not free. GPS is browser-provided and stays on the device.

QR pairing: five-minute single-use random token, encoded locally, explicit mobile confirmation, originating browser session and CSRF checks. Mobile Google OAuth returns to /drive-confirm. Pairing files are private, in a sibling directory to EV_SESSION_PATH. The existing login session is issued only after approval. Sign out on shared vehicles.

Navigation: requires Tesla OAuth vehicle_cmds consent (optional; existing read-only connection remains usable). Only the navigation_gps_request endpoint is implemented, with a user-selected owned vehicle, explicit confirmation and no wake-up. The Tesla API may reject a command depending on firmware, region, account permissions or command protocol requirements. Test in a parked vehicle; do not interact during driving.

Deploy uses the existing production workflow. It checks /drive/ and PHP syntax. Local Node server serves the UI but not the PHP auth APIs.
