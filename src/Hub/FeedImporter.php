<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Hub;

/**
 * Summaries from a feed (MKB-R25): Atom 1.0 or JSON Feed 1.1. Each entry becomes a summary of
 * the instance; with prune, the instance's summaries that left the feed are removed.
 * PHP 7.4 syntax: every branch.
 */
final class FeedImporter
{
    /** @var SummaryStore */
    private $store;

    public function __construct(SummaryStore $store)
    {
        $this->store = $store;
    }

    /**
     * @return array{imported: int, skipped: list<string>, removed: int}
     */
    public function import(string $instance, string $feed, string $type = 'article', string $visibility = 'public', bool $prune = false): array
    {
        $items = '{' === ltrim($feed)[0] ? self::jsonFeed($feed) : self::atom($feed);
        $imported = 0;
        $skipped = [];
        $ids = [];
        foreach ($items as $item) {
            $item += ['type' => $type, 'visibility' => $visibility];
            try {
                $summary = Summary::fromArray($instance, $item);
            } catch (\InvalidArgumentException $e) {
                $skipped[] = (string) ($item['id'] ?? '?') . ': ' . $e->getMessage();
                continue;
            }
            $this->store->upsert($summary);
            $ids[$summary->id] = true;
            ++$imported;
        }
        $removed = 0;
        if ($prune) {
            foreach ($this->store->search(Summary::VISIBILITIES, null, null, null, $instance, 200) as $existing) {
                if (!isset($ids[$existing->id]) && $this->store->delete($instance, $existing->id)) {
                    ++$removed;
                }
            }
        }

        return ['imported' => $imported, 'skipped' => $skipped, 'removed' => $removed];
    }

    /** @return list<array<string, mixed>> */
    private static function jsonFeed(string $json): array
    {
        $data = json_decode($json, true);
        if (!\is_array($data) || !\is_array($data['items'] ?? null)) {
            throw new \InvalidArgumentException('Not a JSON Feed (no items).');
        }
        $language = (string) ($data['language'] ?? '');
        $out = [];
        foreach ($data['items'] as $item) {
            if (!\is_array($item)) {
                continue;
            }
            $out[] = [
                'id' => (string) ($item['id'] ?? ''), 'title' => (string) ($item['title'] ?? ''), 'url' => (string) ($item['url'] ?? ''),
                'language' => (string) ($item['language'] ?? $language), 'summary' => (string) ($item['summary'] ?? ''),
                'tags' => (array) ($item['tags'] ?? []), 'updated' => (string) ($item['date_modified'] ?? $item['date_published'] ?? gmdate('c')),
            ];
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private static function atom(string $xml): array
    {
        $previous = libxml_use_internal_errors(true);
        $doc = simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET);
        libxml_use_internal_errors($previous);
        if (false === $doc) {
            throw new \InvalidArgumentException('Not an Atom feed (XML did not parse).');
        }
        $doc->registerXPathNamespace('a', 'http://www.w3.org/2005/Atom');
        $language = (string) ($doc->attributes('xml', true)['lang'] ?? '');
        $out = [];
        foreach ($doc->xpath('//a:entry') ?: [] as $entry) {
            $entry->registerXPathNamespace('a', 'http://www.w3.org/2005/Atom');
            $link = $entry->xpath('a:link[@rel="alternate" or not(@rel)]/@href');
            $tags = [];
            foreach ($entry->xpath('a:category/@term') ?: [] as $term) {
                $tags[] = (string) $term;
            }
            $out[] = [
                'id' => (string) ($entry->xpath('a:id')[0] ?? ''), 'title' => trim((string) ($entry->xpath('a:title')[0] ?? '')),
                'url' => (string) ($link[0] ?? ''), 'language' => $language,
                'summary' => trim(strip_tags((string) ($entry->xpath('a:summary')[0] ?? ''))), 'tags' => $tags,
                'updated' => (string) ($entry->xpath('a:updated')[0] ?? gmdate('c')),
            ];
        }

        return $out;
    }
}
