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
is never loaded by the legacy kernel in a web request.

**Non-web files (default on, pending owner confirmation).** The scanner now skips, per kernel, the
files that never load in a web request (`Scanner\NonWebFiles`; config
`exponential_multi_kernel.scanner.skip_non_web_files: true`, `mkb-scan --all-files` to include them):

| Kernel | Skipped |
|---|---|
| legacy | `bin/*`, `update/*`, `kernel/private/classes/commands/*`, `ezpm.php`, `runcronjobs.php` (554 files) |
| wordpress | `wp-admin/includes/noop.php`, `wp-admin/load-scripts.php`, `wp-admin/load-styles.php` (3 files) |
| drupal | `scripts/*`, `core/scripts/*` (5 files) |
| codeigniter | `spark` |

With the list, legacy + Laravel has no clash; every other result is unchanged
(`results/pairs-web-files.txt`; the earlier run is `results/pairs-all-files.txt`). WordPress + Laravel
still clashes, on `__()` in `wp-includes/l10n.php`.

**Scanning whole vendor trees is not meaningful for in-process pairs.** An in-process kernel lives in
the platform's Composer project, where Composer keeps one copy of each package, so only the
kernel's own code is compared. Two cases need a profile rule rather than a scan: DXP 6.x + the full
Laravel vendor reports 1,524 "fatal" classes that are the same Composer packages, and CodeIgniter
ships its own copy of `psr/log` under `ThirdParty/` (8 classes), which its autoloader only uses when
the class is not loaded yet. Open: a per-profile "bundled third-party, autoload only" list.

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

## 4b. Runtime gates (2026-12-20, second session)

Raw: `results/gates/`. Scripts: `spike/wp0/laravel13-on-6x/`, `spike/wp0/symfony8-on-6x/`,
`spike/wp0/drupal11-session-on-5x/`.

**Laravel 13 on 6.x, in-process: PASSED (11/11).** `laravel/framework` 13.48.0 added to the DXP 6.x
project (Synergy 8.2.5, 27 packages, no second Symfony). The DXP kernel booted, then a Laravel 13
app (its own `bootstrap/app.php`, routes and storage) served requests in the same process inside the
`StateGuard`: 83 ms for the first request, 3.6 ms for the second on the same app; Laravel's own
`XSRF-TOKEN` and `laravel_session` cookies; `__()` resolved to Laravel's helper; a Laravel exception
stayed a Laravel 500; the platform state fingerprint was identical after every request; the DXP
kernel stayed usable. For the bridge: Laravel's env (APP_KEY, APP_ENV ...) must only be set inside
the guard, since the platform uses the same names, and Laravel's exception bootstrapper registers a
shutdown function that would also handle the platform's fatals, so the bridge calls
`HandleExceptions::flushState()` after each request.

**Symfony 8 app on 6.x, in-process: PASSED (10/10).** A separate Symfony 8 application kernel
(MicroKernelTrait, its own routes, container and session name) next to the DXP kernel: 200 in
23 ms warm, 1.3 ms for the second request; separate compiled container classes; the same Synergy
classes; app 404s stay the app's; a reset (shutdown and boot) gives a fresh container. Rule found:
every operation on the foreign kernel, its shutdown included, must run inside the guard; a
shutdown outside it changed the platform's `$_SESSION`.

**Drupal 11 session on 5.x: PASSED with the session switch (9/9); FAILS without it (4/9).** Drupal
11.5.1 in a Composer project switched to Synergy 7.4.29 (the 5.x Symfony), installed with drush on
MariaDB, run under a web SAPI (Drupal never starts a session on the command line), next to a
platform session opened by Synergy's `NativeSessionStorage`.
- Without isolation Drupal takes over the platform's native session: it writes its data into the
  platform session (`eZSESSID`), closes it, and stores nothing in its own `sessions` table. This
  breaks MKB-R14.
- With the bundle's new `Runtime\NativeSessionSwitch` (close the platform session, let Drupal open
  `SESS<hash>`, close it, reopen the platform session with the same id and save handler) Drupal
  stores its session in its own table under its own name and id, and the platform session keeps
  its id and data untouched.
So the gate passes for in-process Drupal 11 on 5.x, on the condition that the Drupal bridge always
runs Drupal inside the session switch.

## 4c. Findings from `kernel:add wordpress` in the DXP 6.x install

- **Composer scripts.** `composer require` in a DXP project runs the project's `auto-scripts`
  (yarn, asset builds). On the build host yarn was missing, the require failed after Composer had
  already written `composer.json`, and the first rollback left the requirement behind. Composer
  steps now run with `--no-scripts` and restore `composer.json` and `composer.lock` (and reinstall)
  when they fail (`System\ComposerSnapshot`).
- **A proxied kernel must never be in the platform's Composer project.** With Laravel 13 installed
  in the DXP project (for the Laravel gate), the in-process WordPress at `/blog` died with "Cannot
  redeclare function __()": Laravel's helpers are a Composer "files" autoload, loaded on every
  request whether Laravel is used or not, and they win the race against WordPress's own `__()`.
  The scanner's "shadow" for `__()` is therefore a fatal in practice. Consequences: the Laravel
  bridge installs a proxied Laravel with `composer create-project` (its own vendor/), and an
  in-process Laravel never shares a project with an in-process WordPress.
- **Containment works per instance.** With the `news` instance registered but its key file env
  variable unset, `/news` answered the branded 500 and `/blog` stayed 200; with the key set and no
  pool running, `/news` answered the branded 502. One broken instance never took the others down.
- The generated PHP-FPM pool passed `php-fpm -t`, the generated `wp-config.php` passed `php -l`, and
  `kernel:list` showed the new instance as `proxy (second-instance)`.

## 4d. Hop timing, internal HTTP (MKB-R05)

`spike/wp0/http-bench.php`, the bundle's `HttpTransport`, loopback, 500 sequential requests to a
static nginx answer: keep-alive **p50 0.06 ms, p95 0.08 ms**; without keep-alive p50 0.15 ms,
p95 0.22 ms. To a PHP built-in server script without keep-alive: p50 0.24 ms, p95 0.29 ms. Target
(p95 <= 25 ms): met with a wide margin. Across the WireGuard mesh it still has to be measured.

## 4e. Session 3: the 5.x line, Joomla and bundled libraries

**5.x gates** (a DXP 5.x skeleton install, Synergy 7.4.29, PHP 8.4; the bundle loaded from a checkout
because its 6.x branch needs Synergy 8; raw in `results/gates/*-on-5x.txt`):

| Gate | Result |
|---|---|
| Laravel 11.57.2 in-process | PASSED 11/11 (78 ms first request) |
| Laravel 12.77.0 in-process | PASSED 11/11 (78 ms) |
| Laravel 13.48.0 in-process | PASSED 11/11 (83 ms) |
| Symfony 7.4 app in-process | PASSED 10/10 (246 ms cold, 0.7 ms second request) |
| Drupal 11 session (session 2) | PASSED 9/9 with the session switch |

Finding: an app kernel's compiled container must not be shared between lines; the Symfony app's
`var/cache` built on 6.x broke on 5.x. Each instance keeps its cache under its own directory per
install, which `kernel:add` already does.

**Joomla (proxy profile).** Joomla is not a Composer package; the 5.4.12 and 6.2.2 full packages
were downloaded from the Joomla releases. Joomla 6.2.2 was installed with its CLI installer on
MariaDB and served from its own PHP-FPM 8.4 pool through the bundle's FastCGI transport: front page
**200** (p50 132 ms, Joomla's own render time), administrator **200**. Joomla has three front
controllers (site, `administrator/`, `api/`), so the FastCGI transport now takes more front
controllers by path prefix (`transport.scripts`).

Joomla in-process is not proven: Joomla ships its own Composer tree (`libraries/vendor`, 89
packages, 21 Symfony 7.4 packages) with its own autoloader. Against DXP 5.x the scanner finds no
fatal, 884 bundled classes (the platform's copies would load, so Joomla would run on the
platform's library versions) and 2 shadowed constants. **Joomla stays proxy** on every line until a
runtime gate passes; the 5.x cell remains IP\* in name only.

**Bundled-library rule.** `Scanner\BundledLibraries` lists third-party copies a kernel loads only
through its own, later autoloader (CodeIgniter `ThirdParty/`, Joomla `libraries/vendor/`). Classes
there that the platform also has are "bundled": no fatal, the platform's copy wins, a version
check for `kernel:doctor` rather than a clash. Functions and constants count as bundled only where
the tree's own Composer autoloader does not load their file eagerly (`composer/autoload_files.php`).
WordPress's bundled libraries are not on the list: WordPress loads them with `require_once`.
With the rule, DXP 6.x + CodeIgniter goes from 8 "fatal" to 8 bundled (CodeIgniter's `psr/log` copy).

Scanner fixes from these runs: `use function` / `use const` imports are no longer read as
declarations, and fully qualified guards (`\function_exists(...)`, `\defined(...)`) are recognised.

**Bundle on the 5.x line.** Branch `5.x` of the bundle (Symfony ^7.4, PHP 8.3+) passes the full
suite (210 tests) on PHP 8.3 with Symfony 7.4, unchanged from 6.x apart from its constraints and the
default line, and installs into the DXP 5.x project next to Synergy 7.4.29 (no second Symfony). Its
console commands run in the DXP 5.x console; `kernel:add` there reports Laravel 13, Drupal 11 and
Joomla 6 as "proxy until the gate is set", since the passed gates are not yet in the default
configuration (owner decision).

## 4f. Session 4: run passthrough, bundled versions, Joomla bridge

- **WordPress in-process on 5.x**: the WordPress bridge's 5.x branch served `/blog/` at 200 inside the
  DXP 5.x kernel (Synergy 7.4.29).
- **`exponential:kernel:run`** works against real kernels: `kernel:run blog -- option get blogname`
  through wp-cli in the DXP 6.x and 5.x consoles, artisan through the generated shim on Laravel 13,
  `drush status` on Drupal 11.5.1, Joomla's `cli/joomla.php`. `wp plugin install` is refused (exit 2).
- **Bundled versions** (`kernel:doctor`): Joomla 6.2.2's own vendor tree against DXP 5.x has six
  libraries on another major: lcobucci/jwt 4.3 vs 5.7, psr/link 1.1 vs 2.0, symfony/uid, validator,
  web-link and yaml 6.4 vs 7.4. That settles Joomla as proxy only.
- **Joomla companion plugin** on a real Joomla 6.2.2 behind its pool: a signed identity for an
  administrator opens the administrator dashboard; the same assertion replayed gets the login form.

- **Bundle branch 4.x (DXP 4.6).** Made from 5.x with Rector's downgrade to PHP 7.4 plus a few
  Symfony 5.4 fixes; all 217 tests pass on PHP 7.4 with Symfony 5.4 and PHP 8.5, CI green on PHP 7.4,
  8.1 and 8.3. Installed into a DXP 4.6 skeleton next to Synergy 5.4: `kernel:add wordpress` plans
  in-process, Laravel 13 proxy (Synergy 5.4), `kernel:doctor` clean.

## 4g. Session 5: the 4.6, 3.3 and 2.5 lines

- **WordPress in-process on 4.6**: the WordPress bridge's `4.x` branch (PHP 7.4 syntax, Symfony 5.4)
  served `/blog/` at 200 inside the DXP 4.6 install, and `kernel:run blog -- option get blogname`
  worked there. WordPress in-process is now proven on 4.6, 5.x and 6.x.
- **Bundle `3.x`** (DXP 3.3, Synergy 5.4, PHP 8.0+) inside an Exponential Platform Legacy 3.3 project
  (DXP 3.3.44.2, Synergy 5.4.61): `kernel:add` dry runs (WordPress in-process, Drupal 10 proxy-only)
  and `kernel:doctor` clean.
- **Bundle `2.x`** (DXP 2.5, Synergy 3.4, no Flex) inside an Exponential Platform Legacy 2.5 project
  (ezpublish-kernel 7.5.44, Synergy 3.4.62): registered with `bin/mkb-install`, then the same
  commands ran in the 2.5 console (WordPress in-process; Laravel 13 and CodeIgniter proxy).
- Legacy projects installed with Composer scripts and plugins off need the legacy kernel reinstalled
  with plugins on (it then lands in `ezpublish_legacy/`) and `parameters.yml` on 2.5; that is the
  test installs, not the bundle.

## 4h. Session 6: WordPress on every line, legacy in the chain, older-line dry runs

- **WordPress in-process on every line.** The WordPress bridge's `3.x` and `2.x` branches served
  `/blog/` at 200 inside the 3.3 legacy project (Synergy 5.4.61) and the 2.5 legacy project
  (AppKernel, Synergy 3.4.62, registered with `bin/mkb-install`); `kernel:run blog -- option get
  blogname` worked on both. With 4.6, 5.x and 6.x from earlier sessions, the WordPress row of the
  matrix is proven on 2.5, 3.3, 4.6, 5.x and 6.x.
- **Legacy in the chain (decision 15).** In both legacy projects the adapter found the legacy
  bridge's `ezpublish_legacy.kernel`: `kernel:list` shows the instance `legacy` (in-process, legacy
  bridge, last), `route:list` shows the legacy fallback (`_ezpublishLegacyRoute`, priority -255)
  after every multi-kernel route. The legacy bridge is unchanged.
- **Default pool PHP.** `kernel:add` gives a proxied instance the lowest installed PHP its kernel
  supports (8.3 for Laravel 13, Drupal 11 and Joomla 6 on the build host) unless `--pool-php` is given.
- **Laravel 13 and Drupal 11 `kernel:add` dry runs on 4.6, 3.3 and 2.5**: proxy (Synergy 5.4 / 3.4 do
  not fit), own Composer project, pool with PHP 8.3, companion, keys and settings files; on 2.5 the
  configuration lands in `app/config/exponential_multi_kernel.yml`.
- Composer's advisory block stays on everywhere. The `2.x` branches carry the 2.5 projects'
  documented fork-evidence list (`config.policy.advisories.ignore-id` / `config.audit.ignore`, 171
  entries, each naming the 7x fork release with the fix) and resolve Synergy 3.4.62 with the block on.

## 5. Matrix changes proposed by WP0

| Cell | Plan | WP0 |
|---|---|---|
| CodeIgniter 4 on 2.5 | IP if PHP >= 8.1 | PX (no supported release resolves); now in the matrix as proxy-only |
| Drupal 10, all lines | PX | PX confirmed (3.3/4.6 only resolve to a 2022 pre-release); now marked proxy-only |
| Laravel 13 on 6.x | IP\* | **IP**: resolution and runtime gate passed |
| Laravel 11/12/13 on 5.x | IP\* | **IP**: resolution and runtime gates passed (session 3) |
| Drupal 11 on 5.x | IP\* | **IP with the session switch**: resolution and session gate passed |
| Symfony app 8 on 6.x | IP\* | **IP**: resolution and runtime gate passed |
| Symfony app 7 on 5.x | IP\* | **IP**: resolution and runtime gate passed (session 3) |
| Joomla 6 on 5.x | IP\* | **PX**: proxy works (200, identity verified); its own vendor tree has six libraries on other majors |

## 6. Still open in WP0

1. WordPress in-process on 2.5, 3.3, 4.6 and 5.x (the bridge has only a 6.x branch so far).
2. Runtime gates still open: Laravel and Symfony 7 apps on 5.x, Joomla. The gates passed so far are
   not yet set in the bundle's default `gates:` configuration; that waits for the owner.
3. Internal HTTP transport timing (MKB-R05: p95 <= 25 ms).
4. Velocity and FrankenPHP worker mode: proxy only until a proven `reset()`.
