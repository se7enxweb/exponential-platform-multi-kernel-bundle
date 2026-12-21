<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Add;

use Exponential\MultiKernel\Compatibility\ModeDecision;
use Exponential\MultiKernel\Kernel\KernelMode;

/** Everything a step provider needs to plan `exponential:kernel:add` for one instance. */
final class AddContext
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
     * @readonly
     */
    public string $version;
    /**
     * @readonly
     */
    public string $line;
    /**
     * @readonly
     */
    public ModeDecision $decision;
    /**
     * @readonly
     */
    public string $projectDir;
    /**
     * @readonly
     */
    public string $site;
    /**
     * @readonly
     */
    public string $databaseEngine;
    /**
     * @var array<string, mixed>
     */
    public array $instance;
    /**
     * @var array<string, mixed>
     *
     * @readonly
     */
    public array $options = [];

    /**
     * @param array<string, mixed> $instance the configuration entry being written (bridges may add to `options`)
     * @param array<string, mixed> $options  the command's options, by name
     */
    public function __construct(string $name, string $kernel, string $version, string $line, ModeDecision $decision, string $projectDir, string $site, string $databaseEngine, array $instance, array $options = [])
    {
        $this->name = $name;
        $this->kernel = $kernel;
        $this->version = $version;
        $this->line = $line;
        $this->decision = $decision;
        $this->projectDir = $projectDir;
        $this->site = $site;
        $this->databaseEngine = $databaseEngine;
        $this->instance = $instance;
        $this->options = $options;
    }

    public function isProxy(): bool
    {
        return KernelMode::Proxy === $this->decision->mode;
    }

    /**
     * @param mixed $default
     *
     * @return mixed
     */
    public function option(string $name, $default = null)
    {
        return $this->options[$name] ?? $default;
    }

    /** Where generated system files go when --apply-system is not given. */
    public function systemDir(): string
    {
        return $this->projectDir . '/var/multi-kernel/system/' . $this->name;
    }
}
