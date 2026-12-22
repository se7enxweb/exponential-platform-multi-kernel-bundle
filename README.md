# Exponential Platform Multi-Kernel Bridge (MKB)

[![CI](https://github.com/se7enxweb/exponential-platform-multi-kernel-bundle/actions/workflows/ci.yml/badge.svg?branch=6.x)](https://github.com/se7enxweb/exponential-platform-multi-kernel-bundle/actions/workflows/ci.yml) [![Live conformance](https://github.com/se7enxweb/exponential-platform-multi-kernel-bundle/actions/workflows/conformance.yml/badge.svg?branch=6.x)](https://github.com/se7enxweb/exponential-platform-multi-kernel-bundle/actions/workflows/conformance.yml)

Run WordPress, Laravel, Drupal, Joomla, Plone and any PHP, Python or Ruby app inside one Exponential Platform project (DXP 2.5 to 6.x): in-process or proxied, one router with legacy fallback, signed single sign-on, cookie isolation, one cache purge for every layer, console-first exponential:kernel:* commands.

<!-- mkb-paths:start -->
## Which path are you on?

| You have today | You want | Your path |
|---|---|---|
| A running site (WordPress, Drupal, Joomla, Laravel, CodeIgniter, a Symfony app, Plone, a Python or Ruby app, any HTTP app, or an older Exponential site) | Exponential Platform in front of it now, its content in Exponential step by step, and in the end (optionally) pure Exponential without the MKB | **[Path A: migrate an existing site](#path-a-migrate-an-existing-site)** |
| Nothing yet (a new project) | A new Exponential Platform site with the MKB and one or more foreign kernels from day one | **[Path B: new site installation](#path-b-new-site-installation-into-the-mkb)** |
| An existing Exponential Platform project | Add a foreign kernel to it | Path B, from step 2 |

Path A has three stages; you may stop at any of them and stay there as long as you like:

```
Stage A1  run the existing site unchanged behind Exponential Platform (MKB bridge + profile)
   |          rollback: exponential:kernel:remove <name> --yes  (keeps every file and table)
Stage A2  import its content into Exponential in repeatable stages (SQLi Import: dry run, run, report, retry, undo)
   |          rollback per stage: ext:sqliimport:undo <run> ; route back with exponential:kernel:route:add
Stage A3  pure Exponential: remove the instance, the bridge and (optionally) the bundle; MKB no longer required
```

Full guides: [migrating an existing site](https://github.com/se7enxweb/exponential/blob/main/doc/eng-us/guides/platform-multi-kernel/migrating-an-existing-site.md) and [new site installation](https://github.com/se7enxweb/exponential/blob/main/doc/eng-us/guides/platform-multi-kernel/new-site-installation.md) (all pages: [kernel guide folder](https://github.com/se7enxweb/exponential/tree/main/doc/eng-us/guides/platform-multi-kernel), [doc.exponential.earth](https://doc.exponential.earth/platform/multi-kernel-bridge)).

This branch is for **DXP 6.x**: require `~1.4.0.0`. Releases per line:

| Platform line | Branch | Bundle and bridges |
|---|---|---|
| DXP 6.x | `6.x` | `~1.4.0.0` |
| DXP 5.x | `5.x` | `~1.3.0.0` |
| DXP 4.6 | `4.x` | `~1.2.0.0` |
| DXP 3.3 | `3.x` | `~1.1.0.0` |
| DXP 2.5 | `2.x` | `~1.0.0.0` (no Flex: `bin/mkb-install`) |
| every line (profiles) | `1.x` | `~1.0.0.0`, pulled in by the bridge |

## Path A: migrate an existing site

### Stage A1: run the existing site unchanged behind Exponential Platform

1. Back up the site's files and database; note its address and document root (manual).
2. Require the bundle and the bridge of the site's platform (none for generic, Plone, Python, Ruby or an Exponential target):
   ```bash
   composer require se7enxweb/exponential-platform-multi-kernel-bundle:~1.4.0.0
   composer require se7enxweb/exponential-platform-wordpress-bridge:~1.4.0.0   # pulls its profile
   bin/console exponential:kernel:doctor
   ```
3. Plan the instance against the running site, proxied, dry run first (`--upstream-url`, `--script-filename`, `--root`, `--no-composer`, `--db-mode=same|separate|config`, `--table-prefix`):
   ```bash
   bin/console exponential:kernel:add generic --name=oldsite --upstream-url=http://127.0.0.1:8000 --host=www.example.com --dry-run
   bin/console exponential:kernel:add wordpress --name=blog --path=/blog --mode=proxy --table-prefix=wp_ --set reconfigure=1 --no-composer --dry-run
   bin/console exponential:kernel:add exponential --name=archive --mode=proxy --upstream-url=http://127.0.0.1:8081 --host=archive.example.com --dry-run
   ```
4. Apply: the same command without `--dry-run`, with `--yes` (`--apply-system` installs a generated pool). Set the printed environment variables; point the public host at the platform (manual).
5. Check: `exponential:kernel:list`, `exponential:kernel:status`, `exponential:kernel:route:match <url>`, `exponential:kernel:conformance <name>`, `exponential:kernel:doctor`.

Rollback: `bin/console exponential:kernel:remove <name> --yes` (registration only). Stage A1 is a supported end state.

### Stage A2: import the content into Exponential

**Precondition for Stage A2: an Exponential 6.0.15 installation with a siteaccess for the target site.** The MKB moves no content itself; content is imported by 7x SQLI Import (`se7enxweb/sqliimport` 2.0.8), whose commands run inside that installation's root against a siteaccess (`-s <siteaccess>`). In a platform project that is the bundled Exponential 6 kernel (`ezpublish_legacy/`, `se7enxweb/exponential:dev-main`, the 6.0.15 line) sharing the platform's database, with `expqueue` and `expui` active. Exponential Platform DXP ships no Exponential 6 kernel: use Exponential Platform Legacy (2.5, 3.3, 4.6, 5.0) or Nexus 1.2.0.x or earlier, or a plain Exponential 6.0.15 install on the same database. Expose the siteaccess first, then install the import tables (`./console ext:expqueue:install-schema`, `./console ext:sqliimport:install-schema`) and the `expqueue` cron line; the nine set-up steps are in the [migration guide](https://github.com/se7enxweb/exponential/blob/main/doc/eng-us/guides/platform-multi-kernel/migrating-an-existing-site.md).

| Existing site | SQLi Import source |
|---|---|
| WordPress | `wxr` (the WordPress export file) |
| Drupal | `drupal` (JSON:API) |
| Joomla | `joomla` (CSV export of the articles table, or J2XML) |
| Older Exponential | `exponential_site` (REST) or `ezpkg` |
| WooCommerce, Shopify | `woocommerce`, `shopify` (product CSV), `google_merchant` |
| Laravel, CodeIgniter, Symfony app | `sql`, `rest_api`, `json`/`ndjson`, `csv` |
| Plone, Python, Ruby, any HTTP site | `rest_api`, `json`, `sitemap` + `webpage` |

Per section (news, blog, products ...), from the Exponential 6 root:

1. Create the import in the administration (Imports, Catalogue, New import) with the source of the table above. Map it to a content class and parent node, with a key / remote ID pattern such as `drupal-{id}` so re-runs update instead of duplicating. *(Manual: imports are defined in the admin editor.)*
2. Dry run, then run, then check:
   ```bash
   ./console ext:sqliimport:run <import> --dry-run --wait -s admin
   ./console ext:sqliimport:run <import> --wait -s admin
   ./console ext:sqliimport:status <run> -s admin
   ./console ext:sqliimport:report <run> --outcome=failed --output=var/import/run-<run>-failed.csv -s admin
   ./console ext:sqliimport:retry <run> --wait -s admin
   ```
3. Re-run (or schedule) the import while the old site is still edited; records are matched by key.
4. Switch that section to Exponential: `bin/console exponential:kernel:route:list`, `bin/console exponential:kernel:route:remove <route>`, then `bin/console exponential:kernel:route:match <url>`; purge with `bin/console exponential:kernel:cache:purge <name> --tag=<tag>` and `php bin/php/ezcache.php --clear-id=content`. Changed URLs need redirects (manual).

Rollback of a stage: `./console ext:sqliimport:undo <run> --wait -s admin` (created objects go to the trash, updated ones get their previous version back) and `bin/console exponential:kernel:route:add <route> --upstream=<name> --path=/<section>`.

### Stage A3: pure Exponential, MKB no longer required

1. Last sync and freeze (manual): stop editing in the old site, run every import once more, check the reports.
2. Nothing may still route there: `bin/console exponential:kernel:route:list`; `bin/console exponential:kernel:remove <name> --refuse-if-data` exits `2` while its directories or tables exist.
3. Remove the instance: `bin/console exponential:kernel:remove <name> --dry-run`, then `--yes` (registration only, keeps the data) or `--purge --yes --confirm-name=<name> --apply-system` (backed up first into `var/multi-kernel/backup/<time>-<name>/`).
4. Remove the packages: `composer remove se7enxweb/exponential-platform-<platform>-bridge`, then `composer remove se7enxweb/exponential-platform-multi-kernel-bundle` when no instance is left; move the MKB configuration file aside (manual).
5. Retire the old site's virtual host, pool and database server after your own backup (manual). The imported content stays: it is ordinary Exponential content.

## Path B: new site installation into the MKB

1. Create the project: Exponential Platform Legacy (`se7enxweb/exponential-platform-legacy`, with Exponential 6 and SQLi Import) or Exponential Platform DXP (`composer create-project se7enxweb/exponential-platform-dxp-skeleton exponential_website`, no Exponential 6 kernel); install it by its README.
2. Require the bundle (`~1.4.0.0` on this line), then a bridge per foreign kernel; run `bin/console exponential:kernel:doctor`.
3. Plan and add: `bin/console exponential:kernel:add wordpress --path=/blog --dry-run`, then `--yes`; a proxied kernel with its own pool: `bin/console exponential:kernel:add laravel --kernel-version=13 --name=shop --path=/shop --pool-user=shop --apply-system --yes`. Set the environment variables it prints.
4. Check: `exponential:kernel:list`, `exponential:kernel:status`, `exponential:kernel:route:match <url>`, `exponential:kernel:conformance <name>`, `exponential:kernel:doctor`.
5. Kernel tools and cron through the platform: `bin/console exponential:kernel:run blog -- plugin list`, `bin/console exponential:kernel:run shop --cron --print-timer`.

Rollback: `bin/console exponential:kernel:remove <name> --yes` (keeps data) or `--purge ...` (backed up first).

Per platform: the README of each bridge ([WordPress](https://github.com/se7enxweb/exponential-platform-wordpress-bridge), [Drupal](https://github.com/se7enxweb/exponential-platform-drupal-bridge), [Joomla](https://github.com/se7enxweb/exponential-platform-joomla-bridge), [Laravel](https://github.com/se7enxweb/exponential-platform-laravel-bridge), [CodeIgniter](https://github.com/se7enxweb/exponential-platform-codeigniter-bridge), [Symfony app](https://github.com/se7enxweb/exponential-platform-symfony-app-bridge)) and the profiles [generic](https://github.com/se7enxweb/exponential-platform-multi-kernel-profile-generic) and [exponential](https://github.com/se7enxweb/exponential-platform-multi-kernel-profile-exponential).
<!-- mkb-paths:end -->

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
