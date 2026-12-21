#!/usr/bin/env python3
"""WP17 client-library run, Python: authlib's OAuth2Session (PKCE S256) against the throwaway Exponential on a throwaway test host."""
import os
import json, subprocess, sys, requests, authlib
from authlib.integrations.requests_client import OAuth2Session
from authlib.common.security import generate_token

meta = requests.get('http://127.0.0.1:8611/.well-known/oauth-authorization-server').json()
client = OAuth2Session('exp-mkb-test-shop', redirect_uri='http://127.0.0.1:9999/oauth/callback', code_challenge_method='S256', token_endpoint_auth_method='none')
verifier = generate_token(48)
url, state = client.create_authorization_url(meta['authorization_endpoint'], code_verifier=verifier)
callback = subprocess.check_output([sys.executable, os.path.join(os.path.dirname(os.path.abspath(__file__)), 'browser.py'), url], text=True).strip()
out = {'library': 'authlib ' + authlib.__version__}
token = client.fetch_token(meta['token_endpoint'], authorization_response=callback, code_verifier=verifier, state=state)
out['state'] = True
out['login'] = bool(token.get('access_token')) and bool(token.get('refresh_token'))
first_refresh = token['refresh_token']
new = client.refresh_token(meta['token_endpoint'], refresh_token=first_refresh)
out['refresh'] = bool(new.get('access_token')) and new['access_token'] != token['access_token']
out['rotation'] = bool(new.get('refresh_token')) and new['refresh_token'] != first_refresh
try:
    client.refresh_token(meta['token_endpoint'], refresh_token=first_refresh)
    out['reuse_refused'] = False
except Exception:
    out['reuse_refused'] = True
print(json.dumps(out))
