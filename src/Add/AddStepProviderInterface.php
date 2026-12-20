<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Add;

/**
 * A bridge's part of `exponential:kernel:add`: Composer packages, files, database checks, proxy
 * pools. Tag: `exponential_multi_kernel.add_step_provider`.
 */
interface AddStepProviderInterface
{
    public function supports(string $kernel): bool;

    /**
     * Plans the steps. Read only: nothing may change here (it runs for --dry-run too). A provider
     * that finds a reason to refuse throws {@see AddRefusedException}.
     *
     * @return list<AddStep>
     */
    public function steps(AddContext $context): array;
}
