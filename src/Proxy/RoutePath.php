<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Proxy;

final class RoutePath
{
    /** Segment-aware: "/blog" is under "/blog", "/blog/x" is too, "/blogger" is not. */
    public static function under(string $prefix, string $path): bool
    {
        $prefix = rtrim($prefix, '/');
        if ('' === $prefix) {
            return true;
        }

        return $path === $prefix || strncmp($path, $prefix . '/', strlen($prefix . '/')) === 0 || strncmp($path, $prefix . '?', strlen($prefix . '?')) === 0;
    }
}
