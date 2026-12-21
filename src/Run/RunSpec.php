<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Run;

/** The child process a bridge wants: arguments after the PHP binary, working directory, environment. */
final class RunSpec
{
    /**
     * @var list<string>
     *
     * @readonly
     */
    public array $script;
    /**
     * @readonly
     */
    public string $cwd;
    /**
     * @var array<string, string>
     *
     * @readonly
     */
    public array $env = [];

    /**
     * @param list<string>          $script the script and its arguments, run with the instance's PHP
     * @param array<string, string> $env    added to the inherited environment
     */
    public function __construct(array $script, string $cwd, array $env = [])
    {
        $this->script = $script;
        $this->cwd = $cwd;
        $this->env = $env;
    }
}
