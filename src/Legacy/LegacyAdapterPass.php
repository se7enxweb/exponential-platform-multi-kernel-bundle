<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Legacy;

use Exponential\MultiKernel\Kernel\InstanceRegistry;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Finds the legacy bridge and registers legacy as the instance "legacy" (decision 15). The legacy
 * bridge's kernel service is `ezpublish_legacy.kernel` on every line; it is a closure service, so
 * nothing boots until legacy is used.
 */
final class LegacyAdapterPass implements CompilerPassInterface
{
    public const KERNEL_SERVICES = ['ezpublish_legacy.kernel', 'exponential_legacy.kernel', 'ibexa.legacy.kernel'];
    public const PARAMETER = 'exponential_multi_kernel.legacy_detected';

    public function process(ContainerBuilder $container): void
    {
        $found = null;
        foreach (self::KERNEL_SERVICES as $id) {
            if ($container->has($id)) {
                $found = $id;
                break;
            }
        }
        $enabled = !$container->hasParameter('exponential_multi_kernel.legacy') || false !== $container->getParameter('exponential_multi_kernel.legacy');
        $container->setParameter(self::PARAMETER, null !== $found && $enabled);
        if (null === $found || !$enabled || !$container->hasDefinition(InstanceRegistry::class)) {
            return;
        }
        $container->register(LegacyKernel::class, LegacyKernel::class)->setArguments([new Reference($found)])->setPublic(false);
        $container->getDefinition(InstanceRegistry::class)
            ->addMethodCall('register', [LegacyKernel::NAME, new ServiceClosureArgument(new Reference(LegacyKernel::class))]);
    }
}
