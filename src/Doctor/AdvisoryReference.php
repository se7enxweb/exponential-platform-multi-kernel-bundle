<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Doctor;

/**
 * The fork-evidence reference list that AdvisoryDrift compares a project with: which one is in
 * effect, and how a new one is built from a source composer.json (the nexus projects').
 *
 * Building never loosens anything: only entries that name the 7x fork release with the fix are
 * taken (see EVIDENCE), both of the source's lists must agree, and the
 * project's own composer.json is never read or written here.
 */
final class AdvisoryReference
{
    /** Project copy, written by exponential:kernel:advisories:refresh; preferred when present. */
    public const PROJECT_FILE = 'config/exponential_multi_kernel/fork-evidence.json';

    /**
     * How an entry names the 7x fork release (the forms the nexus projects use): "Fixed in",
     * "Resolved in", "Not affected and hardened in" or "Not applicable to" se7enxweb/<package> <version>.
     */
    public const EVIDENCE = '/(?:Fixed in|Resolved in|Not affected and hardened in|Not applicable to) se7enxweb\/[A-Za-z0-9._-]+ v?\d/';

    public static function effective(string $projectDir): string
    {
        $project = rtrim($projectDir, '/') . '/' . self::PROJECT_FILE;

        return is_file($project) ? $project : AdvisoryDrift::REFERENCE;
    }

    /**
     * @return array<string, string> the reference's entries
     */
    public static function entries(string $file): array
    {
        $data = json_decode((string) file_get_contents($file), true);

        return \is_array($data['ignore-id'] ?? null) ? array_map('strval', $data['ignore-id']) : [];
    }

    /**
     * @return array{entries: array<string, string>, rejected: array<string, string>}
     *
     * @throws \InvalidArgumentException when the source is not a composer.json with advisory ignores,
     *                                   or its two lists disagree
     */
    public static function fromComposerJson(string $json): array
    {
        $data = json_decode($json, true);
        if (!\is_array($data)) {
            throw new \InvalidArgumentException('The source is not JSON.');
        }
        $policy = $data['config']['policy']['advisories']['ignore-id'] ?? null;
        $audit = $data['config']['audit']['ignore'] ?? null;
        if (!\is_array($policy) && !\is_array($audit)) {
            throw new \InvalidArgumentException('The source has neither config.policy.advisories.ignore-id nor config.audit.ignore.');
        }
        $policy = \is_array($policy) ? $policy : $audit;
        $audit = \is_array($audit) ? $audit : $policy;
        if (self::ids($policy) !== self::ids($audit)) {
            throw new \InvalidArgumentException('In the source, config.policy.advisories.ignore-id and config.audit.ignore are not the same list; it is refused.');
        }

        $entries = $rejected = [];
        foreach ($policy as $id => $text) {
            if (\is_int($id)) {
                $rejected[(string) $text] = 'no reason given';
                continue;
            }
            $text = \is_string($text) ? $text : '';
            if (!preg_match(self::EVIDENCE, $text)) {
                $rejected[(string) $id] = 'does not name the 7x fork release with the fix';
                continue;
            }
            $entries[(string) $id] = $text;
        }
        ksort($entries);
        ksort($rejected);

        return ['entries' => $entries, 'rejected' => $rejected];
    }

    /**
     * @param array<string, string> $old
     * @param array<string, string> $new
     *
     * @return array{added: list<string>, removed: list<string>, changed: list<string>}
     */
    public static function diff(array $old, array $new): array
    {
        $changed = [];
        foreach (array_intersect_key($new, $old) as $id => $text) {
            if ($text !== $old[$id]) {
                $changed[] = (string) $id;
            }
        }

        return [
            'added' => array_map('strval', array_keys(array_diff_key($new, $old))),
            'removed' => array_map('strval', array_keys(array_diff_key($old, $new))),
            'changed' => $changed,
        ];
    }

    /** @param array<string, string> $entries */
    public static function encode(array $entries, string $source, string $sha256, string $date): string
    {
        return json_encode([
            '_source' => sprintf('%s, config.policy.advisories.ignore-id (= config.audit.ignore); sha256 %s; refreshed %s', $source, $sha256, $date),
            '_rule' => 'Every entry names the advisory, the package and the 7x fork release that fixes it. Refresh from the source; never add an entry here without that evidence.',
            'ignore-id' => $entries,
        ], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) . "\n";
    }

    /**
     * @param array<int|string, mixed> $list
     *
     * @return list<string>
     */
    private static function ids(array $list): array
    {
        $ids = [];
        foreach ($list as $k => $v) {
            $ids[] = \is_int($k) ? (string) $v : (string) $k;
        }
        sort($ids);

        return $ids;
    }
}
