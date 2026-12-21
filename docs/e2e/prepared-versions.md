# Prepared, off: WordPress 7 and Drupal 12 (2026-12-20)

> Superseded on 2026-12-21: decision 11 was widened, both versions are supported, the `next`
> branches are merged (`docs/decisions.md`). The record below is how they were prepared.

Both were released after decision 11 set the supported versions. Everything below is ready and
nothing of it is on: `exponential_multi_kernel.extended_versions` is empty by default, the bridges'
`6.x` branches keep their Composer conflicts (`johnpbloch/wordpress-core >=7.0`,
`drupal/core >=12.0`), and the profiles' `1.x` branches do not list the new majors. Widening
decision 11 means: name the entry in `extended_versions`, merge the profile's and the bridge's
`next` branch, release.

| | WordPress 7 | Drupal 12 |
|---|---|---|
| Upstream checked | 7.2 (PHP 7.4+, MySQL 5.5.5+) | 12.0.1 (PHP 8.5+, Symfony ^8.2, Twig ^3.31) |
| Matrix row (`PENDING`) | no Symfony, PHP 7.4: in-process on every line, as 6 | in-process only on 6.x behind `drupal-session`, proxied elsewhere |
| Profile branch `next` | `'7': supported` | `'12': supported` |
| Bridge branch `next` | conflict `>=8.0`, profile `^1.1@dev` | conflict `>=13.0`, profile `^1.1@dev` |
| In-process | bridge integration tests against real 7.2: pass on PHP 8.4 and 8.5 (`MKB_WP_MAJOR=7`) | not tried: the session gate is not proven for 12 |
| Proxied conformance | `blog7`: 10 checks PASS, p95 177.8 ms (50) | `site12`: 10 checks PASS, p95 29 ms (50), pool PHP 8.5 |

The flag, on the DXP 6.x test project:

```text
$ bin/console exponential:kernel:add drupal --kernel-version=12 --path=/d12 --dry-run
drupal 12 is outside the supported versions (10, 11). Support for drupal 12 is prepared and off
until decision 11 is widened (exponential_multi_kernel.extended_versions: [drupal:12]).      exit 2

# with extended_versions: ['drupal:12']
Pool PHP: 8.5 (the lowest installed PHP that drupal 12 supports; --pool-php to choose)
Mode:     proxy (gate: gate "drupal-session" not proven yet)                                  exit 0
```

What a Drupal 12 site needs that 11 did not:

- PHP 8.5 for its pool; no drush release installs next to core 12 yet (all conflict), so
  `kernel:run` for Drupal 12 has no CLI until one does.
- The standard profile installs no content type and makes `/admin/welcome` the front page, which
  anonymous visitors may not see (403). The test site got a basic page type and a page as its
  front page, as a real site sets its own.
- SQLite 3.45+; the build host's 3.34 is too old, so the test site uses MariaDB 11.4.
