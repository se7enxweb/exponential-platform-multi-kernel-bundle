<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Kernel;

/**
 * Builds a kernel instance from its configuration entry. The bundle ships the proxy factory, which
 * serves every kernel type in proxy mode; bridges add in-process factories for their kernel type.
 * Tag: `exponential_multi_kernel.kernel_factory`.
 */
interface KernelFactoryInterface
{
    /** @param array<string, mixed> $config the normalized `instances.<name>` entry */
    public function supports(string $kernelType, KernelMode $mode, array $config): bool;

    /** @param array<string, mixed> $config */
    public function create(string $name, array $config): ForeignKernelInterface;
}
