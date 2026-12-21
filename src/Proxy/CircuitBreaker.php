<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Proxy;

/**
 * One breaker per target (decision 55, MKB-R33): after `failures` failures within `window`
 * seconds it opens for `open` seconds; then one trial request is let through (half-open). A success
 * closes it, a failure opens it again.
 */
final class CircuitBreaker
{
    /**
     * @readonly
     */
    private int $threshold = 5;
    /**
     * @readonly
     */
    private int $window = 30;
    /**
     * @readonly
     */
    private int $open = 60;
    /**
     * @var \Closure(): float|null
     *
     * @readonly
     */
    private ?\Closure $clock = null;
    /**
     * @var string
     */
    public const CLOSED = 'closed';
    /**
     * @var string
     */
    public const OPEN = 'open';
    /**
     * @var string
     */
    public const HALF_OPEN = 'half-open';

    /** @var list<float> failure times inside the window */
    private array $failures = [];

    private ?float $openedAt = null;

    private bool $trialInFlight = false;

    /** @param (\Closure(): float)|null $clock */
    public function __construct(int $threshold = 5, int $window = 30, int $open = 60, ?\Closure $clock = null)
    {
        $this->threshold = $threshold;
        $this->window = $window;
        $this->open = $open;
        $this->clock = $clock;
    }

    /** "5/30/60" as given to `kernel:add --breaker`. */
    public static function fromSpec(string $spec, ?\Closure $clock = null): self
    {
        if (!preg_match('#^(\d+)/(\d+)/(\d+)$#', $spec, $m)) {
            throw new \InvalidArgumentException(sprintf('Breaker spec must be <failures>/<window s>/<open s>, not "%s".', $spec));
        }

        return new self((int) $m[1], (int) $m[2], (int) $m[3], $clock);
    }

    public function state(): string
    {
        if (null === $this->openedAt) {
            return self::CLOSED;
        }

        return $this->now() - $this->openedAt >= $this->open ? self::HALF_OPEN : self::OPEN;
    }

    /** Whether a request may go to the target now. */
    public function allow(): bool
    {
        switch ($this->state()) {
            case self::CLOSED:
                return true;
            case self::OPEN:
                return false;
            default:
                if ($this->trialInFlight) {
                    return false;
                }
                $this->trialInFlight = true;

                return true;
        }
    }

    public function success(): void
    {
        $this->failures = [];
        $this->openedAt = null;
        $this->trialInFlight = false;
    }

    public function failure(): void
    {
        $now = $this->now();
        if (self::HALF_OPEN === $this->state()) {
            $this->openedAt = $now;
            $this->trialInFlight = false;

            return;
        }
        $this->failures = array_values(array_filter($this->failures, fn (float $t): bool => $now - $t < $this->window));
        $this->failures[] = $now;
        if (\count($this->failures) >= $this->threshold) {
            $this->openedAt = $now;
            $this->failures = [];
        }
    }

    private function now(): float
    {
        return null !== $this->clock ? ($this->clock)() : microtime(true);
    }
}
