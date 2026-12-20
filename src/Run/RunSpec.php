<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Run;

/** The child process a bridge wants: arguments after the PHP binary, working directory, environment. */
final class RunSpec
{
    /**
     * @param list<string>          $script the script and its arguments, run with the instance's PHP
     * @param array<string, string> $env    added to the inherited environment
     */
    public function __construct(
        public readonly array $script,
        public readonly string $cwd,
        public readonly array $env = [],
    ) {
    }
}
