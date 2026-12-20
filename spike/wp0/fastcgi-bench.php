#!/usr/bin/env php
<?php

/**
 * WP0 / MKB-R05: FastCGI hop timing with the bundle's own client.
 * Usage: fastcgi-bench.php <socket> <script> <host> <uri> [n=200]
 * Prints p50, p95, p99 and max in ms for n sequential requests (after 10 warm-up requests).
 */

declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

use Exponential\MultiKernel\Proxy\FastCgi\Client;
use Exponential\MultiKernel\Proxy\FastCgi\FastCgiTransport;
use Exponential\MultiKernel\Proxy\ProxyRequestInfo;

[$self, $socket, $script, $host, $uri] = $argv + [null, null, null, 'localhost', '/'];
$n = (int) ($argv[5] ?? 200);
$transport = new FastCgiTransport(new Client($socket, 1000, 30000), $script, dirname($script));
$info = new ProxyRequestInfo('http', $host, 80, '127.0.0.1');
[$path, $query] = array_pad(explode('?', $uri, 2), 2, '');

$times = [];
$status = 0;
$bytes = 0;
for ($i = 0; $i < $n + 10; ++$i) {
    $t = hrtime(true);
    $r = $transport->send('GET', $path, $query, ['accept' => 'text/html'], '', $info);
    $ms = (hrtime(true) - $t) / 1e6;
    if ($i >= 10) {
        $times[] = $ms;
    }
    $status = $r['status'];
    $bytes = strlen($r['body']);
}
sort($times);
$p = static fn (float $q): float => $times[(int) min(count($times) - 1, floor($q * count($times)))];
printf("%s %s%s: status %d, %d bytes, n=%d, p50 %.2f ms, p95 %.2f ms, p99 %.2f ms, max %.2f ms\n", basename($script), $host, $uri, $status, $bytes, $n, $p(0.5), $p(0.95), $p(0.99), end($times));
