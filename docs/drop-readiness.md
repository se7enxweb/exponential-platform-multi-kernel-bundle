# Drop readiness: MKB-R01 to MKB-R36 (2026-12-20, updated in session 10)

Every requirement of the plan, mapped to the code that meets it, its tests and the proof on record.
**Met** means the acceptance criteria (AC) are met or covered by an equivalent check. **Partial**
means the mechanism is in place but an AC is not proven yet. **Gap** means it is not built.

Paths are in this bundle unless a repository is named. Proof documents are in `docs/`.

| | Met | Partial | Gap |
|---|---|---|---|
| Count | 24 | 12 | 0 |

## A. Execution model

| Req | Status | Code | Tests | Proof | Gap or note |
|---|---|---|---|---|---|
| R01 Mode selection | Met | `Compatibility\CompatibilityChecker`, `CompatibilityMatrix`, `ModeDecision` | `CompatibilityCheckerTest` (every matrix cell, forced in-process refused), `CommandsTest::testKernelAddRefusesForcedInProcess` | `wp0/README.md` gates | Mode and reason are stored as `mode`/`mode_reason`. |
| R02 Vendor isolation | Met | proxied kernels get their own Composer project; `Doctor\VendorIsolation` (platform autoloader never points into a proxied project), `Doctor\PrincipleCheck`, `Doctor\BundledVersions` | `VendorIsolationTest`, `DoctorChecksTest`, `BundledVersionsTest` | `e2e/partials-closed.md`, `e2e/proxied-laravel-apply-system.md` | One Symfony major per install follows from Synergy replacing `symfony/*`. |
| R03 Globals containment | Met | `Runtime\StateGuard`, `Runtime\GlobalState`, `Runtime\NativeSessionSwitch` | `StateGuardTest::testThousandAlternatingCallsLeaveNoTrace`, `NativeSessionSwitchTest` | `wp0/README.md` | |
| R04 Fatal and exit containment | Met | `UpstreamException::FAILED` (empty 5xx after a fatal or `exit()` under PHP-FPM), listener catches every `Throwable` from in-process kernels, `ErrorPageFactory`; WordPress `DieSignal`/`RedirectSignal` | `FailureContainmentTest`, `ProxyKernelTest`, `FastCgiTest::testClosedConnection`, WordPress `WordPressKernelTest` | `e2e/partials-closed.md` | An engine fatal (E_ERROR) inside an in-process kernel other than WordPress still ends the PHP process; such kernels run proxied when they are known to. |
| R05 Latency budget | Partial | FastCGI and HTTP transports with timing | `spike/wp0/fastcgi-bench`, `http-bench` (branch 6.x) | `wp0/README.md`, conformance p95 in `e2e/conformance-runs.md` | No nightly benchmark job; no profiler panel for in-process boot time. |

## B. Routing

| Req | Status | Code | Tests | Proof | Gap or note |
|---|---|---|---|---|---|
| R06 Declarative route table | Met | `Routing\RouteTable`, `DependencyInjection\Configuration` | `RouteMatcherTest`, `ExtensionTest::testInvalidRouteRefusesToLoadAndNamesIt` | | |
| R07 Dry-run matcher | Met | `Routing\RouteMatcher`, `Console\RouteMatchCommand` | `RouteMatcherTest` with `Fixtures/golden/route-match.json` | | |
| R08 Route console | Met | `Console\Route*Command`, `Console\PlanWriter` | `CommandsTest::testRouteAddListRemoveLeavesFileByteIdentical`, `testDryRunChangesNothing` | | Prompts in `route:add`; every change writes a plan. |
| R09 Edge and bundle routing | Met | `Edge\EdgeExporter` (nginx sends other methods to the next broader route, as the matcher), `Edge\ConfigCheck` | `EdgeExporterTest` (golden files, `apachectl -t`, `nginx -t`, `caddy validate`), `Integration\EdgeParityTest` (real nginx and Caddy) | `e2e/partials-closed.md` | Velocity takes whole hosts only. |
| R10 Legacy in-process fallback | Met | `Legacy\LegacyAdapterPass`, `Legacy\LegacyKernel` | `LegacyAdapterTest`, `spike/legacy/run-inside.php` | `wp0/README.md` (real 2.5 and 3.3 kernels, 6/6 checks) | Legacy appears in `route:list` as the fallback row. |
| R11 Exponential as targets | Partial | matrix row `exponential` (proxy only), profile package `exponential`, `prefix_cookies` for the target's own `eZSESSID` | `ProxyKernelTest::testPrefixedCookiesTravelBackUnprefixedAndAloneUpstream` | `e2e/wp24-exponential-target.md` (DXP 6.x -> Exponential 6.0.15; 6.x -> 2.5 and 4.6 -> 6.x PASS; 5.x -> 3.3 13 of 14; identity and purge into a target) | The 5.x -> 3.3 pair's missing page is a 500 from the 3.3 project's own theme; no purge round trip against a 2.5 target (no tags on its private pages). |

## C. Headers and trust

| Req | Status | Code | Tests | Proof | Gap or note |
|---|---|---|---|---|---|
| R12 Trusted headers | Partial | `Proxy\Header\ForwardedHeaders` (strip-set, append, RFC 7239) | `ForwardedHeadersTest` (spoofing, trusted hops, RFC 7239 examples) | | Not yet checked against a 6.0.15 target with the platform in `TrustedProxies[]`. |
| R13 Correlation ids | Partial | `ProxyKernel::newCorrelationId()`, `x-request-id` to upstreams, error page, log line | `ProxyKernelTest`, conformance rule "correlation id" | `e2e/conformance-*.json` | Purge calls and webhooks do not exist yet (R23, R24), so the id cannot reach them. |

## D. Identity

| Req | Status | Code | Tests | Proof | Gap or note |
|---|---|---|---|---|---|
| R14 No shared sessions | Partial | `NativeSessionSwitch`, platform cookies never forwarded | `NativeSessionSwitchTest`, `ProxyKernelTest::testForwardsSignedIdentityAndOnlyUpstreamCookies` | Drupal session gate in `wp0/README.md` | Login, logout and role changes not yet run end to end for every profile. |
| R15 Signed identity assertion | Met | `Identity\AssertionSigner`, `AssertionVerifier`, `KeyRing`, nonce store; companions in every bridge | `AssertionTest` (expiry, replay, audience, wrong key, rotation, TTL at most 30 s) | `e2e/proxied-laravel-apply-system.md` (identity verified) | Rotation under load not measured. |
| R16 OAuth 2.0 with PKCE | Partial | `kernel:add --identity=oauth` registers a public PKCE client in Exponential (`Identity\OAuth\ClientRegistration`), `Identity\OAuth\Pkce`, `Identity\OAuth\ServerMetadata` | `OAuthTest`, `CommandsTest::testKernelAddWithOAuthIdentityRegistersAPublicClient` | `e2e/wp17-oauth.md` (PHP, Python and Ruby libraries: login, refresh, rotation, reuse refused against a throwaway Exponential) | OpenID Connect is approved and being built in the Exponential kernel (owner decision 2026-12-21); the bridge side (`--identity=oidc`, discovery, doctor) is ready, its run planned in `e2e/wp17-oauth.md`. Token errors are text/html, not RFC 6749 JSON. |
| R17 User links and role map | Partial | companions link users by the asserted id (WordPress, Laravel, Drupal, Joomla) | bridge `CompanionTest`s | | No `kernel:sync-users`, no golden file, no traffic-capture check. |

## E. Rewriting, cookies, CSRF

| Req | Status | Code | Tests | Proof | Gap or note |
|---|---|---|---|---|---|
| R18 Base URL, redirects, assets | Partial | `Proxy\ResponseMapper` (Location, Content-Location, Refresh), `public_base_url`, `upstream_base_urls` | `ProxyKernelTest::testMapperRewritesRefreshAndRelativeLocation`, conformance "no internal redirects" | `e2e/conformance-runs.md` | Profiles' `asset_prefixes` are in the schema but not applied by the mapper yet. |
| R19 Body rewriting opt-in | Partial | none: responses are passed through unchanged | conformance runs | | The default (no rewriting) holds; the opt-in per-route rewriting and `kernel:status` do not exist. |
| R20 Cookie isolation | Met | `ResponseMapper` cookie scoping and optional prefixes, `ProxyKernel` platform-cookie list | `ProxyKernelTest`, conformance "cookie scoped" | `e2e/conformance-joomla.json` | |
| R21 CSRF preservation | Met | bodies and headers other than trust headers pass unchanged; `conformance.csrf` probe in `ConformanceRunner` | `ProfileTest::testCsrfProbeAcceptsTheTokenAndRefusesItsAbsence` | `e2e/conformance-joomla-csrf.json`, `e2e/partials-closed.md` | WordPress, Drupal and Laravel have no CSRF-protected anonymous form in a default install; their profiles carry no probe. |

## F. Cache

| Req | Status | Code | Tests | Proof | Gap or note |
|---|---|---|---|---|---|
| R22 Tag ingestion | Met | `ResponseMapper` (collect and namespace), `EventListener\CacheTagListener` (FOSHttpCache tagger or the platform tag header, limits) | `CacheTagListenerTest`, `ProxyKernelTest` | `e2e/partials-closed.md` | |
| R23 One purge | Partial | `Cache\PurgeDispatcher` with the platform, Varnish (xkey), Velocity (by URL) and Cloudflare (by tag or URL) layers, `Cache\TagUrlIndex`, `exponential:kernel:cache:purge` | `PurgeTest` | `e2e/wp18-purge-and-events.md` (real Varnish and real Velocity: HIT to MISS; Cloudflare at the API level, by decision) | The platform cache's own MISS not checked. |
| R24 Upstream-driven invalidation | Met | `Webhook\CloudEventVerifier` (HMAC, 300 s, replay store), `Webhook\WebhookListener` (`/_exp_mkb/events/<instance>`, tags namespaced to the instance) | `WebhookTest` | `e2e/wp18-purge-and-events.md` (real project: 401, 202 in 28 ms with Varnish MISS, 409) | |

## G. Shared layer

| Req | Status | Code | Tests | Proof | Gap or note |
|---|---|---|---|---|---|
| R25 Content summaries hub | Met | `Hub\Summary`, `Hub\SummaryStore` (`exp_mkb_summary`), CloudEvents `summary.upsert`/`.delete` in `Webhook\WebhookListener`, `Hub\FeedImporter` (Atom, JSON Feed), `exponential:kernel:hub`, REST and GraphQL in `Hub\HubListener`, `Resources/hub/openapi.json`, `Resources/hub/schema.graphql` | `HubTest` | `e2e/wp19-shared-layer.md`, `e2e/wp19-hub_check.json` (queryable 0.08 s after the event; delete removes it) | |
| R26 Unified search | Met | `GET /_exp_mkb/search`, `Hub\PlatformSearchInterface`, `Hub\PlatformContentSearch` (full text, run as the reader) | `HubTest::testFiltersAndSearch` | `e2e/wp19-search_check.json` (platform and blog results in one list) | Ranking is by date, not relevance. |
| R27 Unified menus | Met | `Hub\MenuProvider`, `menu.json`, `menu.html` tagged `exp-mkb:menu` | `HubTest::testMenuContract` | `e2e/wp19-hub_check.json` (fragment served with the tag) | The menu comes from configuration, not from the content tree. |
| R28 Permissions | Met | `Hub\Visibility` (role map), `Hub\PlatformRoles` (content roles as `ROLE_EXP_<IDENTIFIER>`) | `HubTest::testVisibilityByRole`, `testPlatformRolesBecomeRoleNames` | `e2e/wp19-visibility_check.json` (anonymous, member, editor, administrator each see the expected set, real logins) | |

## H. Profiles

| Req | Status | Code | Tests | Proof | Gap or note |
|---|---|---|---|---|---|
| R29 Versioned profile packages | Met | profile repositories (wordpress, laravel, drupal, joomla, generic), `Profile\ProfileLoader`, schema 1; every bridge requires its profile | `ProfileTest`, each profile's `bin/validate-profile` in CI | | Doctor warns outside the matrix; `kernel:add` refuses removed or unlisted versions. |
| R30 Weekly conformance CI | Partial | each profile's `weekly.yml` (`bin/check-upstream`, deduplicated issue) | profile CI | issue for WordPress 7.2 opened by the weekly job | The weekly job checks releases, not a live conformance run; no README badge. |
| R31 Generic upstream profile | Met | profile `generic`, proxy-only matrix row, HTTP transport | `Integration\GenericProfileConformanceTest` with `Fixtures/generic-app.php` | `e2e/partials-closed.md` | |
| R32 Profile lifecycle | Met | `Profile::lifecycle()`, doctor and `kernel:add` | `ProfileTest`, `CommandsTest::testKernelAddFollowsTheProfileLifecycle`, `DoctorChecksTest` | | |

## I. Failure

| Req | Status | Code | Tests | Proof | Gap or note |
|---|---|---|---|---|---|
| R33 Containment | Met | per-target timeouts, `Proxy\CircuitBreaker`, `ErrorPageFactory`, lazy per-instance configuration | `ProxyKernelTest::testBreakerOpensAndRefuses`, `testFailingTargetGivesBrandedPageAndLogLineWithSameId`, `ExtensionTest::testABrokenSecretFailsOnlyItsInstance`, FastCGI and HTTP timeout tests | | |

## J. Scope and standards

| Req | Status | Code | Tests | Proof | Gap or note |
|---|---|---|---|---|---|
| R34 PHP frameworks in scope | Partial | bridges and profiles for WordPress, Laravel, Drupal, Joomla, with passing conformance | bridge suites, conformance | `e2e/conformance-runs.md` | Symfony app and CodeIgniter have matrix rows and gates but no bridge or profile; the Exponential target profile is missing (R11). |
| R35 Non-PHP stacks | Met | matrix rows `plone`, `wsgi`, `asgi`, `rack` (proxy only); reference profiles in the generic package (`standards/`) | fixtures `tests/Fixtures/standards/` | `e2e/wp25-non-php-standards.md` (WSGI, ASGI, Rack, a real Plone 6 site: PASS) | |
| R36 Opt-in only | Met | nothing in the platform requires the bundle; `Doctor\PrincipleCheck`; principle gate in this bundle's and every bridge's CI | `DoctorChecksTest` | | The gate in the platform repositories' own CI is the platform's to add (not touched here). |

## Beyond the requirements

| Area | Status | Proof |
|---|---|---|
| Five lines (2.5, 3.3, 4.6, 5.x, 6.x), bundle and four bridges | all branches green on the throwaway test host; bundle CI green on GitHub | |
| Static analysis | PHPStan level 8 clean on every branch of every repository | `phpstan.neon.dist` |
| Coding standard | Symfony rules, clean on every branch | `.php-cs-fixer.dist.php` |
| kernel:remove | keep data by default; purge backed up first, undone on failure; bridge steps | `e2e/kernel-remove.md` |
| Widened versions | WordPress 7 and Drupal 12 supported (decision 11 widened 2026-12-21) | `e2e/prepared-versions.md`, `decisions.md` |
| Bridge CI on GitHub | checks out the public bundle and profiles, no token | |

## What a clean, feature-complete drop still needs

1. **Decisions:** all taken on 2026-12-21 (`decisions.md`); the first release waits.
2. **Not built (Gap):** none.
3. **Not proven (Partial):** R05, R11, R12, R13, R14, R16, R17 to R19, R23, R30, R34.
