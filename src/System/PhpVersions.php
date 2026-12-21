<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\System;

/**
 * Installed PHP versions (Plesk /opt/plesk/php/<v>, Debian /usr/bin/php<v>, and the running PHP),
 * and the one a proxied instance's pool gets by default: the lowest installed version the foreign
 * kernel supports (console spec, `--pool-php`).
 */
final class PhpVersions
{
    /** @return list<string> "8.3", "8.4", ... sorted */
    public static function installed(string $root = ''): array
    {
        $found = [PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION => true];
        foreach (glob($root . '/opt/plesk/php/*/bin/php') ?: [] as $bin) {
            if (preg_match('#/opt/plesk/php/(\d+\.\d+)/bin/php$#', $bin, $m)) {
                $found[$m[1]] = true;
            }
        }
        foreach (glob($root . '/usr/bin/php[0-9]*.[0-9]*') ?: [] as $bin) {
            if (preg_match('#/usr/bin/php(\d+\.\d+)$#', $bin, $m)) {
                $found[$m[1]] = true;
            }
        }
        $versions = array_map('strval', array_keys($found));
        usort($versions, static fn (string $a, string $b): int => version_compare($a, $b));

        return $versions;
    }

    /** The lowest installed version at or above the floor; the running PHP when none is. */
    public static function choose(?string $floor, string $root = ''): string
    {
        $current = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
        if (null === $floor || '' === $floor) {
            return $current;
        }
        foreach (self::installed($root) as $v) {
            if (version_compare($v, $floor, '>=')) {
                return $v;
            }
        }

        return $current;
    }
}
