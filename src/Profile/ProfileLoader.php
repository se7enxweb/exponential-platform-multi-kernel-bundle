<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Profile;

use Symfony\Component\Yaml\Yaml;

/**
 * Reads profile.yaml files and checks them against schema 1 (Resources/profile/profile.schema.json,
 * which profile packages validate against in their own CI). The checks here are the same rules,
 * so the bundle needs no JSON Schema library. Also finds installed profile packages: Composer
 * packages of type `exponential-mkb-profile`, profile file at extra.exponential-mkb.profile
 * (default profile.yaml).
 */
final class ProfileLoader
{
    public const PACKAGE_TYPE = 'exponential-mkb-profile';

    private const TOP = ['schema', 'name', 'kernel', 'description', 'upstream', 'versions', 'transport', 'identity', 'companion', 'cookies', 'cache_tag_header', 'asset_prefixes', 'conformance', 'last_conformance'];

    public function load(string $file): Profile
    {
        if (!is_file($file)) {
            throw new InvalidProfileException(sprintf('%s does not exist.', $file));
        }
        $data = Yaml::parseFile($file);
        if (!\is_array($data)) {
            throw new InvalidProfileException(sprintf('%s is not a YAML map.', $file));
        }
        $errors = self::validate($data);
        if ([] !== $errors) {
            throw new InvalidProfileException(sprintf("%s is not a valid profile:\n- %s", $file, implode("\n- ", $errors)));
        }

        return new Profile($data, $file);
    }

    /**
     * @param array<string, mixed> $d
     *
     * @return list<string>
     */
    public static function validate(array $d): array
    {
        $e = [];
        foreach (array_diff(array_keys($d), self::TOP) as $unknown) {
            $e[] = sprintf('unknown key "%s"', $unknown);
        }
        if (1 !== ($d['schema'] ?? null)) {
            $e[] = 'schema must be 1';
        }
        foreach (['name', 'kernel'] as $k) {
            if (!isset($d[$k]) || !\is_string($d[$k]) || !preg_match('/^[a-z0-9][a-z0-9-]*$/', $d[$k])) {
                $e[] = sprintf('%s must be a lower-case name', $k);
            }
        }
        if (!isset($d['versions']) || !\is_array($d['versions']) || [] === $d['versions']) {
            $e[] = 'versions must list at least one upstream version';
        } else {
            foreach ($d['versions'] as $v => $state) {
                if (!\in_array($state, ['supported', 'deprecated', 'removed'], true)) {
                    $e[] = sprintf('versions.%s must be supported, deprecated or removed', $v);
                }
            }
        }
        $t = $d['transport'] ?? null;
        if (!\is_array($t) || !\in_array($t['type'] ?? null, ['fastcgi', 'http'], true)) {
            $e[] = 'transport.type must be fastcgi or http';
        } elseif (isset($t['php']) && !preg_match('/^\d+\.\d+$/', (string) $t['php'])) {
            $e[] = 'transport.php must look like 8.3';
        }
        foreach (['identity' => ['assertion', 'oauth', 'none'], 'cookies' => ['path', 'path+prefix'], 'cache_tag_header' => ['auto', 'cache-tag', 'surrogate-key', 'xkey', 'none']] as $k => $allowed) {
            if (isset($d[$k]) && !\in_array($d[$k], $allowed, true)) {
                $e[] = sprintf('%s must be one of %s', $k, implode(', ', $allowed));
            }
        }
        $probes = $d['conformance']['probes'] ?? null;
        if (!\is_array($probes) || [] === $probes) {
            $e[] = 'conformance.probes must list at least one probe';
        } else {
            foreach ($probes as $i => $p) {
                if (!\is_array($p) || !isset($p['name'], $p['path'], $p['expect']) || 0 !== strpos((string) $p['path'], '/')) {
                    $e[] = sprintf('conformance.probes.%d needs name, a path starting with / and expect', $i);
                    continue;
                }
                if (isset($p['method']) && !\in_array($p['method'], ['GET', 'HEAD', 'POST'], true)) {
                    $e[] = sprintf('conformance.probes.%d.method must be GET, HEAD or POST', $i);
                }
                foreach (array_keys((array) $p['expect']) as $k) {
                    if (!\in_array($k, ['status', 'body_contains', 'header'], true)) {
                        $e[] = sprintf('conformance.probes.%d.expect.%s is not known', $i, $k);
                    }
                }
            }
        }
        if (isset($d['conformance']['csrf'])) {
            $c = $d['conformance']['csrf'];
            foreach (['form', 'action', 'token', 'with_token', 'without_token'] as $k) {
                if (!\is_array($c) || !isset($c[$k])) {
                    $e[] = sprintf('conformance.csrf.%s is required', $k);
                }
            }
            if (\is_array($c) && isset($c['token']) && false === @preg_match('#' . str_replace('#', '\\#', (string) $c['token']) . '#', '')) {
                $e[] = 'conformance.csrf.token is not a valid regular expression';
            }
        }
        if (isset($d['conformance']['missing_path']) && 0 !== strpos((string) $d['conformance']['missing_path'], '/')) {
            $e[] = 'conformance.missing_path must start with /';
        }
        if (isset($d['last_conformance']['result']) && !\in_array($d['last_conformance']['result'], ['pass', 'fail'], true)) {
            $e[] = 'last_conformance.result must be pass or fail';
        }

        return $e;
    }

    /**
     * Installed profile packages, by kernel.
     *
     * @return array<string, Profile>
     */
    public function installed(string $projectDir): array
    {
        $installed = rtrim($projectDir, '/') . '/vendor/composer/installed.json';
        if (!is_file($installed)) {
            return [];
        }
        $data = json_decode((string) file_get_contents($installed), true);
        $out = [];
        foreach ((array) ($data['packages'] ?? $data ?? []) as $package) {
            if (self::PACKAGE_TYPE !== ($package['type'] ?? null)) {
                continue;
            }
            $dir = rtrim($projectDir, '/') . '/vendor/' . $package['name'];
            $file = $dir . '/' . ($package['extra']['exponential-mkb']['profile'] ?? 'profile.yaml');
            $profile = $this->load($file);
            $out[$profile->kernel()] = $profile;
        }

        return $out;
    }
}
