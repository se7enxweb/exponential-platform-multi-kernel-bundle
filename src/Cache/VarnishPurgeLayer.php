<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Cache;

/**
 * Varnish servers in front of the platform, purged by tag with the xkey module: one request per
 * server (`PURGE` with `xkey-purge: <tags>` by default; `xkey-softpurge` keeps grace).
 * PHP 7.4 syntax: every branch.
 */
final class VarnishPurgeLayer implements PurgeLayerInterface
{
    /** @var list<string> */
    private $servers;

    /** @var HttpSenderInterface */
    private $http;

    /** @var string */
    private $method;

    /** @var string */
    private $header;

    /** @param list<string> $servers base URLs, e.g. http://127.0.0.1:6081 */
    public function __construct(array $servers, HttpSenderInterface $http, string $method = 'PURGE', string $header = 'xkey-purge')
    {
        $this->servers = $servers;
        $this->http = $http;
        $this->method = $method;
        $this->header = $header;
    }

    public function name(): string
    {
        return 'varnish';
    }

    public function purge(array $tags, array $urls, string $correlationId = ''): array
    {
        $failed = [];
        foreach ($this->servers as $server) {
            $r = $this->http->send($this->method, rtrim($server, '/') . '/', [$this->header => implode(' ', $tags)] + ('' !== $correlationId ? ['x-request-id' => $correlationId] : []));
            if ($r['status'] < 200 || $r['status'] >= 300) {
                $failed[] = sprintf('%s answered %d', $server, $r['status']);
            }
        }

        return [] === $failed ? ['ok' => true, 'detail' => sprintf('%d servers', \count($this->servers))] : ['ok' => false, 'detail' => implode('; ', $failed)];
    }
}
