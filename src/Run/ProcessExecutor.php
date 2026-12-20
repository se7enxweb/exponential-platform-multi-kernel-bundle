<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Run;

use Symfony\Component\Process\Process;

final class ProcessExecutor implements ProcessExecutorInterface
{
    public function execute(array $command, string $cwd, array $env, callable $output): int
    {
        $process = new Process($command, $cwd, $env, null, null);
        if (method_exists(Process::class, 'isTtySupported') && Process::isTtySupported() && \function_exists('posix_isatty') && @posix_isatty(STDOUT)) {
            $process->setTty(true);

            return $process->run();
        }

        return $process->run($output);
    }
}
