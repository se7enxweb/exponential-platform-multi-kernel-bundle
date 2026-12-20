<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Run;

/** What `exponential:kernel:run` knows when it asks a bridge for the command line. */
final class RunContext
{
    /**
     * @param array<string, mixed> $instance the instance's configuration, env references resolved
     * @param list<string>         $args     the arguments after `--`
     */
    public function __construct(
        public readonly string $name,
        public readonly string $kernel,
        public readonly array $instance,
        public readonly string $projectDir,
        public readonly array $args,
        public readonly bool $cron = false,
    ) {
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
