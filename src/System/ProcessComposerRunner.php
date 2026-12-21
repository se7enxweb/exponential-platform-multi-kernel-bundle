<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\System;

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

final class ProcessComposerRunner implements ComposerRunnerInterface
{
    /**
     * @readonly
     */
    private ?string $composer = null;
    /**
     * @readonly
     */
    private int $timeout = 1800;

    public function __construct(?string $composer = null, int $timeout = 1800)
    {
        $this->composer = $composer;
        $this->timeout = $timeout;
    }

    public function run(string $projectDir, array $arguments): void
    {
        $composer = $this->composer ?? (new ExecutableFinder())->find('composer');
        if (null === $composer) {
            throw new \RuntimeException('composer was not found on the PATH.');
        }
        $process = new Process(array_merge([$composer], $arguments, ['--no-interaction']), $projectDir);
        $process->setTimeout($this->timeout);
        $process->run();
        if (!$process->isSuccessful()) {
            throw new \RuntimeException(sprintf("composer %s failed:\n%s", implode(' ', $arguments), trim($process->getErrorOutput())));
        }
    }
}
