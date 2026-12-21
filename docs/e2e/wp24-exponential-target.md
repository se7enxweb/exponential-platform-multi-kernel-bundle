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

## What R11 still needs

- The other three pairs of the AC (6.x -> 2.5, 4.6 -> 6.x, 5.x -> 3.3): throwaway installs of
  those lines on a throwaway test host, and CI pair tests.
- Cache purge for an Exponential target: the throwaway target sends no cache tags in its default
  configuration (`Cache-Control` only), so the purge part of the pair is not shown yet.
- Identity by assertion or OAuth from the platform into the target (here the visitor signs in to
  the target itself).

R11 moves from not built to partial.
