<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Remove;

use Exponential\MultiKernel\Add\AddStep;

/**
 * A bridge's part of `exponential:kernel:remove`: what of an instance only the bridge knows about
 * (a database of its own, a companion installed into a root outside the project), and the purge
 * steps for it. Steps follow the bundle's rules: back up first, move rather than delete, and undo
 * in the rollback. PHP 7.4 syntax: every branch.
 */
interface RemoveStepProviderInterface
{
    public function supports(string $kernel): bool;

    /**
     * Read only: what the instance still has, one line each. Every line counts as data for
     * --refuse-if-data.
     *
     * @return list<string>
     */
    public function describe(RemoveContext $context): array;

    /**
     * The purge steps. Run after the configuration step, before the instance's directories move.
     *
     * @return list<AddStep>
     *
     * @throws \Exponential\MultiKernel\Add\AddRefusedException when the data cannot be backed up
     */
    public function removeSteps(RemoveContext $context): array;
}
