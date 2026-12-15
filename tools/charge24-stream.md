# Charge24 streamPoint — server integration

This adapter is disabled by default. Only use an endpoint, authorization value and
geographic bounds explicitly provisioned for server access by Charge24. The
browser session JWT and Turnstile tokens from network logs are not server
credentials. If the endpoint requires a browser challenge, do not run the
worker until the operator supplies supported server access.

Node.js 22+ is required. Set the following in the private environment of the
worker (do not commit secrets):
- CHARGE24_STREAM_ENABLED=1
- CHARGE24_STREAM_URL: operator-approved wss URL
- CHARGE24_STREAM_AUTHORIZATION: operator-provisioned Authorization value
- CHARGE24_STREAM_BOUNDS: minLat,maxLat,minLng,maxLng approved by the operator

Run as the same service account as the PHP API:
`node tools/charge24-stream-worker.mjs`

Also set CHARGE24_STREAM_ENABLED=1 in the PHP runtime. The existing shared
cache directory must be available to both processes. The worker writes
charge24-stream.json atomically under ~/.tesla-station-cache with mode 0600.
Do not place it under the web root. Do not run multiple workers against this
file. The worker retries transient transport failures with bounded exponential
backoff (up to five consecutive retries). It stops on subscription rejection,
normal completion or other non-transient close codes; investigate before restarting. It does not obtain or renew browser credentials.

The existing HTTP catalog remains the base. Fresh stream documents supplement
it, and no partial batch replaces the catalog. Data expires after six minutes.
Provider-level HTTP health metadata is preserved, with separate partial-stream
metadata. No notifications or UI-wide live status are enabled solely by this
stream. Validate map display, coverage, access, and freshness on staging before
deploying. Shared-host support for a long-running Node process must be verified.

Offline regression tests:
`node --test tools/charge24-stream-worker.test.mjs`
`php tools/test-charge24-stream.php`
