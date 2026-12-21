<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Proxy;

/**
 * An upstream could not answer. The kind decides the visitor's status: connect and protocol
 * errors become 502, timeouts 504, an open circuit breaker 503, an upstream that failed with an
 * empty 5xx (a fatal error or exit() under PHP-FPM) 500 (decision 55, MKB-R04).
 */
class UpstreamException extends \RuntimeException
{
    public const string CONNECT = 'connect';
    public const string TIMEOUT = 'timeout';
    public const string PROTOCOL = 'protocol';
    public const string OVERLOADED = 'overloaded';
    public const string CIRCUIT_OPEN = 'circuit-open';
    /** The upstream answered 5xx with nothing to show: a PHP fatal error or exit() under PHP-FPM. */
    public const string FAILED = 'failed';

    public function __construct(string $message, public readonly string $kind = self::PROTOCOL, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public function statusCode(): int
    {
        return match ($this->kind) {
            self::TIMEOUT => 504,
            self::CIRCUIT_OPEN, self::OVERLOADED => 503,
            self::FAILED => 500,
            default => 502,
        };
    }
}
