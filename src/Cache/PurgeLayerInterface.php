<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Cache;

/**
 * One cache layer a purge reaches (MKB-R23): the platform's HTTP cache, Varnish, Velocity's response
 * cache, Cloudflare. A layer that purges by URL gets the URLs the tag index knows for the tags.
 * PHP 7.4 syntax: every branch.
 */
interface PurgeLayerInterface
{
    public function name(): string;

    /**
     * @param list<string> $tags          namespaced tags, `<instance>:<tag>`
     * @param list<string> $urls          absolute URLs the tags were seen on
     * @param string       $correlationId the id of the request or event that asked for the purge
     *                                    (MKB-R13); a layer that calls out sends it as x-request-id
     *
     * @return array{ok: bool, detail: string}
     */
    public function purge(array $tags, array $urls, string $correlationId = ''): array;
}
