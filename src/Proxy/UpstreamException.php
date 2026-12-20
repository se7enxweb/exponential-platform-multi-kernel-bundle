<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Proxy;

/**
 * An upstream could not answer. The kind decides the visitor's status: connect and protocol
 * errors become 502, timeouts 504, an open circuit breaker 503 (decision 55).
 */
class UpstreamException extends \RuntimeException
{
    public const string CONNECT = 'connect';
    public const string TIMEOUT = 'timeout';
    public const string PROTOCOL = 'protocol';
    public const string OVERLOADED = 'overloaded';
    public const string CIRCUIT_OPEN = 'circuit-open';

    public function __construct(string $message, public readonly string $kind = self::PROTOCOL, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public function statusCode(): int
    {
        return match ($this->kind) {
            self::TIMEOUT => 504,
            self::CIRCUIT_OPEN, self::OVERLOADED => 503,
            default => 502,
        };
    }
}
