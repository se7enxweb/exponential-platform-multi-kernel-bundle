<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Tests\Unit\Proxy;

use Exponential\MultiKernel\Proxy\FastCgi\Client;
use Exponential\MultiKernel\Proxy\FastCgi\FastCgiException;
use Exponential\MultiKernel\Proxy\FastCgi\FastCgiResponse;
use Exponential\MultiKernel\Proxy\FastCgi\FastCgiTransport;
use Exponential\MultiKernel\Proxy\FastCgi\Protocol;
use Exponential\MultiKernel\Proxy\ProxyRequestInfo;
use Exponential\MultiKernel\Proxy\UpstreamException;
use PHPUnit\Framework\TestCase;

final class FastCgiTest extends TestCase
{
    /** @var resource|null */
    private static $server;

    private static string $socket = '';

    public static function setUpBeforeClass(): void
    {
        self::$socket = sys_get_temp_dir() . '/mkb-fcgi-test-' . getmypid() . '.sock';
        if (file_exists(self::$socket)) {
            unlink(self::$socket);
        }
        self::$server = proc_open(
            [PHP_BINARY, __DIR__ . '/../../Fixtures/fake-fastcgi-server.php', 'unix://' . self::$socket],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        fgets($pipes[1]);
    }

    public static function tearDownAfterClass(): void
    {
        if (\is_resource(self::$server)) {
            try {
                (new Client('unix://' . self::$socket, 500, 500))->request(['REQUEST_URI' => '/stop']);
            } catch (\Throwable $exception) {
            }
            proc_close(self::$server);
        }
        if (file_exists(self::$socket)) {
            unlink(self::$socket);
        }
    }

    public function testParamsRoundTripIncludingLongValues(): void
    {
        $params = ['A' => 'b', 'LONG' => str_repeat('x', 300), str_repeat('N', 200) => ''];
        self::assertSame($params, Protocol::decodeParams(Protocol::encodeParams($params)));
    }

    public function testRecordPadding(): void
    {
        $r = Protocol::record(Protocol::STDIN, 7, 'abc');
        self::assertSame(0, \strlen($r) % 8);
        $h = Protocol::decodeHeader(substr($r, 0, 8));
        self::assertSame(['version' => 1, 'type' => Protocol::STDIN, 'requestId' => 7, 'contentLength' => 3, 'paddingLength' => 5], $h);
    }

    public function testLargeStreamIsSplit(): void
    {
        $s = Protocol::stream(Protocol::STDIN, 1, str_repeat('a', 200000));
        self::assertGreaterThan(200000, \strlen($s));
        self::assertStringEndsWith(Protocol::record(Protocol::STDIN, 1), $s);
    }

    public function testCgiOutputParsing(): void
    {
        $r = FastCgiResponse::fromCgiOutput("Status: 404 Not Found\r\nSet-Cookie: a=1\r\nSet-Cookie: b=2\r\nContent-Type: text/html\r\n\r\n<p>x</p>");
        self::assertSame(404, $r->status);
        self::assertSame(['a=1', 'b=2'], $r->headers['set-cookie']);
        self::assertSame('<p>x</p>', $r->body);

        $redirect = FastCgiResponse::fromCgiOutput("Location: https://example.com/x\n\n");
        self::assertSame(302, $redirect->status);
    }

    public function testRequestThroughSocket(): void
    {
        $transport = new FastCgiTransport(new Client('unix://' . self::$socket), '/srv/wp/index.php', '/srv/wp');
        $result = $transport->send(
            'POST',
            '/blog/wp-comments-post.php',
            'a=1',
            ['content-type' => 'application/x-www-form-urlencoded', 'x-request-id' => 'rid-1', 'x_evil' => 'no'],
            'comment=hello',
            new ProxyRequestInfo('https', 'www.example.com', 443, '203.0.113.9'),
        );
        self::assertSame(200, $result['status']);
        self::assertSame(['a=1; path=/', 'b=2; path=/'], $result['headers']['set-cookie']);
        $echo = json_decode($result['body'], true);
        self::assertSame('comment=hello', $echo['stdin']);
        self::assertSame('POST', $echo['params']['REQUEST_METHOD']);
        self::assertSame('/blog/wp-comments-post.php?a=1', $echo['params']['REQUEST_URI']);
        self::assertSame('on', $echo['params']['HTTPS']);
        self::assertSame('13', $echo['params']['CONTENT_LENGTH']);
        self::assertSame('application/x-www-form-urlencoded', $echo['params']['CONTENT_TYPE']);
        self::assertSame('rid-1', $echo['params']['HTTP_X_REQUEST_ID']);
        self::assertSame('www.example.com', $echo['params']['HTTP_HOST']);
        self::assertArrayNotHasKey('HTTP_X_EVIL', $echo['params'], 'underscore headers are dropped');
    }

    public function testSeveralFrontControllers(): void
    {
        $t = new FastCgiTransport(new Client('unix://' . self::$socket), '/srv/joomla/index.php', '/srv/joomla', '/index.php', ['/administrator' => 'administrator/index.php', 'api' => '/srv/joomla/api/index.php']);
        self::assertSame(['/srv/joomla/administrator/index.php', '/administrator/index.php'], $t->scriptFor('/administrator/index.php'));
        self::assertSame(['/srv/joomla/api/index.php', '/api/index.php'], $t->scriptFor('/api/v1/content'));
        self::assertSame(['/srv/joomla/index.php', '/index.php'], $t->scriptFor('/administratorx'));
        $echo = json_decode($t->send('GET', '/administrator/', '', [], '', new ProxyRequestInfo('http', 'j.local', 80, '127.0.0.1'))['body'], true);
        self::assertSame('/srv/joomla/administrator/index.php', $echo['params']['SCRIPT_FILENAME']);
    }

    public function testStatusFromUpstream(): void
    {
        $r = (new Client('unix://' . self::$socket))->request(['REQUEST_URI' => '/missing']);
        self::assertSame(404, $r->status);
    }

    public function testTimeout(): void
    {
        try {
            (new Client('unix://' . self::$socket, 1000, 300))->request(['REQUEST_URI' => '/slow']);
            self::fail('expected a timeout');
        } catch (FastCgiException $e) {
            self::assertSame(UpstreamException::TIMEOUT, $e->kind);
            self::assertSame(504, $e->statusCode());
        }
    }

    public function testClosedConnection(): void
    {
        $this->expectException(FastCgiException::class);
        (new Client('unix://' . self::$socket))->request(['REQUEST_URI' => '/close']);
    }

    public function testConnectFailure(): void
    {
        try {
            (new Client('unix:///nonexistent/mkb.sock', 200))->request([]);
            self::fail('expected a connect error');
        } catch (FastCgiException $e) {
            self::assertSame(UpstreamException::CONNECT, $e->kind);
            self::assertSame(502, $e->statusCode());
        }
    }
}
