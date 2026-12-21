<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\EventListener;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\FilterResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * MKB-R22: the cache tags an upstream sent (`Cache-Tag`, `Surrogate-Key`, `xkey`), already
 * namespaced as `<instance>:<tag>` by the ResponseMapper, become the platform's own HTTP cache
 * tags: through FOSHttpCache's response tagger when the platform has one (Exponential's HTTP cache
 * does), else merged into the platform's tag header. Tags are cleaned (no spaces, commas or
 * control characters) and limited in number and in header size; what does not fit is dropped and
 * counted in `X-Exp-Mkb-Tags-Dropped`. The internal header never reaches the visitor.
 * PHP 7.4 syntax: every branch.
 */
final class CacheTagListener implements EventSubscriberInterface
{
    public const INTERNAL_HEADER = 'x-exp-mkb-cache-tags';

    /** @var object|null FOS\HttpCache\ResponseTagger, when installed */
    private $tagger;

    /** @var string */
    private $header;

    /** @var int */
    private $maxTags;

    /** @var int */
    private $maxHeaderBytes;

    /** @var \Exponential\MultiKernel\Cache\TagUrlIndex|null */
    private $index;

    /** @param object|null $tagger FOS\HttpCache\ResponseTagger */
    public function __construct($tagger = null, string $header = 'xkey', int $maxTags = 100, int $maxHeaderBytes = 4096, ?\Exponential\MultiKernel\Cache\TagUrlIndex $index = null)
    {
        $this->index = $index;
        $this->tagger = $tagger;
        $this->header = strtolower($header);
        $this->maxTags = max(1, $maxTags);
        $this->maxHeaderBytes = max(64, $maxHeaderBytes);
    }

    /** @return array<string, array{string, int}> */
    public static function getSubscribedEvents(): array
    {
        // Before FOSHttpCache's tag listener writes its header (priority 0 or lower).
        return [KernelEvents::RESPONSE => ['onKernelResponse', 16]];
    }

    public function onKernelResponse(FilterResponseEvent $event): void
    {
        $result = $this->apply($event->getResponse());
        // URL-based layers (Velocity, Cloudflare without tag purge) find the pages by tag later.
        if (null !== $this->index && [] !== $result['kept'] && $event->isMasterRequest()) {
            $this->index->record($result['kept'], $event->getRequest()->getUri());
        }
    }

    /** @return array{kept: list<string>, dropped: int} */
    public function apply(Response $response): array
    {
        $raw = $response->headers->get(self::INTERNAL_HEADER);
        $raw = \is_array($raw) ? ($raw[0] ?? null) : $raw;
        if (null === $raw) {
            return ['kept' => [], 'dropped' => 0];
        }
        $response->headers->remove(self::INTERNAL_HEADER);

        $existing = [];
        if (null === $this->tagger) {
            // Symfony 3.4: get() with $first = false gives every value.
            foreach ((array) $response->headers->get($this->header, null, false) as $value) {
                foreach (preg_split('/[\s,]+/', (string) $value, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $tag) {
                    $existing[$tag] = true;
                }
            }
        }

        $kept = [];
        $dropped = 0;
        $bytes = \strlen(implode(' ', array_keys($existing)));
        foreach (preg_split('/\s+/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $tag) {
            $tag = (string) preg_replace('/[^A-Za-z0-9:._\/@+=-]/', '_', $tag);
            if ('' === $tag || isset($existing[$tag]) || \in_array($tag, $kept, true)) {
                continue;
            }
            if (\count($kept) >= $this->maxTags || $bytes + 1 + \strlen($tag) > $this->maxHeaderBytes) {
                ++$dropped;
                continue;
            }
            $kept[] = $tag;
            $bytes += 1 + \strlen($tag);
        }

        if ([] !== $kept) {
            if (null !== $this->tagger && method_exists($this->tagger, 'addTags')) {
                $this->tagger->addTags($kept);
            } else {
                $response->headers->set($this->header, implode(' ', array_merge(array_keys($existing), $kept)));
            }
        }
        if ($dropped > 0) {
            $response->headers->set('x-exp-mkb-tags-dropped', (string) $dropped);
        }

        return ['kept' => $kept, 'dropped' => $dropped];
    }
}
