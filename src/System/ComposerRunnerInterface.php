<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\System;

/** Runs Composer in the project; tests use a fake. */
interface ComposerRunnerInterface
{
    /**
     * @param list<string> $arguments for example ['require', 'vendor/package:^1.0']
     *
     * @throws \RuntimeException when Composer fails
     */
    public function run(string $projectDir, array $arguments): void;
}
