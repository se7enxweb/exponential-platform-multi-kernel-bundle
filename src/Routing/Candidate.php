<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Routing;

/** A route that did not win, with the reason. */
final class Candidate
{
    public function __construct(
        public readonly Route $route,
        public readonly string $reason,
    ) {
    }
}
