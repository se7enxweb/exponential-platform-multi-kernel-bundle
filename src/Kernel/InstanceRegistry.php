<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Kernel;

/**
 * Holds the kernel instances of a site. Instances are registered as closures so that nothing boots
 * on container boot (the same lazy pattern the legacy bridge uses for its kernel).
 */
final class InstanceRegistry
{
    /** @var array<string, \Closure(): ForeignKernelInterface> */
    private array $factories = [];

    /** @var array<string, ForeignKernelInterface> */
    private array $instances = [];

    /** @param \Closure(): ForeignKernelInterface $factory */
    public function register(string $name, \Closure $factory): void
    {
        if (isset($this->factories[$name])) {
            throw new \LogicException(sprintf('Kernel instance "%s" is already registered.', $name));
        }
        $this->factories[$name] = $factory;
    }

    public function has(string $name): bool
    {
        return isset($this->factories[$name]);
    }

    public function get(string $name): ForeignKernelInterface
    {
        if (!isset($this->instances[$name])) {
            if (!isset($this->factories[$name])) {
                throw new \OutOfBoundsException(sprintf('Unknown kernel instance "%s".', $name));
            }
            $instance = ($this->factories[$name])();
            if ($instance->getName() !== $name) {
                throw new \LogicException(sprintf('Kernel factory for "%s" returned instance "%s".', $name, $instance->getName()));
            }
            $this->instances[$name] = $instance;
        }

        return $this->instances[$name];
    }

    public function isBooted(string $name): bool
    {
        return isset($this->instances[$name]);
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_keys($this->factories);
    }

    /** Resets every booted instance; instances that never booted stay untouched. */
    public function resetAll(): void
    {
        foreach ($this->instances as $instance) {
            $instance->reset();
        }
    }
}
