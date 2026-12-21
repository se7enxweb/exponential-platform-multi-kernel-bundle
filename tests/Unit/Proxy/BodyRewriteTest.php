<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Tests\Unit\Proxy;

use Exponential\MultiKernel\Console\ConfigFile;
use Exponential\MultiKernel\Console\KernelStatusCommand;
use Exponential\MultiKernel\Proxy\ResponseMapper;
use Exponential\MultiKernel\Routing\Route;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Response;

/** MKB-R19: body rewriting is off by default and opt in per route; kernel:status shows it. */
final class BodyRewriteTest extends TestCase
{
    public function testRewritesTheUpstreamsUrlsPlainAndJsonEscaped(): void
    {
        $m = new ResponseMapper('blog', 'https://www.example.com/blog', ['http://127.0.0.1:8080'], false, ['/wp-content/uploads/' => 'https://cdn.example.com/uploads/']);
        $html = '<a href="http://127.0.0.1:8080/hello/">x</a><img src="http://127.0.0.1:8080/wp-content/uploads/a.jpg"><script>var u="http:\/\/127.0.0.1:8080\/wp-json\/";</script><a href="/about/">rel</a> http://127.0.0.10:8080/no';
        self::assertSame(
            '<a href="https://www.example.com/blog/hello/">x</a><img src="https://cdn.example.com/uploads/a.jpg"><script>var u="https:\/\/www.example.com\/blog\/wp-json\/";</script><a href="/about/">rel</a> http://127.0.0.10:8080/no',
            $m->rewriteBody($html),
        );
    }

    public function testOnlyUncompressedTextIsRewritable(): void
    {
        self::assertTrue(ResponseMapper::isRewritableText(new Response('', 200, ['content-type' => 'text/html; charset=UTF-8'])));
        self::assertTrue(ResponseMapper::isRewritableText(new Response('', 200, ['content-type' => 'application/json'])));
        self::assertFalse(ResponseMapper::isRewritableText(new Response('', 200, ['content-type' => 'image/png'])));
        self::assertFalse(ResponseMapper::isRewritableText(new Response('', 200, ['content-type' => 'text/html', 'content-encoding' => 'gzip'])));
    }

    public function testRoutesKeepTheFlagAndDefaultToOff(): void
    {
        self::assertFalse(Route::fromArray('a', ['upstream' => 'blog', 'path' => '/blog'])->rewriteBody);
        $on = Route::fromArray('b', ['upstream' => 'blog', 'path' => '/blog', 'rewrite_body' => true]);
        self::assertTrue($on->rewriteBody);
        self::assertTrue($on->toArray()['rewrite_body']);
        self::assertArrayNotHasKey('rewrite_body', Route::fromArray('a', ['upstream' => 'blog', 'path' => '/blog'])->toArray());
    }

    public function testKernelStatusShowsTreatmentAndReachability(): void
    {
        $dir = sys_get_temp_dir() . '/mkb-status-' . bin2hex(random_bytes(4));
        $server = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($server);
        $port = (int) substr((string) stream_socket_get_name($server, false), strrpos((string) stream_socket_get_name($server, false), ':') + 1);
        $config = new ConfigFile($dir . '/config/packages/exponential_multi_kernel.yaml');
        $config->write([
            'instances' => [
                'blog' => ['kernel' => 'wordpress', 'version' => '6', 'mode' => 'proxy', 'transport' => ['type' => 'http', 'address' => 'http://127.0.0.1:' . $port]],
                'shop' => ['kernel' => 'laravel', 'version' => '12', 'mode' => 'proxy', 'transport' => ['type' => 'fastcgi', 'address' => 'tcp://127.0.0.1:1']],
            ],
            'routes' => [
                'blog' => ['upstream' => 'blog', 'path' => '/blog', 'rewrite_body' => true],
                'shop' => ['upstream' => 'shop', 'path' => '/shop', 'strip_prefix' => true],
            ],
        ]);
        $app = new Application();
        $app->addCommand(new KernelStatusCommand($config));
        $tester = new CommandTester($app->find('exponential:kernel:status'));
        $tester->execute(['--format' => 'json', '--timeout' => '1']);
        $rows = json_decode($tester->getDisplay(), true);
        self::assertSame(['up', 'down'], array_column($rows, 'upstream'));
        self::assertStringContainsString('[body rewritten]', $rows[0]['routes']);
        self::assertStringContainsString('[prefix stripped, body as is]', $rows[1]['routes']);
        self::assertSame(5, $tester->getStatusCode(), 'an upstream that does not answer is a warning');
        fclose($server);
        (new Filesystem())->remove($dir);
    }
}
