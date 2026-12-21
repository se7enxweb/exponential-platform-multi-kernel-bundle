<?php
// R16, PHP: league/oauth2-client (PKCE S256) with the ID token checked by firebase/php-jwt against
// the provider's JWKS (signature, iss, aud, exp, nonce), then userinfo and refresh. Environment:
// MKB_PHP_VENDOR (a vendor dir with both libraries), MKB_ISSUER, MKB_CLIENT_ID, MKB_REDIRECT_URI,
// MKB_TARGET_ADMIN_PASSWORD_FILE (for browser.py).
require getenv('MKB_PHP_VENDOR') . '/autoload.php';
use Firebase\JWT\{JWK, JWT};
use League\OAuth2\Client\Provider\GenericProvider;
$issuer = rtrim((string) getenv('MKB_ISSUER'), '/');
$clientId = (string) getenv('MKB_CLIENT_ID');
$redirect = (string) (getenv('MKB_REDIRECT_URI') ?: 'http://127.0.0.1:9999/oauth/callback');
$conf = json_decode((string) file_get_contents($issuer . '/.well-known/openid-configuration'), true);
$out = ['library' => 'league/oauth2-client ' . \Composer\InstalledVersions::getPrettyVersion('league/oauth2-client') . ', firebase/php-jwt ' . \Composer\InstalledVersions::getPrettyVersion('firebase/php-jwt')];
$out['discovery'] = ($conf['issuer'] ?? null) === $issuer;
$provider = new GenericProvider(['clientId' => $clientId, 'redirectUri' => $redirect, 'urlAuthorize' => $conf['authorization_endpoint'], 'urlAccessToken' => $conf['token_endpoint'], 'urlResourceOwnerDetails' => $conf['userinfo_endpoint'], 'pkceMethod' => GenericProvider::PKCE_METHOD_S256, 'scopes' => 'openid profile email', 'scopeSeparator' => ' ']);
$nonce = bin2hex(random_bytes(12));
$url = $provider->getAuthorizationUrl(['nonce' => $nonce]);
$state = $provider->getState();
$pkce = $provider->getPkceCode();
$callback = trim((string) shell_exec('python3 ' . escapeshellarg(__DIR__ . '/browser.py') . ' ' . escapeshellarg($url)));
parse_str((string) parse_url($callback, PHP_URL_QUERY), $q);
$out['state'] = ($q['state'] ?? null) === $state;
$provider->setPkceCode($pkce);
$token = $provider->getAccessToken('authorization_code', ['code' => $q['code'] ?? '']);
$idToken = $token->getValues()['id_token'] ?? '';
$out['login'] = '' !== $token->getToken() && '' !== $idToken;
$keys = JWK::parseKeySet(json_decode((string) file_get_contents($conf['jwks_uri']), true));
$claims = (array) JWT::decode($idToken, $keys);
$header = json_decode((string) base64_decode(strtr(explode('.', $idToken)[0], '-_', '+/')), true);
$out['id_token'] = ['alg' => $header['alg'] ?? null, 'iss_ok' => ($claims['iss'] ?? null) === $issuer, 'aud_ok' => \in_array($clientId, (array) ($claims['aud'] ?? []), true), 'nonce_ok' => ($claims['nonce'] ?? null) === $nonce];
$owner = $provider->getResourceOwner($token)->toArray();
$out['userinfo'] = ($owner['sub'] ?? null) === ($claims['sub'] ?? '');
$new = $provider->getAccessToken('refresh_token', ['refresh_token' => $token->getRefreshToken()]);
$out['refresh'] = $new->getToken() !== $token->getToken();
$out['pass'] = $out['discovery'] && $out['state'] && $out['login'] && !\in_array(false, $out['id_token'], true) && $out['userinfo'] && $out['refresh'];
echo json_encode($out), "\n";
