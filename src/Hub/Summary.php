<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Hub;

/**
 * A content summary a foreign application publishes (MKB-R25): enough to list, search and link
 * to the item, never the item itself. PHP 7.4 syntax: every branch.
 */
final class Summary
{
    public const VISIBILITIES = ['public', 'members', 'editors', 'private'];

    /** @var string */
    public $instance;
    /** @var string */
    public $id;
    /** @var string */
    public $type;
    /** @var string */
    public $title;
    /** @var string */
    public $url;
    /** @var string */
    public $language;
    /** @var string */
    public $summary;
    /** @var list<string> */
    public $tags;
    /** @var string */
    public $visibility;
    /** @var string ISO 8601 */
    public $updated;

    /** @param list<string> $tags */
    public function __construct(string $instance, string $id, string $type, string $title, string $url, string $language, string $summary, array $tags, string $visibility, string $updated)
    {
        $this->instance = $instance;
        $this->id = $id;
        $this->type = $type;
        $this->title = $title;
        $this->url = $url;
        $this->language = $language;
        $this->summary = $summary;
        $this->tags = $tags;
        $this->visibility = $visibility;
        $this->updated = $updated;
    }

    /**
     * @param array<string, mixed> $data the fields of a summary (CloudEvent data, a feed item)
     *
     * @throws \InvalidArgumentException naming what is wrong
     */
    public static function fromArray(string $instance, array $data): self
    {
        $errors = [];
        foreach (['id', 'type', 'title', 'url'] as $key) {
            if (!\is_string($data[$key] ?? null) || '' === trim((string) $data[$key])) {
                $errors[] = $key . ' is required';
            }
        }
        $url = (string) ($data['url'] ?? '');
        if ('' !== $url && !preg_match('#^https?://#', $url)) {
            $errors[] = 'url must be an absolute http(s) URL';
        }
        $visibility = (string) ($data['visibility'] ?? 'public');
        if (!\in_array($visibility, self::VISIBILITIES, true)) {
            $errors[] = 'visibility must be one of ' . implode(', ', self::VISIBILITIES);
        }
        $updated = (string) ($data['updated'] ?? gmdate('Y-m-d\TH:i:s\Z'));
        if (false === strtotime($updated)) {
            $errors[] = 'updated is not a date';
        }
        if ([] !== $errors) {
            throw new \InvalidArgumentException('Summary: ' . implode('; ', $errors) . '.');
        }

        return new self(
            $instance,
            substr((string) $data['id'], 0, 190),
            substr((string) $data['type'], 0, 64),
            substr((string) $data['title'], 0, 500),
            substr($url, 0, 2000),
            substr((string) ($data['language'] ?? ''), 0, 16),
            substr((string) ($data['summary'] ?? ''), 0, 4000),
            array_values(array_slice(array_map('strval', (array) ($data['tags'] ?? [])), 0, 50)),
            $visibility,
            gmdate('Y-m-d\TH:i:s\Z', (int) strtotime($updated)),
        );
    }

    /** @return array{instance: string, id: string, type: string, title: string, url: string, language: string, summary: string, tags: list<string>, visibility: string, updated: string} */
    public function toArray(): array
    {
        return [
            'instance' => $this->instance, 'id' => $this->id, 'type' => $this->type, 'title' => $this->title, 'url' => $this->url,
            'language' => $this->language, 'summary' => $this->summary, 'tags' => $this->tags, 'visibility' => $this->visibility, 'updated' => $this->updated,
        ];
    }
}
