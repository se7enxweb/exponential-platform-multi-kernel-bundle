<?php
// R23 against a real Velocity: a page in Velocity's response cache is a HIT, one purge through the
// bundle's dispatcher (tag -> URL from the tag index -> VelocityPurgeLayer -> POST /Q/api/cache/purge)
// makes the next request a MISS with a new page. Environment: MKB_VELOCITY_URL (the site, also the
// panel), MKB_VELOCITY_TOKEN_FILE (the dashboard token, Q.dashboard.token), MKB_PAGE (default /page),
// MKB_INDEX_DIR (a throwaway directory for the tag index).
require __DIR__ . '/../../vendor/autoload.php';
use Exponential\MultiKernel\Cache\{PurgeDispatcher, StreamHttpSender, TagUrlIndex, VelocityPurgeLayer};
$base = rtrim((string) getenv('MKB_VELOCITY_URL'), '/');
$page = (string) (getenv('MKB_PAGE') ?: '/page');
$get = static function () use ($base, $page): array {
    $body = (string) @file_get_contents($base . $page, false, stream_context_create(['http' => ['ignore_errors' => true]]));
    $cache = '';
    foreach ($http_response_header ?? [] as $h) { if (0 === stripos($h, 'x-cache:')) { $cache = trim(substr($h, 8)); } }
    return [$cache ?: 'MISS', $body];
};
$index = new TagUrlIndex((string) getenv('MKB_INDEX_DIR'));
$index->record(['site:page-1'], $base . $page);
$out = [];
[$out['first']] = $get();
[$out['second'], $before] = $get();
$results = (new PurgeDispatcher([new VelocityPurgeLayer($base, new StreamHttpSender(), trim((string) @file_get_contents((string) getenv('MKB_VELOCITY_TOKEN_FILE'))))], $index))->purge(['site:page-1'], 'r23-velocity');
$out['purge'] = $results;
[$out['after_purge'], $after] = $get();
[$out['again']] = $get();
$out['new_page'] = $before !== $after;
$out['pass'] = 'HIT' === $out['second'] && 'MISS' === $out['after_purge'] && $out['new_page'] && 'HIT' === $out['again'];
echo json_encode($out, JSON_PRETTY_PRINT), "\n";
