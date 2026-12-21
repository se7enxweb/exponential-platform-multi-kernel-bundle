#!/usr/bin/env python3
"""R11: purge round trip against an Exponential target behind the platform. A target page is stored by
the platform's own HTTP cache under the target's namespaced tags; a signed CloudEvent from the target
(what its publish hook sends) takes it out, one for a tag the page does not carry leaves it, the next request renders it again and is stored again;
the same for exponential:kernel:cache:purge with another tag. The target must not run its own
HttpCache (AppCache), which keeps its tags to itself and answers private: the platform is its cache.

Environment: MKB_HOST_URL (the platform), MKB_HOST (the target's host name there), MKB_PATH,
MKB_INSTANCE, MKB_PROJECT (the platform project, for the console), MKB_PHP, MKB_WEBHOOK_SECRET_FILE
(the instance's webhook secret, one line), MKB_EVENT_TAG and MKB_CONSOLE_TAG (target tags, without
the namespace). The platform's cache keeps the tags to itself (no X-Cache-Tags to the visitor), so
the tags are shown by what a purge does."""
import hashlib, hmac, json, os, secrets, subprocess, time, urllib.request

base, host, path = os.environ['MKB_HOST_URL'], os.environ['MKB_HOST'], os.environ.get('MKB_PATH', '/')
instance = os.environ['MKB_INSTANCE']


def get():
    r = urllib.request.urlopen(urllib.request.Request(base + path, headers={'Host': host}))
    r.read()
    return {'status': r.status, 'trace': r.headers.get('X-Probe-Cache', ''), 'tags': r.headers.get('X-Cache-Tags', '')}


def fresh(g):
    return 'fresh' in g['trace']


def event(tag):
    secret = open(os.environ['MKB_WEBHOOK_SECRET_FILE']).read().strip()
    body = json.dumps({'specversion': '1.0', 'type': 'com.exponential.mkb.cache.invalidate', 'source': 'urn:exponential:target:' + instance,
                       'id': 'r11-' + secrets.token_hex(4), 'data': {'tags': [tag]}}).encode()
    t = int(time.time())
    sig = 't=%d,v1=%s' % (t, hmac.new(secret.encode(), str(t).encode() + b'.' + body, hashlib.sha256).hexdigest())
    req = urllib.request.Request(base + '/_exp_mkb/events/' + instance, body, {'Content-Type': 'application/cloudevents+json', 'X-Exp-Mkb-Signature': sig})
    try:
        r = urllib.request.urlopen(req)
        return r.status, json.loads(r.read())
    except urllib.error.HTTPError as e:
        return e.code, e.read().decode()[:200]


out = {'first': get()}
out['stored'] = get()
# Control: a tag the page does not carry leaves it stored.
other, _ = event('location-999999')
out['other_tag'] = {'status': other, 'after': get()}
status, answer = event(os.environ['MKB_EVENT_TAG'])
out['event'] = {'status': status, 'layers': {k: v.get('ok') for k, v in (answer.get('layers') or {}).items()} if isinstance(answer, dict) and isinstance(answer.get('layers'), dict) else answer}
out['after_event'] = get()
out['stored_again'] = get()
purge = subprocess.run([os.environ.get('MKB_PHP', 'php'), 'bin/console', 'exponential:kernel:cache:purge', instance, '--tag=' + os.environ['MKB_CONSOLE_TAG'], '--format=json'],
                       cwd=os.environ['MKB_PROJECT'], capture_output=True, text=True)
start = purge.stdout.find('{')
out['console'] = json.loads(purge.stdout[start:]) if start >= 0 else purge.stdout[-300:]
out['after_console'] = get()
out['stored_third'] = get()
out['pass'] = (out['first']['status'] == 200 and fresh(out['stored']) and fresh(out['other_tag']['after'])
               and status == 202 and not fresh(out['after_event']) and fresh(out['stored_again'])
               and not fresh(out['after_console']) and fresh(out['stored_third']))
print(json.dumps(out))
