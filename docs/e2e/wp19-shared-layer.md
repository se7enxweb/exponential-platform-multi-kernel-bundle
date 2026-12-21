# WP19: the shared layer (MKB-R25 to R28)

Run on a throwaway test host, 2026-12-21, against the throwaway DXP 6.x test project (a throwaway project,
served by `php -S 127.0.0.1:8623`), with the platform installed into a throwaway SQLite
database (`exponential:install ibexa-oss`) and the summary read model in a second SQLite file.
No live data; the readers are throwaway users made for the run (`spike/wp19/make_users.php`).

## What was built

| Part | Code |
|---|---|
| Summary and read model (`exp_mkb_summary`, MySQL/MariaDB, PostgreSQL, SQLite) | `Hub\Summary`, `Hub\SummaryStore` |
| Ingestion: signed CloudEvents `com.exponential.mkb.summary.upsert` / `.delete` on `/_exp_mkb/events/<instance>` | `Webhook\CloudEventVerifier::event()`, `Webhook\WebhookListener` |
| Ingestion: Atom 1.0 and JSON Feed 1.1, with prune | `Hub\FeedImporter`, `exponential:kernel:hub import` |
| REST, GraphQL, published OpenAPI 3.1 and GraphQL SDL | `Hub\HubListener` (route `exponential_multi_kernel_hub`), `Resources/hub/openapi.json`, `Resources/hub/schema.graphql` |
| Unified search: the platform's own results (run as the reader) and summaries | `Hub\PlatformContentSearch`, `GET /_exp_mkb/search` |
| Menu contract: JSON and HTML fragment, tagged `exp-mkb:menu` | `Hub\MenuProvider`, `menu.json`, `menu.html` |
| Visibilities: role map, platform content roles as `ROLE_EXP_<IDENTIFIER>` | `Hub\Visibility`, `Hub\PlatformRoles` |

The platform imports the route once:

```yaml
# config/routes/exponential_multi_kernel_hub.yaml
exponential_multi_kernel_hub:
    resource: '@ExponentialMultiKernelBundle/Resources/config/routing/hub.yaml'
```

and switches the layer on with `exponential_multi_kernel.hub.enabled: true` (default off),
then `bin/console exponential:kernel:hub install`.

## Results

`docs/e2e/wp19-hub_check.json` (`spike/wp19/hub_check.php`), anonymous reader:

- a signed `summary.upsert` answered 202 and the summary was found in REST and in GraphQL
  0.08 s later (the requirement: within 10 s);
- a `members` summary is a 404 for the anonymous reader;
- a signed `summary.delete` answered 202 and the summary was gone from REST;
- `openapi.json` (3.1.0) and `schema.graphql` are served;
- `menu.html` is served with `xkey: exp-mkb:menu`, so one tag purge (WP18) reaches every page
  that embeds it;
- the JSON Feed import (`exponential:kernel:hub import wiki --feed=... --prune`) put 2 items in.

`docs/e2e/wp19-visibility_check.json` (`spike/wp19/visibility_check.py`), real platform logins
through the login form, four summaries (public, members, editors, private):

| Reader | Platform roles | Sees |
|---|---|---|
| anonymous | Anonymous | public |
| member | Member | public, members |
| editor | Editor, Member | public, members, editors |
| administrator | Administrator | public, members, editors, private |

`docs/e2e/wp19-search_check.json` (`spike/wp19/search_check.py`): one query returned the
platform's root content (source `platform`, its URL alias) and the public blog summary (source
`blog`); the editors-only summary with the same words was left out for the anonymous reader.

## Findings

- The platform's router reads the database for every path (site access languages), so the
  layer needs a working platform database, which any real installation has. The test project
  had none until this run.
- Reading one's own role assignments needs `role/read`, which editors lack; `PlatformRoles`
  reads them with the repository's `sudo()`, which needs the repository passed as the second
  argument on this platform (a `null` is a TypeError).
- The platform's login form uses stateless CSRF: a same-origin `Origin` header is the proof a
  scripted client has to send.
- Once a reader has a session, the platform marks every answer `private`; the layer itself
  marks role-dependent answers private and anonymous ones public for 60 s.
