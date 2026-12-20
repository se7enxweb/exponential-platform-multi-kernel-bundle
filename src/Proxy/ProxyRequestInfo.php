<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Proxy;

/** What the transport needs to know about the public request besides the headers. */
final class ProxyRequestInfo
{
    public function __construct(
        public readonly string $scheme,
        public readonly string $host,
        public readonly int $port,
        public readonly string $remoteAddr,
        public readonly string $serverAddr = '127.0.0.1',
        public readonly string $protocol = 'HTTP/1.1',
    ) {
    }
}
