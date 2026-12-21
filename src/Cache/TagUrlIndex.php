<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Cache;

use Symfony\Component\Filesystem\Filesystem;

/**
 * Which URLs carried which tag, for the layers that purge by URL (Velocity, Cloudflare without tag
 * purge). Written when a tagged upstream response passes (CacheTagListener), read by a purge.
 * One small JSON file per tag under var/multi-kernel/tag-index/, at most 500 URLs, entries older
 * than the TTL dropped. PHP 7.4 syntax: every branch.
 */
final class TagUrlIndex
{
    private const MAX_URLS = 500;

    /** @var string */
    private $dir;

    /** @var int */
    private $ttl;

    public function __construct(string $dir, int $ttl = 86400)
    {
        $this->dir = rtrim($dir, '/');
        $this->ttl = max(60, $ttl);
    }

    /** @param list<string> $tags */
    public function record(array $tags, string $url, ?int $now = null): void
    {
        $now = $now ?? time();
        $fs = new Filesystem();
        foreach ($tags as $tag) {
            $entries = $this->read($tag, $now);
            $entries[$url] = $now;
            arsort($entries);
            $fs->dumpFile($this->file($tag), (string) json_encode(\array_slice($entries, 0, self::MAX_URLS, true)));
        }
    }

    /**
     * @param list<string> $tags
     *
     * @return list<string>
     */
    public function urls(array $tags, ?int $now = null): array
    {
        $urls = [];
        foreach ($tags as $tag) {
            foreach (array_keys($this->read($tag, $now ?? time())) as $url) {
                $urls[(string) $url] = true;
            }
        }

        return array_keys($urls);
    }

    /** @param list<string> $tags */
    public function forget(array $tags): void
    {
        foreach ($tags as $tag) {
            if (is_file($this->file($tag))) {
                (new Filesystem())->remove($this->file($tag));
            }
        }
    }

    /** @return array<string, int> */
    private function read(string $tag, int $now): array
    {
        $file = $this->file($tag);
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : [];
        $out = [];
        foreach (\is_array($data) ? $data : [] as $url => $seen) {
            if ((int) $seen >= $now - $this->ttl) {
                $out[(string) $url] = (int) $seen;
            }
        }

        return $out;
    }

    private function file(string $tag): string
    {
        return $this->dir . '/' . sha1($tag) . '.json';
    }
}
