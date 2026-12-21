# End to end: proxied Laravel 13 with `--apply-system` (2026-12-20)

Run on a throwaway host only: a systemd container (AlmaLinux 9, PHP 8.4 FPM from the Remi module,
RHEL layout `/etc/php-fpm.d`, service `php-fpm`) on the build host; never on a serving node.
The platform is a DXP 6.x project (Synergy 8.2.5) with the bundle and the Laravel bridge (6.x).

```bash
podman run -d --name mkb-e2e --systemd=always --security-opt label=disable -v <workdir>:<workdir> almalinux:9 /sbin/init
# in the container: remi-release-9, dnf module enable php:remi-8.4, php-fpm php-cli php-pgsql ...; systemctl enable --now php-fpm

bin/console exponential:kernel:add laravel --kernel-version=13 --name=shop --path=/shop \
    --pool-user=apache --site=e2e --apply-system --dry-run      # the plan below, nothing changed
bin/console exponential:kernel:add laravel --kernel-version=13 --name=shop --path=/shop \
    --pool-user=apache --site=e2e --apply-system --yes
```

Plan and result:

1. `project`: `composer create-project laravel/laravel:^13.0 laravel/shop --no-scripts` (own vendor/).
2. `proxy`: pool file, companion middleware copied and **registered in `bootstrap/app.php`** (marked
   line), `.env` with a new APP_KEY and file session and cache (0640, owned by the pool user),
   `storage/` and `bootstrap/cache` given to the pool user, signing key file (group of the pool user).
3. `app-key`: kept (written by step 2 already).
4. `system`: `/etc/php-fpm.d/exp-mk-e2e-shop.conf` installed, `php-fpm -t -y /etc/php-fpm.conf`
   passed, `systemctl reload php-fpm`: the pool socket `/run/php-fpm/exp-mk-e2e-shop.sock` (apache,
   0660) came up next to `www`.
5. `config`: instance and route registered; pool PHP 8.4 chosen by default (the lowest installed
   PHP Laravel 13 supports).

Then, through the DXP 6.x kernel (`spike/wp0/dxp6/handle.php`):

| Request | Result |
|---|---|
| `GET /shop/` | 200, Laravel's welcome page from the system pool |
| `GET /shop/whoami` (test route) | 200, `{"claims":"<rid>","path":"whoami"}`: the companion verified the platform's signed identity, the correlation id in the assertion equals the `x-request-id` the visitor got, and the `/shop` prefix was stripped |
| `exponential:kernel:system:apply shop --yes` again | pool replaced (marked file), tested, reloaded |
| `exponential:kernel:run shop -- route:list` | artisan as `runuser -u apache` with the pool's PHP |

Findings fixed on the way (Laravel bridge): a project created without its scripts has no `.env` and
no APP_KEY, and the companion was only copied, not registered; both are now steps. In this
container the DXP project needed `memory_limit` above 128M for `cache:clear`, and a database
driver for the platform's own router (not the bundle's).

## Conformance against the same instance

`exponential:kernel:conformance shop --profile-file=<profile-laravel>/profile.yaml --samples=20`
through the system-installed pool: front page 200, `/up` 200, a missing page stays Laravel's 404,
every response carries a correlation id and no hop-by-hop headers, Laravel's `XSRF-TOKEN` and
session cookies are scoped to `/shop`, p95 31.8 ms (budget 500 ms). PASS. Report:
`conformance-laravel.json`.

## A failure found by doing it

`systemctl reload php-fpm` returns before PHP-FPM has read its configuration again. A second pool
file that appeared right after the config test (a hand-made `[someone-else]` pool without a user)
made the reload fail after `--apply-system` had already reported success, and PHP-FPM stopped. The
system step now waits until the service is active and the pool's socket exists (10 s), and undoes
the install and reloads again otherwise.
