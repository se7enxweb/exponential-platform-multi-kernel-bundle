<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Proxy;

/** What the transport needs to know about the public request besides the headers. */
final class ProxyRequestInfo
{
    /**
     * @readonly
     */
    public string $scheme;
    /**
     * @readonly
     */
    public string $host;
    /**
     * @readonly
     */
    public int $port;
    /**
     * @readonly
     */
    public string $remoteAddr;
    /**
     * @readonly
     */
    public string $serverAddr = '127.0.0.1';
    /**
     * @readonly
     */
    public string $protocol = 'HTTP/1.1';

    public function __construct(string $scheme, string $host, int $port, string $remoteAddr, string $serverAddr = '127.0.0.1', string $protocol = 'HTTP/1.1')
    {
        $this->scheme = $scheme;
        $this->host = $host;
        $this->port = $port;
        $this->remoteAddr = $remoteAddr;
        $this->serverAddr = $serverAddr;
        $this->protocol = $protocol;
    }
}
