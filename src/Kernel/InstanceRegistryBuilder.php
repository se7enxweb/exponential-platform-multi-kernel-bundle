<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Kernel;

/**
 * Fills the registry from the configured instances. Each instance gets a closure that asks the
 * first factory that supports it, so nothing is built before the first request that needs it.
 */
final class InstanceRegistryBuilder
{
    /**
     * @param array<string, array<string, mixed>> $instances
     * @param iterable<KernelFactoryInterface>    $factories
     */
    public static function build(array $instances, iterable $factories): InstanceRegistry
    {
        $factories = $factories instanceof \Traversable ? iterator_to_array($factories, false) : array_values($factories);
        $registry = new InstanceRegistry();
        foreach ($instances as $name => $config) {
            $registry->register((string) $name, static function () use ($name, $config, $factories): ForeignKernelInterface {
                $mode = KernelMode::from((string) $config['mode']);
                foreach ($factories as $factory) {
                    if ($factory->supports((string) $config['kernel'], $mode, $config)) {
                        return $factory->create((string) $name, $config);
                    }
                }

                throw new \LogicException(sprintf(
                    'No factory can build instance "%s" (%s, %s). Is the %s bridge installed?',
                    $name,
                    $config['kernel'],
                    $mode->value,
                    $config['kernel'],
                ));
            });
        }

        return $registry;
    }
}
