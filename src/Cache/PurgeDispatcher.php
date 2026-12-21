<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Cache;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * One purge, every layer (MKB-R23): the tags go to each configured layer, the URLs the tag index
 * knows for them go along for layers that purge by URL. One log line per layer, with the
 * correlation id of the request or event that asked for it. PHP 7.4 syntax: every branch.
 */
final class PurgeDispatcher
{
    /** @var iterable<PurgeLayerInterface> */
    private $layers;

    /** @var TagUrlIndex|null */
    private $index;

    /** @var LoggerInterface */
    private $logger;

    /** @param iterable<PurgeLayerInterface> $layers */
    public function __construct(iterable $layers, ?TagUrlIndex $index = null, ?LoggerInterface $logger = null)
    {
        $this->layers = $layers;
        $this->index = $index;
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * @param list<string> $tags namespaced tags
     *
     * @return array<string, array{ok: bool, detail: string}> by layer name
     */
    public function purge(array $tags, string $correlationId): array
    {
        $tags = array_values(array_unique(array_filter($tags, static function (string $t): bool {
            return '' !== $t;
        })));
        $urls = null !== $this->index ? $this->index->urls($tags) : [];
        $results = [];
        foreach ($this->layers as $layer) {
            $result = $layer->purge($tags, $urls, $correlationId);
            $results[$layer->name()] = $result;
            $this->logger->log($result['ok'] ? 'info' : 'error', 'Multi-kernel purge', [
                'correlation_id' => $correlationId, 'layer' => $layer->name(), 'tags' => \count($tags), 'urls' => \count($urls), 'ok' => $result['ok'], 'detail' => $result['detail'],
            ]);
        }
        $failed = array_filter($results, static function (array $r): bool {
            return !$r['ok'];
        });
        if (null !== $this->index && [] === $failed) {
            $this->index->forget($tags);
        }

        return $results;
    }
}
