#!/usr/bin/env python3
"""WP24: platform identity into a target platform (MKB-R11, R14). The host platform proxies the
target for the host name in MKB_TARGET_HOST. A visitor signed in to the host reaches a page of
the target that needs a signed-in user; an anonymous visitor is sent to the target's login.
Environment: MKB_HOST_URL (the host platform), MKB_TARGET_HOST, MKB_HOST_LOGIN,
MKB_HOST_PASSWORD_FILE, MKB_TARGET_PRIVATE_PATH (default /user/settings/list)."""
import http.cookiejar, json, os, urllib.error, urllib.parse, urllib.request

base = os.environ['MKB_HOST_URL']
target = os.environ['MKB_TARGET_HOST']
path = os.environ.get('MKB_TARGET_PRIVATE_PATH', '/user/settings/list')
login = os.environ.get('MKB_HOST_LOGIN', 'admin')
password = open(os.environ['MKB_HOST_PASSWORD_FILE']).read().strip()


class Stay(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a, **k):
        return None


def opener():
    jar = http.cookiejar.CookieJar()
    return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar), Stay), jar


def get(op, url, headers=None):
    try:
        r = op.open(urllib.request.Request(url, headers=headers or {}))
        return r.status, {k.lower(): v for k, v in r.headers.items()}
    except urllib.error.HTTPError as e:
        return e.code, {k.lower(): v for k, v in e.headers.items()}


out = {}
anon, _ = opener()
out['anonymous'] = get(anon, base + path, {'Host': target})
out['anonymous'] = {'status': out['anonymous'][0], 'location': out['anonymous'][1].get('location', '')}
signed, jar = opener()
signed.open(base + '/login').read()
try:
    signed.open(urllib.request.Request(base + '/login_check', urllib.parse.urlencode({'_username': login, '_password': password, '_csrf_token': 'csrf-token'}).encode(), {'Origin': base}))
except urllib.error.HTTPError as e:
    out['host_login'] = e.code
status, headers = get(signed, base + path, {'Host': target})
out['signed_in'] = {'status': status, 'location': headers.get('location', '')}
try:
    signed.open(urllib.request.Request(base + '/logout'))
except urllib.error.HTTPError:
    pass
status, headers = get(signed, base + path, {'Host': target})
out['after_logout'] = {'status': status, 'location': headers.get('location', '')}
out['pass'] = out['anonymous']['status'] in (301, 302) and 'login' in out['anonymous']['location'] and out['signed_in']['status'] == 200 and out['after_logout']['status'] in (301, 302)
print(json.dumps(out))
