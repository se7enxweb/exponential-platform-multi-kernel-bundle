<?php
// WP18 on a throwaway test host: a signed CloudEvent POSTed to the real DXP 6 project purges the tagged page in Varnish
// (HIT -> MISS) within 5 s; unsigned and replayed events are refused.
require __DIR__ . '/../../vendor/autoload.php';
use Exponential\MultiKernel\Webhook\CloudEventVerifier;
$secret = '';
foreach (file(getenv('MKB_TEST_PROJECT') . '/.env.local') ?: [] as $line) {
    if (0 === strpos($line, 'MKB_BLOG_WEBHOOK_SECRET=')) {
        $secret = trim(substr($line, strlen('MKB_BLOG_WEBHOOK_SECRET=')));
    }
}
$xcache = static function (): string {
    $h = @get_headers('http://127.0.0.1:8622/blog/hello', true) ?: [];
    return (string) ($h['X-Cache'] ?? '?');
};
$post = static function (string $body, ?string $signature): array {
    $headers = "Content-Type: application/cloudevents+json\r\n" . (null !== $signature ? "X-Exp-Mkb-Signature: $signature\r\n" : '');
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => $headers, 'content' => $body, 'ignore_errors' => true, 'timeout' => 10]]);
    $answer = (string) @file_get_contents('http://127.0.0.1:8623/_exp_mkb/events/blog', false, $ctx);
    preg_match('#HTTP/\S+ (\d{3})#', implode("\n", $http_response_header ?? []), $m);
    return [(int) ($m[1] ?? 0), json_decode($answer, true)];
};
$xcache();
$out = ['before' => $xcache()];
$body = (string) json_encode(['specversion' => '1.0', 'type' => CloudEventVerifier::TYPE, 'source' => 'https://blog.internal', 'id' => 'wp18-' . bin2hex(random_bytes(4)), 'data' => ['tags' => ['post-1']]]);
[$status] = $post($body, null);
$out['unsigned'] = $status;
$t = microtime(true);
[$status, $answer] = $post($body, CloudEventVerifier::sign($secret, $body, time()));
$out['signed'] = $status;
$out['signed_ms'] = round((microtime(true) - $t) * 1000, 1);
$out['layers'] = array_map(static fn (array $r): bool => $r['ok'], $answer['layers'] ?? []);
$out['after'] = $xcache();
[$status] = $post($body, CloudEventVerifier::sign($secret, $body, time()));
$out['replay'] = $status;
echo json_encode($out), "\n";
