#!/usr/bin/env python3
"""R23: the platform's own HTTP cache. A proxied page is stored by the platform's cache (Ibexa's
AppCache, front controller reporting its trace in X-Probe-Cache); one exponential:kernel:cache:purge
for the upstream's tag takes it out, and the next request renders it again. Environment: MKB_HOST_URL,
MKB_HOST (the proxied host name), MKB_PROJECT (the platform project), MKB_PHP, MKB_INSTANCE, MKB_TAG,
MKB_PATH."""
import json, os, subprocess, urllib.request

base, host, path = os.environ['MKB_HOST_URL'], os.environ['MKB_HOST'], os.environ.get('MKB_PATH', '/blog/hello')

def get():
    r = urllib.request.urlopen(urllib.request.Request(base + path, headers={'Host': host}))
    return r.headers.get('X-Probe-Cache', ''), r.read().decode(), r.headers.get('X-Cache-Tags', '')

out = {}
_, first, tags = get()
trace, second, _ = get()
out['tags'] = tags
out['cached'] = 'fresh' in trace and first == second
purge = subprocess.run([os.environ.get('MKB_PHP', 'php'), 'bin/console', 'exponential:kernel:cache:purge', os.environ['MKB_INSTANCE'], '--tag=' + os.environ['MKB_TAG'], '--format=json'], cwd=os.environ['MKB_PROJECT'], capture_output=True, text=True)
start = purge.stdout.find('{')
out['purge'] = json.loads(purge.stdout[start:]) if start >= 0 else purge.stdout[-300:]
trace, third, _ = get()
out['after_purge'] = trace
out['new_page'] = third != second
trace, fourth, _ = get()
out['again'] = trace
out['pass'] = out['cached'] and 'fresh' not in out['after_purge'] and out['new_page'] and 'fresh' in trace
print(json.dumps(out))
