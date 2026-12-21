<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Identity;

/** For tests and single-process companions. Shared pools use a store backed by APCu or a cache. */
final class InMemoryNonceStore implements NonceStore
{
    /**
     * @var \Closure(): int|null
     *
     * @readonly
     */
    private ?\Closure $clock = null;
    /** @var array<string, int> */
    private array $seen = [];

    /** @param (\Closure(): int)|null $clock */
    public function __construct(?\Closure $clock = null)
    {
        $this->clock = $clock;
    }

    public function remember(string $nonce, int $expiresAt): bool
    {
        $now = null !== $this->clock ? ($this->clock)() : time();
        foreach ($this->seen as $n => $until) {
            if ($until < $now) {
                unset($this->seen[$n]);
            }
        }
        if (isset($this->seen[$nonce])) {
            return false;
        }
        $this->seen[$nonce] = $expiresAt;

        return true;
    }
}
