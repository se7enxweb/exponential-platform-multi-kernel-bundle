# WP17: OAuth 2.0 with PKCE against Exponential (MKB-R16), started 2026-12-20

An upstream with its own login stack logs its users in with the platform's Exponential as the
OAuth authorization server, instead of trusting the signed assertion.

## What exists in Exponential (6.0.15 and later)

Read from the kernel (`kernel/private/rest/classes/oauth/`, `bin/php/expoauthclient.php`):

- authorization code grant with PKCE (S256; `plain` only when `AllowPlainPkce` is on), public
  clients without a secret, refresh-token rotation with reuse detection;
- server metadata (RFC 8414) at `/.well-known/oauth-authorization-server` and
  `{ApiPrefix}/auth/v1/oauth/metadata`;
- client registration on the command line: `exp:oauth:client create --public --client-id=...
  --redirect-uri=... --json` (no delete action; Setup > oAuth admin removes clients).

What it does **not** offer yet: OpenID Connect. There is no ID token, no `userinfo_endpoint`, no
`end_session_endpoint`, no `jwks_uri`, no `openid` scope and no scopes on tokens
(`exp_token_scopes: false`).

## What the bridge does now

| Piece | Where | Tests |
|---|---|---|
| `kernel:add --identity=oauth`: registers the instance as a public client (`exp-mkb-<site>-<name>`, found again on a second run), records `client_id`, `issuer` (`--oauth-issuer` or `%env(EXP_MKB_OAUTH_ISSUER)%`) and `redirect_uris` (`--oauth-redirect-uri`, default `<public base>/oauth/callback`); no signed assertion is sent to such an instance | `Console\KernelAddCommand`, `Identity\OAuth\ClientRegistration` | `CommandsTest::testKernelAddWithOAuthIdentityRegistersAPublicClient`, `OAuthTest` |
| PKCE (RFC 7636, S256) | `Identity\OAuth\Pkce` | RFC 7636 Appendix B vector |
| Server metadata check: what a public client needs (code, S256, authorization code grant, matching issuer), and what an OIDC client would miss | `Identity\OAuth\ServerMetadata` | Exponential's own document, refusals |

## Client libraries against a real Exponential (2026-12-21)

A throwaway Exponential (kernel `main` at 2a9b93f4, SQLite, the `sevenx_site` package, no live data,
two-factor enforcement off, served by `php -S` on 127.0.0.1) on nas. Scripts: `spike/wp17/`.

1. `register_client.php` registers `exp-mkb-nas-shop` (public, redirect
   `http://127.0.0.1/oauth/callback`, any loopback port) through the bundle's
   `ClientRegistration` step, the same as `kernel:add --identity=oauth`. A second run finds it
   ("existing") instead of creating another.
2. `metadata_check.php`: the real metadata document passes `ServerMetadata` for a public client
   with refresh tokens; OIDC is missing `userinfo_endpoint`, `end_session_endpoint`, `jwks_uri`
   and the `openid` scope.
3. Each library builds its own authorization URL with PKCE S256; `browser.py` plays the person
   (signs in, clicks Authorize) and hands back the callback; the library checks `state`, redeems
   the code with the verifier, refreshes, and tries the first refresh token again:

| Library | Login (code + PKCE) | Refresh | Rotation | Reused refresh token refused |
|---|---|---|---|---|
| PHP: league/oauth2-client 2.10.0 | pass | pass | pass | pass (the error is not JSON, see below) |
| Python: authlib 1.6.12 | pass | pass | pass | pass |
| Ruby: oauth2 2.0.9 | pass | pass | pass | pass |

Two runs each, all green (`wp17-client-run.jsonl`).

**Found in Exponential:** the token endpoint answers errors as `text/html` with
`invalid_grant: ...`, not the JSON object of RFC 6749 section 5.2. Python's and Ruby's libraries
still see the refusal; league/oauth2-client cannot parse it and throws a generic exception.
A kernel fix (owner decision, the kernel is not this bridge's to change).

## What R16 still needs

1. **OpenID Connect in Exponential's OAuth server** (ID token, userinfo, end-session, JWKS,
   `openid` scope, scopes on tokens). That is a kernel feature of Exponential, outside this
   bridge; the AC asks for *OIDC* client libraries, which need it.
2. **Role-map scopes**: needs scopes on Exponential's tokens (item 1).
3. **Logout and claims**: login and refresh are shown above with PHP, Python and Ruby libraries;
   logout (end-session) and claims need item 1.
4. **RFC 6749 error bodies** from the token endpoint (see above).

R16 moves from not built to partial.
