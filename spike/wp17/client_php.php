<?php
// WP17 client-library run, PHP: league/oauth2-client (GenericProvider, PKCE S256) against the
// throwaway Exponential on a throwaway test host: login through browser.py, token, refresh, rotation, reuse refused.
require __DIR__ . '/php/vendor/autoload.php';
use League\OAuth2\Client\Provider\AbstractProvider;
use League\OAuth2\Client\Provider\GenericProvider;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;

$meta = json_decode((string) file_get_contents('http://127.0.0.1:8611/.well-known/oauth-authorization-server'), true);
$provider = new GenericProvider([
    'clientId' => 'exp-mkb-test-shop',
    'redirectUri' => 'http://127.0.0.1:9999/oauth/callback',
    'urlAuthorize' => $meta['authorization_endpoint'],
    'urlAccessToken' => $meta['token_endpoint'],
    'urlResourceOwnerDetails' => '',
    'pkceMethod' => AbstractProvider::PKCE_METHOD_S256,
]);
$url = $provider->getAuthorizationUrl();
$state = $provider->getState();
$callback = trim((string) shell_exec('python3 ' . __DIR__ . '/browser.py ' . escapeshellarg($url)));
parse_str((string) parse_url($callback, PHP_URL_QUERY), $q);
$out = ['library' => 'league/oauth2-client ' . \Composer\InstalledVersions::getPrettyVersion('league/oauth2-client'), 'state' => ($q['state'] ?? '') === $state];
$token = $provider->getAccessToken('authorization_code', ['code' => $q['code']]);
$out['login'] = '' !== $token->getToken() && null !== $token->getRefreshToken();
$refreshed = $provider->getAccessToken('refresh_token', ['refresh_token' => $token->getRefreshToken()]);
$out['refresh'] = '' !== $refreshed->getToken() && $refreshed->getToken() !== $token->getToken();
$out['rotation'] = null !== $refreshed->getRefreshToken() && $refreshed->getRefreshToken() !== $token->getRefreshToken();
try {
    $provider->getAccessToken('refresh_token', ['refresh_token' => $token->getRefreshToken()]);
    $out['reuse_refused'] = false;
} catch (IdentityProviderException $e) {
    $out['reuse_refused'] = true;
    $out['error_body'] = 'json';
} catch (\UnexpectedValueException $e) {
    // Exponential answers token errors as text/html "invalid_grant: ...", not RFC 6749 5.2 JSON.
    $out['reuse_refused'] = true;
    $out['error_body'] = 'not json';
}
echo json_encode($out), "\n";
