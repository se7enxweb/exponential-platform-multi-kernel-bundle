<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Add;

/**
 * One step of `exponential:kernel:add`: what the plan shows, what it does, and how it is undone.
 * Steps run in order; when one fails, the ones before it are rolled back in reverse order.
 */
final class AddStep
{
    /**
     * @param array<string, mixed>     $plan     what the plan file and --dry-run show
     * @param \Closure(): void         $apply
     * @param (\Closure(): void)|null  $rollback
     */
    public function __construct(
        public readonly string $name,
        public readonly string $summary,
        public readonly array $plan,
        public readonly \Closure $apply,
        public readonly ?\Closure $rollback = null,
    ) {
    }
}
