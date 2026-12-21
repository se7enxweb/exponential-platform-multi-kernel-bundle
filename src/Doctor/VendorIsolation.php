<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Doctor;

/**
 * MKB-R02: a proxied target keeps its own vendor/, never merged into the platform's. The platform's
 * Composer autoloader (PSR-4, PSR-0, classmap and files) must not point into a proxied instance's
 * directory; if it does, the target's classes load in the platform's process next to Synergy.
 * PHP 7.4 syntax: every branch.
 */
final class VendorIsolation
{
    /**
     * @param array<string, string> $proxiedRoots instance name => directory of a proxied instance
     *
     * @return list<array{instance: string, entry: string, path: string}>
     */
    public static function check(string $projectDir, array $proxiedRoots): array
    {
        $project = realpath($projectDir) ?: rtrim($projectDir, '/');
        $roots = [];
        foreach ($proxiedRoots as $name => $root) {
            $base = self::projectOf($root, $project);
            if (null !== $base && $base !== $project) {
                $roots[(string) $name] = $base;
            }
        }
        if ([] === $roots) {
            return [];
        }
        $findings = [];
        foreach (self::autoloadPaths(rtrim($projectDir, '/') . '/vendor/composer') as $entry => $path) {
            $real = realpath($path);
            if (false === $real) {
                continue;
            }
            foreach ($roots as $name => $base) {
                if (0 === strpos($real . '/', $base . '/')) {
                    $findings[] = ['instance' => $name, 'entry' => $entry, 'path' => $real];
                }
            }
        }

        return $findings;
    }

    /**
     * The Composer project a proxied instance runs in: the nearest directory with a composer.json
     * and a vendor/ at or above its root (a Laravel or Drupal project) below the platform project,
     * else the root itself.
     */
    private static function projectOf(string $root, string $platform): ?string
    {
        $dir = realpath($root);
        if (false === $dir) {
            return null;
        }
        $start = $dir;
        for ($i = 0; $i < 3 && '/' !== $dir && $dir !== $platform; ++$i) {
            if (is_file($dir . '/composer.json') && is_dir($dir . '/vendor')) {
                return $dir;
            }
            $dir = \dirname($dir);
        }

        return $start;
    }

    /**
     * Every path the platform's generated autoloader uses, keyed "<file>: <namespace or class>".
     *
     * @return array<string, string>
     */
    private static function autoloadPaths(string $composerDir): array
    {
        $out = [];
        foreach (['autoload_psr4.php', 'autoload_namespaces.php', 'autoload_classmap.php', 'autoload_files.php'] as $file) {
            $map = is_file($composerDir . '/' . $file) ? self::load($composerDir . '/' . $file) : [];
            foreach ($map as $key => $paths) {
                $i = 0;
                foreach ((array) $paths as $path) {
                    $out[$file . ': ' . $key . ($i++ > 0 ? ' #' . $i : '')] = (string) $path;
                }
            }
        }

        return $out;
    }

    /** @return array<array-key, mixed> */
    private static function load(string $file): array
    {
        // Composer's generated maps: plain PHP that returns an array built from $vendorDir/$baseDir.
        $map = (static function (string $__file) {
            return require $__file;
        })($file);

        return \is_array($map) ? $map : [];
    }
}
