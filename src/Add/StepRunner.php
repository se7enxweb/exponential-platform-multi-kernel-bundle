<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Add;

/**
 * Runs steps in order. On a failure it rolls back the steps that completed, newest first, and
 * reports whether the rollback was complete (exit 3) or not (exit 4).
 */
final class StepRunner
{
    /** @var list<array{step: string, status: string, error?: string}> */
    public array $log = [];

    /** @param list<AddStep> $steps */
    public function run(array $steps): StepResult
    {
        $this->log = [];
        $done = [];
        foreach ($steps as $step) {
            try {
                ($step->apply)();
                $done[] = $step;
                $this->log[] = ['step' => $step->name, 'status' => 'done'];
            } catch (\Throwable $e) {
                $this->log[] = ['step' => $step->name, 'status' => 'failed', 'error' => $e->getMessage()];
                $complete = true;
                foreach (array_reverse($done) as $undo) {
                    if (null === $undo->rollback) {
                        continue;
                    }
                    try {
                        ($undo->rollback)();
                        $this->log[] = ['step' => $undo->name, 'status' => 'rolled back'];
                    } catch (\Throwable $r) {
                        $complete = false;
                        $this->log[] = ['step' => $undo->name, 'status' => 'rollback failed', 'error' => $r->getMessage()];
                    }
                }

                return new StepResult(false, $complete, $step->name, $e->getMessage());
            }
        }

        return new StepResult(true, true, null, null);
    }
}
