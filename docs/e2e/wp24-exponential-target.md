# WP24: Exponential installations as targets (MKB-R11), started 2026-12-21

## Profile

`se7enxweb/exponential-platform-multi-kernel-profile-exponential` (private, branch `1.x`):
lines 2.5 to 6.x, HTTP transport, the target's own login (OAuth server or its login form),
`xkey` cache tags, probes for the front page, the login form and the OAuth metadata.

## Pair 1: DXP 6.x platform -> Legacy-only Exponential 6.0.15

The DXP 6.x test project on a throwaway test host proxies the throwaway Exponential (kernel `main`, SQLite) for the
host `legacy6015.local`, over HTTP, with `prefix_cookies: true`.

| Check | Result |
|---|---|
| Conformance with the Exponential profile | PASS, p95 62.3 ms over 20 requests (`conformance-exponential-6015.json`) |
| Routing: host route to the target, redirects rewritten to the public host | pass |
| Identity: signing in to the target through the platform; `/user/edit` shows the login form to an anonymous visitor and the account after signing in | pass |
| Cookies: the visitor holds `legacy6015_eZSESSID`, never mixed with the platform's own `eZSESSID` | pass |
| Error containment: target stopped, the platform answers 502 with its branded page and the correlation id; other routes keep serving | pass |

`spike/wp24/wp24_pair_check.py`, result in `wp24-pair-check.json`.

The pair found a real bug first: the target's session cookie has the platform's own name
(`eZSESSID`), which the proxy never sends upstream, so nobody could stay signed in to a proxied
Exponential. With `prefix_cookies`, the upstream's cookies now travel back unprefixed and alone
(`ProxyKernelTest::testPrefixedCookiesTravelBackUnprefixedAndAloneUpstream`).

## Pairs 2 to 4, platform identity and purge (2026-12-21)

Throwaway installs on a test host: DXP 2.5 (MariaDB), DXP 3.3 (MariaDB), DXP 6.x (SQLite), each
platform installed with its own installer; the hosts DXP 4.6, 5.x and 6.x run the bundle of their
branch. Targets are added with `exponential:kernel:add exponential --mode=proxy --host=...`, with
`prefix_cookies: true`, and checked with the new profile for platform targets
(`platform.yaml` in the `exponential` profile package: front page, the platform login form,
missing page).

| Pair | Conformance | Notes |
|---|---|---|
| 6.x -> 2.5 | PASS, 11 of 11, p95 4.1 ms (`conformance-pair-6x-to-25.json`) | the target's `eZSESSID` reaches the visitor as `platform25_eZSESSID` |
| 4.6 -> 6.x | PASS, 10 of 10, p95 75.3 ms (`conformance-pair-46-to-6x.json`) | the target's `X-Cache-Tags` arrive at the host as `platform6:<tag>` |
| 5.x -> 3.3 | 13 of 14, p95 97.5 ms (`conformance-pair-5x-to-33.json`) | the missing page is a 500 on the target itself: the 3.3 project's site error templates extend a layouts page layout that a fresh install does not have; the bridge passes it through as it is |

**Platform identity into a target** (`wp24-platform-identity-6x-to-25.json`,
`spike/wp24/platform_identity_check.py`): a visitor signed in to the DXP 6.x host opens a page of
the 2.5 target that needs a signed-in user and gets it (200); an anonymous visitor is sent to the
target's login (302 to `http://platform25.local/login`). The host asserts the reader
(`PlatformIdentityProvider`, reading the token from the session because the proxy runs before the
firewall); the target verifies it (`accept_identity`) and hands the token to its firewall through
the session for that one request, then restores the session (`AssertionLoginListener`).
`spike/wp24/target_assertion_probe.php` checks the target side alone: 302 without an assertion,
200 with one.

**Purge for a target** (`wp24-purge-46-platform6.json`): the 6.x target's tags (`ez-all`, `c1`,
`l2` ...) arrive at the 4.6 host namespaced (`platform6:l2`), and
`exponential:kernel:cache:purge platform6 --tag=l2 --tag=c1` reaches the host's platform layer
(2 tags, ok).

Findings fixed on the way: the proxy asserted every visitor as anonymous (the identity provider was
never wired); a target platform's firewall reset an asserted token, and ignored a session the
request did not bring; accepted keys from an env reference were read at compile time; upstream
`X-Cache-Tags` were not collected; the Joomla bridge's 6.x CI ran on the 5.x branch.

## What R11 still needs

- The 5.x -> 3.3 pair's missing page (a defect of the 3.3 project's site theme, not of the bridge).
- The 2.5 target sends no cache tags for anonymous pages in this setup (its responses are private),
  so a purge round trip against a 2.5 target is not shown.

R11 moved from not built to partial in session 11 and stays partial: three of four pairs pass, identity and purge into a target are shown.
