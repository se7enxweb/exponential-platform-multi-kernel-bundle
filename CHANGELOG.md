# Changelog

## Unreleased (6.x)

The first tagged release of this branch will be `6.0.0.0`.

- Added: Correlation ids in every purge call and webhook answer; asset prefixes; opt-in body
  rewriting per route and `exponential:kernel:status`; a profiler panel and a nightly latency budget
  job; `identity.role_map` and `exponential:kernel:sync-users`; a weekly live conformance workflow.
- Updated: Namespaced cache tags are `<instance>.<tag>` (the platform's own HTTP cache refused `:`);
  the DXP session cookie (`IBX_SESSION_ID*`) never goes upstream.
- Updated: The Velocity purge layer signs in to the panel (`purge.velocity.password`); upstream
  `X-Cache-Tags` are collected like the other tag headers; one `firewall_context` setting for the
  identity on both sides.
- Updated: Decisions of 2026-12-21 (`docs/decisions.md`): WordPress 7 and Drupal 12 supported, the
  gates that passed on the line on by default, Joomla proxied on every line.
- Added: The platform asserts its signed-in reader to proxied upstreams; a platform that is itself
  an upstream signs the asserted login in per request (`accept_identity`).
- Added: Kernel contract (`ForeignKernelInterface`), lazy instance registry and kernel factories.
- Added: Mode selection per line, kernel and version, matching the compatibility matrix (MKB-R01).
- Added: Process state guard for in-process kernels: superglobals, cwd, handlers, locale,
  timezone, ini values, session reference and output buffers (MKB-R03).
- Added: Declarative route table with schema validation and a deterministic matcher (MKB-R06, R07).
- Added: Bundle routing listener with platform routes first and a 404 fallback chain.
- Added: Collision scanner for global functions, classes and constants, with `bin/mkb-scan`.
- Added: FastCGI client and transport for proxy mode, with timeouts and error kinds.
- Added: Trusted header modes strip-set, append and RFC 7239, with correlation ids (MKB-R12, R13).
- Added: Signed short-lived identity assertion bound to the request, with key rotation and replay
  protection (MKB-R15).
- Added: Response mapping: Location, Content-Location and Refresh rewriting, cookie path scoping,
  cache tag collection.
- Added: Circuit breaker per target and the branded error page with the correlation id (MKB-R33).
- Added: Console commands `exponential:kernel:add`, `:list`, `:doctor`, `:route:list`, `:route:add`,
  `:route:remove` and `:route:match`.
- Added: Principle check: no platform package may require a foreign kernel, the bundle or a bridge.
- Added: Scanner list of files that never load in a web request, per kernel, on by default.
- Added: Native session switch for foreign kernels with their own PHP session.
- Added: `GlobalState::diff()` names what changed between two snapshots.
- Added: `route:export` for Apache, nginx, Caddy and Velocity, with config tests and golden files.
- Added: Internal HTTP/1.1 transport with keep-alive, chunked bodies, timeouts and mTLS options.
- Added: Step framework for `kernel:add` with bridge step providers and rollback, Composer runner
  and snapshot, PHP-FPM pool generator, table prefix checker, `--db-dsn`, `--db-mode`,
  `--table-prefix`, `--site`, `--pool-user`, `--pool-php`, `--no-composer`.
- Updated: Each instance's configuration resolves on first use, so one broken secret fails only
  its own instance.
- Updated: CodeIgniter on 2.5 and Drupal 10 are proxy-only (WP0).
- Added: `--apply-system` and `exponential:kernel:system:apply`: install the generated PHP-FPM pool,
  test the master config, reload gracefully, undo on failure; never without the explicit flag.
- Added: Bundled-library rule in the scanner (CodeIgniter `ThirdParty/`, Joomla `libraries/vendor/`).
- Added: Several FastCGI front controllers per upstream by path prefix (`transport.scripts`).
- Updated: The scanner ignores `use function` / `use const` imports and sees fully qualified guards.
- Added: `exponential:kernel:run`: the instance's own CLI (bridges provide wp-cli, artisan, drush,
  the Joomla console) with its environment, the pool's PHP and user for proxied instances, `--cron`,
  `--print-timer` for systemd units, `--print`; code installs outside Composer are refused.
- Added: `kernel:doctor` compares bundled library copies with the platform's versions.
- Added: `kernel:add --set key=value` for bridge settings.
- Added: `kernel:add --apply-system` and `exponential:kernel:system:apply`: the pool goes into the
  PHP version's pool directory (Plesk, Debian or RHEL), the master is tested and reloaded, and the
  step waits until PHP-FPM is active with the pool's socket; the previous file comes back otherwise.
- Added: Proxied instances get a pool PHP at kernel:add: the lowest installed PHP the kernel
  supports (`--pool-php` to choose).
- Added: Legacy adapter: the legacy bridge's kernel is the instance `legacy`, run inside a state
  guard; `route:list` shows its fallback row.
- Added: `kernel:doctor` checks the pool PHP of proxied instances and compares Composer advisory
  ignores with the documented fork-evidence list.
- Added: Profile packages (schema 1) and `exponential:kernel:conformance`; kernel:add follows the
  installed profile's version lifecycle (removed or unlisted versions are refused, deprecated ones
  warned about).
- Updated: Conformance takes the resolved public base URL from the running kernel, and a profile may
  name its missing-page path (`conformance.missing_path`).
- Added: `exponential:kernel:remove`: the registration only by default; `--purge` backs up the
  configuration and the instance's tables, moves its directories into
  `var/multi-kernel/backup/<time>-<name>/`, drops the tables and, with `--apply-system`, takes the
  pool out; the name has to be typed back, every step is undone if a later one fails,
  `--refuse-if-data` exits 2.
- Added: `exponential:kernel:advisories:refresh`: rebuilds the fork-evidence reference from the
  nexus projects' composer.json (file or https URL) into the project's config, documented entries
  only; the doctor recognises all four evidence forms.
- Added: WordPress 7 and Drupal 12 prepared in the compatibility matrix and off:
  `exponential_multi_kernel.extended_versions` (empty) names the prepared entries the owner enables
  when decision 11 is widened.
- Added: Bridge steps for `kernel:remove --purge` (`RemoveStepProviderInterface`, `OwnDatabase`,
  `MoveIntoBackup`): an instance's own database and a companion outside the project, backed up first
  and undone on failure; the generated pool file and signing keys move into the backup too.
- Added: `--help` text with examples and exit codes for every command (`Console\Help`); the doctor's
  fixes name commands that exist.
- Added: PHPStan level 8 and the Symfony coding standard, both in CI; fixes from the analysis
  (unpack and PDO results checked, an empty FastCGI stream is one terminating record on every PHP).
- Added: Install guide (`docs/install.md`) and upgrade notes (`UPGRADE.md`).
- Added: Vendor isolation check (R02), branded page for upstreams that fail without output (R04),
  nginx method fallback and a real-server edge parity test (R09), CSRF conformance probe (R21),
  upstream cache tags merged into the platform's HTTP cache tags (R22), generic profile run against
  a minimal app (R31).
- Added: `kernel:add --identity=oauth`: the instance becomes a public PKCE client of the platform's
  Exponential (`exp:oauth:client`); PKCE and server metadata helpers (WP17, R16 partial).
- Added: One purge over the platform's HTTP cache, Varnish, Velocity and Cloudflare
  (`exponential:kernel:cache:purge`, R23), and signed CloudEvents from upstreams at
  /_exp_mkb/events/<instance> (R24).
- Added: Exponential target pair test, prefix_cookies forwarding the target's own session (R11);
  WSGI, ASGI and Rack fixtures passing their reference profiles (R35).
- Added: The shared layer (MKB-R25 to R28): content summaries from signed CloudEvents or feeds in a
  read model, REST and GraphQL with published OpenAPI and GraphQL schemas, unified search with the
  platform's own results, the menu contract tagged for one purge, and visibilities from the
  platform's roles (`exponential:kernel:hub`, route `exponential_multi_kernel_hub`).
