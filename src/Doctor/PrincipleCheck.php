<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Doctor;

/**
 * The principle (decisions 13 and 42): no platform package ever requires a foreign kernel, the
 * multi-kernel bundle, a bridge or a profile. Only the site's own composer.json may, after
 * `kernel:add` put them there. Used by `kernel:doctor` and, as a script, by every platform repo's CI.
 */
final class PrincipleCheck
{
    /**
     * Package name patterns a platform package must never require.
     *
     * @var mixed[]
     */
    public const FORBIDDEN = [
        '#^johnpbloch/wordpress#',
        '#^roots/wordpress#',
        '#^wordpress/#',
        '#^laravel/#',
        '#^illuminate/#',
        '#^drupal/#',
        '#^joomla/#',
        '#^codeigniter4/#',
        '#^se7enxweb/exponential-platform-multi-kernel-bundle$#',
        '#^se7enxweb/exponential-platform-[a-z-]+-bridge$#',
        '#^se7enxweb/exponential-platform-multi-kernel-profile-#',
    ];

    /**
     * Packages that belong to the multi-kernel family themselves, so they may depend on each other.
     *
     * @var string
     */
    private const FAMILY = '#^se7enxweb/exponential-platform-(multi-kernel-|[a-z-]+-bridge$)#';

    /**
     * @param array<string, mixed> $composer a decoded composer.json
     *
     * @return list<string> the forbidden requirements found
     */
    public static function violations(array $composer): array
    {
        $name = (string) ($composer['name'] ?? '');
        if (preg_match(self::FAMILY, $name)) {
            return [];
        }
        $found = [];
        foreach (['require'] as $section) {
            foreach (array_keys($composer[$section] ?? []) as $package) {
                foreach (self::FORBIDDEN as $pattern) {
                    if (preg_match($pattern, strtolower((string) $package))) {
                        $found[] = (string) $package;
                        break;
                    }
                }
            }
        }

        return $found;
    }

    /**
     * Checks every installed platform package (vendor/composer/installed.json).
     *
     * @return array<string, list<string>> package => forbidden requirements
     */
    public static function checkInstalled(string $installedJson): array
    {
        if (!is_file($installedJson)) {
            return [];
        }
        $data = json_decode((string) file_get_contents($installedJson), true);
        $packages = $data['packages'] ?? $data ?? [];
        $out = [];
        foreach ($packages as $package) {
            $name = (string) ($package['name'] ?? '');
            if (0 !== strncmp($name, 'se7enxweb/', strlen('se7enxweb/'))) {
                continue;
            }
            $violations = self::violations($package);
            if ([] !== $violations) {
                $out[$name] = $violations;
            }
        }

        return $out;
    }
}
