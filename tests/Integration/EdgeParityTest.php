<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Tests\Integration;

use Exponential\MultiKernel\Console\RouteExportCommand;
use Exponential\MultiKernel\Edge\EdgeExporter;
use Exponential\MultiKernel\Routing\RequestContext;
use Exponential\MultiKernel\Routing\RouteMatcher;
use Exponential\MultiKernel\Routing\RouteTable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * MKB-R09 parity: the same request set through a real nginx and a real Caddy running the exported
 * edge configuration reaches, request by request, the upstream the bundle's matcher picks.
 * Requests no edge route takes go to the platform. Runs when MKB_EDGE_PARITY=1 (needs nginx and
 * Caddy, MKB_NGINX and MKB_CADDY name the binaries).
 */
final class EdgeParityTest extends TestCase
{
    /**
     * @var mixed[]
     */
    private const UPSTREAMS = ['docs', 'shop', 'api', 'wiki', 'platform'];

    /**
     * @var mixed[]
     */
    private const ROUTES = [
        'docs-host' => ['upstream' => 'docs', 'host' => 'docs.example.com', 'routing' => 'edge'],
        'shop' => ['upstream' => 'shop', 'path' => '/shop', 'routing' => 'edge'],
        'shop-api' => ['upstream' => 'api', 'path' => '/shop/api', 'methods' => ['GET', 'POST'], 'routing' => 'edge'],
        'wiki' => ['upstream' => 'wiki', 'path' => '/wiki', 'routing' => 'edge'],
        'wiki-api' => ['upstream' => 'api', 'path' => '/wiki/api', 'routing' => 'edge', 'priority' => 10],
        'blog' => ['upstream' => 'docs', 'path' => '/blog'],
    ];

    /**
     * method, host, path.
     *
     * @var mixed[]
     */
    private const REQUESTS = [
        ['GET', 'www.example.com', '/'],
        ['GET', 'www.example.com', '/shop'],
        ['GET', 'www.example.com', '/shop/cart'],
        ['GET', 'www.example.com', '/shopping'],
        ['GET', 'www.example.com', '/shop/api/orders'],
        ['POST', 'www.example.com', '/shop/api/orders'],
        ['DELETE', 'www.example.com', '/shop/api/orders'],
        ['GET', 'www.example.com', '/wiki/page'],
        ['GET', 'www.example.com', '/wiki/api/search'],
        ['GET', 'docs.example.com', '/'],
        ['GET', 'docs.example.com', '/shop/cart'],
        ['GET', 'www.example.com', '/blog/hello'],
        ['PUT', 'www.example.com', '/shop/item'],
    ];

    /** @var list<Process> */
    private array $processes = [];
    private string $dir;
    /** @var array<string, int> */
    private array $ports = [];

    protected function setUp(): void
    {
        if ('1' !== getenv('MKB_EDGE_PARITY')) {
            self::markTestSkipped('MKB_EDGE_PARITY is not set.');
        }
        $this->dir = sys_get_temp_dir() . '/mkb-parity-' . bin2hex(random_bytes(4));
        (new Filesystem())->mkdir($this->dir);
        foreach (self::UPSTREAMS as $name) {
            $this->ports[$name] = self::freePort();
            $p = new Process([PHP_BINARY, '-S', '127.0.0.1:' . $this->ports[$name], __DIR__ . '/../Fixtures/echo-upstream.php'], null, ['MKB_UPSTREAM' => $name]);
            $p->start();
            $this->processes[] = $p;
        }
        foreach ($this->ports as $port) {
            self::waitFor($port);
        }
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->processes) as $p) {
            $p->stop(2);
        }
        if (isset($this->dir)) {
            (new Filesystem())->remove($this->dir);
        }
    }

    /** @return array<string, array<string, mixed>> */
    private function instances(): array
    {
        $out = [];
        foreach (self::UPSTREAMS as $name) {
            $out[$name] = ['kernel' => 'generic', 'mode' => 'proxy', 'identity' => ['mode' => 'none'], 'transport' => ['type' => 'http', 'address' => 'http://127.0.0.1:' . $this->ports[$name]]];
        }

        return $out;
    }

    /** @return array<string, string> request key => expected upstream */
    private function expected(): array
    {
        $edgeOnly = array_filter(self::ROUTES, static fn (array $r): bool => 'edge' === ($r['routing'] ?? 'bundle'));
        $matcher = new RouteMatcher(RouteTable::fromConfig($edgeOnly));
        $out = [];
        foreach (self::REQUESTS as [$method, $host, $path]) {
            $winner = $matcher->match(new RequestContext($path, $host, $method))->winner;
            $out[$method . ' ' . $host . $path] = null === $winner ? 'platform' : $winner->upstream;
        }

        return $out;
    }

    public function testNginxAndCaddyReachTheMatchersUpstream(): void
    {
        $routes = RouteExportCommand::edgeRoutes(RouteTable::fromConfig(self::ROUTES), $this->instances());
        $expected = $this->expected();
        self::assertContains('platform', $expected, 'the set includes requests no edge route takes');

        foreach (['nginx', 'caddy'] as $server) {
            $port = self::freePort();
            $process = 'nginx' === $server ? $this->startNginx($routes, $port) : $this->startCaddy($routes, $port);
            try {
                self::waitFor($port);
                foreach (self::REQUESTS as [$method, $host, $path]) {
                    $key = $method . ' ' . $host . $path;
                    self::assertSame($expected[$key], self::upstreamFor($port, $method, $host, $path), $server . ': ' . $key);
                }
            } finally {
                $process->stop(2);
            }
        }
    }

    /** @param list<\Exponential\MultiKernel\Edge\EdgeRoute> $routes */
    private function startNginx(array $routes, int $port): Process
    {
        [$locations, $servers] = (new EdgeExporter())->nginxParts($routes);
        $dir = $this->dir . '/nginx';
        (new Filesystem())->mkdir($dir);
        file_put_contents($dir . '/fastcgi_params', '');
        file_put_contents($dir . '/nginx.conf', sprintf(
            "daemon off;\npid %s/nginx.pid;\nerror_log %s/error.log;\nevents {}\nhttp {\n    access_log off;\n    client_body_temp_path %s;\n    proxy_temp_path %s;\n    server {\n        listen 127.0.0.1:%d default_server;\n        server_name _;\n%s\n        location / { proxy_pass http://127.0.0.1:%d; }\n    }\n%s\n}\n",
            $dir, $dir, $dir, $dir, $port, implode("\n", $locations), $this->ports['platform'], str_replace("server {\n", "server {\n    listen 127.0.0.1:" . $port . ";\n", implode("\n", $servers)),
        ));
        $p = new Process([getenv('MKB_NGINX') ?: 'nginx', '-p', $dir, '-c', $dir . '/nginx.conf']);
        $p->start();
        $this->processes[] = $p;

        return $p;
    }

    /** @param list<\Exponential\MultiKernel\Edge\EdgeRoute> $routes */
    private function startCaddy(array $routes, int $port): Process
    {
        $dir = $this->dir . '/caddy';
        (new Filesystem())->mkdir($dir);
        file_put_contents($dir . '/edge.caddy', (new EdgeExporter())->export('caddy', $routes));
        file_put_contents($dir . '/Caddyfile', sprintf("{\n    admin off\n    auto_https off\n}\nhttp://:%d {\n    bind 127.0.0.1\n    import %s/edge.caddy\n    handle {\n        reverse_proxy 127.0.0.1:%d\n    }\n}\n", $port, $dir, $this->ports['platform']));
        $p = new Process([getenv('MKB_CADDY') ?: 'caddy', 'run', '--adapter', 'caddyfile', '--config', $dir . '/Caddyfile'], null, ['HOME' => $dir, 'XDG_DATA_HOME' => $dir, 'XDG_CONFIG_HOME' => $dir]);
        $p->start();
        $this->processes[] = $p;

        return $p;
    }

    private static function upstreamFor(int $port, string $method, string $host, string $path): string
    {
        $context = stream_context_create(['http' => ['method' => $method, 'header' => "Host: $host\r\nConnection: close\r\n", 'ignore_errors' => true, 'timeout' => 5]]);
        $handle = @fopen('http://127.0.0.1:' . $port . $path, 'r', false, $context);
        if (false === $handle) {
            return 'no answer';
        }
        $headers = (array) (stream_get_meta_data($handle)['wrapper_data'] ?? []);
        fclose($handle);
        foreach ($headers as $line) {
            if (\is_string($line) && 0 === stripos($line, 'X-Upstream:')) {
                return trim((string) substr($line, 11));
            }
        }

        return 'no upstream header';
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    private static function waitFor(int $port): void
    {
        for ($i = 0; $i < 100; ++$i) {
            $s = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if (false !== $s) {
                fclose($s);

                return;
            }
            usleep(100000);
        }
        self::fail('Nothing listens on port ' . $port);
    }
}
