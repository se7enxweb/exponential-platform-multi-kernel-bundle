#!/usr/bin/env python3
"""WP19 on a throwaway test host: unified search (MKB-R26): one query returns the platform's own content and the
foreign summaries in one list, each with its source; a summary the reader may not see is left out."""
import os
import hashlib, hmac, json, time, urllib.request

BASE = "http://127.0.0.1:8623"
secret = next(l.split("=", 1)[1].strip() for l in open(os.environ["MKB_TEST_PROJECT"] + "/.env.local") if l.startswith("MKB_BLOG_WEBHOOK_SECRET="))

def event(ev):
    body = json.dumps(ev).encode()
    t = str(int(time.time()))
    sig = hmac.new(secret.encode(), t.encode() + b"." + body, hashlib.sha256).hexdigest()
    return urllib.request.urlopen(urllib.request.Request(BASE + "/_exp_mkb/events/blog", body, {"Content-Type": "application/json", "X-Exp-Mkb-Signature": f"t={t},v1={sig}"})).status

run = str(int(time.time()))
for vis in ["public", "editors"]:
    event({"specversion": "1.0", "type": "com.exponential.mkb.summary.upsert", "source": "https://blog.internal", "id": f"s-{run}-{vis}",
           "data": {"id": f"search-{vis}", "type": "post", "title": f"Platform news from the blog ({vis})", "url": f"https://www.example.com/blog/search-{vis}", "visibility": vis}})
items = json.loads(urllib.request.urlopen(BASE + "/_exp_mkb/search?q=platform").read())["items"]
for vis in ["public", "editors"]:
    event({"specversion": "1.0", "type": "com.exponential.mkb.summary.delete", "source": "https://blog.internal", "id": f"sd-{run}-{vis}", "data": {"id": f"search-{vis}"}})
sources = sorted({i["source"] for i in items})
out = {"results": [{"source": i["source"], "title": i["title"], "url": i["url"]} for i in items], "sources": sources,
       "pass": "platform" in sources and "blog" in sources and not any("editors" in i["title"] for i in items)}
print(json.dumps(out))
