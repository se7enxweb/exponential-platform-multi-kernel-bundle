<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Doctor;

use Exponential\MultiKernel\Routing\Route;
use Exponential\MultiKernel\Routing\RouteTable;

/**
 * Route table lint for `kernel:doctor`: routes that can never win, and edge routes whose upstream
 * needs identity.
 */
final class RouteLint
{
    /**
     * @param array<string, array<string, mixed>> $instances
     *
     * @return list<string> problems, empty when clean
     */
    public static function check(RouteTable $table, array $instances): array
    {
        $problems = [];
        $routes = $table->all();
        foreach ($routes as $i => $a) {
            foreach ($routes as $j => $b) {
                if ($i === $j || !self::sameCriteria($a, $b)) {
                    continue;
                }
                // $b shadows $a when it ranks first for exactly the same requests.
                if ([$b->priority, $j < $i ? 1 : 0] > [$a->priority, $i < $j ? 1 : 0]) {
                    $problems[] = sprintf('Route "%s" never wins: "%s" matches the same requests and ranks first.', $a->name, $b->name);
                }
            }
            if (Route::ROUTING_EDGE === $a->routing && 'none' !== ($instances[$a->upstream]['identity']['mode'] ?? 'assertion')) {
                $problems[] = sprintf('Route "%s" is routed at the edge, but instance "%s" needs identity.', $a->name, $a->upstream);
            }
        }

        return $problems;
    }

    private static function sameCriteria(Route $a, Route $b): bool
    {
        $norm = static function (Route $r): array {
            $m = $r->methods;
            sort($m);
            $s = $r->siteaccess;
            sort($s);

            return [null === $r->path ? null : rtrim($r->path, '/'), $r->pathPattern, $r->host, $m, $s];
        };

        return $norm($a) === $norm($b);
    }
}
