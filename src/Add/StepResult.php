<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Add;

final class StepResult
{
    /**
     * @readonly
     */
    public bool $ok;
    /**
     * @readonly
     */
    public bool $rollbackComplete;
    /**
     * @readonly
     */
    public ?string $failedStep;
    /**
     * @readonly
     */
    public ?string $error;

    public function __construct(bool $ok, bool $rollbackComplete, ?string $failedStep, ?string $error)
    {
        $this->ok = $ok;
        $this->rollbackComplete = $rollbackComplete;
        $this->failedStep = $failedStep;
        $this->error = $error;
    }
}
