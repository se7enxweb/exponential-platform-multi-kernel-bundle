<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Compatibility;

/**
 * The facts mode selection rests on (MKB-R01): each platform line's Synergy (Symfony) version and
 * PHP floor, and each foreign kernel version's Symfony constraint and PHP floor.
 *
 * Symfony constraints are lists of [major, lowest minor] ranges, so `^7.4 || ^8.0` is [[7, 4], [8, 0]].
 * `null` means the kernel does not use Symfony at all. The gate names the WP0 proof an in-process
 * cell depends on; a cell with a gate is "IP*" until the gate has passed.
 */
final class CompatibilityMatrix
{
    /** @var array<string, array{synergy: array{int, int}, php: string}> */
    public const LINES = [
        '2.5' => ['synergy' => [3, 4], 'php' => '7.4'],
        '3.3' => ['synergy' => [5, 4], 'php' => '8.0'],
        '4.6' => ['synergy' => [5, 4], 'php' => '7.4'],
        '5.x' => ['synergy' => [7, 4], 'php' => '8.3'],
        '6.x' => ['synergy' => [8, 2], 'php' => '8.4'],
    ];

    /**
     * @var array<string, array<string, array{symfony: list<array{int, int}>|null, php: string|null, gate: string|null, proxy_only?: bool, proxy_lines?: array<string, string>}>>
     */
    public const KERNELS = [
        'legacy' => [
            '*' => ['symfony' => null, 'php' => null, 'gate' => null],
        ],
        'wordpress' => [
            '6' => ['symfony' => null, 'php' => '7.2', 'gate' => null],
        ],
        'laravel' => [
            '11' => ['symfony' => [[7, 0]], 'php' => '8.2', 'gate' => 'laravel-shared-deps'],
            '12' => ['symfony' => [[7, 2]], 'php' => '8.2', 'gate' => 'laravel-shared-deps'],
            '13' => ['symfony' => [[7, 4], [8, 0]], 'php' => '8.3', 'gate' => 'laravel-shared-deps'],
        ],
        'drupal' => [
            // WP0: no line ships Synergy 6.4; on 3.3/4.6 only 10.0.0-alpha1 resolves. Proxy only.
            '10' => ['symfony' => [[6, 4]], 'php' => '8.1', 'gate' => null, 'proxy_only' => true],
            '11' => ['symfony' => [[7, 0]], 'php' => '8.3', 'gate' => 'drupal-session'],
        ],
        'symfony-app' => [
            '6.4' => ['symfony' => [[6, 4]], 'php' => '8.1', 'gate' => 'symfony-app-bundles'],
            '7' => ['symfony' => [[7, 4]], 'php' => '8.2', 'gate' => 'symfony-app-bundles'],
            '8' => ['symfony' => [[8, 0]], 'php' => '8.4', 'gate' => 'symfony-app-bundles'],
        ],
        'joomla' => [
            '5' => ['symfony' => [[6, 4]], 'php' => '8.1', 'gate' => 'joomla-global-state'],
            '6' => ['symfony' => [[7, 0]], 'php' => '8.3', 'gate' => 'joomla-global-state'],
        ],
        'codeigniter' => [
            // WP0: on 2.5 (Synergy 3.4, psr/log 1) only 4.0.0-alpha.3 resolves. Proxy there.
            '4' => ['symfony' => null, 'php' => '8.1', 'gate' => null, 'proxy_lines' => ['2.5' => 'no supported CodeIgniter 4 release resolves next to Synergy 3.4 (WP0)']],
        ],
        'exponential' => ['*' => ['symfony' => null, 'php' => null, 'gate' => null, 'proxy_only' => true]],
        'generic' => ['*' => ['symfony' => null, 'php' => null, 'gate' => null, 'proxy_only' => true]],
        'plone' => ['*' => ['symfony' => null, 'php' => null, 'gate' => null, 'proxy_only' => true]],
        'wsgi' => ['*' => ['symfony' => null, 'php' => null, 'gate' => null, 'proxy_only' => true]],
        'asgi' => ['*' => ['symfony' => null, 'php' => null, 'gate' => null, 'proxy_only' => true]],
        'rack' => ['*' => ['symfony' => null, 'php' => null, 'gate' => null, 'proxy_only' => true]],
    ];

    /**
     * Database engines a kernel can use; `null` means whatever the kernel's own config says.
     * @var mixed[]
     */
    public const DATABASE_ENGINES = [
        'wordpress' => ['mysql'],
        'laravel' => ['mysql', 'postgresql', 'sqlite'],
        'drupal' => ['mysql', 'postgresql', 'sqlite'],
        'joomla' => ['mysql', 'postgresql'],
        'codeigniter' => ['mysql', 'postgresql', 'sqlite', 'oracle'],
    ];

    /** @return list<string> */
    public static function lines(): array
    {
        return array_keys(self::LINES);
    }

    /** @return list<string> */
    public static function kernels(): array
    {
        return array_keys(self::KERNELS);
    }

    /** @return list<string> */
    public static function versions(string $kernel): array
    {
        return array_map('strval', array_keys(self::KERNELS[$kernel] ?? []));
    }

    /**
     * @return array{symfony: list<array{int, int}>|null, php: string|null, gate: string|null, proxy_only?: bool}
     */
    public static function kernelVersion(string $kernel, string $version): array
    {
        if (!isset(self::KERNELS[$kernel])) {
            throw new UnsupportedKernelException(sprintf('Unknown kernel "%s". Known: %s.', $kernel, implode(', ', self::kernels())));
        }
        $versions = self::KERNELS[$kernel];
        if (isset($versions['*'])) {
            return $versions['*'];
        }
        if (isset($versions[$version])) {
            return $versions[$version];
        }
        // "11.2" or "^11.0" both select the "11" row.
        if (preg_match('/(\d+(?:\.\d+)?)/', $version, $m)) {
            foreach ([$m[1], explode('.', $m[1])[0]] as $key) {
                if (isset($versions[$key])) {
                    return $versions[$key];
                }
            }
        }

        throw new UnsupportedKernelException(sprintf(
            '%s %s is outside the supported versions (%s).',
            $kernel,
            $version,
            implode(', ', self::versions($kernel)),
        ));
    }

    /** @param list<array{int, int}> $ranges caret ranges [major, lowest minor] */
    public static function acceptsSymfony(array $ranges, int $major, int $minor): bool
    {
        foreach ($ranges as [$rMajor, $rMinor]) {
            if ($major === $rMajor && $minor >= $rMinor) {
                return true;
            }
        }

        return false;
    }
}
