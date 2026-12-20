<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Run;

/** The PHP command line binary for a version (a proxied instance runs with its pool's PHP). */
final class PhpBinary
{
    public static function find(?string $version, string $root = ''): string
    {
        if (null === $version || '' === $version || $version === PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION) {
            return PHP_BINARY;
        }
        foreach (["/opt/plesk/php/$version/bin/php", "/usr/bin/php$version", '/usr/local/bin/php' . $version] as $candidate) {
            if (is_file($root . $candidate)) {
                return $candidate;
            }
        }

        throw new \RuntimeException(sprintf('PHP %s is not installed (looked in Plesk and Debian locations).', $version));
    }
}
