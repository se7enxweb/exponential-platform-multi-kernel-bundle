#!/usr/bin/env python3
"""R12 against an Exponential 6.0.15 target that lists the platform in [HTTPHeaderSettings]
TrustedProxies[] (with ClientIpByCustomHTTPHeader=X-Forwarded-For). A visitor's forged forwarded
headers do not survive the platform; the target sees the visitor and the public host. A direct
request from an untrusted address is not believed either. The target serves trusted_proxy_probe.php.
Environment: MKB_HOST_URL (the platform), MKB_TARGET_HOST, MKB_TARGET_URL, MKB_UNTRUSTED_SOURCE (a
local address that is not a trusted proxy, e.g. 127.0.0.2)."""
import json, os, subprocess

forged = ['-H', 'X-Forwarded-For: 6.6.6.6', '-H', 'X-Forwarded-Host: evil.example', '-H', 'X-Forwarded-Proto: https']
def probe(url, *args):
    return json.loads(subprocess.check_output(['curl', '-s', *args, *forged, url + '/trusted_proxy_probe.php'], text=True))

out = {}
out['via_platform'] = probe(os.environ['MKB_HOST_URL'], '-H', 'Host: ' + os.environ['MKB_TARGET_HOST'])
out['direct_untrusted'] = probe(os.environ['MKB_TARGET_URL'], '--interface', os.environ.get('MKB_UNTRUSTED_SOURCE', '127.0.0.2'))
v, d = out['via_platform'], out['direct_untrusted']
out['pass'] = (v['client_ip'] != '6.6.6.6' and v['hostname'] == os.environ['MKB_TARGET_HOST'] and v['https'] is False
               and d['client_ip'] == d['remote_addr'] and 'evil' not in d['hostname'] and d['https'] is False)
print(json.dumps(out))
