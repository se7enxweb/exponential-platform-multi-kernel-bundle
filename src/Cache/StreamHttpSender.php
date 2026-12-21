<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Cache;

/** HTTP over PHP streams (any method, including PURGE and BAN). PHP 7.4 syntax: every branch. */
final class StreamHttpSender implements HttpSenderInterface
{
    /** @var float */
    private $timeout;

    public function __construct(float $timeout = 5.0)
    {
        $this->timeout = $timeout;
    }

    public function send(string $method, string $url, array $headers = [], string $body = ''): array
    {
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $context = stream_context_create(['http' => [
            'method' => $method, 'header' => implode("\r\n", $lines), 'content' => $body,
            'timeout' => $this->timeout, 'ignore_errors' => true, 'follow_location' => 0,
        ]]);
        $status = 0;
        $content = '';
        $handle = @fopen($url, 'r', false, $context);
        if (false !== $handle) {
            foreach ((array) (stream_get_meta_data($handle)['wrapper_data'] ?? []) as $line) {
                if (\is_string($line) && preg_match('#^HTTP/\S+ (\d{3})#', $line, $m)) {
                    $status = (int) $m[1];
                }
            }
            $content = (string) stream_get_contents($handle);
            fclose($handle);
        }

        return ['status' => $status, 'body' => $content];
    }
}
