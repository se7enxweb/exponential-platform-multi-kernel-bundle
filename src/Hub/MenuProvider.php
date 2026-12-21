<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Hub;

/**
 * MKB-R27: the platform's menu as a contract the upstreams consume, as JSON and as an HTML
 * fragment, filtered by the reader's visibilities (R28) and tagged `exp-mkb:menu` so one purge
 * brings a change to every page that embeds it. The items come from configuration
 * (`exponential_multi_kernel.hub.menu`). PHP 7.4 syntax: every branch.
 */
final class MenuProvider
{
    public const TAG = 'exp-mkb:menu';

    /** @var list<array<string, mixed>> */
    private $items;

    /** @param list<array<string, mixed>> $items title, url, visibility, children */
    public function __construct(array $items)
    {
        $this->items = $items;
    }

    /**
     * @param list<string>                     $visibilities
     * @param list<array<string, mixed>>|null $items
     *
     * @return list<array{title: string, url: string, children: list<mixed>}>
     */
    public function tree(array $visibilities, ?array $items = null): array
    {
        $out = [];
        foreach ($items ?? $this->items as $item) {
            if (!\in_array((string) ($item['visibility'] ?? 'public'), $visibilities, true)) {
                continue;
            }
            $out[] = ['title' => (string) ($item['title'] ?? ''), 'url' => (string) ($item['url'] ?? ''), 'children' => $this->tree($visibilities, array_values((array) ($item['children'] ?? [])))];
        }

        return $out;
    }

    /** @param list<array{title: string, url: string, children: list<mixed>}> $tree */
    public static function html(array $tree): string
    {
        if ([] === $tree) {
            return '';
        }
        $html = '<ul class="exp-mkb-menu">';
        foreach ($tree as $item) {
            $html .= sprintf('<li><a href="%s">%s</a>%s</li>', htmlspecialchars($item['url'], ENT_QUOTES), htmlspecialchars($item['title'], ENT_QUOTES), self::html($item['children']));
        }

        return $html . '</ul>';
    }
}
