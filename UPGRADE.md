# Upgrade notes

Each branch has its own release series, first released on 2026-12-21: 2.x `1.0.0.0`, 3.x `1.1.0.0`,
4.x `1.2.0.0`, 5.x `1.3.0.0`, 6.x `1.4.0.0`; later fixes count the last position. These notes
cover the development builds installed so far and the move from one platform line to the next.

## Development builds (before the first release)

- **Profiles are required.** Each bridge now requires its profile package
  (`se7enxweb/exponential-platform-multi-kernel-profile-<kernel>`); Composer installs it from
  Packagist with the bridge. `kernel:add` then refuses a version the profile marks removed
  or does not list.
- **Core versions are pinned.** The bridges conflict with WordPress core 8.0+, Drupal core 13.0+
  and Laravel 14.0+. WordPress 7 and Drupal 12 are supported since decision 11 was widened
  (2026-12-21); `exponential_multi_kernel.extended_versions` still accepts `wordpress:7` and
  `drupal:12`, so an existing configuration keeps working.
- **No `--reconfigure` option.** Earlier doctor messages named one; it never existed. To change an
  instance's mode: `exponential:kernel:remove <name>` (keeps the data), then `kernel:add` again
  with `--set reconfigure=1` (WordPress reuses its tables). To change a pool's PHP: set
  `options.pool_php` and run `exponential:kernel:system:apply <name> --pool-php=<version>`.
- **Advisory reference.** `exponential:kernel:advisories:refresh` writes
  `config/exponential_multi_kernel/fork-evidence.json`; the doctor prefers it to the copy in the
  bundle. Commit it with the project.
- **Conformance.** Profiles may name `conformance.missing_path`; the command takes the public base
  URL from the running kernel, so `%env()%` values in `public_base_url` work.

## Moving to the next platform line

The bundle and the bridges follow the platform line: moving a site from DXP 2.5 to 3.3 (or 3.3 to
4.6, 4.6 to 5.x, 5.x to 6.x) means requiring the next major of the bundle and of every bridge in
the same Composer run, then:

```bash
bin/console cache:clear
bin/console exponential:kernel:doctor      # mode decisions are made again for the new line
```

The doctor reports an instance whose mode the new line would choose differently (a kernel that
fits in-process on 5.x may need a proxy on 4.6, and the other way round); follow its fix.

From **2.5** to **3.3** the registration changes from `AppKernel` to Symfony Flex:

1. `bin/mkb-install unregister` removes exactly the lines it added to `app/AppKernel.php` and the
   import from `app/config/config.yml` (a backup is taken first).
2. Move `app/config/exponential_multi_kernel.yml` to
   `config/packages/exponential_multi_kernel.yaml` (same content).
3. Require the `^3.0` bundle and bridges; Flex registers them in `config/bundles.php`.
