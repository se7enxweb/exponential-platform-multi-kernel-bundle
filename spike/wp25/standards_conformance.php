<?php
// WP25 on a throwaway test host: the WSGI, ASGI and Rack fixtures (tests/Fixtures/standards/) run in their own
// servers; each standards profile's suite runs against it through ProxyKernel and the HTTP
// transport, mounted at /app with the prefix stripped. Usage: php standards_conformance.php <profiles dir>
require __DIR__ . '/../../vendor/autoload.php';
use Exponential\MultiKernel\Conformance\ConformanceRunner;
use Exponential\MultiKernel\Profile\ProfileLoader;
use Exponential\MultiKernel\Proxy\CircuitBreaker;
use Exponential\MultiKernel\Proxy\Header\ForwardedHeaders;
use Exponential\MultiKernel\Proxy\Http\HttpTransport;
use Exponential\MultiKernel\Proxy\ProxyKernel;
use Exponential\MultiKernel\Proxy\ResponseMapper;
use Symfony\Component\Process\Process;

$fixtures = __DIR__ . '/../../tests/Fixtures/standards';
$s11 = (string) getenv('MKB_TOOLS_DIR'); // venv/ (uvicorn) and gems/ (rackup)
$servers = [
    'wsgi' => fn (int $p) => ['python3', $fixtures . '/wsgi_app.py', (string) $p],
    'asgi' => fn (int $p) => [$s11 . '/venv/bin/uvicorn', '--app-dir', $fixtures, 'asgi_app:app', '--host', '127.0.0.1', '--port', (string) $p, '--log-level', 'warning'],
    'rack' => fn (int $p) => [$s11 . '/gems/gems/rackup-2.3.1/bin/rackup', $fixtures . '/config.ru', '-s', 'webrick', '-o', '127.0.0.1', '-p', (string) $p, '-q'],
];
$out = [];
foreach ($servers as $name => $command) {
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) stream_socket_get_name($socket, false), strrpos((string) stream_socket_get_name($socket, false), ':') + 1);
    fclose($socket);
    $process = new Process($command($port), null, ['GEM_HOME' => $s11 . '/gems', 'GEM_PATH' => $s11 . '/gems']);
    $process->start();
    for ($i = 0; $i < 100 && false === ($c = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.2)); ++$i) {
        usleep(100000);
    }
    if (isset($c) && is_resource($c)) {
        fclose($c);
    }
    $profile = (new ProfileLoader())->load($argv[1] . '/' . $name . '.yaml');
    $kernel = new ProxyKernel('app', $name, new HttpTransport('http://127.0.0.1:' . $port), new ForwardedHeaders(), new ResponseMapper('app', 'https://www.example.com/app', ['http://127.0.0.1:' . $port]), new CircuitBreaker(), null, null, '/app', true);
    $report = (new ConformanceRunner())->run($kernel, $profile, 'https://www.example.com/app', 20);
    $process->stop(2);
    $out[$name] = ['result' => $report['result'], 'checks' => count($report['checks']), 'p95_ms' => $report['p95_ms'], 'failed' => array_values(array_filter($report['checks'], fn (array $c): bool => !$c['ok']))];
}
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
