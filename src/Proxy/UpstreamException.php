<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Proxy;

/**
 * An upstream could not answer. The kind decides the visitor's status: connect and protocol
 * errors become 502, timeouts 504, an open circuit breaker 503 (decision 55).
 */
class UpstreamException extends \RuntimeException
{
    /**
     * @readonly
     */
    public string $kind = self::PROTOCOL;
    /**
     * @var string
     */
    public const CONNECT = 'connect';
    /**
     * @var string
     */
    public const TIMEOUT = 'timeout';
    /**
     * @var string
     */
    public const PROTOCOL = 'protocol';
    /**
     * @var string
     */
    public const OVERLOADED = 'overloaded';
    /**
     * @var string
     */
    public const CIRCUIT_OPEN = 'circuit-open';

    public function __construct(string $message, string $kind = self::PROTOCOL, ?\Throwable $previous = null)
    {
        $this->kind = $kind;
        parent::__construct($message, 0, $previous);
    }

    public function statusCode(): int
    {
        switch ($this->kind) {
            case self::TIMEOUT:
                return 504;
            case self::CIRCUIT_OPEN:
            case self::OVERLOADED:
                return 503;
            default:
                return 502;
        }
    }
}
