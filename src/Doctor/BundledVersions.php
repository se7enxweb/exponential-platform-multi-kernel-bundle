<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Doctor;

use Exponential\MultiKernel\Scanner\BundledLibraries;

/**
 * For an in-process kernel that ships autoload-only copies of libraries (see BundledLibraries), the
 * platform's copy is the one that loads. This compares the versions: the same major is fine, a
 * different major means the kernel runs against an API it was not built for.
 */
final class BundledVersions
{
    /**
     * Bundled directories without Composer metadata, mapped to the package they copy.
     *
     * @var mixed[]
     */
    public const KNOWN_COPIES = [
        'codeigniter' => [
            'ThirdParty/PSR/Log' => 'psr/log',
            'ThirdParty/Escaper' => 'laminas/laminas-escaper',
            'ThirdParty/Kint' => 'kint-php/kint',
        ],
    ];

    /**
     * @return list<array{package: string, platform: string, bundled: string, status: string}>
     *                                                                                         status: same-major, different-major or unknown
     */
    public static function compare(string $kernel, string $root, string $platformInstalledJson): array
    {
        $platform = self::versions($platformInstalledJson);
        $bundled = [];
        foreach (BundledLibraries::patterns($kernel) as $pattern) {
            $dir = rtrim($root, '/') . '/' . substr($pattern, 0, -2);
            if (is_file($dir . '/composer/installed.json')) {
                $bundled += self::versions($dir . '/composer/installed.json');
            }
        }
        foreach (self::KNOWN_COPIES[$kernel] ?? [] as $path => $package) {
            if (is_dir(rtrim($root, '/') . '/' . $path)) {
                $bundled[$package] ??= '?';
            }
        }

        $out = [];
        ksort($bundled);
        foreach ($bundled as $package => $version) {
            if (!isset($platform[$package])) {
                continue;
            }
            $a = self::major($platform[$package]);
            $b = self::major($version);
            $out[] = [
                'package' => $package,
                'platform' => $platform[$package],
                'bundled' => $version,
                'status' => null === $a || null === $b ? 'unknown' : ($a === $b ? 'same-major' : 'different-major'),
            ];
        }

        return $out;
    }

    /**
     * Package versions from an installed.json, including the packages a package replaces at its own
     * version (Synergy replaces symfony/*).
     *
     * @return array<string, string>
     */
    public static function versions(string $installedJson): array
    {
        if (!is_file($installedJson)) {
            return [];
        }
        $data = json_decode((string) file_get_contents($installedJson), true);
        $packages = $data['packages'] ?? $data ?? [];
        $out = [];
        foreach ((array) $packages as $p) {
            if (!isset($p['name'])) {
                continue;
            }
            $version = (string) ($p['version'] ?? '?');
            $out[(string) $p['name']] = $version;
            foreach ((array) ($p['replace'] ?? []) as $replaced => $constraint) {
                $out[(string) $replaced] ??= 'self.version' === $constraint ? $version : (string) $constraint;
            }
        }

        return $out;
    }

    private static function major(string $version): ?string
    {
        return preg_match('/^v?(\d+)\./', $version, $m) ? $m[1] : null;
    }
}
