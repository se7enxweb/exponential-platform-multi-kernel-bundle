<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\System;

/** Runs a system command (config tests, service reloads); tests use a fake. */
interface CommandRunnerInterface
{
    /**
     * @param list<string> $command
     *
     * @return array{code: int, output: string}
     */
    public function run(array $command): array;
}
