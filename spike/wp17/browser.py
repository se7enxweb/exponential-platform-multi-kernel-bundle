#!/usr/bin/env python3
"""The person in the browser, for the WP17 client-library run on a throwaway test host: opens the authorization URL a
client library built, signs in to the throwaway Exponential as its administrator, clicks Authorize,
and prints the redirect the site answers with (the app's callback with code and state).
Usage: browser.py <authorization url>"""
import os
import html, re, sys, requests

B = os.environ.get('MKB_ISSUER', 'http://127.0.0.1:8611')
url = sys.argv[1]
s = requests.Session()
r = s.get(url)
form = re.search(r'<form[^>]*name="loginform".*?</form>', r.text, re.S)
if form:
    fields = {k: html.unescape(v) for k, v in re.findall(r'<input[^>]*type="hidden"[^>]*name="([^"]+)"[^>]*value="([^"]*)"', form.group(0))}
    fields.update({'Login': 'admin', 'Password': open(os.environ['MKB_TARGET_ADMIN_PASSWORD_FILE']).read().strip(), 'LoginButton': 'Login'})
    r = s.post(B + '/site/user/login', data=fields)
consent = re.search(r'<form[^>]*action="([^"]*oauth/authorize)".*?</form>', r.text, re.S)
if not consent:
    sys.exit('no consent form at ' + r.url)
fields = {k: html.unescape(v) for k, v in re.findall(r'<input[^>]*type="hidden"[^>]*name="([^"]+)"[^>]*value="([^"]*)"', consent.group(0))}
fields['AuthorizeButton'] = 'Authorize'
r = s.post(B + consent.group(1), data=fields, allow_redirects=False)
if r.status_code not in (301, 302, 303) or 'location' not in r.headers:
    sys.exit('no redirect after Authorize: %d' % r.status_code)
print(r.headers['location'])
