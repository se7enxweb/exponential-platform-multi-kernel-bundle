# WP18: one purge, and upstream-driven invalidation (MKB-R23, R24), 2026-12-21

## What was built

| Piece | Where | Tests |
|---|---|---|
| Purge layers: the platform's HTTP cache through its purge client (`ibexa.http_cache.purge_client`, or FOSHttpCache's cache manager), Varnish by xkey, Velocity's response cache by URL (`POST /Q/api/cache/purge`), Cloudflare by tag or by URL (30 per call) | `Cache\PlatformPurgeLayer`, `VarnishPurgeLayer`, `VelocityPurgeLayer`, `CloudflarePurgeLayer` | `PurgeTest` |
| One purge over every configured layer, one log line per layer with the correlation id; a tag leaves the index only when every layer succeeded | `Cache\PurgeDispatcher`, `exponential_multi_kernel.purge` | `PurgeTest` |
| Which URLs carried which tag, for the URL layers (written as tagged upstream pages pass) | `Cache\TagUrlIndex`, `CacheTagListener` | `PurgeTest::testIndexLimitsAndExpiry` |
| `exponential:kernel:cache:purge <instance> --tag=...` | `Console\CachePurgeCommand` | real run below |
| Signed CloudEvents (spec 1.0, type `com.exponential.mkb.cache.invalidate`) to `/_exp_mkb/events/<instance>`, HMAC-SHA256 over `<time>.<body>` with the instance's webhook secret, at most 300 s old, event ids remembered across processes; tags namespaced to the instance | `Webhook\CloudEventVerifier`, `FileEventStore`, `WebhookListener` | `WebhookTest` |

## Real runs on a throwaway test host (`spike/wp18/`)

1. **Varnish 7.6 with xkey** (container, `default.vcl`), a backend that tags `/blog/hello` with
   `blog:post-1`: both pages HIT; one purge of `blog:post-1` through `PurgeDispatcher`
   (1.6 ms); `/blog/hello` is a MISS on the next request and a HIT again after it, the other page
   stays a HIT (`purge_check.php`).
2. **The DXP 6.x test project** (served by `php -S`), with a webhook secret for the instance
   `blog` (an env reference) and that Varnish as a purge layer
   (`webhook_check.php`):
   - unsigned event: 401;
   - signed event: 202 in 28 ms, platform and Varnish layers both OK, the page is a MISS;
   - the same event again: 409 (replay).
   `exponential:kernel:cache:purge blog --tag=...` on the same project: PASS platform, PASS varnish.

## What is not proven

- Velocity's response cache and Cloudflare are exercised at the API level only (`PurgeTest`:
  the exact requests their documented APIs take); no Velocity server or Cloudflare zone was
  purged for real. No live system was touched.
- The platform layer was called through the real project's purge client, but its cache entry was
  not checked for a MISS.

R23 moves from not built to partial; R24 is met.

## Velocity (2026-12-21)

A throwaway Velocity (`sbin/qbixserver.php`, response cache on, a panel password set) caches a
page; one purge through the bundle's dispatcher (tag -> URL from the tag index ->
`VelocityPurgeLayer` -> `POST /Q/api/cache/purge`) turns the next request into a MISS with a newly
rendered page, and the one after is a HIT again (`wp18-velocity-purge.json`,
`spike/wp18/velocity_purge_check.php`). Velocity's panel API takes a session, not the dashboard
token, so the layer now signs in with `purge.velocity.password` and again when the session has
expired. Cloudflare stays at the API level (unit tests), by decision.

