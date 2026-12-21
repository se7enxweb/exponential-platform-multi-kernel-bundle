<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Routing;

final class MatchResult
{
    /**
     * @readonly
     */
    public RequestContext $context;
    /**
     * @readonly
     */
    public ?Route $winner;
    /**
     * @var list<Candidate>
     *
     * @readonly
     */
    public array $losers;

    /** @param list<Candidate> $losers */
    public function __construct(RequestContext $context, ?Route $winner, array $losers)
    {
        $this->context = $context;
        $this->winner = $winner;
        $this->losers = $losers;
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
            'winner' => ($nullsafeVariable1 = $this->winner) ? $nullsafeVariable1->name : null,
            'upstream' => ($nullsafeVariable2 = $this->winner) ? $nullsafeVariable2->upstream : null,
            'routing' => ($nullsafeVariable3 = $this->winner) ? $nullsafeVariable3->routing : null,
            'losers' => array_map(
                static fn (Candidate $c): array => ['route' => $c->route->name, 'reason' => $c->reason],
                $this->losers,
            ),
        ];
    }
}
