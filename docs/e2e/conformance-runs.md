# Conformance runs: WordPress, Joomla, Drupal, Laravel (2026-12-20)

All four proxied kernels pass their profile through the platform's own `ProxyKernel`
(`exponential:kernel:conformance`, MKB-R32). Build host only, DXP 6.x project (Synergy 8.2.5),
each upstream behind its own PHP 8.4 FPM pool on a unix socket.

| Instance | Kernel | Upstream | Transport | Checks | p95 (samples) | Report |
|---|---|---|---|---|---|---|
| `blog-proxy` | wordpress | WordPress 6.9.12 | FastCGI, assertion identity | 10 PASS | 271.3 ms (50) | `conformance-wordpress.json` |
| `portal` | joomla | Joomla 6.2.2 | FastCGI, three front controllers, assertion identity | 13 PASS | 175.7 ms (50) | `conformance-joomla.json` |
| `site11` | drupal | Drupal 11.5.1 | FastCGI | 10 PASS | 55.0 ms (50) | `conformance-drupal.json` |
| `shop` | laravel | Laravel 13 | FastCGI, `--apply-system` | PASS | 31.8 ms (20) | `conformance-laravel.json` |
| `sproxy` | symfony-app | Symfony 8 (symfony/skeleton) | FastCGI, assertion identity, added by `kernel:add --mode=proxy` | 7 PASS | 57.3 ms (20) | `r34-symfony-app-codeigniter.json` |
| `ciproxy` | codeigniter | CodeIgniter 4.7 (appstarter) | FastCGI, assertion identity, added by `kernel:add --mode=proxy` | 7 PASS | 36.9 ms (20) | `r34-symfony-app-codeigniter.json` |

```bash
bin/console exponential:kernel:conformance portal --profile-file=vendor/se7enxweb/exponential-platform-multi-kernel-profile-joomla/profile.yaml \
    --samples=50 --report=var/multi-kernel/conformance-joomla.json
```

With the profile package installed, `--profile-file` can be left out.

## What the first run found

1. **The redirect rule compared against an unresolved placeholder.** The command read
   `public_base_url` from the configuration file, where it was `%env(MKB_WP_PROXY_HOME)%`. It now
   takes the resolved value from the running proxy kernel (`ProxyKernel::publicBaseUrl()`).
2. **WordPress adds a trailing slash with a 301 before it answers 404.** Profiles may now name the
   path that must stay a 404 (`conformance.missing_path`, optional, schema 1 unchanged); the
   WordPress profile uses `/__mkb_conformance_missing__/`.
3. **A WordPress site with plain permalinks answers every unknown path with the front page (200).**
   That is WordPress behaviour, not a bridge fault, but a proxied WordPress should run with pretty
   permalinks and `home` set to the public URL (`http://wp0.local/blog` here). The test site was
   changed to `/%postname%/`; the in-process instance on the same database still renders (200).
