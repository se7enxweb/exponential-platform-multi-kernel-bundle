<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Remove;

/**
 * Where an instance keeps its files: the bridges' own directory (`<project>/<kernel>/<name>`), the
 * instance root and, for WordPress, its content directory. Only directories inside the project and
 * outside the platform's own top-level directories (vendor/, config/, public/ ...) can be purged;
 * the rest is reported and never touched. A directory that holds another instance is left alone.
 */
final class InstanceData
{
    /** Top-level project directories that belong to the platform, never to one instance. */
    public const PLATFORM_DIRS = ['app', 'assets', 'bin', 'config', 'ezpublish_legacy', 'migrations', 'node_modules', 'public', 'src', 'templates', 'tests', 'translations', 'var', 'vendor', 'web'];

    /**
     * @param array<string, mixed>                $instance
     * @param array<string, array<string, mixed>> $others   the other instances, by name
     *
     * @return array{inside: list<string>, outside: list<string>, shared: list<string>}
     */
    public static function paths(string $kernel, string $name, array $instance, string $projectDir, array $others = []): array
    {
        $project = rtrim((string) (realpath($projectDir) ?: $projectDir), '/');
        $candidates = [$project . '/' . $kernel . '/' . $name];
        if (!empty($instance['root'])) {
            $candidates[] = (string) $instance['root'];
        }
        if (!empty($instance['options']['constants']['WP_CONTENT_DIR'])) {
            $candidates[] = (string) $instance['options']['constants']['WP_CONTENT_DIR'];
        }

        $othersPaths = [];
        foreach ($others as $otherName => $other) {
            foreach ([$project . '/' . ($other['kernel'] ?? '') . '/' . $otherName, (string) ($other['root'] ?? '')] as $p) {
                $real = '' !== $p ? realpath($p) : false;
                if (false !== $real) {
                    $othersPaths[] = $real;
                }
            }
        }

        $inside = $outside = $shared = [];
        foreach ($candidates as $candidate) {
            $real = realpath($candidate);
            if (false === $real || !is_dir($real)) {
                continue;
            }
            if (0 !== strncmp($real . '/', $project . '/', strlen($project . '/')) || $real === $project) {
                $outside[] = $real;
                continue;
            }
            $top = explode('/', (string) substr($real, \strlen($project) + 1))[0];
            if (\in_array($top, self::PLATFORM_DIRS, true)) {
                continue;
            }
            foreach ($othersPaths as $o) {
                if ($o === $real || 0 === strncmp($o . '/', $real . '/', strlen($real . '/')) || 0 === strncmp($real . '/', $o . '/', strlen($o . '/'))) {
                    $shared[] = $real;
                    continue 2;
                }
            }
            $inside[] = $real;
        }

        // A directory inside another one is moved with it.
        $inside = array_values(array_unique($inside));
        usort($inside, static fn (string $a, string $b): int => \strlen($a) <=> \strlen($b));
        $kept = [];
        foreach ($inside as $p) {
            foreach ($kept as $k) {
                if (0 === strncmp($p . '/', $k . '/', strlen($k . '/'))) {
                    continue 2;
                }
            }
            $kept[] = $p;
        }

        return ['inside' => $kept, 'outside' => array_values(array_unique($outside)), 'shared' => array_values(array_unique($shared))];
    }
}
