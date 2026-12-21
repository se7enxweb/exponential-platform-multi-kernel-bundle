# Decisions

The product decisions the Multi-Kernel Bridge follows. Each entry says what was decided, when, and
where it lives in the code. An open decision is listed as open; nothing open is switched on.

## Decided on 2026-12-21

| # | Decision | Where |
|---|---|---|
| 1 | The repositories are public on GitHub and registered on Packagist as dev branches (`2.x-dev` to `6.x-dev`, profiles `1.x-dev`). No tags and no releases yet. CI checks out the bundle and the profiles without a token. | every `composer.json`, `.github/workflows/` |
| 11 | Supported versions widened: **WordPress 7** and **Drupal 12** join the matrix. The bridges' Composer conflicts move up one major (`johnpbloch/wordpress-core >=8.0`, `drupal/core >=13.0`); the profiles list `7` and `12` (profile `1.1.x-dev`); the `next` branches are merged. `extended_versions` keeps accepting `wordpress:7` and `drupal:12`, so an existing configuration keeps working. | `CompatibilityMatrix::KERNELS`, `PROMOTED` |
| Gates | The WP0 gates that passed are on by default on their line: 5.x Laravel 11 to 13, Symfony 7 apps, Drupal 11 inside the session switch; 6.x Laravel 13 and Symfony 8 apps. `exponential_multi_kernel.gates` overrides a default. Drupal 12 has its own gate (`drupal-session-12`), not proven yet, so it is proxied. | `CompatibilityMatrix::PASSED_GATES` per branch |
| Joomla | Proxied on every line (its global state is not shared in-process). | `KERNELS['joomla']` (`proxy_only`) |
| CodeIgniter | Proxied on 2.5 (no supported CodeIgniter 4 resolves next to Synergy 3.4), and on 3.3 and 4.6 (4.4.8 resolves there; in-process runs on CodeIgniter's worker mode, 4.7 and later). | `KERNELS['codeigniter']` (`proxy_lines`) |
| Drupal 10 | Proxied on every line. | `KERNELS['drupal']['10']` |
| Legacy | The Exponential legacy adapter is on by default (the instance `legacy`). | `exponential_multi_kernel.legacy` |
| Option name | `--kernel-version` (the console keeps `--version` for itself). | `kernel:add` |
| Scanner lists | The per-kernel web-only file lists and bundled-library lists, as built in WP0. | `Scanner/`, `docs/wp0/README.md` |
| Advisories | The three advisory entries that the 2.5 project lists and the nexus projects did not are added to the nexus projects with their fork evidence; the bundle's advisory reference follows. | `Resources/advisories/fork-evidence.json` |
| Release | First releases on 2026-12-21, one series per branch: 2.x `1.0.0.0`, 3.x `1.1.0.0`, 4.x `1.2.0.0`, 5.x `1.3.0.0`, 6.x `1.4.0.0`; profiles `1.0.0.0`. Fixes count the last position. | |

## Earlier

- Platform lines 2.5, 3.3, 4.6, 5.x and 6.x; bundle and bridges on branches `2.x` to `6.x`.
- License GPL-2.0-or-later; Composer's advisory block stays on, with ignores only as documented
  fork evidence.
- OpenID Connect for MKB-R16 is built in the Exponential kernel; the bridge side is ready
  (`kernel:add --identity=oidc`) and is finished once the kernel serves it.
