#!/usr/bin/env php
<?php

/**
 * WP0 / MKB-R05: internal HTTP hop timing with the bundle's HttpTransport (keep-alive on).
 * Usage: http-bench.php <address> <uri> [n=500] [keepalive=1]
 */

declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

use Exponential\MultiKernel\Proxy\Http\HttpTransport;
use Exponential\MultiKernel\Proxy\ProxyRequestInfo;

$address = $argv[1];
[$path, $query] = array_pad(explode('?', $argv[2] ?? '/', 2), 2, '');
$n = (int) ($argv[3] ?? 500);
$keepAlive = '0' !== ($argv[4] ?? '1');
$t = new HttpTransport($address, 1000, 30000, [], 64 * 1024 * 1024, $keepAlive);
$info = new ProxyRequestInfo('http', 'localhost', 80, '127.0.0.1');
$times = [];
$status = 0;
for ($i = 0; $i < $n + 10; ++$i) {
    $s = hrtime(true);
    $r = $t->send('GET', $path, $query, ['accept' => 'text/html'], '', $info);
    if ($i >= 10) {
        $times[] = (hrtime(true) - $s) / 1e6;
    }
    $status = $r['status'];
}
sort($times);
$p = static fn (float $q): float => $times[(int) min(count($times) - 1, floor($q * count($times)))];
printf("%s%s keep-alive=%s: status %d, n=%d, p50 %.2f ms, p95 %.2f ms, p99 %.2f ms, max %.2f ms\n", $address, $argv[2] ?? '/', $keepAlive ? 'on' : 'off', $status, $n, $p(0.5), $p(0.95), $p(0.99), end($times));
