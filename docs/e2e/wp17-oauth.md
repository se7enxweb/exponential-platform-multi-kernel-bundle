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

## What R16 still needs

1. **OpenID Connect in Exponential's OAuth server** (ID token, userinfo, end-session, JWKS,
   `openid` scope, scopes on tokens). That is a kernel feature of Exponential, outside this
   bridge; the AC asks for *OIDC* client libraries, which need it.
2. **Role-map scopes**: needs scopes on Exponential's tokens (item 1).
3. **Client libraries end to end** (PHP, Python, Ruby: login, refresh, logout) against a throwaway
   Exponential 6.0.15 install on nas. Login and refresh with plain OAuth 2.0 libraries can be shown
   before item 1; logout and claims cannot.

R16 moves from not built to partial.
