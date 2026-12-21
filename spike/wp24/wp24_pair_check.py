#!/usr/bin/env python3
"""WP24 on a throwaway test host: the DXP 6.x test project (127.0.0.1:8623) proxies the throwaway Exponential 6.0.15
for the host legacy6015.local. Signs in to the target through the platform, checks the target's
session survives the proxy (prefixed cookie, never the platform's), then takes the target down and
checks the platform's branded page with its correlation id."""
import os
import html, json, re, subprocess, sys, requests

P = 'http://127.0.0.1:8623'
H = {'Host': 'legacy6015.local'}
s = requests.Session()
out = {}
r = s.get(P + '/user/login', headers=H, allow_redirects=False)
form = re.search(r'<form[^>]*action="([^"]+)"[^>]*name="loginform".*?</form>', r.text, re.S)
out['login_form'] = r.status_code == 200 and bool(form)
fields = {k: html.unescape(v) for k, v in re.findall(r'<input[^>]*type="hidden"[^>]*name="([^"]+)"[^>]*value="([^"]*)"', form.group(0))}
fields.update({'Login': 'admin', 'Password': open(os.environ['MKB_TARGET_ADMIN_PASSWORD_FILE']).read().strip(), 'LoginButton': 'Login', 'RedirectURI': '/user/edit'})
r = s.post(P + form.group(1), data=fields, headers=H, allow_redirects=False)
out['login_status'] = r.status_code
out['cookies'] = sorted(c.name for c in s.cookies)
loc = r.headers.get('location', '')
out['redirect_public'] = loc.startswith('http://legacy6015.local') or loc.startswith('/')
# /user/edit shows the login form to anonymous visitors, the account to a signed-in one.
anonymous = requests.get(P + '/user/edit', headers=H)
mine = s.get(P + '/user/edit', headers=H)
out['signed_in_page'] = 'name="loginform"' in anonymous.text and 'name="loginform"' not in mine.text
subprocess.run(['pkill', '-f', 'php -S 127.0.0.1:8611'], check=False)
r = requests.get(P + '/', headers=H)
out['target_down_status'] = r.status_code
out['branded_page_has_id'] = bool(r.headers.get('x-request-id')) and r.headers.get('x-request-id', 'x') in r.text
r = requests.get(P + '/_exp_mkb/events/blog', headers={'Host': 'www.example.com'})
out['other_routes_serve'] = r.status_code == 405
print(json.dumps(out))
