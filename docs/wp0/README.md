# WP0: proofs and gates (first results, 2026-12-20)

What runs in-process on each platform line, what has to be proxied, and what the first prototypes
measured. All runs were made on a build host, never on a serving node. Raw output is in
`results/`; the scripts are in `spike/wp0/`.

## 1. Composer resolution: can the foreign framework live in the platform's project?

`spike/wp0/resolve-probe.php` writes a throwaway project per cell: the line's DXP metapackage
(which brings Synergy, the platform's one copy of `symfony/*`), the foreign package and the line's
PHP, then runs `composer update --dry-run`. Nothing is installed. Raw: `results/resolve.jsonl`.

| Kernel | 2.5 (Synergy 3.4) | 3.3 (5.4) | 4.6 (5.4) | 5.x (7.4) | 6.x (8.2) |
|---|---|---|---|---|---|
| WordPress 6 (6.9.12) | yes | yes | yes | yes | yes |
| Laravel 11 | no | no | no | **yes** (11.57.2) | no |
| Laravel 12 | no | no | no | **yes** (12.77.0) | no |
| Laravel 13 | no | no | no | **yes** (13.48.0) | **yes** (13.48.0) |
| Drupal 10 | no | only 10.0.0-alpha1 (1) | only 10.0.0-alpha1 (1) | no | no |
| Drupal 11 | no | no | no | **yes** (11.5.1) | no |
| Symfony app 6.4 | no | no | no | no | no |
| Symfony app 7.x | no | no | no | **yes** | no |
| Symfony app 8 | no | no | no | no | **yes** |
| CodeIgniter 4 | only 4.0.0-alpha.3 (2) | yes (4.4.8) | yes (4.4.8) | yes (4.7.7) | yes (4.7.7) |

(1) A pre-release long out of support; every supported Drupal 10 needs Symfony 6.4. The cell stays PX.
(2) A pre-release; no supported CodeIgniter 4 resolves on 2.5 with PHP 8.1. The cell becomes PX
(the matrix said "IP if PHP >= 8.1").

Every cell the compatibility matrix marks IP or IP\* resolves, and every PX cell fails to resolve,
except the two pre-release artefacts above. Joomla was not probed: the Joomla CMS is not
installable as a Composer package, so the Joomla 6 cell on 5.x stays PX until a probe exists.

**Gate state after resolution only** (the runtime half of each gate is still open):

| Gate | Resolution | Still to prove |
|---|---|---|
| laravel-shared-deps | passes: 11/12/13 on 5.x, 13 on 6.x (monolog 3, carbon 3, guzzle 7/8, twig 3) | boot and a request in-process; global helper clashes (section 2) |
| drupal-session | passes: Drupal 11.5 on 5.x | Drupal's own native session next to the platform session |
| symfony-app-bundles | passes: 7.x on 5.x, 8 on 6.x | no bundle class at two versions; kernel reset |
| joomla-global-state | not probed | everything |

## 2. Collision scans

`bin/mkb-scan` (the bundle's `TreeScanner` and `CollisionScanner`) extracted every global function,
class and constant with the tokenizer only, and compared the pairs of the plan. Raw:
`results/pairs.txt`, `results/collisions-*.json`.

| Trees | Files | Functions | Classes | Constants |
|---|---|---|---|---|
| DXP 6.x install (vendor + src) | 17,103 | 275 | 14,923 | 270 |
| WordPress 6.9.12 core | 1,289 | 4,244 | 673 | 692 |
| Exponential legacy kernel (6.0) | 3,847 | 421 | 3,031 | 45 |
| Laravel 13 framework | 1,685 | 116 | 1,666 | 1 |
| Drupal 11 core | 5,275 | 640 | 4,917 | 66 |
| CodeIgniter 4 system | 577 | 176 | 516 | 19 |

A full DXP 6.x vendor tree scans in 23 s; WordPress in 4 s.

| Older + newer | Result | Clash |
|---|---|---|
| legacy + WordPress | **no clash** (2 benign polyfills) | |
| DXP 6.x + WordPress | **no clash** (11 benign polyfills: `str_contains`, `array_find`, `mb_substr` ...) | |
| DXP 6.x + legacy | no clash (baseline: the legacy bridge today) | |
| legacy + Drupal 11 | no clash | |
| legacy + CodeIgniter | no clash | |
| WordPress + Drupal 11 | no clash | |
| WordPress + Laravel | **clash**: `__()` (unguarded in WordPress, guarded in Laravel: a silent shadow) | Laravel moves to proxy |
| WordPress + CodeIgniter | **clash**: `site_url()` | CodeIgniter moves to proxy |
| Drupal 11 + Laravel | **clash**: `base_path()` (new finding) | Laravel moves to proxy |
| legacy + Laravel | **clash**: `abort()` (new finding; declared only in the legacy CLI script `kernel/private/classes/commands/dfscleanup.php`) | Laravel moves to proxy (see below) |
| Laravel + CodeIgniter | no clash (17 benign) | |

The plan's expected clashes are confirmed (`__()`, `site_url()`). Two are new: `base_path()` and
`abort()`. The `abort()` case is a false positive at web runtime: the file is a CLI script that
is never loaded by the legacy kernel in a web request. The scanner needs a per-profile list of
files that never load at runtime (owner decision 3 below).

## 3. WordPress in-process on the 6.x line

- The bundle and the WordPress bridge were added to a fresh Exponential Platform DXP 6.x install
  (`exponential-platform-dxp-skeleton` 6.x, Synergy 8.2.5, PHP 8.4). Composer added exactly the two
  packages; `composer show` lists no second `symfony/*` (MKB-R02).
- `bin/console exponential:kernel:list`, `:route:match`, `:add --dry-run` and `:doctor` run inside
  the DXP console. Two fixes came out of it: the DXP console adds a global `--siteaccess` when a
  command starts, and Symfony's config normalizes `-` to `_` in instance and route names.
- `GET /blog/` through the DXP 6.x kernel: **200**, WordPress 6.9.12 front page with the test post,
  rendered in-process by `WordPressKernel` (`spike/wp0/dxp6/`). Warm: about 140 ms on the PHP
  built-in server; CLI cold first request about 1.15 s (container boot included).
- Bridge integration tests against real WordPress (PHP 8.4 and 8.5): front page in-process,
  `get_posts()` through `runInside()`, the platform state fingerprint identical before and after.
- Findings fixed in the bridge: WordPress runs `_wp_cron()` and other `shutdown` actions from a PHP
  shutdown function, after the platform has its state back; the bridge now runs them inside the
  guard and turns WP-Cron off (it belongs to a systemd timer). `wp_redirect()`/`wp_die()` are
  turned into exceptions instead of `exit`.

## 4. Proxy mode, FastCGI prototype

- The same WordPress behind its own PHP-FPM 8.4 pool (`pm=static`, 4 children, OPcache on, socket
  0600), reached from the DXP 6.x kernel through `ProxyKernel` + `FastCgiTransport` for requests to
  `wp0.local/blog`: **200**, same page. The companion mu-plugin verified the platform's signed
  identity (audience `blog-proxy`) and saw the same correlation id the visitor got in
  `x-request-id`. A forged `X-Exp-Kernel-Identity` and `X-Forwarded-For` sent by the client were
  stripped before the hop and never reached WordPress.
- Finding: PHP-FPM's `env[]` strips the double quotes of a JSON value, so the companion now also
  reads its keys from `EXP_MKB_KEYS_FILE` (a file readable only by the pool user), which also keeps
  the secret out of the process environment.
- **FastCGI hop cost** (`spike/wp0/fastcgi-bench.php`, the bundle's client, same host, Unix socket,
  500 sequential requests to a one-line script): **p50 0.37 ms, p95 1.48 ms, p99 2.18 ms**. Target
  MKB-R05 (p95 <= 10 ms same-host FastCGI): met with a wide margin.
- WordPress front page through FastCGI, 100 requests: p50 244 ms, p95 329 ms. This is WordPress's
  own render time on the build host (its database in a container), not the hop.

## 5. Matrix changes proposed by WP0

| Cell | Plan | WP0 |
|---|---|---|
| CodeIgniter 4 on 2.5 | IP if PHP >= 8.1 | PX (no supported release resolves) |
| Drupal 10, all lines | PX | PX confirmed (3.3/4.6 only resolve to a 2022 pre-release) |
| Laravel 11/12/13 on 5.x, 13 on 6.x | IP\* | resolution half passed; runtime half open |
| Drupal 11 on 5.x | IP\* | resolution passed; session half open |
| Symfony app 7 on 5.x, 8 on 6.x | IP\* | resolution passed; bundle and reset half open |
| Joomla 6 on 5.x | IP\* | not probed; PX until a probe exists |

## 6. Still open in WP0

1. WordPress in-process on 2.5, 3.3, 4.6 and 5.x (the bridge has only a 6.x branch so far).
2. Runtime gates: Laravel boot and request in-process on 5.x/6.x, the Drupal 11 session, Symfony
   app bundle sharing, Joomla.
3. Internal HTTP transport timing (MKB-R05: p95 <= 25 ms).
4. Velocity and FrankenPHP worker mode: proxy only until a proven `reset()`.
