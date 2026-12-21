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
     * @readonly
     */
    public string $name;
    /**
     * @readonly
     */
    public string $summary;
    /**
     * @var array<string, mixed>
     *
     * @readonly
     */
    public array $plan;
    /**
     * @var \Closure(): void
     *
     * @readonly
     */
    public \Closure $apply;
    /**
     * @var \Closure(): void|null
     *
     * @readonly
     */
    public ?\Closure $rollback = null;

    /**
     * @param array<string, mixed>    $plan     what the plan file and --dry-run show
     * @param \Closure(): void        $apply
     * @param (\Closure(): void)|null $rollback
     */
    public function __construct(string $name, string $summary, array $plan, \Closure $apply, ?\Closure $rollback = null)
    {
        $this->name = $name;
        $this->summary = $summary;
        $this->plan = $plan;
        $this->apply = $apply;
        $this->rollback = $rollback;
    }
}
