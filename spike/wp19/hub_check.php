<?php
// WP19 on a throwaway test host: the shared layer of the DXP 6.x test project (served on 127.0.0.1:8623) end to end:
// a signed summary event is queryable in REST and GraphQL within 10 s, a delete event removes it,
// the schemas are published, the menu fragment is tagged. Anonymous reader.
require __DIR__ . '/../../vendor/autoload.php';
use Exponential\MultiKernel\Webhook\CloudEventVerifier;
$base = 'http://127.0.0.1:8623/_exp_mkb';
$secret = '';
foreach (file(getenv('MKB_TEST_PROJECT') . '/.env.local') ?: [] as $line) {
    if (0 === strpos($line, 'MKB_BLOG_WEBHOOK_SECRET=')) {
        $secret = trim(substr($line, strlen('MKB_BLOG_WEBHOOK_SECRET=')));
    }
}
$http = static function (string $method, string $url, string $body = '', array $headers = []): array {
    $h = '';
    foreach ($headers as $k => $v) {
        $h .= "$k: $v\r\n";
    }
    $ctx = stream_context_create(['http' => ['method' => $method, 'header' => $h, 'content' => $body, 'ignore_errors' => true, 'timeout' => 10]]);
    $handle = @fopen($url, 'r', false, $ctx);
    if (false === $handle) {
        return [0, '', []];
    }
    $meta = stream_get_meta_data($handle)['wrapper_data'] ?? [];
    $content = (string) stream_get_contents($handle);
    fclose($handle);
    preg_match('#HTTP/\S+ (\d{3})#', implode("\n", $meta), $m);
    return [(int) ($m[1] ?? 0), $content, $meta];
};
$event = static function (string $type, string $id, array $data) use ($secret, $http, $base): int {
    $body = (string) json_encode(['specversion' => '1.0', 'type' => $type, 'source' => 'https://blog.internal', 'id' => $id, 'data' => $data]);
    return $http('POST', $base . '/events/blog', $body, ['Content-Type' => 'application/cloudevents+json', 'X-Exp-Mkb-Signature' => CloudEventVerifier::sign($secret, $body, time())])[0];
};
$out = [];
$id = 'wp19-' . bin2hex(random_bytes(3));
$t = microtime(true);
$out['upsert'] = $event(CloudEventVerifier::TYPE_SUMMARY_UPSERT, 'ev-' . $id, ['id' => $id, 'type' => 'post', 'title' => 'Hub check ' . $id, 'url' => 'https://www.example.com/blog/' . $id, 'language' => 'eng-GB', 'summary' => 'Published through the hub', 'tags' => ['hub'], 'visibility' => 'public']);
$rest = json_decode($http('GET', $base . '/summaries?q=' . $id)[1], true);
$out['rest_found'] = [$id] === array_column($rest['items'] ?? [], 'id');
$gql = json_decode($http('POST', $base . '/graphql', (string) json_encode(['query' => sprintf('{ summary(instance: "blog", id: "%s") { title url } }', $id)]), ['Content-Type' => 'application/json'])[1], true);
$out['graphql_found'] = 'Hub check ' . $id === ($gql['data']['summary']['title'] ?? null);
$out['seconds_to_queryable'] = round(microtime(true) - $t, 3);
$out['members_hidden'] = (function () use ($event, $http, $base, $id): bool {
    $event(CloudEventVerifier::TYPE_SUMMARY_UPSERT, 'ev-m-' . $id, ['id' => 'm-' . $id, 'type' => 'post', 'title' => 'Members only', 'url' => 'https://www.example.com/blog/m', 'visibility' => 'members']);
    return 404 === $http('GET', $base . '/summaries/blog/m-' . $id)[0];
})();
$out['delete'] = $event(CloudEventVerifier::TYPE_SUMMARY_DELETE, 'ev-d-' . $id, ['id' => $id]);
$out['gone'] = [] === json_decode($http('GET', $base . '/summaries?q=' . $id)[1], true)['items'];
$event(CloudEventVerifier::TYPE_SUMMARY_DELETE, 'ev-dm-' . $id, ['id' => 'm-' . $id]);
$out['openapi'] = '3.1.0' === (json_decode($http('GET', $base . '/openapi.json')[1], true)['openapi'] ?? null);
$out['schema_graphql'] = false !== strpos($http('GET', $base . '/schema.graphql')[1], 'type Summary');
[$status, $html, $meta] = $http('GET', $base . '/menu.html');
$out['menu_html'] = 200 === $status && false !== strpos($html, '<ul class="exp-mkb-menu">');
$out['menu_tagged'] = 1 === preg_match('/^xkey:.*exp-mkb:menu/mi', implode("\n", $meta));
$out['feed_items'] = count(json_decode($http('GET', $base . '/summaries?instance=wiki')[1], true)['items'] ?? []);
echo json_encode($out), "\n";
