# Exponential Platform Multi-Kernel Bridge (MKB)

`se7enxweb/exponential-platform-multi-kernel-bundle` lets an Exponential Platform DXP install run
other PHP kernels (WordPress, Laravel, Drupal, Symfony apps, Joomla, CodeIgniter), other Exponential
installs and any HTTP application next to it:

- **in-process** when the foreign kernel fits the line's Synergy (Symfony) version and PHP, so one
  PHP process serves both;
- **proxied** otherwise, over FastCGI to the kernel's own PHP-FPM pool (internal HTTP to follow),
  with the platform still the front door: routing, trusted headers, the signed identity, cookie
  isolation, cache tags and contained failures.

> **Status: private, in development.** Not on Packagist and not released. This is branch `2.x`:
> Exponential Platform DXP 2.5 (Synergy 3.4, PHP 7.4+, no Symfony Flex). Registration and
> configuration without Flex are described in `docs/no-flex.md`.

No platform release requires this bundle or any foreign kernel. A site opts in on the console:

```bash
composer require se7enxweb/exponential-platform-multi-kernel-bundle:^2.0
vendor/bin/mkb-install register && vendor/bin/mkb-install config   # 2.5 has no Flex
bin/console exponential:kernel:add wordpress --path=/blog --dry-run
```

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
| Console (decision 47) | `exponential:kernel:add`, `:list`, `:doctor`, `:route:list`, `:route:add`, `:route:remove`, `:route:match`, `:route:export`, `:system:apply` |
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

`--kernel-version` stands for the planned `--version`, which the Symfony console reserves for itself.
Exit codes: 0 OK, 1 error, 2 refused (nothing changed), 3 rolled back, 4 rollback incomplete,
5 warnings.

## Tests

```bash
composer install
vendor/bin/phpunit
```

The FastCGI tests start a small FastCGI responder of their own (`tests/Fixtures/fake-fastcgi-server.php`);
no PHP-FPM is needed. WP0 proofs and their results are in `docs/wp0/`.

## License

GPL-2.0-or-later. See `LICENSE`.
