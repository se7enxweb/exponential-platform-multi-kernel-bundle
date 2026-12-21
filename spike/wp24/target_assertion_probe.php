<?php
// WP24: signs an assertion for one request with the bundle's own signer and sends it straight to a
// target platform, to check the target side alone. Environment: MKB_BUNDLE_DIR, MKB_KEY_FILE (base64
// key), MKB_TARGET_URL, MKB_AUDIENCE, MKB_LOGIN, MKB_PATH.
require getenv('MKB_BUNDLE_DIR') . '/vendor/autoload.php';
use Exponential\MultiKernel\Identity\{AssertionSigner, Identity, KeyRing};
$key = base64_decode(trim((string) file_get_contents((string) getenv('MKB_KEY_FILE'))), true);
$path = (string) getenv('MKB_PATH');
$token = (new AssertionSigner(new KeyRing(['k1' => $key])))->sign(new Identity('14', (string) getenv('MKB_LOGIN')), (string) getenv('MKB_AUDIENCE'), 'GET', $path, '', 'probe');
foreach (['without' => null, 'with' => $token] as $name => $t) {
    $ctx = stream_context_create(['http' => ['ignore_errors' => true, 'follow_location' => 0, 'header' => null === $t ? '' : "X-Exp-Kernel-Identity: $t\r\n"]]);
    @file_get_contents(getenv('MKB_TARGET_URL') . $path, false, $ctx);
    preg_match('#HTTP/\S+ (\d+)#', $http_response_header[0] ?? '', $m);
    $loc = '';
    foreach ($http_response_header ?? [] as $h) { if (0 === stripos($h, 'location:')) { $loc = trim(substr($h, 9)); } }
    echo "$name assertion: {$m[1]} $loc\n";
}
