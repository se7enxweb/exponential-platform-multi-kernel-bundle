# The last three partials closed (2026-12-21)

R11, R14 and R34 move from Partial to Met. Every run was on a throwaway test host (a DXP 6.x
project served by PHP's built-in server with the platform's own HTTP cache in front, PHP-FPM pools
for the proxied applications); the records are JSON files next to this document.

## MKB-R14 No shared sessions: met

The companions now apply the instance's mapped roles (identity `role_map`, MKB-R17) to their own
users, and nothing else. Each run (`r14-companion-roles.json`): anonymous; signed in on the platform;
a role added on the platform; removed again; signed out. The upstream's own record of the user is
read after each step, and no platform cookie ever reaches the upstream.

| Upstream | How the roles land | Result |
|---|---|---|
| WordPress 6 | known WordPress roles, set with `set_role`/`add_role` | pass |
| Joomla 5 | user groups matched by title, set with `UserHelper::setUserGroups` | pass |
| Drupal 11 | role ids (not anonymous or authenticated) set and saved; a request with an assertion is never served from the page cache (`DenyAssertedRequests`) | pass |
| Laravel 13 | the request attribute `exp_mkb_roles`; Spatie's `syncRoles` when installed, else an `exp_mkb_roles` column | pass |
| Symfony app 8 (new bridge) | signed in for the request only, the mapped roles as `ROLE_<NAME>` on top of its own | pass |
| CodeIgniter 4.7 (new bridge) | `VerifyExponentialIdentity::claims()`; Shield groups when Shield is installed | pass |

`EXP_MKB_APPLY_ROLES=0` turns role application off in every companion. The WordPress, Drupal,
Joomla and Laravel changes are on every bridge branch (2.x to 6.x) and green there.

## MKB-R34 PHP frameworks in scope: met

Two new bridges and two new profiles, public and on Packagist as development versions, branches like
the others (bridges 2.x to 6.x, profiles 1.x):

- `se7enxweb/exponential-platform-symfony-app-bridge`, `se7enxweb/exponential-platform-multi-kernel-profile-symfony-app`
- `se7enxweb/exponential-platform-codeigniter-bridge`, `se7enxweb/exponential-platform-multi-kernel-profile-codeigniter`

On DXP 6.x (`r34-symfony-app-codeigniter.json`):

- **In-process.** `kernel:add symfony-app` creates a micro-kernel application in its own namespace
  (never `App`), sharing the platform's Symfony; `/sapp/` answers 200, a missing page 404,
  `kernel:run sapp -- debug:router` lists its routes. `kernel:add codeigniter` requires
  `codeigniter4/framework` through its Composer step and copies the framework's application starter;
  the application runs on CodeIgniter's own worker mode (booted once, reset after every request);
  `/ciin/` 200, a missing page 404 (the application's own error view), `kernel:run ciin -- routes`.
- **Proxied.** `kernel:add ... --mode=proxy` creates the project (`symfony/skeleton`,
  `codeigniter4/appstarter`), the companion, the pool file and the keys. Conformance: **PASS** for
  both profiles (health route or front page, missing page stays a 404, correlation ids, no hop-by-hop
  headers, p95 57 ms and 37 ms). Live identity with mapped roles: pass (above).
- **Remove and add again.** `kernel:remove --purge` moved configuration, pool file, keys and the
  application into the backup; `kernel:add` built both again.

Findings fixed on the way: a fresh `symfony/skeleton` has no route at all in production, so
`kernel:add` writes a health route `/up` (also the profile's probe); CodeIgniter refuses a `baseURL`
without scheme and host, so it is only set from an absolute public base URL; CodeIgniter leaves 404s
to its exception handler, which sends headers itself, so in-process its error view is rendered by
the kernel; request headers reach an in-process CodeIgniter as server variables.

**Matrix change:** CodeIgniter is proxied on 3.3 and 4.6 as well. 4.4.8 is the newest release
next to Synergy 5.4 there (WP0), and in-process needs the worker mode that came with 4.7.

## MKB-R11 Exponential as targets: met

The open item was a purge round trip against a 2.5 target (`r11-purge-2.5-target.json`). A 2.5
target answered every anonymous page private because it ran its own internal HttpCache (AppCache),
which keeps the tags to itself: behind the platform it must not, the platform is its cache. Without
it, its content views are public and tagged (`ez-all content-1 location-2 ...`). Then, through the
DXP 6.x host:

1. the target's front page is stored by the platform's cache (miss, store; then fresh);
2. a signed CloudEvent for a tag the page does not carry: 202, the page stays stored;
3. a signed CloudEvent for `location-2`, as the target's publish hook sends it: 202, the next request
   is a miss and stores the page again;
4. `exponential:kernel:cache:purge platform25 --tag=content-1`: the same.

Check: `spike/wp24/target_purge_round_trip.py`. The Varnish layer was not part of this run (it is
proven in `wp18-purge-and-events.md`).

Found on the way, in the 2.5 line's theme: a container with children answered 500, because the
container template read each child as a Location while `ez_location_children` returns hashes. Fix:
se7enxweb/exponential-platform-legacy#73 (master, the 2.5 line).

With these three, all 36 requirements are met.
