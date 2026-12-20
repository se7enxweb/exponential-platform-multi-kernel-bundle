<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Proxy;

/**
 * Sends one prepared request to an upstream (decision 26): FastCGI, internal HTTP, ...
 */
interface TransportInterface
{
    /**
     * @param array<string, string> $headers lower-case names, already normalized and signed
     *
     * @return array{status: int, headers: array<string, list<string>>, body: string}
     *
     * @throws UpstreamException
     */
    public function send(string $method, string $path, string $query, array $headers, string $body, ProxyRequestInfo $info): array;
}
