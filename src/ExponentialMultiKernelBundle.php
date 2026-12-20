<?php

declare(strict_types=1);

namespace Exponential\MultiKernel;

use Exponential\MultiKernel\DependencyInjection\ExponentialMultiKernelExtension;
use Exponential\MultiKernel\Legacy\LegacyAdapterPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;
use Symfony\Component\HttpKernel\Bundle\Bundle;

/**
 * The Exponential Platform Multi-Kernel Bridge (MKB). It is never required by a platform release;
 * `exponential:kernel:add` installs it on demand (decisions 13 and 42).
 */
final class ExponentialMultiKernelBundle extends Bundle
{
    public function build(ContainerBuilder $container): void
    {
        parent::build($container);
        $container->addCompilerPass(new LegacyAdapterPass());
    }

    public function getContainerExtension(): ExtensionInterface
    {
        return new ExponentialMultiKernelExtension();
    }

    public function getPath(): string
    {
        return __DIR__;
    }
}
