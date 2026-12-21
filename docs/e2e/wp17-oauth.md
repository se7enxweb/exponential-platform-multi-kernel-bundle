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
two-factor enforcement off, served by `php -S` on 127.0.0.1) on a throwaway test host. Scripts: `spike/wp17/`.

1. `register_client.php` registers `exp-mkb-test-shop` (public, redirect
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

## OpenID Connect: bridge side ready, run plan (owner decision 2026-12-21)

The owner approved OpenID Connect for R16, built in the Exponential kernel (a separate pull
request). The bridge does not build it; its side is ready:

- `kernel:add --identity=oidc`: the same public PKCE client, plus `identity.discovery`
  (`<issuer>/.well-known/openid-configuration`) and `identity.scopes` (`openid profile email`).
- `Identity\OAuth\Discovery`: the OIDC discovery document first, the OAuth metadata otherwise.
- `ServerMetadata`: `jwksUri()`, `userinfoEndpoint()`, `endSessionEndpoint()`,
  `idTokenAlgorithms()`; `oidc()` / `missingForOidc()` decide whether the issuer is ready.
- `kernel:doctor` reports an `oidc` instance whose issuer does not offer OpenID Connect yet.
- Tests: `OAuthTest::testDiscoveryPrefersOpenIdConfigurationAndFallsBackToOAuth`,
  `CommandsTest::testKernelAddWithOidcIdentityRecordsDiscoveryAndScopes`.

Once the kernel pull request is merged, on a throwaway test host (throwaway again, as above):

1. Rebuild the throwaway Exponential from kernel `main` (kickstarter, SQLite, two-factor off).
2. `metadata_check.php` with `Discovery`: `oidc()` true, the JWKS answers, RS256 announced.
3. `kernel:add generic --identity=oidc` in the DXP test project against it; `kernel:doctor` clean.
4. Client libraries, each with OpenID Connect proper: PHP `jumbojett/openid-connect-php` (or
   league/oauth2-client with an ID-token check), Python authlib's OIDC client, Ruby
   `openid_connect`. Per library: login with PKCE and a nonce, the ID token's signature checked
   against the JWKS (`iss`, `aud`, `exp`, `nonce`), userinfo, refresh, end-session (logout), and
   the role map arriving as scopes or claims. `browser.py` signs in and consents as today.
5. Record in this document, move R16 to met in `drop-readiness.md` if every check passes.

## OpenID Connect run (2026-12-21)

The kernel's OpenID Connect pull request is merged (Exponential `main`, 729502a43c2). A fresh
throwaway install of kernel `main` on a test host (kickstarter, SQLite, two-factor off; the upgrade
step `6.0.15-oauth-openid-connect` reports its schema in place) served discovery at
`/.well-known/openid-configuration` and the JWKS at `/api/auth/v1/oauth/jwks`, with
`[OAuthSettings] Issuer` set to the test address. One public client (PKCE), signed in and
consented by `browser.py` as the throwaway administrator.

| Library | Login (PKCE S256, nonce) | ID token checked against the JWKS | userinfo | refresh | revocation, end session, JSON errors |
|---|---|---|---|---|---|
| Python: authlib 1.6.12 (OIDC `CodeIDToken`) | pass | RS256; iss, aud, exp, nonce, at_hash | pass | pass | pass, pass, pass |
| PHP: league/oauth2-client 2.10.0 + firebase/php-jwt 6.11.1 | pass, state checked | RS256; iss, aud, exp, nonce | pass | pass | |
| Ruby: oauth2 2.0.9 + jwt 2.10.3 (JWKS) | pass, state checked | RS256; iss, aud, exp, nonce | pass | pass | |

Records: `wp17-oidc-client-run.jsonl`; scripts `spike/wp17/oidc_python.py`, `oidc_php.php`,
`oidc_ruby.rb`. The Ruby `openid_connect` gem did not install on the test host's Ruby 3.0 (its
`json` dependency needs a native build), so Ruby uses the oauth2 and jwt gems, which check the same
claims. The RFC 6749 JSON error the earlier run missed is now there (`invalid_grant`).

Bridge side: `kernel:add generic --identity=oidc --oauth-issuer=<issuer>` registered its public
client in the install (`exp-mkb-<site>-<name>`, PKCE), recorded discovery and the scopes
`openid profile email`, and `kernel:doctor` found the issuer ready. The kernel refuses a public
client whose redirect is plain http on a non-loopback host, as it should; the instance uses https.

