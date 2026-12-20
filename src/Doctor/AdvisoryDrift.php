<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Doctor;

/**
 * Compares a project's Composer advisory ignores with the documented fork-evidence list (each entry
 * names the 7x fork release that fixes the advisory). Composer's block stays on; an ignore is only
 * acceptable with that evidence.
 *
 * Findings:
 * - `undocumented`: the project ignores an advisory without naming a 7x fork release that fixes it
 * - `not-in-reference`: the entry names a fork release, but the reference list does not have it yet
 *   (refresh the reference, or bring the entry to the nexus projects)
 * - `differs`: same advisory, different evidence text
 * - `split`: config.policy.advisories.ignore-id and config.audit.ignore are not the same list
 */
final class AdvisoryDrift
{
    public const REFERENCE = __DIR__ . '/../Resources/advisories/fork-evidence.json';

    /**
     * @return list<array{kind: string, id: string, detail: string}>
     */
    public static function check(string $composerJson, ?string $reference = null): array
    {
        if (!is_file($composerJson)) {
            return [];
        }
        $project = json_decode((string) file_get_contents($composerJson), true);
        $config = \is_array($project) ? ($project['config'] ?? []) : [];
        $policy = self::normalize($config['policy']['advisories']['ignore-id'] ?? []);
        $audit = self::normalize($config['audit']['ignore'] ?? []);
        if ([] === $policy && [] === $audit) {
            return [];
        }
        $ref = json_decode((string) file_get_contents($reference ?? self::REFERENCE), true);
        $evidence = self::normalize($ref['ignore-id'] ?? []);

        $findings = [];
        if (array_keys($policy) !== array_keys($audit) && [] !== $policy && [] !== $audit) {
            $only = array_merge(array_diff(array_keys($policy), array_keys($audit)), array_diff(array_keys($audit), array_keys($policy)));
            sort($only);
            $findings[] = ['kind' => 'split', 'id' => implode(', ', \array_slice($only, 0, 5)), 'detail' => 'config.policy.advisories.ignore-id and config.audit.ignore differ'];
        }
        foreach ($policy + $audit as $id => $text) {
            if (!isset($evidence[$id])) {
                $documented = (bool) preg_match('/Fixed in se7enxweb\/[A-Za-z0-9._-]+ v?\d/', $text);
                $findings[] = $documented
                    ? ['kind' => 'not-in-reference', 'id' => $id, 'detail' => 'names its fork release but is missing from the reference list: ' . substr($text, 0, 120)]
                    : ['kind' => 'undocumented', 'id' => $id, 'detail' => 'not in the fork-evidence list: ' . substr($text, 0, 120)];
            } elseif ('' !== $text && $text !== $evidence[$id]) {
                $findings[] = ['kind' => 'differs', 'id' => $id, 'detail' => 'evidence text differs from the reference'];
            }
        }

        return $findings;
    }

    /**
     * Both list forms Composer accepts: ["ID", ...] or {"ID": "reason"}.
     *
     * @param mixed $list
     *
     * @return array<string, string>
     */
    private static function normalize($list): array
    {
        $out = [];
        foreach ((array) $list as $key => $value) {
            if (\is_int($key)) {
                $out[(string) $value] = '';
            } else {
                $out[(string) $key] = \is_string($value) ? $value : '';
            }
        }
        ksort($out);

        return $out;
    }
}
