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
    /**
     * The upstream answered 5xx with nothing to show: a PHP fatal error or exit() under PHP-FPM.
     *
     * @var string
     */
    public const FAILED = 'failed';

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
            case self::FAILED:
                return 500;
            default:
                return 502;
        }
    }
}
