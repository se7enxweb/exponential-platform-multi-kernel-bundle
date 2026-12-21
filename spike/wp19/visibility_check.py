#!/usr/bin/env python3
"""WP19 on a throwaway test host: the visibility sets (MKB-R28) through a real platform login on the DXP 6 project:
anonymous, a member, an editor and the administrator each list /_exp_mkb/summaries."""
import hashlib, hmac, http.cookiejar, json, os, re, time, html, urllib.parse, urllib.request

BASE = "http://127.0.0.1:8623"
secret = next(l.split("=", 1)[1].strip() for l in open(os.environ["MKB_TEST_PROJECT"] + "/.env.local") if l.startswith("MKB_BLOG_WEBHOOK_SECRET="))
admin_pw = open(os.environ["MKB_PLATFORM_ADMIN_PASSWORD_FILE"]).read().strip()
reader_pw = os.environ["MKB_READER_PASSWORD"]

def event(ev):
    body = json.dumps(ev).encode()
    t = str(int(time.time()))
    sig = hmac.new(secret.encode(), t.encode() + b"." + body, hashlib.sha256).hexdigest()
    req = urllib.request.Request(BASE + "/_exp_mkb/events/blog", body, {"Content-Type": "application/json", "X-Exp-Mkb-Signature": f"t={t},v1={sig}"})
    return urllib.request.urlopen(req).status

run = os.urandom(3).hex()
for vis in ["public", "members", "editors", "private"]:
    event({"specversion": "1.0", "type": "com.exponential.mkb.summary.upsert", "source": "https://blog.internal", "id": f"v-{run}-{vis}",
           "data": {"id": f"vis-{vis}", "type": "post", "title": f"Visibility {vis} {run}", "url": f"https://www.example.com/blog/{vis}", "visibility": vis}})

def reader(login, password):
    jar = http.cookiejar.CookieJar()
    class Stay(urllib.request.HTTPRedirectHandler):
        def redirect_request(self, *a, **k):  # the login answers 302; the cookie is what counts
            return None
    op = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar), Stay)
    if login:
        page = op.open(BASE + "/login").read().decode()
        token = re.search(r'name="_csrf_token"\s+value="([^"]+)"', page)
        form = {"_username": login, "_password": password}
        if token:
            form["_csrf_token"] = html.unescape(token.group(1))
        # The platform's login form uses stateless CSRF: a same-origin request is the proof.
        try:
            op.open(urllib.request.Request(BASE + "/login_check", urllib.parse.urlencode(form).encode(), {"Origin": BASE}))
        except urllib.error.HTTPError as e:
            assert e.code == 302 and not e.headers.get("Location", "").endswith("/login"), f"login of {login} failed"
    res = op.open(BASE + "/_exp_mkb/summaries?q=" + run)
    ids = [i["id"] for i in json.loads(res.read())["items"]]
    return sorted(ids), res.headers.get("Cache-Control", "")

out = {}
for name, login, pw in [("anonymous", None, None), ("member", "mkbmember", reader_pw), ("editor", "mkbeditor", reader_pw), ("admin", "admin", admin_pw)]:
    ids, cc = reader(login, pw)
    out[name] = {"ids": ids, "cache_control": cc}
for vis in ["public", "members", "editors", "private"]:
    event({"specversion": "1.0", "type": "com.exponential.mkb.summary.delete", "source": "https://blog.internal", "id": f"d-{run}-{vis}", "data": {"id": f"vis-{vis}"}})
expected = {"anonymous": ["vis-public"], "member": ["vis-members", "vis-public"], "editor": ["vis-editors", "vis-members", "vis-public"], "admin": ["vis-editors", "vis-members", "vis-private", "vis-public"]}
out["pass"] = all(out[k]["ids"] == v for k, v in expected.items())
print(json.dumps(out))
