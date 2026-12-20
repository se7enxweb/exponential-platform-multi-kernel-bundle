<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Add;

use Exponential\MultiKernel\Compatibility\ModeDecision;
use Exponential\MultiKernel\Kernel\KernelMode;

/** Everything a step provider needs to plan `exponential:kernel:add` for one instance. */
final class AddContext
{
    /**
     * @param array<string, mixed> $instance the configuration entry being written (bridges may add to `options`)
     * @param array<string, mixed> $options  the command's options, by name
     */
    public function __construct(
        public readonly string $name,
        public readonly string $kernel,
        public readonly string $version,
        public readonly string $line,
        public readonly ModeDecision $decision,
        public readonly string $projectDir,
        public readonly string $site,
        public readonly string $databaseEngine,
        public array $instance,
        public readonly array $options = [],
    ) {
    }

    public function isProxy(): bool
    {
        return KernelMode::Proxy === $this->decision->mode;
    }

    public function option(string $name, mixed $default = null): mixed
    {
        return $this->options[$name] ?? $default;
    }

    /** Where generated system files go when --apply-system is not given. */
    public function systemDir(): string
    {
        return $this->projectDir . '/var/multi-kernel/system/' . $this->name;
    }
}
