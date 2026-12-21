# Registration without Symfony Flex (the 2.5 line)

Exponential Platform DXP 2.5 runs on Synergy 3.4 with an `AppKernel` and no Symfony Flex. On 3.3 and
newer a Flex recipe registers a bundle and drops its configuration into `config/packages/`; on 2.5
nothing does, so the branch `2.x` of the bundle brings its own, reversible registration.

## What changes on 2.5

| | 3.3 and newer | 2.5 |
|---|---|---|
| Bundle registration | `config/bundles.php` (Flex) | `app/AppKernel.php::registerBundles()` |
| Configuration file | `config/packages/exponential_multi_kernel.yaml` | `app/config/exponential_multi_kernel.yml`, imported from `app/config/config.yml` |
| Console | `bin/console` | `bin/console` (2.5 keeps it there too) |
| Generated files | `var/multi-kernel/` | `var/multi-kernel/` |

## The installer: `bin/mkb-install`

2.5 projects set Composer's `bin-dir` to `bin/`, so the script is `bin/mkb-install` there
(`vendor/bin/mkb-install` in a project with the default bin-dir).

It runs before the console knows the bundle, so it is a plain script with no container:

```bash
composer require se7enxweb/exponential-platform-multi-kernel-bundle:~1.0.0.0
bin/mkb-install register --dry-run        # shows what would be added
bin/mkb-install register                  # adds the Multi-Kernel bundle to AppKernel
bin/mkb-install config                    # app/config/exponential_multi_kernel.yml + import
bin/console exponential:kernel:list

# a bridge adds its own bundle the same way
bin/mkb-install register 'Exponential\MultiKernel\WordPress\ExponentialWordPressBridgeBundle'

# and everything this added can be taken out again, nothing else
bin/mkb-install unregister
```

Rules it follows (`Install\NoFlexInstaller`):

- **Marked lines only.** Every line it adds to `AppKernel.php` ends with
  `// exponential-multi-kernel`; `unregister` removes exactly those lines. The import in
  `config.yml` carries `# exponential-multi-kernel`.
- **Backup first.** The file is copied to `var/multi-kernel/backup/<time>/` before any change.
- **Never a broken kernel.** After adding lines, `AppKernel.php` must pass `php -l`; if it does not,
  the previous file is written back and the command fails (exit 2).
- **Idempotent.** A bundle already listed, or an import already present, is left alone.
- **Dry run** with `--dry-run`.

## The `exponential:kernel:add` bootstrap stub on 2.5

Decision 42 puts a stub `exponential:kernel:add` into each line's core package. On 2.5 the stub (in
the kernel fork, not changed yet) has to do three things instead of one: `composer require` the
bundle and the bridge, then `bin/mkb-install register <bundles>` and `bin/mkb-install
config`, then run the same command line again with the bundle loaded. Without the stub the three
steps above are the documented manual path.

## Symfony 3.4 differences handled in this branch

- Events: `GetResponseEvent` / `GetResponseForExceptionEvent`, `isMasterRequest()`, `getException()`.
- Configuration: `new TreeBuilder()` plus `root()`.
- Service locators: `ServiceLocatorTagPass::register()` instead of `ServiceLocatorArgument`.
- Console: no typed `mergeApplicationDefinition()` / `setApplication()`; the 2.5 console defines
  `--siteaccess` up front, so the late re-merge of 6.x is not needed.
- Process: `isTtySupported()` only where it exists; Yaml: `DUMP_EMPTY_ARRAY_AS_SEQUENCE` only where
  it exists.
- PHP 7.4 syntax, as on the `4.x` branch it is made from.

## Composer advisories on this branch

Composer blocks Symfony 3.4 packages, including the names Synergy 3.4 replaces, because of published
advisories. The block stays on. Like the 2.5 projects, this branch's `composer.json` carries the
documented fork-evidence list in `config.policy.advisories.ignore-id` and `config.audit.ignore`:
each entry names the advisory, the package and the 7x fork release that fixes it (for example
"Fixed in se7enxweb/synergy 3.4.61, which backports the upstream fix to the 3.4 line"). The list is
copied unchanged from `se7enxweb/cjw-exponential-platform-nexus` (master, 171 entries; the
`exponential-platform-nexus` 1.0.0.x list is the same minus one) and must be refreshed from there,
never extended here without the same evidence.

## Verified in a 2.5 project (2026-12-20)

`se7enxweb/exponential-platform-legacy` 2.5 (ezpublish-kernel 7.5.44, Synergy 3.4.62, PHP 8.1):
`bin/mkb-install register` added the bundle line to `app/AppKernel.php` (dry run first), `config`
created and imported the configuration, and `exponential:kernel:add` (dry runs), `:doctor` and
`:route:match` ran in the 2.5 console: WordPress in-process, Laravel 13 and CodeIgniter proxy.
`unregister --dry-run` found exactly the one added line.
