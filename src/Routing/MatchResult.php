<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Routing;

final class MatchResult
{
    /** @param list<Candidate> $losers */
    public function __construct(
        public readonly RequestContext $context,
        public readonly ?Route $winner,
        public readonly array $losers,
    ) {
    }

    public function isMatch(): bool
    {
        return null !== $this->winner;
    }

    /** @return array<string, mixed> stable shape for `route:match --format=json` and golden files */
    public function toArray(): array
    {
        return [
            'request' => [
                'method' => $this->context->method,
                'host' => $this->context->host,
                'path' => $this->context->path,
                'siteaccess' => $this->context->siteaccess,
            ],
            'winner' => $this->winner?->name,
            'upstream' => $this->winner?->upstream,
            'routing' => $this->winner?->routing,
            'losers' => array_map(
                static fn (Candidate $c): array => ['route' => $c->route->name, 'reason' => $c->reason],
                $this->losers,
            ),
        ];
    }
}
