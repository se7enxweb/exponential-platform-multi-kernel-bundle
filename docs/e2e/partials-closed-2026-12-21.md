# Partials closed on 2026-12-21

Real runs on a throwaway test host, unless a GitHub workflow is named. Records next to this file.

## MKB-R05 Latency budget: met

- **Profiler panel.** The dispatcher times getting the kernel (an in-process kernel boots then)
  and handling the request; `DataCollector\MultiKernelDataCollector` shows instance, mode, both
  times and the budget (in-process boot 50 ms, a proxy hop 25 ms) in the Symfony profiler
  (`MultiKernelDataCollectorTest`).
- **Nightly job.** `.github/workflows/benchmark.yml` runs `tests/Live/benchmark.php` every night:
  p95 of 300 requests for the HTTP hop, the whole proxy path and, with a PHP-FPM pool, the
  FastCGI hop, against 25, 25 and 10 ms. First GitHub run: HTTP 0.21 ms, proxy 0.31 ms, FastCGI
  0.14 ms, all kept. The test host: HTTP 0.37 ms, proxy 0.51 ms (`r05-benchmark.json`).

## MKB-R11 Exponential as targets: partial

- **5.x -> 3.3 now passes 12 of 12** (`conformance-pair-5x-to-33.json`). Two causes were found
  on the target side: its legacy fallback had no site access and no autoloads (configuration of
  the install), and the theme's error templates extended a layouts page layout that a fresh 3.3
  install does not have, so every error page became a 500. The template fix is pull request
  se7enxweb/exponential-platform-legacy#70 (3.x).
- **Still open:** a purge round trip against a 2.5 target. Its anonymous pages here are the
  welcome page (not a cacheable content view) and pages behind the login; publishing a public
  content item from the command line needs the legacy request context.

## MKB-R12 Trusted headers: met

A 6.0.15 target (kernel `main`) with `ClientIpByCustomHTTPHeader=X-Forwarded-For` and the
platform in `TrustedProxies[]` (`r12-trusted-proxies.json`, `spike/wp24/trusted_proxy_check.py`):
a visitor's forged `X-Forwarded-For`, `-Host` and `-Proto` do not survive the platform; the target
sees the visitor's address, the public host name and plain http. A direct request from an address
that is not a trusted proxy is not believed either.

## MKB-R13 Correlation ids: met

Every purge layer that calls out (Varnish, Velocity, Cloudflare) sends the id of the request or
event that asked for the purge as `x-request-id`; a webhook keeps the sender's `x-request-id` when
it is usable and answers with it; `kernel:cache:purge` prints its id (`PurgeTest`, `WebhookTest`).

## MKB-R14 No shared sessions: partial

Through the DXP 6.x platform with real logins (`r14-session-roles.json`,
`spike/wp24/platform_identity_check.py` with logout):

| Step | What the upstream is told | WordPress (companion) |
|---|---|---|
| anonymous | no login | nobody |
| signed in as a member | login, roles `member` (role map) | the linked WordPress user |
| Editor role given on the platform | roles `member`, `editor`, at once | same user |
| role taken away | `member` | same user |
| logged out | no login | nobody |

The platform's session cookie never reached an upstream. The run found that the DXP session
cookie (`IBX_SESSION_ID<hash>`) was not in the list of platform cookies and went to every upstream
without prefixed cookies; fixed. A 2.5 target signs in, and after logout asks for the login again.
**Still open:** the same run against live Laravel, Drupal and Joomla sites, and the companions
applying the mapped roles to their own users (they link the user, they do not set roles yet).

## MKB-R17 User links and role map: met

`identity.role_map` per instance (only mapped roles are asserted), `exponential:kernel:sync-users`
writing the link table (id, login, mapped roles; no names or addresses). Golden file
`tests/Fixtures/golden/sync-users-blog.json`; traffic capture: a real upstream
(`tests/Fixtures/capture-upstream.php`) receives only the mapped roles and no platform cookie
(`SyncUsersTest`). Against the DXP 6.x platform's real users: 4 users, 3 linked
(`r17-sync-users.json`).

## MKB-R18 Base URL, redirects, assets: met

An instance's `asset_prefixes` (copied from the profile by `kernel:add`) send asset URLs in
Location, Content-Location, Refresh and Link headers to their public location, the longest prefix
first (`ResponseMapperAssetsTest`).

## MKB-R19 Body rewriting opt-in: met

`rewrite_body: true` on a route rewrites the upstream's own absolute URLs in uncompressed text
bodies, JSON-escaped ones and asset prefixes included; without it bodies pass as they are.
`exponential:kernel:status` shows each instance's routes, how they treat responses and whether a
proxied upstream answers (`BodyRewriteTest`).

## MKB-R23 One purge: met

The platform's own HTTP cache (Ibexa's AppCache) stores a proxied page; one
`kernel:cache:purge` for the upstream's tag takes it out and the next request renders it again
(`r23-platform-cache.json`, `spike/wp18/platform_cache_check.py`). The run found that the cache
refused to store any proxied page: the namespaced tags held `:`, which Symfony's cache store
reserves. Tags are now `<instance>.<tag>` with reserved characters as `_`. Varnish and Velocity
were shown before; Cloudflare stays at the API level by decision.

## MKB-R30 Weekly conformance CI: met

`.github/workflows/conformance.yml` runs weekly (and on demand) against real servers: the minimal
PHP app, the WSGI, ASGI and Rack fixtures and a Plone 6 site in a service container, through the
proxy path (`tests/Live/live_conformance.php`). First GitHub run: all five pass; the test host run
too (`r30-live-conformance.json`). README badges for CI and live conformance.

## MKB-R34 PHP frameworks in scope: partial

Not started this session: the Symfony app and CodeIgniter bridges and profiles.
