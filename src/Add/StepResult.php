<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Add;

final class StepResult
{
    public function __construct(
        public readonly bool $ok,
        public readonly bool $rollbackComplete,
        public readonly ?string $failedStep,
        public readonly ?string $error,
    ) {
    }
}
