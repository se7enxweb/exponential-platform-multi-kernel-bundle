<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Routing;

/**
 * The deterministic matcher (MKB-R07). It is a pure function of the table and the request
 * context: no cache, no clock, no I/O, so the dry-run console and the request listener always agree.
 *
 * Order among matching routes: higher priority first, then higher specificity, then declaration
 * order. Every route that loses carries the reason.
 */
final class RouteMatcher
{
    /**
     * @readonly
     */
    private RouteTable $table;

    public function __construct(RouteTable $table)
    {
        $this->table = $table;
    }

    public function match(RequestContext $context): MatchResult
    {
        $matching = [];
        $rejected = [];
        foreach ($this->table->all() as $index => $route) {
            $reason = $this->rejectReason($route, $context);
            if (null === $reason) {
                $matching[] = [$route, $index];
            } else {
                $rejected[] = new Candidate($route, $reason);
            }
        }

        usort($matching, static function (array $a, array $b): int {
            return [$b[0]->priority, $b[0]->specificity(), $a[1]] <=> [$a[0]->priority, $a[0]->specificity(), $b[1]];
        });

        if ([] === $matching) {
            return new MatchResult($context, null, $rejected);
        }

        $winner = array_shift($matching)[0];
        $losers = [];
        foreach ($matching as [$route]) {
            if ($route->priority !== $winner->priority) {
                $why = sprintf('outranked by "%s" (priority %d over %d)', $winner->name, $winner->priority, $route->priority);
            } elseif ($route->specificity() !== $winner->specificity()) {
                $why = sprintf('outranked by "%s" (more specific)', $winner->name);
            } else {
                $why = sprintf('outranked by "%s" (declared earlier)', $winner->name);
            }
            $losers[] = new Candidate($route, $why);
        }

        return new MatchResult($context, $winner, array_merge($losers, $rejected));
    }

    private function rejectReason(Route $route, RequestContext $context): ?string
    {
        if (null !== $route->host && !self::hostMatches($route->host, $context->host)) {
            return sprintf('host "%s" is not "%s"', $context->host, $route->host);
        }
        if (null !== $route->path && !self::pathMatches($route->path, $context->path)) {
            return sprintf('path "%s" is not under "%s"', $context->path, $route->path);
        }
        if (null !== $route->pathPattern && 1 !== preg_match($route->pathPattern, $context->path)) {
            return sprintf('path "%s" does not match %s', $context->path, $route->pathPattern);
        }
        if ([] !== $route->methods && !\in_array($context->method, $route->methods, true)) {
            return sprintf('method %s is not one of %s', $context->method, implode(', ', $route->methods));
        }
        if ([] !== $route->siteaccess && !\in_array($context->siteaccess, $route->siteaccess, true)) {
            return sprintf('siteaccess "%s" is not one of %s', (string) $context->siteaccess, implode(', ', $route->siteaccess));
        }

        return null;
    }

    /** Segment-aware prefix match: "/blog" matches "/blog" and "/blog/x", never "/blogger". */
    public static function pathMatches(string $prefix, string $path): bool
    {
        $prefix = rtrim($prefix, '/');
        if ('' === $prefix) {
            return true;
        }

        return $path === $prefix || 0 === strncmp($path, $prefix . '/', strlen($prefix . '/'));
    }

    public static function hostMatches(string $pattern, string $host): bool
    {
        $host = strtolower($host);
        if (0 === strncmp($pattern, '*.', strlen('*.'))) {
            return 0 === substr_compare($host, (string) substr($pattern, 1), -strlen((string) substr($pattern, 1))) && \strlen($host) > \strlen($pattern) - 1;
        }

        return $host === $pattern;
    }
}
