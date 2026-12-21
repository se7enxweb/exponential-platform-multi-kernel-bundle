<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Hub;

/**
 * The platform's own search, for unified results (MKB-R26): platform hits and foreign summaries
 * in one list. An adapter for the platform's search service implements it. PHP 7.4 syntax: every branch.
 */
interface PlatformSearchInterface
{
    /**
     * @param list<string> $roles the reader's roles, for the platform's own permission checks
     *
     * @return list<array{title: string, url: string, summary: string, updated: string}>
     */
    public function search(string $text, array $roles, int $limit): array;
}
