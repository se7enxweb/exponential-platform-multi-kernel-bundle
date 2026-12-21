<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Routing;

/** A route that did not win, with the reason. */
final class Candidate
{
    /**
     * @readonly
     */
    public Route $route;
    /**
     * @readonly
     */
    public string $reason;

    public function __construct(Route $route, string $reason)
    {
        $this->route = $route;
        $this->reason = $reason;
    }
}
