<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Run;

/** What `exponential:kernel:run` knows when it asks a bridge for the command line. */
final class RunContext
{
    /**
     * @readonly
     */
    public string $name;
    /**
     * @readonly
     */
    public string $kernel;
    /**
     * @var array<string, mixed>
     *
     * @readonly
     */
    public array $instance;
    /**
     * @readonly
     */
    public string $projectDir;
    /**
     * @var list<string>
     *
     * @readonly
     */
    public array $args;
    /**
     * @readonly
     */
    public bool $cron = false;

    /**
     * @param array<string, mixed> $instance the instance's configuration, env references resolved
     * @param list<string>         $args     the arguments after `--`
     */
    public function __construct(string $name, string $kernel, array $instance, string $projectDir, array $args, bool $cron = false)
    {
        $this->name = $name;
        $this->kernel = $kernel;
        $this->instance = $instance;
        $this->projectDir = $projectDir;
        $this->args = $args;
        $this->cron = $cron;
    }

    public function isProxy(): bool
    {
        return 'proxy' === ($this->instance['mode'] ?? null);
    }

    /** Where generated run files (wp-config.php for wp-cli, the artisan shim) live. */
    public function runDir(): string
    {
        return rtrim($this->projectDir, '/') . '/var/multi-kernel/run/' . $this->name;
    }
}
