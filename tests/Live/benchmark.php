<?php

// MKB-R05: the nightly latency check. Sequential requests, after a warm-up, measured three ways:
//   http hop   HttpTransport to a PHP built-in server script                 budget p95 <= 25 ms
//   proxy      the whole ProxyKernel (forwarded headers, mapping, cookies)   budget p95 <= 25 ms
//   fastcgi    FastCgiTransport to PHP-FPM (MKB_FPM_SOCKET, when there is one) budget p95 <= 10 ms
// Usage: php tests/Live/benchmark.php [n=300] [report.json]. Exit 1 when a budget is exceeded.
require __DIR__ . '/../../vendor/autoload.php';

use Exponential\MultiKernel\Proxy\CircuitBreaker;
use Exponential\MultiKernel\Proxy\FastCgi\Client;
use Exponential\MultiKernel\Proxy\FastCgi\FastCgiTransport;
use Exponential\MultiKernel\Proxy\Header\ForwardedHeaders;
use Exponential\MultiKernel\Proxy\Http\HttpTransport;
use Exponential\MultiKernel\Proxy\ProxyKernel;
use Exponential\MultiKernel\Proxy\ProxyRequestInfo;
use Exponential\MultiKernel\Proxy\ResponseMapper;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Process\Process;

$n = (int) ($argv[1] ?? 300);
$fixture = __DIR__ . '/../Fixtures/echo-upstream.php';
$socket = stream_socket_server('tcp://127.0.0.1:0');
$port = (int) substr((string) stream_socket_get_name($socket, false), strrpos((string) stream_socket_get_name($socket, false), ':') + 1);
fclose($socket);
$server = new Process([PHP_BINARY, '-S', '127.0.0.1:' . $port, $fixture], null, ['MKB_UPSTREAM' => 'bench']);
$server->start();
for ($i = 0; $i < 100 && false === ($c = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.2)); ++$i) {
    usleep(100000);
}
if (isset($c) && \is_resource($c)) {
    fclose($c);
}
$measure = static function (callable $once) use ($n): array {
    $times = [];
    for ($i = 0; $i < $n + 10; ++$i) {
        $t = hrtime(true);
        $once();
        if ($i >= 10) {
            $times[] = (hrtime(true) - $t) / 1e6;
        }
    }
    sort($times);
    $q = static fn (float $p): float => round($times[(int) min(\count($times) - 1, floor($p * \count($times)))], 3);

    return ['n' => $n, 'p50_ms' => $q(0.5), 'p95_ms' => $q(0.95), 'p99_ms' => $q(0.99)];
};
$info = new ProxyRequestInfo('http', 'www.example.com', 80, '127.0.0.1');
$transport = new HttpTransport('http://127.0.0.1:' . $port);
$out = ['date' => gmdate('Y-m-d\TH:i:s\Z'), 'php' => PHP_VERSION];
$out['http hop'] = $measure(static fn () => $transport->send('GET', '/hello', '', ['accept' => 'text/html'], '', $info)) + ['budget_ms' => 25.0];
$kernel = new ProxyKernel('bench', 'generic', $transport, new ForwardedHeaders(), new ResponseMapper('bench', 'https://www.example.com/app', ['http://127.0.0.1:' . $port]), new CircuitBreaker(), null, null, '/app', true);
$out['proxy'] = $measure(static fn () => $kernel->handle(Request::create('https://www.example.com/app/hello'))) + ['budget_ms' => 25.0];
if ('' !== (string) getenv('MKB_FPM_SOCKET')) {
    $fpm = new FastCgiTransport(new Client((string) getenv('MKB_FPM_SOCKET'), 1000, 30000), realpath($fixture), \dirname((string) realpath($fixture)));
    $out['fastcgi'] = $measure(static fn () => $fpm->send('GET', '/hello', '', ['accept' => 'text/html'], '', $info)) + ['budget_ms' => 10.0];
}
$server->stop(1);
$failed = false;
foreach ($out as $name => $r) {
    if (\is_array($r)) {
        $out[$name]['within_budget'] = $r['p95_ms'] <= $r['budget_ms'];
        $failed = $failed || !$out[$name]['within_budget'];
    }
}
$json = (string) json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
echo $json, "\n";
if (isset($argv[2])) {
    file_put_contents($argv[2], $json . "\n");
}
if ('' !== (string) getenv('GITHUB_STEP_SUMMARY')) {
    $md = "| Path | p50 ms | p95 ms | p99 ms | Budget (p95) |\n|---|---|---|---|---|\n";
    foreach ($out as $name => $r) {
        if (\is_array($r)) {
            $md .= sprintf("| %s | %s | %s | %s | %s ms %s |\n", $name, $r['p50_ms'], $r['p95_ms'], $r['p99_ms'], $r['budget_ms'], $r['within_budget'] ? 'kept' : 'EXCEEDED');
        }
    }
    file_put_contents((string) getenv('GITHUB_STEP_SUMMARY'), $md, FILE_APPEND);
}
exit($failed ? 1 : 0);
