<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Tests\Integration;

use Exponential\MultiKernel\Conformance\ConformanceRunner;
use Exponential\MultiKernel\Profile\Profile;
use Exponential\MultiKernel\Profile\ProfileLoader;
use Exponential\MultiKernel\Proxy\CircuitBreaker;
use Exponential\MultiKernel\Proxy\Header\ForwardedHeaders;
use Exponential\MultiKernel\Proxy\Http\HttpTransport;
use Exponential\MultiKernel\Proxy\ProxyKernel;
use Exponential\MultiKernel\Proxy\ResponseMapper;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * MKB-R31: a minimal HTTP application (tests/Fixtures/generic-app.php under `php -S`) passes the
 * generic profile's conformance suite through the platform's proxy path, with no
 * framework-specific code. Runs when MKB_GENERIC_CONFORMANCE=1 (or MKB_GENERIC_PROFILE names the
 * generic profile package's profile.yaml).
 */
final class GenericProfileConformanceTest extends TestCase
{
    public function testTheMinimalAppPassesTheGenericProfile(): void
    {
        if ('1' !== getenv('MKB_GENERIC_CONFORMANCE') && !getenv('MKB_GENERIC_PROFILE')) {
            self::markTestSkipped('MKB_GENERIC_CONFORMANCE is not set.');
        }
        $profile = getenv('MKB_GENERIC_PROFILE')
            ? (new ProfileLoader())->load((string) getenv('MKB_GENERIC_PROFILE'))
            : new Profile([
                'schema' => 1, 'name' => 'generic', 'kernel' => 'generic', 'versions' => ['*' => 'supported'],
                'transport' => ['type' => 'http'], 'identity' => 'none', 'cookies' => 'path',
                'conformance' => ['probes' => [['name' => 'front page', 'path' => '/', 'expect' => ['status' => [200, 301, 302]]]], 'p95_ms' => 1000],
            ], 'inline');

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        $server = new Process([PHP_BINARY, '-S', '127.0.0.1:' . $port, __DIR__ . '/../Fixtures/generic-app.php']);
        $server->start();
        try {
            for ($i = 0; $i < 50 && false === ($s = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2)); ++$i) {
                usleep(100000);
            }
            if (isset($s) && \is_resource($s)) {
                fclose($s);
            }
            $kernel = new ProxyKernel('app', 'generic', new HttpTransport('http://127.0.0.1:' . $port), new ForwardedHeaders(), new ResponseMapper('app', 'https://www.example.com/app', ['http://127.0.0.1:' . $port]), new CircuitBreaker(), null, null, '/app', true);
            $report = (new ConformanceRunner())->run($kernel, $profile, 'https://www.example.com/app', 20);
            $failed = array_filter($report['checks'], static fn (array $c): bool => !$c['ok']);
            self::assertSame('pass', $report['result'], (string) json_encode(array_values($failed)));
            self::assertGreaterThanOrEqual(7, \count($report['checks']));
        } finally {
            $server->stop(2);
        }
    }
}
