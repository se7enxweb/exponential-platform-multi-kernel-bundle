# WP25: non-PHP stacks by standards only (MKB-R35), started 2026-12-21

Non-PHP upstreams are proxy-only and reached only through standards (HTTP, RFC 7239, OAuth 2.0,
cookies, cache tags). Nothing language-specific runs in the platform.

## Reference profiles

In the generic profile package, `standards/` (validated in its CI): `wsgi.yaml` (PEP 3333),
`asgi.yaml` (ASGI 3.0), `rack.yaml` (Rack 3), `plone.yaml` (Plone on WSGI/Zope). HTTP transport,
OAuth identity, path-scoped cookies, front-page and redirect probes on top of the bridge's rules.

## Fixture applications and runs

`tests/Fixtures/standards/`: the same small application three times, `wsgi_app.py` (the standard
library's wsgiref server), `asgi_app.py` (uvicorn 0.39) and `config.ru` (rackup 2.3, WEBrick
1.9, Rack 3.2), each with a front page that sets a cookie and a cache tag, a redirect and 404 for
the rest. `spike/wp25/standards_conformance.php` starts each in its own server and runs its
reference profile's suite through `ProxyKernel` and the HTTP transport, mounted at `/app`:

| Stack | Result | Checks | p95 (20 requests) |
|---|---|---|---|
| WSGI | PASS | 12 | 1.3 ms |
| ASGI | PASS | 12 | 1.3 ms |
| Rack | PASS | 12 | 92 ms |

Report: `wp25-standards.json`. The generic profile's own suite already passes against the PHP
fixture (`GenericProfileConformanceTest`).

## What R35 still needs

- Plone: the profile exists, but no Plone site was installed and run against it (a full Plone
  install is a larger throwaway than this session's).

R35 moves from not built to partial.

## Plone 6 (2026-12-21)

A throwaway Plone 6.1 backend (the official `plone/plone-backend` image, Classic UI, site id
`Plone`) proxied by the DXP 6.x project for the host `plone.local`, checked with the Plone
reference profile (`standards/plone.yaml`, now probing a real site): PASS, 14 of 14, p95 74.0 ms
over 20 requests (`conformance-plone.json`). The anonymous redirect to Plone's login arrives
rewritten to the public host.

