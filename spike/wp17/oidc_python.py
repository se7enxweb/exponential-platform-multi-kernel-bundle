#!/usr/bin/env python3
"""R16, Python: authlib against Exponential's OpenID Connect provider. Discovery, login with PKCE
S256 and a nonce, the ID token's signature checked against the JWKS (iss, aud, exp, nonce,
at_hash), userinfo, refresh, revocation and end session. Environment: MKB_ISSUER, MKB_CLIENT_ID,
MKB_REDIRECT_URI, MKB_TARGET_ADMIN_PASSWORD_FILE (for browser.py)."""
import json, os, subprocess, sys, urllib.parse
import authlib, requests
from authlib.common.security import generate_token
from authlib.integrations.requests_client import OAuth2Session
from authlib.jose import JsonWebKey, jwt
from authlib.oidc.core import CodeIDToken

issuer = os.environ['MKB_ISSUER'].rstrip('/')
client_id = os.environ['MKB_CLIENT_ID']
redirect = os.environ.get('MKB_REDIRECT_URI', 'http://127.0.0.1:9999/oauth/callback')
out = {'library': 'authlib ' + authlib.__version__}
conf = requests.get(issuer + '/.well-known/openid-configuration').json()
out['discovery'] = conf.get('issuer') == issuer and 'openid' in conf.get('scopes_supported', ['openid'])
keys = JsonWebKey.import_key_set(requests.get(conf['jwks_uri']).json())
client = OAuth2Session(client_id, redirect_uri=redirect, scope='openid profile email', code_challenge_method='S256', token_endpoint_auth_method='none')
verifier, nonce = generate_token(48), generate_token(24)
url, state = client.create_authorization_url(conf['authorization_endpoint'], code_verifier=verifier, nonce=nonce)
callback = subprocess.check_output([sys.executable, os.path.join(os.path.dirname(os.path.abspath(__file__)), 'browser.py'), url], text=True).strip()
token = client.fetch_token(conf['token_endpoint'], authorization_response=callback, code_verifier=verifier, state=state)
out['login'] = bool(token.get('access_token')) and bool(token.get('id_token'))
claims = jwt.decode(token['id_token'], keys, claims_cls=CodeIDToken,
                    claims_options={'iss': {'essential': True, 'value': issuer}},
                    claims_params={'nonce': nonce, 'client_id': client_id, 'access_token': token['access_token']})
claims.validate()
out['id_token'] = {'alg': claims.header.get('alg'), 'sub': claims['sub'], 'aud_ok': client_id in ([claims['aud']] if isinstance(claims['aud'], str) else claims['aud']), 'nonce_ok': claims.get('nonce') == nonce, 'at_hash': 'at_hash' in claims}
info = requests.get(conf['userinfo_endpoint'], headers={'Authorization': 'Bearer ' + token['access_token']}).json()
out['userinfo'] = info.get('sub') == claims['sub'] and bool(info.get('email') or info.get('preferred_username') or info.get('name'))
new = client.refresh_token(conf['token_endpoint'], refresh_token=token['refresh_token'])
out['refresh'] = bool(new.get('access_token')) and new['access_token'] != token['access_token']
if conf.get('revocation_endpoint'):
    r = requests.post(conf['revocation_endpoint'], data={'token': new['access_token'], 'token_type_hint': 'access_token', 'client_id': client_id})
    after = requests.get(conf['userinfo_endpoint'], headers={'Authorization': 'Bearer ' + new['access_token']})
    out['revocation'] = r.status_code == 200 and after.status_code == 401
if conf.get('end_session_endpoint'):
    q = urllib.parse.urlencode({'id_token_hint': token['id_token'], 'post_logout_redirect_uri': redirect, 'state': 'bye', 'client_id': client_id})
    r = requests.get(conf['end_session_endpoint'] + '?' + q, allow_redirects=False)
    out['end_session'] = r.status_code in (302, 303) and r.headers.get('location', '').startswith(redirect)
bad = requests.post(conf['token_endpoint'], data={'grant_type': 'authorization_code', 'code': 'nope', 'client_id': client_id, 'redirect_uri': redirect, 'code_verifier': verifier})
out['json_errors'] = bad.headers.get('content-type', '').startswith('application/json') and bad.json().get('error') == 'invalid_grant'
out['pass'] = all(v for k, v in out.items() if k not in ('library', 'id_token')) and all(out['id_token'][k] for k in ('aud_ok', 'nonce_ok', 'at_hash'))
print(json.dumps(out))
