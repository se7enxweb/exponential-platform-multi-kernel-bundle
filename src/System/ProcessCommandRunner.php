<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\System;

use Symfony\Component\Process\Process;

final class ProcessCommandRunner implements CommandRunnerInterface
{
    public function run(array $command): array
    {
        $process = new Process($command);
        $process->setTimeout(120);
        $process->run();

        return ['code' => (int) $process->getExitCode(), 'output' => trim($process->getErrorOutput() . "\n" . $process->getOutput())];
    }
}
