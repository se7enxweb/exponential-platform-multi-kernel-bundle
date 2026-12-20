<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Routing;

use Symfony\Component\HttpFoundation\Request;

/**
 * What the matcher looks at. Built from a live request or from the console's
 * `route:match <url>` arguments, so both go through the same code.
 */
final class RequestContext
{
    public function __construct(
        public readonly string $path,
        public readonly string $host = 'localhost',
        public readonly string $method = 'GET',
        public readonly ?string $siteaccess = null,
    ) {
    }

    public static function fromRequest(Request $request, ?string $siteaccess = null): self
    {
        return new self(
            self::normalizePath($request->getPathInfo()),
            strtolower($request->getHost()),
            strtoupper($request->getMethod()),
            $siteaccess,
        );
    }

    public static function fromUrl(string $url, string $method = 'GET', ?string $host = null, ?string $siteaccess = null): self
    {
        $parts = parse_url($url);
        if (false === $parts) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a URL or path.', $url));
        }

        return new self(
            self::normalizePath($parts['path'] ?? '/'),
            strtolower($host ?? ($parts['host'] ?? 'localhost')),
            strtoupper($method),
            $siteaccess,
        );
    }

    /** Collapses duplicate slashes and resolves dot segments, so "/a/../blog" cannot dodge a route. */
    public static function normalizePath(string $path): string
    {
        $path = rawurldecode($path);
        $out = [];
        foreach (explode('/', $path) as $segment) {
            if ('' === $segment || '.' === $segment) {
                continue;
            }
            if ('..' === $segment) {
                array_pop($out);
                continue;
            }
            $out[] = $segment;
        }
        $normalized = '/' . implode('/', $out);
        if ('/' !== $normalized && str_ends_with($path, '/')) {
            $normalized .= '/';
        }

        return $normalized;
    }
}
