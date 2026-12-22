# Installing the Multi-Kernel Bridge

> **Migrating an existing site or installing a new one?** Start with [Which path are you on?](../README.md#which-path-are-you-on) in the README: Path A (an existing site: behind the MKB, then its content imported into Exponential with SQLi Import, then optionally pure Exponential) and Path B (a new site installation).

> On Packagist: each line branch has its own release series (`1.4.0.0` here, released 2026-12-21;
> later fixes count the last position). The branch head stays available as `6.x-dev`.

## 1. Pick the branch for the platform line

| Platform line | Bundle and bridges | PHP | Registration |
|---|---|---|---|
| DXP 6.x | `~1.4.0.0` (branch `6.x`) | 8.4+ | Symfony Flex: `config/bundles.php` |
| DXP 5.x | `~1.3.0.0` (branch `5.x`) | 8.3+ | Flex |
| DXP 4.6 | `~1.2.0.0` (branch `4.x`) | 7.4 to 8.5 | Flex |
| DXP 3.3 | `~1.1.0.0` (branch `3.x`) | 8.0+ | Flex |
| DXP 2.5 | `~1.0.0.0` (branch `2.x`) | 7.4+ | no Flex: `bin/mkb-install` (see the `2.x` branch's `docs/no-flex.md`) |

## 2. Packagist

Nothing to configure: the bundle, the bridges and the profiles are on Packagist. Their line
branches are development versions, so a project with `minimum-stability: stable` requires them
with `@dev`, as below.

## 3. Require the bundle, then a bridge

```bash
composer require se7enxweb/exponential-platform-multi-kernel-bundle:~1.4.0.0
composer require se7enxweb/exponential-platform-wordpress-bridge:~1.4.0.0   # also pulls its profile
bin/console exponential:kernel:doctor
```

The bridges: `exponential-platform-wordpress-bridge`, `-laravel-bridge`, `-drupal-bridge`,
`-joomla-bridge`, `-symfony-app-bridge` and `-codeigniter-bridge` (all `se7enxweb/`), each with
the branch of your platform line (`2.x` for 2.5, `3.x` for 3.3, `4.x` for 4.6, `5.x`, `6.x`).

No platform package requires the bundle or a foreign kernel (the doctor's principle check says
so if one does). A foreign kernel's own packages are installed by `exponential:kernel:add`, never
by the bridge.

## 4. Add an instance

```bash
bin/console exponential:kernel:add wordpress --path=/blog --dry-run      # the plan, nothing changes
bin/console exponential:kernel:add wordpress --path=/blog --yes
bin/console exponential:kernel:add laravel --kernel-version=13 --name=shop --path=/shop \
    --pool-user=shop --apply-system --yes                                 # proxied, with its pool
bin/console exponential:kernel:list
bin/console exponential:kernel:conformance shop                           # proxied instances
```

`kernel:add` prints the environment variables to set (database credentials, signing key files);
it never writes a secret into the configuration. Without `--apply-system` nothing outside the
project changes: the generated pool file waits in `var/multi-kernel/system/<name>/` for
`exponential:kernel:system:apply <name>`.

## 5. Check and keep it healthy

```bash
bin/console exponential:kernel:doctor               # setup, profiles, pool PHP, advisories
bin/console exponential:kernel:route:match https://www.example.com/blog/hello
bin/console exponential:kernel:route:export --server=nginx --check   # edge-routed routes
```

## 6. The shared layer (optional)

Foreign applications can publish content summaries to the platform, which serves them with
the menu contract and unified search under `/_exp_mkb/` (MKB-R25 to R28):

```yaml
# config/packages/exponential_multi_kernel.yaml
exponential_multi_kernel:
    hub:
        enabled: true
        menu:
            - { title: Home, url: / }
            - { title: Staff, url: /staff, visibility: editors }
# config/routes/exponential_multi_kernel_hub.yaml
exponential_multi_kernel_hub:
    resource: '@ExponentialMultiKernelBundle/Resources/config/routing/hub.yaml'
```

```bash
bin/console exponential:kernel:hub install
bin/console exponential:kernel:hub import blog --feed=https://blog.example.com/feed.json --prune
```

An instance with a `webhook.secret` can also send signed `com.exponential.mkb.summary.upsert`
and `.delete` events to `/_exp_mkb/events/<instance>`. The schemas are served at
`/_exp_mkb/openapi.json` and `/_exp_mkb/schema.graphql`.

## Removing

```bash
bin/console exponential:kernel:remove shop --yes                          # registration only
bin/console exponential:kernel:remove shop --purge --yes --confirm-name=shop --apply-system
composer remove se7enxweb/exponential-platform-laravel-bridge             # when no instance uses it
```

A purge backs everything up into `var/multi-kernel/backup/<time>-<name>/` first.
