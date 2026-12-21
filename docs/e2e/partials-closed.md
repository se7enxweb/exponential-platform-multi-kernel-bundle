# Closing the partial requirements: R02, R04, R09, R21, R22, R31 (2026-12-20)

Each of these had its mechanism in place but an acceptance criterion (AC) that was not proven yet.

## R02 Vendor isolation

`Doctor\VendorIsolation`: `kernel:doctor` reads the platform's generated Composer autoloader
(PSR-4, PSR-0, classmap, files) and fails when an entry points into a proxied instance's own
project (the nearest directory with `composer.json` and `vendor/` at or above its root, below the
platform project). One Symfony major per install follows from Synergy replacing `symfony/*`.

- Tests: `tests/Unit/Doctor/VendorIsolationTest.php` (clean setup; a Laravel project's
  `vendor/laravel/framework/src` and `app/` on the platform autoloader are both found; the platform
  project itself is never taken for a proxied root).
- On the throwaway DXP 6.x test project with four proxied instances: no finding.

## R04 Fatal errors and exit() containment

A proxied upstream that answers 5xx with an empty body (what PHP-FPM sends after a fatal error, or
after `exit()` before any output) now raises `UpstreamException::FAILED`; the request listener
turns it into the branded page (500) with the correlation id and logs one line with the same id.
An upstream's own error page with content is shown as it is. An in-process kernel that throws (a
fatal `Error` since PHP 7) takes the same path. WordPress's own `exit()` and `wp_die()` are
captured by its bridge.

- Tests: `tests/Unit/EventListener/FailureContainmentTest.php` (fatal, exit and in-process throw:
  branded page, `x-request-id`, one log line each with the same id; a healthy route keeps serving),
  `ProxyKernelTest`, `FastCgiTest::testClosedConnection`, WordPress `WordPressKernelTest`.

## R09 Edge and bundle parity

`tests/Integration/EdgeParityTest.php` starts five upstreams that answer with their own name,
exports the edge routes for nginx and for Caddy, runs the real servers (nginx and Caddy
2.11.9 on a throwaway test host) and sends 13 requests (hosts, nested prefixes, a prefix boundary, methods, a
priority, a bundle-only route) through each. Every answer comes from the upstream the bundle's
matcher picks; requests no edge route takes reach the platform.

The test found a real difference first: nginx denied the methods an edge route did not take
(`limit_except`, 403) where the matcher goes on to the next route. The nginx export now sends those
methods to the next broader path route through a named location, and refuses the route at the
edge when there is none. Apache (`RewriteCond` on the method) and Caddy (method matchers) already
fall through. `apachectl -t`, `nginx -t` and `caddy validate` run in `EdgeExporterTest`.

```bash
MKB_EDGE_PARITY=1 MKB_CADDY=/path/to/caddy vendor/bin/phpunit --testsuite integration
```

## R21 CSRF preservation

Profiles may declare a CSRF probe (`conformance.csrf`): the form page is fetched, its token read,
the form posted once with the token and once without (as a real body, with the cookies the form
page set), and both answers checked. Through the platform, against Joomla 6.2.2's login form:

- with its token: the login is attempted (wrong password: "do not match"), no token error;
- without it: Joomla refuses the request ("invalid security token").

Report: `conformance-joomla-csrf.json` (15 checks PASS, p95 160.3 ms). The Joomla profile carries
the probe. WordPress, Drupal and Laravel have no CSRF-protected form for anonymous visitors in a
default install, so their profiles have none. Tests: `ProfileTest::testCsrfProbeAcceptsTheTokenAndRefusesItsAbsence`
(including a path that loses the token, which fails the check).

## R22 Tag ingestion

`EventListener\CacheTagListener` takes the tags the ResponseMapper collected from `Cache-Tag`,
`Surrogate-Key` and `xkey` (namespaced `<instance>.<tag>`) into the platform's HTTP cache tags:
through FOSHttpCache's response tagger when the platform has one, else merged into the platform's
tag header (`exponential_multi_kernel.cache.tag_header`, default `xkey`). Tags are cleaned, limited
(`max_tags` 100, `max_header_bytes` 4096) and the number dropped is sent in
`X-Exp-Mkb-Tags-Dropped`; the internal header never reaches the visitor.

- Tests: `tests/Unit/EventListener/CacheTagListenerTest.php` (each convention, the platform's own
  tags kept, limits, cleaning, the FOSHttpCache tagger).

## R31 Generic upstream profile

`tests/Integration/GenericProfileConformanceTest.php` runs `tests/Fixtures/generic-app.php` (a front
page with a cookie, a redirect, 404 for the rest) under `php -S` and runs the generic profile
package's suite against it through `ProxyKernel` and the HTTP transport, mounted at `/app` with the
prefix stripped: all checks pass (front page, correlation id, hop-by-hop headers, cookie scope,
missing page 404, p95).

```bash
MKB_GENERIC_PROFILE=/path/to/exponential-platform-multi-kernel-profile-generic/profile.yaml \
    vendor/bin/phpunit --filter GenericProfileConformanceTest
```
