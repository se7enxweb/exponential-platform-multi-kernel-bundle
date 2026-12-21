<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Edge;

use Exponential\MultiKernel\Routing\Route;

/**
 * A route the web server answers by itself (decision 56): the route, and where its upstream lives.
 */
final class EdgeRoute
{
    /**
     * @readonly
     */
    public Route $route;
    /**
     * @readonly
     */
    public string $transport;
    /**
     * @readonly
     */
    public string $address;
    /**
     * @readonly
     */
    public ?string $scriptFilename = null;
    /**
     * @readonly
     */
    public ?string $documentRoot = null;
    /**
     * @var string
     */
    public const FASTCGI = 'fastcgi';
    /**
     * @var string
     */
    public const HTTP = 'http';

    /**
     * Request headers a client may never send upstream; removed or overwritten at the edge.
     *
     * @var mixed[]
     */
    public const STRIPPED_HEADERS = [
        'X-Exp-Kernel-Identity', 'X-Exp-Kernel-Signature', 'X-Exp-Kernel-Chain', 'X-Exp-Siteaccess',
        'Forwarded', 'X-Forwarded-For', 'X-Forwarded-Proto', 'X-Forwarded-Host', 'X-Forwarded-Port',
        'X-Request-Id', 'X-Correlation-Id', 'X-Real-IP', 'Client-IP', 'True-Client-IP',
    ];

    public function __construct(Route $route, string $transport, string $address, ?string $scriptFilename = null, ?string $documentRoot = null)
    {
        $this->route = $route;
        $this->transport = $transport;
        $this->address = $address;
        $this->scriptFilename = $scriptFilename;
        $this->documentRoot = $documentRoot;
    }

    /**
     * @param array<string, mixed> $instance the `instances.<name>` entry the route points at
     */
    public static function fromConfig(Route $route, array $instance): self
    {
        if (Route::ROUTING_EDGE !== $route->routing) {
            throw new EdgeExportException(sprintf('Route "%s" is not marked for edge routing.', $route->name));
        }
        if (($instance['mode'] ?? null) !== 'proxy') {
            throw new EdgeExportException(sprintf('Route "%s": instance "%s" runs in-process; only proxied instances can be routed at the edge.', $route->name, $route->upstream));
        }
        if ('none' !== ($instance['identity']['mode'] ?? 'assertion')) {
            throw new EdgeExportException(sprintf('Route "%s": instance "%s" needs identity, which only bundle routing can give.', $route->name, $route->upstream));
        }
        $t = $instance['transport'] ?? [];
        $address = (string) ($t['address'] ?? '');
        if ('' === $address) {
            throw new EdgeExportException(sprintf('Route "%s": instance "%s" has no transport address.', $route->name, $route->upstream));
        }
        $type = (string) ($t['type'] ?? (0 === strncmp($address, 'http', strlen('http')) ? self::HTTP : self::FASTCGI));
        if (self::FASTCGI === $type && empty($t['script_filename'])) {
            throw new EdgeExportException(sprintf('Route "%s": FastCGI instance "%s" has no script_filename.', $route->name, $route->upstream));
        }

        return new self(
            $route,
            $type,
            $address,
            isset($t['script_filename']) ? (string) $t['script_filename'] : null,
            isset($instance['root']) ? (string) $instance['root'] : (isset($t['script_filename']) ? \dirname((string) $t['script_filename']) : null),
        );
    }

    /** "/run/php-fpm/x.sock" for unix addresses, "127.0.0.1:9000" for TCP, the URL for HTTP. */
    public function socketPath(): ?string
    {
        foreach (['unix://', 'unix:'] as $prefix) {
            if (0 === strncmp($this->address, $prefix, strlen($prefix))) {
                return (string) substr($this->address, \strlen($prefix));
            }
        }

        return 0 === strncmp($this->address, '/', strlen('/')) ? $this->address : null;
    }

    public function tcpAddress(): ?string
    {
        if (null !== $this->socketPath()) {
            return null;
        }

        return preg_replace('#^(tcp|https?)://#', '', rtrim($this->address, '/'));
    }

    /** The path prefix without a trailing slash; "" for the whole host. */
    public function prefix(): string
    {
        return rtrim((string) $this->route->path, '/');
    }
}
