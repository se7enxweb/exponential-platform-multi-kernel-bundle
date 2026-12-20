<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Identity;

interface NonceStore
{
    /** Stores the nonce until $expiresAt; false if it was already seen (a replay). */
    public function remember(string $nonce, int $expiresAt): bool;
}
