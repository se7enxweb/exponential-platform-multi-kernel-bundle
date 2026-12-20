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
     * Each instance's configuration comes from its own service in $configs (see {@see InstanceConfig}),
     * resolved when the instance is first used.
     *
     * @param array<string, string>            $kernelTypes instance name => kernel type
     * @param iterable<KernelFactoryInterface> $factories
     */
    public static function buildLazy(array $kernelTypes, \Psr\Container\ContainerInterface $configs, iterable $factories): InstanceRegistry
    {
        $factories = $factories instanceof \Traversable ? iterator_to_array($factories, false) : array_values($factories);
        $registry = new InstanceRegistry();
        foreach ($kernelTypes as $name => $type) {
            $registry->register((string) $name, static function () use ($name, $configs, $factories): ForeignKernelInterface {
                $config = $configs->get((string) $name);
                if (!$config instanceof InstanceConfig) {
                    throw new \LogicException(sprintf('No configuration service for instance "%s".', $name));
                }

                return self::create((string) $name, $config->config, $factories);
            });
        }

        return $registry;
    }

    /**
     * @param array<string, array<string, mixed>> $instances
     * @param iterable<KernelFactoryInterface>    $factories
     */
    public static function build(array $instances, iterable $factories): InstanceRegistry
    {
        $factories = $factories instanceof \Traversable ? iterator_to_array($factories, false) : array_values($factories);
        $registry = new InstanceRegistry();
        foreach ($instances as $name => $config) {
            $registry->register((string) $name, static fn (): ForeignKernelInterface => self::create((string) $name, $config, $factories));
        }

        return $registry;
    }

    /**
     * @param array<string, mixed>          $config
     * @param list<KernelFactoryInterface> $factories
     */
    private static function create(string $name, array $config, array $factories): ForeignKernelInterface
    {
        $mode = KernelMode::from((string) $config['mode']);
        foreach ($factories as $factory) {
            if ($factory->supports((string) $config['kernel'], $mode, $config)) {
                return $factory->create($name, $config);
            }
        }

        throw new \LogicException(sprintf(
            'No factory can build instance "%s" (%s, %s). Is the %s bridge installed?',
            $name,
            $config['kernel'],
            $mode->value,
            $config['kernel'],
        ));
    }
}
