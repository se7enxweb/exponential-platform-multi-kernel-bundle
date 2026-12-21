# Exponential Platform Multi-Kernel Bridge (MKB)

[![CI](https://github.com/se7enxweb/exponential-platform-multi-kernel-bundle/actions/workflows/ci.yml/badge.svg?branch=6.x)](https://github.com/se7enxweb/exponential-platform-multi-kernel-bundle/actions/workflows/ci.yml) [![Live conformance](https://github.com/se7enxweb/exponential-platform-multi-kernel-bundle/actions/workflows/conformance.yml/badge.svg?branch=6.x)](https://github.com/se7enxweb/exponential-platform-multi-kernel-bundle/actions/workflows/conformance.yml)

Run WordPress, Laravel, Drupal, Joomla, Plone and any PHP, Python or Ruby app inside one Exponential Platform project (DXP 2.5 to 6.x): in-process or proxied, one router with legacy fallback, signed single sign-on, cookie isolation, one cache purge for every layer, console-first exponential:kernel:* commands.

`se7enxweb/exponential-platform-multi-kernel-bundle` lets an Exponential Platform DXP install run
other PHP kernels (WordPress, Laravel, Drupal, Symfony apps, Joomla, CodeIgniter), other Exponential
installs and any HTTP application next to it:

- **in-process** when the foreign kernel fits the line's Synergy (Symfony) version and PHP, so one
  PHP process serves both;
- **proxied** otherwise, over FastCGI to the kernel's own PHP-FPM pool (internal HTTP to follow),
  with the platform still the front door: routing, trusted headers, the signed identity, cookie
  isolation, cache tags and contained failures.

> **Status:** released as `1.4.0.0` (2026-12-21; later fixes count the last position, `1.4.0.1`); the
> branch head is on Packagist as `6.x-dev`. Branch `6.x` targets
> Exponential Platform DXP 6.x (Synergy 8.2, PHP 8.4+). The 2.x to 5.x branches serve DXP 2.5 to 5.x (releases 1.0.0.0 to 1.3.0.0).

No platform release requires this bundle or any foreign kernel. A site opts in on the console:

```bash
composer require se7enxweb/exponential-platform-multi-kernel-bundle:~1.4.0.0
bin/console exponential:kernel:add wordpress --path=/blog --dry-run
```

Install guide: [`docs/install.md`](docs/install.md). Upgrade notes: [`UPGRADE.md`](UPGRADE.md).
Drop readiness against MKB-R01 to R36: [`docs/drop-readiness.md`](docs/drop-readiness.md).

## Branches

| Branch | Platform line | Symfony (Synergy) | PHP | Notes |
|---|---|---|---|---|
| `6.x` | DXP 6.x | 8.2 | 8.4+ | reference implementation |
| `5.x` | DXP 5.x | 7.4 | 8.3+ | same code |
| `4.x` | DXP 4.6 | 5.4 | 7.4 to 8.5 | made from `5.x` with `tools/downgrade/rector.php` |
| `3.x` | DXP 3.3 | 5.4 | 8.0+ | same code as `4.x` |
| `2.x` | DXP 2.5 | 3.4 | 7.4+ | no Flex: `vendor/bin/mkb-install`, see that branch's `docs/no-flex.md` |

## What is in it

| Area | Classes |
|---|---|
| Kernel contract and registry | `Kernel\ForeignKernelInterface`, `Kernel\InstanceRegistry`, `Kernel\KernelFactoryInterface` |
| Mode selection (MKB-R01) | `Compatibility\CompatibilityChecker`, `Compatibility\CompatibilityMatrix` |
| Process state containment (MKB-R03) | `Runtime\StateGuard`, `Runtime\GlobalState` |
| Route table and matcher (MKB-R06, R07) | `Routing\RouteTable`, `Routing\RouteMatcher`, `EventListener\MultiKernelRequestListener` |
| Collision scanner (decision 39) | `Scanner\TreeScanner`, `Scanner\CollisionScanner`, `Scanner\NonWebFiles` (skips CLI-only files, on by default), `Scanner\BundledLibraries` (autoload-only third-party copies are "bundled", not a clash), `bin/mkb-scan` |
| Proxy mode (decision 26) | `Proxy\ProxyKernel`, `Proxy\FastCgi\FastCgiTransport`, `Proxy\Http\HttpTransport` (keep-alive, chunked, mTLS options) |
| Per-instance configuration (MKB-R33) | `Kernel\InstanceConfig`: env references resolve when that instance is first used |
| Native sessions (MKB-R14) | `Runtime\NativeSessionSwitch` for kernels with their own PHP session (Drupal) |
| Edge routing (MKB-R09) | `Edge\EdgeExporter` (Apache, nginx, Caddy, Velocity), `Edge\ConfigCheck` |
| kernel:add steps | `Add\AddStepProviderInterface`, `Add\StepRunner` (rollback newest first), `System\FpmPoolGenerator`, `System\ComposerSnapshot` |
| Trusted headers (MKB-R12, R13) | `Proxy\Header\ForwardedHeaders` (strip-set, append, RFC 7239) |
| Identity (MKB-R15) | `Identity\AssertionSigner`, `Identity\AssertionVerifier`, `Identity\KeyRing` |
| Rewriting, cookies, cache tags (decisions 50-52) | `Proxy\ResponseMapper` |
| Failures (MKB-R33) | `Proxy\CircuitBreaker`, `Proxy\ErrorPageFactory` |
| Console (decision 47) | `exponential:kernel:add`, `:remove`, `:list`, `:doctor`, `:run`, `:conformance`, `:system:apply`, `:advisories:refresh`, `:route:list`, `:route:add`, `:route:remove`, `:route:match`, `:route:export` (each with `--help`) |
| kernel:remove steps | `Remove\RemoveStepProviderInterface`, `Remove\OwnDatabase`, `Remove\MoveIntoBackup`, `Remove\InstanceData` |
| Profiles and conformance (WP20) | `Profile\ProfileLoader`, `Conformance\ConformanceRunner` |
| System changes (decision 23) | `System\SystemApplier`, `System\FpmLayout` |
| Principle check (decision 13) | `Doctor\PrincipleCheck` |

## Configuration

`config/packages/exponential_multi_kernel.yaml` is the source of truth; the commands edit it.
Secrets are references only (`%env(...)%` or expSecrets), never literals.

```yaml
exponential_multi_kernel:
    line: '6.x'
    instances:
        blog:
            kernel: wordpress
            version: '6'
            mode: proxy
            public_base_url: 'https://www.example.com/blog'
            transport:
                address: 'unix:///run/php-fpm/exp-mk-site-blog.sock'
                script_filename: '/var/www/site/wordpress/index.php'
            identity:
                keys: '%env(json:EXP_MKB_KEYS_BLOG)%'
    routes:
        blog:
            upstream: blog
            path: /blog
```

## Console

```bash
bin/console exponential:kernel:add drupal --kernel-version=11 --path=/portal --dry-run
bin/console exponential:kernel:list
bin/console exponential:kernel:route:match https://www.example.com/blog/hello --format=json
bin/console exponential:kernel:doctor
bin/console exponential:kernel:route:export --server=nginx --check
```

`route:export` writes routes marked `routing: edge` in the matcher's order, for Apache (mod_rewrite,
also read by LiteSpeed), nginx, Caddy/FrankenPHP and Velocity (whole hosts over HTTP only). `--check`
runs the server's own config test on a throwaway copy.

System configuration is changed only with an explicit flag. Generated files go to
`var/multi-kernel/system/<instance>/` for review; `kernel:add --apply-system` (or
`exponential:kernel:system:apply <name> --yes` later) installs the instance's PHP-FPM pool into the
PHP version's pool directory (Plesk, Debian or RHEL layout), runs the master's config test and
reloads it gracefully. A failing test puts the previous file back before anything is reloaded; a
pool file not written by these commands is never replaced. `--dry-run` prints the files and
commands.

Scanner: `exponential_multi_kernel.scanner.skip_non_web_files` (default `true`) leaves out files that
never load in a web request; the list per kernel is `Scanner\NonWebFiles::PATTERNS` and
`mkb-scan --all-files` includes them.

Removing an instance:

```bash
bin/console exponential:kernel:remove news --dry-run                  # what would go
bin/console exponential:kernel:remove news --yes                      # registration only (--keep-data)
bin/console exponential:kernel:remove news --purge                    # asks for the name
bin/console exponential:kernel:remove news --purge --yes --confirm-name=news --apply-system
```

The default takes out the instance, its routes and its place in the fallback chain; files, tables,
the pool and Composer packages stay. `--purge` backs up first, into
`var/multi-kernel/backup/<time>-<name>/`: the configuration file, a dump of the tables with the
instance's prefix (`tables.sql`) and a `manifest.json`; then the instance's directories inside the
project are moved there, the tables dropped and, with `--apply-system`, its installed pool file
moved there too. Directories outside the project or shared with another instance, and a database
of the instance's own, are never touched. A failing step undoes the ones before it.
`--refuse-if-data` changes nothing and exits 2 while any of the instance's directories or tables
exist.

Bridges add what only they know (`Remove\RemoveStepProviderInterface`): WordPress with
`--db-mode=separate`, Laravel (`.env`), Drupal (`EXP_MKB_<NAME>_DB_URL`) and Joomla
(`configuration.php`) purge the tables of the instance's own database, dumped into the backup
first, and take their companion out of a root outside the project. The platform's own database is
never emptied. A purge also moves the instance's generated pool file and signing keys
(`var/multi-kernel/system/<name>/`, `var/multi-kernel/secrets/<name>-*`) into the backup.

`--kernel-version` stands for the planned `--version`, which the Symfony console reserves for itself.
Exit codes: 0 OK, 1 error, 2 refused (nothing changed), 3 rolled back, 4 rollback incomplete,
5 warnings.

## Profiles and conformance

Profile packages (`se7enxweb/exponential-platform-multi-kernel-profile-<name>`, Composer type
`exponential-mkb-profile`, schema `src/Resources/profile/profile.schema.json`) describe an upstream:
version lifecycle, transport, conformance probes. `kernel:doctor` reads the installed ones (deprecated
or removed versions, the last weekly conformance result); `exponential:kernel:conformance <name>`
runs the probes through the platform's own proxy path, plus the bridge's rules (correlation id, no
hop-by-hop headers, cookie scope, no internal redirects, a missing page stays a 404, p95 budget).
Profiles so far: wordpress, laravel, drupal, joomla, symfony-app, codeigniter, exponential, generic
(branch `1.x`). Each bridge requires its
profile; `kernel:add` refuses a version the installed profile marks removed or does not list, and
warns about a deprecated one. Reports of the first runs: `docs/e2e/conformance-runs.md`.

`kernel:doctor` also checks the pool PHP of proxied instances and compares Composer advisory
ignores with the documented fork-evidence list (`src/Resources/advisories/fork-evidence.json`).
`exponential:kernel:advisories:refresh --from=<composer.json file or https URL> [--token-env=VAR]`
rebuilds that list from the nexus projects into `config/exponential_multi_kernel/fork-evidence.json`,
which the doctor then prefers. It takes only entries that name the 7x fork release (`Fixed in`,
`Resolved in`, `Not affected and hardened in`, `Not applicable to` `se7enxweb/<package> <version>`),
refuses a source whose two lists differ, and never changes the project's composer.json: Composer's
advisory block stays on.

## Gates

A cell marked IP\* in the compatibility matrix runs in-process only once its WP0 gate is set as
passed; until then `kernel:add` proxies it. The gates that passed WP0 (`docs/wp0/README.md`) are on
by default on their line (`CompatibilityMatrix::PASSED_GATES`, decided 2026-12-21):

| Line | On by default |
|---|---|
| 5.x | `laravel-shared-deps` (Laravel 11 to 13), `symfony-app-bundles` (Symfony 7 apps), `drupal-session` (Drupal 11, inside the session switch) |
| 6.x | `laravel-shared-deps` (Laravel 13), `symfony-app-bundles` (Symfony 8 apps) |

Joomla is proxied on every line. A site can switch a gate off (or on) in its configuration:

```yaml
exponential_multi_kernel:
    gates:
        laravel-shared-deps: false
```

## Supported versions

WordPress 6 and 7, Laravel 11 to 13, Drupal 10 to 12, Symfony apps 6.4 to 8, Joomla 5 and 6,
CodeIgniter 4, and proxied Exponential, WSGI, ASGI, Rack and Plone targets
(`CompatibilityMatrix::KERNELS`). WordPress 7 and Drupal 12 joined when decision 11 was widened
(2026-12-21); Drupal 12 needs PHP 8.5 and stays proxied until its own session gate is proven.
All decisions: `docs/decisions.md`.

## Tests

```bash
composer install
vendor/bin/phpunit
```

The FastCGI tests start a small FastCGI responder of their own (`tests/Fixtures/fake-fastcgi-server.php`);
no PHP-FPM is needed. WP0 proofs and their results are in `docs/wp0/`.

## Code quality

PHPStan level 8 (`phpstan.neon.dist`), Symfony coding standard (`.php-cs-fixer.dist.php`), no
`TODO`/`FIXME` without an issue number; all three run in CI next to the tests.

## License

GPL-2.0-or-later. See `LICENSE`.
