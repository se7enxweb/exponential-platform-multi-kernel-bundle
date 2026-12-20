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
    public const string CLOSED = 'closed';
    public const string OPEN = 'open';
    public const string HALF_OPEN = 'half-open';

    /** @var list<float> failure times inside the window */
    private array $failures = [];

    private ?float $openedAt = null;

    private bool $trialInFlight = false;

    /** @param (\Closure(): float)|null $clock */
    public function __construct(
        private readonly int $threshold = 5,
        private readonly int $window = 30,
        private readonly int $open = 60,
        private readonly ?\Closure $clock = null,
    ) {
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
        return match ($this->state()) {
            self::CLOSED => true,
            self::OPEN => false,
            self::HALF_OPEN => !$this->trialInFlight && ($this->trialInFlight = true),
        };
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
