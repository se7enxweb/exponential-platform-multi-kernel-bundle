<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Console;

/**
 * The --help text of every exponential:kernel:* command, in one place so the commands use the same
 * words for the same things. PHP 7.4 syntax: every branch.
 */
final class Help
{
    private const EXIT_CODES = <<<'TXT'

Exit codes: 0 OK, 1 error, 2 refused (nothing changed), 3 rolled back, 4 rollback incomplete
(see the plan file), 5 warnings.
TXT;

    private const TEXTS = [
        'kernel:add' => <<<'TXT'
Adds a foreign kernel instance. The mode is chosen by the compatibility matrix: in-process where
the kernel fits the platform's line, PHP and database, proxied otherwise (--mode forces one).
The installed profile package pins the versions; the kernel's bridge plans its own steps.

  <info>%command.full_name% wordpress --path=/blog --dry-run</info>
  <info>%command.full_name% drupal --kernel-version=11 --host=portal.example.com --pool-user=portal</info>
  <info>%command.full_name% laravel --kernel-version=13 --name=shop --path=/shop --apply-system --yes</info>

Bridge settings go through --set key=value (joomla-release, joomla-sha256, reconfigure,
pool-listen-owner). Secrets are never written: the plan names the environment variables to set.
System files change only with --apply-system. Every changing run writes a plan file to
var/multi-kernel/plans/.
TXT,
        'kernel:remove' => <<<'TXT'
Removes an instance. By default (--keep-data) only its registration goes: the instance, its routes
and its place in the fallback chain. --purge also takes its data, after backing it up into
var/multi-kernel/backup/<time>-<name>/: the configuration, its tables and the bridge's data are
dumped, its directories inside the project and its generated files are moved there. The
platform's own database is never emptied, and nothing outside the project is touched except what
a bridge lists in the plan.

  <info>%command.full_name% news --dry-run</info>
  <info>%command.full_name% news --yes</info>
  <info>%command.full_name% news --purge --yes --confirm-name=news --apply-system</info>
  <info>%command.full_name% news --refuse-if-data --yes</info>
TXT,
        'kernel:list' => <<<'TXT'
Lists the instances with their kernel, version, mode (and why), mounts, place in the fallback
chain, transport and identity mode.

  <info>%command.full_name% --format=json</info>
TXT,
        'kernel:doctor' => <<<'TXT'
Checks the setup and says how to fix what it finds: route table, mode decisions against the
compatibility matrix, principle check (no platform package requires a foreign kernel), bundled
library versions, pool PHP, profile lifecycle and last conformance result, and Composer advisory
ignores against the documented fork-evidence list.

  <info>%command.full_name%</info>
  <info>%command.full_name% blog -v</info>
TXT,
        'kernel:run' => <<<'TXT'
Runs an instance's own command line (wp-cli, artisan, drush, the Joomla console) with its
environment, and for a proxied instance with its pool's PHP and user. Code installs outside
Composer are refused.

  <info>%command.full_name% blog -- plugin list</info>
  <info>%command.full_name% shop --cron</info>
  <info>%command.full_name% shop --cron --print-timer</info>
TXT,
        'kernel:conformance' => <<<'TXT'
Runs a profile's conformance probes against a proxied instance through the platform's own proxy
path, plus the bridge's rules: correlation id, no hop-by-hop headers, cookies scoped to the public
path, no redirect to an internal address, a missing page stays a 404, and the p95 budget.

  <info>%command.full_name% portal</info>
  <info>%command.full_name% portal --profile-file=profile.yaml --samples=50 --report=var/conformance.json</info>
TXT,
        'kernel:system:apply' => <<<'TXT'
Installs an instance's generated PHP-FPM pool into the system (Plesk, Debian or RHEL layout),
tests the master configuration and reloads it, then waits until the pool's socket is there. A
failing test or reload puts the previous file back. A pool file this command did not write is
never replaced.

  <info>%command.full_name% shop --pool-php=8.4 --dry-run</info>
  <info>%command.full_name% shop --pool-php=8.4 --yes</info>
TXT,
        'kernel:advisories:refresh' => <<<'TXT'
Rebuilds the fork-evidence reference list that kernel:doctor compares Composer advisory ignores
with, from the nexus projects' composer.json, into config/exponential_multi_kernel/. Only entries
that name the 7x fork release with the fix are taken. The project's composer.json, and with it
Composer's advisory block, is never touched.

  <info>%command.full_name% --from=/path/to/nexus/composer.json --dry-run</info>
  <info>%command.full_name% --from=https://raw.githubusercontent.com/... --token-env=GITHUB_TOKEN</info>
TXT,
        'kernel:cache:purge' => <<<'TXT'
Purges an instance's cache tags on every configured layer at once (exponential_multi_kernel.purge):
the platform's HTTP cache, Varnish (xkey), Velocity's response cache and Cloudflare (by tag, or by
the URLs the tag index saw). Upstreams can ask for the same with a signed CloudEvent to
/_exp_mkb/events/<instance>.

  <info>%command.full_name% blog --tag=post-42</info>
  <info>%command.full_name% shop --tag=product-7 --tag=category-3 --format=json</info>
TXT,
        'kernel:sync-users' => <<<'TXT'
Writes an instance's link table (MKB-R17): every enabled platform user with the upstream roles the
instance's role map gives them, to var/multi-kernel/links/<instance>.json. Only the user id, the
login and the mapped roles leave the platform; users the map gives no role are listed unlinked.

  <info>%command.full_name% blog --dry-run</info>
  <info>%command.full_name% blog --format=json</info>

The role map is part of the instance's identity settings:
  identity: { mode: assertion, keys: ..., role_map: { ROLE_EXP_ADMINISTRATOR: administrator, ROLE_EXP_EDITOR: editor } }
TXT,
        'kernel:status' => <<<'TXT'
Shows each instance, how its routes treat responses (prefix stripped, body rewritten or passed
through as it is) and whether a proxied upstream answers a connection. Exit code 5 when one
does not.

  <info>%command.full_name%</info>
  <info>%command.full_name% --format=json --timeout=1</info>

Body rewriting is off by default and opt in per route (MKB-R19):
  routes:
      blog: { upstream: blog, path: /blog, rewrite_body: true }
TXT,
        'kernel:hub' => <<<'TXT'
The shared layer (MKB-R25 to R28): foreign applications publish content summaries (signed
CloudEvents to /_exp_mkb/events/<instance>, or a feed imported here); the platform serves them
with the menu contract and unified search under /_exp_mkb/ (REST, GraphQL, OpenAPI), filtered by
each reader's visibilities.

  <info>%command.full_name% install</info>
  <info>%command.full_name% import blog --feed=https://blog.example.com/feed.json --prune</info>
  <info>%command.full_name% import wiki --feed=var/wiki.atom --visibility=members</info>
TXT,
        'kernel:route:list' => <<<'TXT'
Lists the routes in the order the matcher tries them, with the legacy fallback last.

  <info>%command.full_name% --format=json</info>
TXT,
        'kernel:route:match' => <<<'TXT'
Shows which route wins for a URL, and why the others do not.

  <info>%command.full_name% https://www.example.com/blog/hello</info>
  <info>%command.full_name% /shop --host=www.example.com --method=POST --format=json</info>
TXT,
        'kernel:route:add' => <<<'TXT'
Adds a route to the route table; the table is validated before it is written.

  <info>%command.full_name% blog-feed --upstream=blog --path=/feed --priority=10</info>
  <info>%command.full_name% docs --upstream=docs --host=docs.example.com --routing=edge</info>
TXT,
        'kernel:route:remove' => <<<'TXT'
Removes a route from the route table.

  <info>%command.full_name% blog-feed --dry-run</info>
TXT,
        'kernel:route:export' => <<<'TXT'
Writes the routes marked "routing: edge" for a web server, in the matcher's order: Apache
(mod_rewrite, also read by LiteSpeed), nginx, Caddy/FrankenPHP or Velocity. --check runs the
server's own configuration test on a throwaway copy.

  <info>%command.full_name% --server=nginx --check</info>
  <info>%command.full_name% --server=apache --output=var/multi-kernel/edge.conf</info>
TXT,
    ];

    public static function text(string $command): string
    {
        return (self::TEXTS[$command] ?? '') . "\n" . self::EXIT_CODES;
    }
}
