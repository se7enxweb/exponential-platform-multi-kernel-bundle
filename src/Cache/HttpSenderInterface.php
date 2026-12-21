<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Cache;

/** A small HTTP client for purge calls; tests replace it. PHP 7.4 syntax: every branch. */
interface HttpSenderInterface
{
    /**
     * @param array<string, string> $headers
     *
     * @return array{status: int, body: string}
     */
    public function send(string $method, string $url, array $headers = [], string $body = ''): array;
}
