<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Tests\Unit\Proxy;

use Exponential\MultiKernel\Proxy\Http\HttpTransport;
use Exponential\MultiKernel\Proxy\ProxyRequestInfo;
use Exponential\MultiKernel\Proxy\UpstreamException;
use PHPUnit\Framework\TestCase;

final class HttpTransportTest extends TestCase
{
    /** @var resource|null */
    private static $server;
    private static string $socket = '';

    public static function setUpBeforeClass(): void
    {
        self::$socket = sys_get_temp_dir() . '/mkb-http-test-' . getmypid() . '.sock';
        @unlink(self::$socket);
        self::$server = proc_open([PHP_BINARY, __DIR__ . '/../../Fixtures/fake-http-server.php', 'unix://' . self::$socket], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        fgets($pipes[1]);
    }

    public static function tearDownAfterClass(): void
    {
        HttpTransport::closeIdle();
        try {
            self::transport(500)->send('GET', '/stop', '', [], '', self::info());
        } catch (\Throwable $exception) {
        }
        if (\is_resource(self::$server)) {
            proc_close(self::$server);
        }
        @unlink(self::$socket);
    }

    private static function transport(int $readMs = 3000): HttpTransport
    {
        return new HttpTransport('unix://' . self::$socket, 500, $readMs);
    }

    private static function info(): ProxyRequestInfo
    {
        return new ProxyRequestInfo('https', 'www.example.com', 443, '203.0.113.9');
    }

    public function testRequestAndKeepAlive(): void
    {
        HttpTransport::closeIdle();
        $t = self::transport();
        $r1 = $t->send('POST', '/echo', 'a=1', ['content-type' => 'text/plain', 'x-request-id' => 'rid', 'x-bad' => "a\r\nInjected: 1"], 'payload', self::info());
        $e1 = json_decode($r1['body'], true);
        self::assertSame(200, $r1['status']);
        self::assertSame(['a=1; path=/', 'b=2; path=/'], $r1['headers']['set-cookie']);
        self::assertSame('POST', $e1['method']);
        self::assertSame('/echo?a=1', $e1['target']);
        self::assertSame('payload', $e1['body']);
        self::assertSame('www.example.com', $e1['headers']['host'], 'the upstream sees the public host');
        self::assertSame('rid', $e1['headers']['x-request-id']);
        self::assertArrayNotHasKey('injected', $e1['headers'], 'header injection is refused');
        self::assertArrayNotHasKey('x-bad', $e1['headers']);

        $r2 = $t->send('GET', '/echo', '', [], '', self::info());
        self::assertSame($e1['connection'], json_decode($r2['body'], true)['connection'], 'the connection is reused');
    }

    public function testChunkedCloseAndStatus(): void
    {
        $t = self::transport();
        self::assertSame('hello, world', $t->send('GET', '/chunked', '', [], '', self::info())['body']);
        self::assertSame('until close', $t->send('GET', '/close', '', [], '', self::info())['body']);
        self::assertSame(404, $t->send('GET', '/missing', '', [], '', self::info())['status']);
    }

    public function testTimeout(): void
    {
        HttpTransport::closeIdle();
        try {
            self::transport(300)->send('GET', '/slow', '', [], '', self::info());
            self::fail('expected a timeout');
        } catch (UpstreamException $e) {
            self::assertSame(UpstreamException::TIMEOUT, $e->kind);
            self::assertSame(504, $e->statusCode());
        }
        HttpTransport::closeIdle();
    }

    public function testConnectFailure(): void
    {
        try {
            (new HttpTransport('http://127.0.0.1:1', 200))->send('GET', '/', '', [], '', self::info());
            self::fail('expected a connect error');
        } catch (UpstreamException $e) {
            self::assertSame(UpstreamException::CONNECT, $e->kind);
        }
    }

    public function testAddressValidation(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new HttpTransport('ftp://example.com');
    }
}
