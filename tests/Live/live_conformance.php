<?php

// MKB-R30: the weekly live conformance run. Real servers, the profiles' suites through ProxyKernel
// and the HTTP transport, mounted at /app with the prefix stripped:
//   generic  the minimal PHP app (tests/Fixtures/generic-app.php under php -S), the generic profile
//   wsgi     tests/Fixtures/standards/wsgi_app.py, standards/wsgi.yaml
//   asgi     the ASGI fixture under uvicorn, standards/asgi.yaml
//   rack     the Rack fixture under rackup (webrick), standards/rack.yaml
//   plone    a running Plone 6 site at MKB_PLONE_URL (optional), standards/plone.yaml
// Usage: php tests/Live/live_conformance.php <generic profile package dir> [report.json]
// uvicorn and rackup come from PATH, or from MKB_TOOLS_DIR (venv/bin, gems). Exit 1 on any failure.
require __DIR__ . '/../../vendor/autoload.php';

use Exponential\MultiKernel\Conformance\ConformanceRunner;
use Exponential\MultiKernel\Profile\ProfileLoader;
use Exponential\MultiKernel\Proxy\CircuitBreaker;
use Exponential\MultiKernel\Proxy\Header\ForwardedHeaders;
use Exponential\MultiKernel\Proxy\Http\HttpTransport;
use Exponential\MultiKernel\Proxy\ProxyKernel;
use Exponential\MultiKernel\Proxy\ResponseMapper;
use Symfony\Component\Process\Process;

$package = rtrim((string) ($argv[1] ?? ''), '/');
if ('' === $package || !is_file($package . '/profile.yaml')) {
    fwrite(STDERR, "Usage: php tests/Live/live_conformance.php <generic profile package dir> [report.json]\n");
    exit(2);
}
$fixtures = __DIR__ . '/../Fixtures';
$tools = (string) getenv('MKB_TOOLS_DIR');
$env = '' !== $tools ? ['GEM_HOME' => $tools . '/gems', 'GEM_PATH' => $tools . '/gems'] : [];
$uvicorn = '' !== $tools ? $tools . '/venv/bin/uvicorn' : 'uvicorn';
$rackup = '' !== $tools ? (glob($tools . '/gems/gems/rackup-*/bin/rackup')[0] ?? 'rackup') : 'rackup';
$runs = [
    'generic' => [$package . '/profile.yaml', static fn (int $p): array => [PHP_BINARY, '-S', '127.0.0.1:' . $p, $fixtures . '/generic-app.php']],
    'wsgi' => [$package . '/standards/wsgi.yaml', static fn (int $p): array => ['python3', $fixtures . '/standards/wsgi_app.py', (string) $p]],
    'asgi' => [$package . '/standards/asgi.yaml', static fn (int $p): array => [$uvicorn, '--app-dir', $fixtures . '/standards', 'asgi_app:app', '--host', '127.0.0.1', '--port', (string) $p, '--log-level', 'warning']],
    'rack' => [$package . '/standards/rack.yaml', static fn (int $p): array => [$rackup, $fixtures . '/standards/config.ru', '-s', 'webrick', '-o', '127.0.0.1', '-p', (string) $p, '-q']],
];
$out = [];
$failed = false;
$check = static function (string $name, string $profileFile, string $upstream) use (&$out, &$failed): void {
    $profile = (new ProfileLoader())->load($profileFile);
    $kernel = new ProxyKernel('app', $name, new HttpTransport($upstream), new ForwardedHeaders(), new ResponseMapper('app', 'https://www.example.com/app', [$upstream]), new CircuitBreaker(), null, null, '/app', true);
    $report = (new ConformanceRunner())->run($kernel, $profile, 'https://www.example.com/app', 20);
    $bad = array_values(array_filter($report['checks'], static fn (array $c): bool => !$c['ok']));
    $out[$name] = ['result' => $report['result'], 'checks' => \count($report['checks']), 'p95_ms' => $report['p95_ms'], 'failed' => $bad];
    $failed = $failed || 'pass' !== $report['result'];
};
foreach ($runs as $name => [$profileFile, $command]) {
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) stream_socket_get_name($socket, false), strrpos((string) stream_socket_get_name($socket, false), ':') + 1);
    fclose($socket);
    $process = new Process($command($port), null, $env);
    $process->start();
    for ($i = 0; $i < 150 && false === ($c = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.2)); ++$i) {
        usleep(100000);
    }
    if (!isset($c) || !\is_resource($c)) {
        $out[$name] = ['result' => 'fail', 'checks' => 0, 'p95_ms' => null, 'failed' => [['name' => 'server', 'detail' => trim($process->getErrorOutput()) ?: 'did not start']]];
        $failed = true;
        $process->stop(1);
        continue;
    }
    fclose($c);
    $check($name, $profileFile, 'http://127.0.0.1:' . $port);
    $process->stop(2);
}
if ('' !== (string) getenv('MKB_PLONE_URL')) {
    $check('plone', $package . '/standards/plone.yaml', rtrim((string) getenv('MKB_PLONE_URL'), '/'));
}
$json = json_encode(['date' => gmdate('Y-m-d\TH:i:s\Z'), 'runs' => $out], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
echo $json, "\n";
if (isset($argv[2])) {
    file_put_contents($argv[2], $json . "\n");
}
if ('' !== (string) getenv('GITHUB_STEP_SUMMARY')) {
    $md = "| Profile | Result | Checks | p95 ms |\n|---|---|---|---|\n";
    foreach ($out as $name => $r) {
        $md .= sprintf("| %s | %s | %d | %s |\n", $name, strtoupper($r['result']), $r['checks'], $r['p95_ms'] ?? '-');
    }
    file_put_contents((string) getenv('GITHUB_STEP_SUMMARY'), $md, FILE_APPEND);
}
exit($failed ? 1 : 0);
