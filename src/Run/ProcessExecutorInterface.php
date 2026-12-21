<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Run;

/** Starts the child and returns its exit code unchanged; tests use a fake. */
interface ProcessExecutorInterface
{
    /**
     * @param list<string>                   $command
     * @param array<string, string>          $env
     * @param callable(string, string): void $output  receives (type, chunk) when no TTY is used
     */
    public function execute(array $command, string $cwd, array $env, callable $output): int;
}
