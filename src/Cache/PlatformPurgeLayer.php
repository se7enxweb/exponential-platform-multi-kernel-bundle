<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Cache;

/**
 * The platform's own HTTP cache, through its purge client: Exponential's
 * `ibexa.http_cache.purge_client` (`purge(array $tags)`; local Symfony cache or Varnish, whichever
 * the platform runs) or FOSHttpCache's cache manager (`invalidateTags()` then `flush()`).
 * PHP 7.4 syntax: every branch.
 */
final class PlatformPurgeLayer implements PurgeLayerInterface
{
    /** @var object */
    private $client;

    /** @param object $client */
    public function __construct($client)
    {
        $this->client = $client;
    }

    public function name(): string
    {
        return 'platform';
    }

    public function purge(array $tags, array $urls, string $correlationId = ''): array
    {
        if ([] === $tags) {
            return ['ok' => true, 'detail' => 'no tags'];
        }
        try {
            if (method_exists($this->client, 'invalidateTags')) {
                $this->client->invalidateTags($tags);
                if (method_exists($this->client, 'flush')) {
                    $this->client->flush();
                }
            } elseif (method_exists($this->client, 'purge')) {
                $this->client->purge($tags);
            } else {
                return ['ok' => false, 'detail' => 'the purge client has neither purge() nor invalidateTags()'];
            }
        } catch (\Throwable $e) {
            return ['ok' => false, 'detail' => \get_class($e) . ': ' . $e->getMessage()];
        }

        return ['ok' => true, 'detail' => sprintf('%d tags', \count($tags))];
    }
}
