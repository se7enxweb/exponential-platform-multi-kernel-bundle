<?php
// WP18 on a throwaway test host: a page in a real Varnish goes from HIT to MISS after one purge through the bundle's
// PurgeDispatcher (Varnish layer by xkey); the page with another tag stays a HIT.
require __DIR__ . '/../../vendor/autoload.php';
use Exponential\MultiKernel\Cache\PurgeDispatcher;
use Exponential\MultiKernel\Cache\StreamHttpSender;
use Exponential\MultiKernel\Cache\VarnishPurgeLayer;
$get = static function (string $path): string {
    $h = @get_headers('http://127.0.0.1:8622' . $path, true) ?: [];
    return (string) ($h['X-Cache'] ?? $h['x-cache'] ?? '?');
};
$out = ['before' => [$get('/blog/hello'), $get('/blog/hello'), $get('/blog/other'), $get('/blog/other')]];
$t = microtime(true);
$results = (new PurgeDispatcher([new VarnishPurgeLayer(['http://127.0.0.1:8622'], new StreamHttpSender())]))->purge(['blog:post-1'], 'wp18-check');
$out['purge'] = $results['varnish'];
$out['purge_ms'] = round((microtime(true) - $t) * 1000, 1);
$out['after'] = ['tagged' => $get('/blog/hello'), 'tagged_again' => $get('/blog/hello'), 'other' => $get('/blog/other')];
echo json_encode($out), "\n";
