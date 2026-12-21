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
    public const array LINES = [
        '2.5' => ['synergy' => [3, 4], 'php' => '7.4'],
        '3.3' => ['synergy' => [5, 4], 'php' => '8.0'],
        '4.6' => ['synergy' => [5, 4], 'php' => '7.4'],
        '5.x' => ['synergy' => [7, 4], 'php' => '8.3'],
        '6.x' => ['synergy' => [8, 2], 'php' => '8.4'],
    ];

    /**
     * @var array<string, array<int|string, array{symfony: list<array{int, int}>|null, php: string|null, gate: string|null, proxy_only?: bool, proxy_lines?: array<string, string>}>>
     */
    public const array KERNELS = [
        'legacy' => [
            '*' => ['symfony' => null, 'php' => null, 'gate' => null],
        ],
        'wordpress' => [
            '6' => ['symfony' => null, 'php' => '7.2', 'gate' => null],
            // WordPress 7.0 to 7.2: PHP 7.4+, no Symfony (decision 11 widened, 2026-12-21).
            '7' => ['symfony' => null, 'php' => '7.4', 'gate' => null],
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
            // Drupal 12: PHP 8.5+, Symfony ^8.2, so in-process only on 6.x (Synergy 8.2) once the
            // session gate has passed there; proxied everywhere else (decision 11 widened, 2026-12-21).
            '12' => ['symfony' => [[8, 2]], 'php' => '8.5', 'gate' => 'drupal-session-12'],
        ],
        'symfony-app' => [
            '6.4' => ['symfony' => [[6, 4]], 'php' => '8.1', 'gate' => 'symfony-app-bundles'],
            '7' => ['symfony' => [[7, 4]], 'php' => '8.2', 'gate' => 'symfony-app-bundles'],
            '8' => ['symfony' => [[8, 0]], 'php' => '8.4', 'gate' => 'symfony-app-bundles'],
        ],
        // Decided (2026-12-21): Joomla is proxied on every line; its global state is not shared in-process.
        'joomla' => [
            '5' => ['symfony' => [[6, 4]], 'php' => '8.1', 'gate' => null, 'proxy_only' => true],
            '6' => ['symfony' => [[7, 0]], 'php' => '8.3', 'gate' => null, 'proxy_only' => true],
        ],
        'codeigniter' => [
            // WP0: on 2.5 (Synergy 3.4, psr/log 1) only 4.0.0-alpha.3 resolves; on 3.3 and 4.6 the
            // newest is 4.4.8. In-process runs on CodeIgniter's worker mode, which came with 4.7
            // (the CodeIgniter bridge, 2026-12-21), so those three lines proxy.
            '4' => ['symfony' => null, 'php' => '8.1', 'gate' => null, 'proxy_lines' => [
                '2.5' => 'no supported CodeIgniter 4 release resolves next to Synergy 3.4 (WP0)',
                '3.3' => 'CodeIgniter 4.4.8 is the newest release next to Synergy 5.4 (WP0); in-process needs its worker mode (4.7)',
                '4.6' => 'CodeIgniter 4.4.8 is the newest release next to Synergy 5.4 (WP0); in-process needs its worker mode (4.7)',
            ]],
        ],
        'exponential' => ['*' => ['symfony' => null, 'php' => null, 'gate' => null, 'proxy_only' => true]],
        'generic' => ['*' => ['symfony' => null, 'php' => null, 'gate' => null, 'proxy_only' => true]],
        'plone' => ['*' => ['symfony' => null, 'php' => null, 'gate' => null, 'proxy_only' => true]],
        'wsgi' => ['*' => ['symfony' => null, 'php' => null, 'gate' => null, 'proxy_only' => true]],
        'asgi' => ['*' => ['symfony' => null, 'php' => null, 'gate' => null, 'proxy_only' => true]],
        'rack' => ['*' => ['symfony' => null, 'php' => null, 'gate' => null, 'proxy_only' => true]],
    ];

    /**
     * Prepared and off: kernel versions released after the supported versions were decided. Each
     * entry is enabled only by naming it in `exponential_multi_kernel.extended_versions`
     * ("kernel:version"). Empty now: WordPress 7 and Drupal 12 moved into KERNELS when decision 11
     * was widened (2026-12-21).
     *
     * @var array<string, array<int|string, array{symfony: list<array{int, int}>|null, php: string|null, gate: string|null, proxy_only?: bool, proxy_lines?: array<string, string>}>>
     */
    public const array PENDING = [];

    /** Former PENDING entries now in KERNELS: still accepted in extended_versions, so an existing config keeps working. */
    public const array PROMOTED = ['wordpress:7', 'drupal:12'];

    /**
     * WP0 gates that passed on this line and are on by default (decided 2026-12-21). A gate set in
     * `exponential_multi_kernel.gates` overrides its default. 5.x: Laravel 11 to 13, Symfony 7 apps,
     * Drupal 11 inside the session switch.
     *
     * @var array<string, bool>
     */
    public const array PASSED_GATES = [
        'laravel-shared-deps' => true,
        'symfony-app-bundles' => true,
        'drupal-session' => true,
    ];

    /** Database engines a kernel can use; `null` means whatever the kernel's own config says. */
    public const array DATABASE_ENGINES = [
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

    /**
     * @param list<string> $extended enabled PENDING entries, "kernel:version"
     *
     * @return list<string>
     */
    public static function versions(string $kernel, array $extended = []): array
    {
        $versions = array_map('strval', array_keys(self::KERNELS[$kernel] ?? []));
        foreach (array_keys(self::pendingTable()[$kernel] ?? []) as $v) {
            if (\in_array($kernel . ':' . $v, $extended, true)) {
                $versions[] = (string) $v;
            }
        }

        return $versions;
    }

    /** @return list<string> every PENDING entry, "kernel:version" */
    public static function pending(): array
    {
        $out = [];
        foreach (self::pendingTable() as $kernel => $versions) {
            foreach (array_keys($versions) as $v) {
                $out[] = $kernel . ':' . $v;
            }
        }

        return $out;
    }

    /**
     * @param list<string> $extended enabled PENDING entries, "kernel:version"
     *
     * @return array{symfony: list<array{int, int}>|null, php: string|null, gate: string|null, proxy_only?: bool, proxy_lines?: array<string, string>}
     */
    public static function kernelVersion(string $kernel, string $version, array $extended = []): array
    {
        if (!isset(self::KERNELS[$kernel])) {
            throw new UnsupportedKernelException(sprintf('Unknown kernel "%s". Known: %s.', $kernel, implode(', ', self::kernels())));
        }
        $versions = self::KERNELS[$kernel];
        if (isset($versions['*'])) {
            return $versions['*'];
        }
        $key = self::row($versions, $version);
        if (null !== $key) {
            return $versions[$key];
        }
        $pendingRows = self::pendingTable()[$kernel] ?? [];
        $pending = self::row($pendingRows, $version);
        if (null !== $pending && isset($pendingRows[$pending]) && \in_array($kernel . ':' . $pending, $extended, true)) {
            return $pendingRows[$pending];
        }

        throw new UnsupportedKernelException(sprintf(
            '%s %s is outside the supported versions (%s).%s',
            $kernel,
            $version,
            implode(', ', self::versions($kernel, $extended)),
            null !== $pending ? sprintf(' Support for %s %s is prepared and off until decision 11 is widened (exponential_multi_kernel.extended_versions: [%s:%s]).', $kernel, $pending, $kernel, $pending) : '',
        ));
    }

    /**
     * The matrix row a version selects: "11.2" or "^11.0" both select "11"; "6.2" is tried before "6".
     *
     * @param array<int|string, mixed> $versions
     */
    private static function row(array $versions, string $version): ?string
    {
        if (isset($versions[$version])) {
            return $version;
        }
        if (preg_match('/(\d+(?:\.\d+)?)/', $version, $m)) {
            foreach ([$m[1], explode('.', $m[1])[0]] as $key) {
                if (isset($versions[$key])) {
                    return (string) $key;
                }
            }
        }

        return null;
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

    /**
     * PENDING with its declared type (an empty constant would otherwise be read as array{}).
     *
     * @return array<string, array<int|string, array{symfony: list<array{int, int}>|null, php: string|null, gate: string|null, proxy_only?: bool, proxy_lines?: array<string, string>}>>
     */
    private static function pendingTable(): array
    {
        return self::PENDING;
    }
}
