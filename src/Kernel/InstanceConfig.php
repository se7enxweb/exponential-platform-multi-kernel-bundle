<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Kernel;

/**
 * One instance's configuration as its own service, so its environment references are resolved only
 * when that instance is first used. A broken value (a missing secret, invalid JSON) then fails that
 * instance and its routes only, never the others or the platform (MKB-R33).
 */
final class InstanceConfig
{
    /**
     * @var array<string, mixed>
     *
     * @readonly
     */
    public array $config;

    /** @param array<string, mixed> $config */
    public function __construct(array $config)
    {
        $this->config = $config;
    }
}
