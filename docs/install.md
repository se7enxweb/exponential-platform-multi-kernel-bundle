# Installing the Multi-Kernel Bridge

> Private and unreleased: the packages are not on Packagist. Until the first release they install
> from the private GitHub repositories with a read-only token (Composer `github-oauth`).

## 1. Pick the branch for the platform line

| Platform line | Bundle and bridges | PHP | Registration |
|---|---|---|---|
| DXP 6.x | `^6.0` (branch `6.x`) | 8.4+ | Symfony Flex: `config/bundles.php` |
| DXP 5.x | `^5.0` (branch `5.x`) | 8.3+ | Flex |
| DXP 4.6 | `^4.0` (branch `4.x`) | 7.4 to 8.5 | Flex |
| DXP 3.3 | `^3.0` (branch `3.x`) | 8.0+ | Flex |
| DXP 2.5 | `^2.0` (branch `2.x`) | 7.4+ | no Flex: `bin/mkb-install` (see the `2.x` branch's `docs/no-flex.md`) |

## 2. Repositories (until the first release)

```bash
composer config repositories.mkb-bundle vcs https://github.com/se7enxweb/exponential-platform-multi-kernel-bundle
composer config repositories.mkb-wordpress vcs https://github.com/se7enxweb/exponential-platform-wordpress-bridge
composer config repositories.mkb-profile-wordpress vcs https://github.com/se7enxweb/exponential-platform-multi-kernel-profile-wordpress
# the same for each bridge and its profile: laravel, drupal, joomla
composer config --global github-oauth.github.com "$TOKEN"   # read-only; never committed
```

## 3. Require the bundle, then a bridge

```bash
composer require se7enxweb/exponential-platform-multi-kernel-bundle:^6.0
composer require se7enxweb/exponential-platform-wordpress-bridge:^6.0   # also pulls its profile
bin/console exponential:kernel:doctor
```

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
