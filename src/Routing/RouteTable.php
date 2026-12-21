<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Routing;

/**
 * The ordered list of routes (MKB-R06). Declaration order is kept: it is the last tie breaker of
 * the matcher and it is the order the console writes back.
 */
final class RouteTable
{
    /** @var array<string, Route> */
    private array $routes = [];

    /** @param iterable<Route> $routes */
    public function __construct(iterable $routes = [])
    {
        foreach ($routes as $route) {
            $this->add($route);
        }
    }

    /**
     * Builds the table from the normalized configuration (`routes:` of exponential_multi_kernel.yaml).
     *
     * @param array<string, array<string, mixed>> $config
     * @param array<int|string>|null              $knownUpstreams when given, every route must name one (instance names)
     */
    public static function fromConfig(array $config, ?array $knownUpstreams = null): self
    {
        $table = new self();
        foreach ($config as $name => $data) {
            $table->add(Route::fromArray((string) $name, $data));
        }
        $table->validate($knownUpstreams);

        return $table;
    }

    public function add(Route $route): void
    {
        if (isset($this->routes[$route->name])) {
            throw new InvalidRouteTableException(sprintf('Route "%s" is defined twice.', $route->name));
        }
        $this->routes[$route->name] = $route;
    }

    public function remove(string $name): void
    {
        if (!isset($this->routes[$name])) {
            throw new InvalidRouteTableException(sprintf('Route "%s" does not exist.', $name));
        }
        unset($this->routes[$name]);
    }

    public function has(string $name): bool
    {
        return isset($this->routes[$name]);
    }

    public function get(string $name): Route
    {
        if (!isset($this->routes[$name])) {
            throw new InvalidRouteTableException(sprintf('Route "%s" does not exist.', $name));
        }

        return $this->routes[$name];
    }

    /** @return list<Route> in declaration order */
    public function all(): array
    {
        return array_values($this->routes);
    }

    /** @return array<string, array<string, mixed>> */
    public function toConfig(): array
    {
        $out = [];
        foreach ($this->routes as $name => $route) {
            $out[$name] = $route->toArray();
        }

        return $out;
    }

    /**
     * Checks every route; the first problem is thrown and names the route.
     *
     * @param array<int|string>|null $knownUpstreams instance names
     */
    public function validate(?array $knownUpstreams = null): void
    {
        foreach ($this->routes as $name => $route) {
            if (!preg_match('/^[a-z0-9][a-z0-9_.-]*$/', $name)) {
                throw new InvalidRouteTableException(sprintf('Route "%s": the name may only hold a-z, 0-9, "_", "." and "-".', $name));
            }
            if (null === $route->path && null === $route->pathPattern && null === $route->host) {
                throw new InvalidRouteTableException(sprintf('Route "%s": needs a path, a path_pattern or a host.', $name));
            }
            if (null !== $route->path && null !== $route->pathPattern) {
                throw new InvalidRouteTableException(sprintf('Route "%s": path and path_pattern exclude each other.', $name));
            }
            if (null !== $route->path && 0 !== strncmp($route->path, '/', strlen('/'))) {
                throw new InvalidRouteTableException(sprintf('Route "%s": path must start with "/".', $name));
            }
            if (null !== $route->pathPattern && false === @preg_match($route->pathPattern, '')) {
                throw new InvalidRouteTableException(sprintf('Route "%s": path_pattern is not a valid regular expression.', $name));
            }
            if (null !== $route->host && !preg_match('/^(\*\.)?[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*$/', $route->host)) {
                throw new InvalidRouteTableException(sprintf('Route "%s": host "%s" is not a host name.', $name, $route->host));
            }
            foreach ($route->methods as $method) {
                if (!preg_match('/^[A-Z]+$/', $method)) {
                    throw new InvalidRouteTableException(sprintf('Route "%s": "%s" is not an HTTP method.', $name, $method));
                }
            }
            if (!\in_array($route->routing, [Route::ROUTING_BUNDLE, Route::ROUTING_EDGE], true)) {
                throw new InvalidRouteTableException(sprintf('Route "%s": routing must be "bundle" or "edge".', $name));
            }
            if (Route::ROUTING_EDGE === $route->routing && null !== $route->pathPattern) {
                throw new InvalidRouteTableException(sprintf('Route "%s": edge routes take a path prefix, not a pattern.', $name));
            }
            if (null !== $knownUpstreams && !\in_array($route->upstream, array_map('strval', $knownUpstreams), true)) {
                throw new InvalidRouteTableException(sprintf('Route "%s": upstream "%s" is not a registered kernel instance.', $name, $route->upstream));
            }
        }
    }
}
