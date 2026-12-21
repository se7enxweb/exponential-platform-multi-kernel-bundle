<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Tests\Unit\Proxy;

use Exponential\MultiKernel\Identity\AssertionSigner;
use Exponential\MultiKernel\Identity\AssertionVerifier;
use Exponential\MultiKernel\Identity\Identity;
use Exponential\MultiKernel\Identity\InMemoryNonceStore;
use Exponential\MultiKernel\Identity\KeyRing;
use Exponential\MultiKernel\Proxy\CircuitBreaker;
use Exponential\MultiKernel\Proxy\ErrorPageFactory;
use Exponential\MultiKernel\Proxy\Header\ForwardedHeaders;
use Exponential\MultiKernel\Proxy\ProxyKernel;
use Exponential\MultiKernel\Proxy\ProxyRequestInfo;
use Exponential\MultiKernel\Proxy\ResponseMapper;
use Exponential\MultiKernel\Proxy\TransportInterface;
use Exponential\MultiKernel\Proxy\UpstreamException;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpFoundation\Request;

final class ProxyKernelTest extends TestCase
{
    private static function transport(int $status = 200, array $headers = [], ?\Throwable $fail = null): TransportInterface
    {
        return new class($status, $headers, $fail) implements TransportInterface {
            private int $status;
            private array $headers;
            private ?\Throwable $fail;
            /** @var list<array<string, mixed>> */
            public array $sent = [];

            public function __construct(int $status, array $headers, ?\Throwable $fail)
            {
                $this->status = $status;
                $this->headers = $headers;
                $this->fail = $fail;
            }

            public function send(string $method, string $path, string $query, array $headers, string $body, ProxyRequestInfo $info): array
            {
                $this->sent[] = compact('method', 'path', 'query', 'headers', 'body', 'info');
                if (null !== $this->fail) {
                    throw $this->fail;
                }

                return ['status' => $this->status, 'headers' => $this->headers, 'body' => 'upstream body'];
            }
        };
    }

    private static function kernel(TransportInterface $t, ?CircuitBreaker $breaker = null, bool $strip = false): ProxyKernel
    {
        return new ProxyKernel(
            'blog',
            'wordpress',
            $t,
            new ForwardedHeaders(),
            new ResponseMapper('blog', 'https://www.example.com/blog', ['http://wp.internal']),
            $breaker ?? new CircuitBreaker(),
            new AssertionSigner(new KeyRing(['k1' => str_repeat('k', 32)])),
            static fn (Request $r): Identity => new Identity('14', 'admin', ['administrator'], 'eng'),
            '/blog',
            $strip,
        );
    }

    private static function request(): Request
    {
        $r = Request::create('https://www.example.com/blog/wp-login.php?x=1', 'POST', [], [
            'PHPSESSID' => 'platform-session',
            'eZSESSID98' => 'legacy-session',
            'IBX_SESSION_ID98defd' => 'dxp-session',
            'wordpress_logged_in_x' => 'wp-cookie',
        ], [], ['REMOTE_ADDR' => '203.0.113.9'], 'log=a');
        $r->headers->set('X-Forwarded-For', '6.6.6.6');
        $r->headers->set('X-Exp-Kernel-Identity', 'forged');

        return $r;
    }

    public function testForwardsSignedIdentityAndOnlyUpstreamCookies(): void
    {
        $t = self::transport(302, ['location' => ['http://wp.internal/wp-admin/'], 'set-cookie' => ['wordpress_logged_in_x=1; path=/'], 'cache-tag' => ['post-1 post-2']]);
        $response = self::kernel($t)->handle(self::request());

        $sent = $t->sent[0];
        self::assertSame('/blog/wp-login.php', $sent['path']);
        self::assertSame('x=1', $sent['query']);
        self::assertSame('203.0.113.9', $sent['headers']['x-forwarded-for']);
        self::assertSame('wordpress_logged_in_x=wp-cookie', $sent['headers']['cookie'], 'platform cookies never go upstream');
        self::assertSame('blog', $sent['headers']['x-exp-kernel-chain']);
        $verifier = new AssertionVerifier(new KeyRing(['k1' => str_repeat('k', 32)]), 'blog', new InMemoryNonceStore());
        $claims = $verifier->verify($sent['headers']['x-exp-kernel-identity'], 'POST', '/blog/wp-login.php', 'log=a');
        self::assertSame('14', $claims['sub']);

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('https://www.example.com/blog/wp-admin/', $response->headers->get('location'));
        $cookie = $response->headers->getCookies()[0];
        self::assertSame('/blog', $cookie->getPath(), 'upstream cookies are scoped to the public path');
        self::assertSame(['blog.post-1', 'blog.post-2'], ResponseMapper::cacheTags($response));
        self::assertNull($response->headers->get('cache-tag'));
        self::assertSame($sent['headers']['x-request-id'], $response->headers->get('x-request-id'));
    }

    public function testStripPrefix(): void
    {
        $t = self::transport();
        self::kernel($t, null, true)->handle(self::request());
        self::assertSame('/wp-login.php', $t->sent[0]['path']);
    }

    public function testBreakerOpensAndRefuses(): void
    {
        $now = 1000.0;
        $breaker = new CircuitBreaker(2, 30, 60, static function () use (&$now): float {
            return $now;
        });
        $kernel = self::kernel(self::transport(200, [], new UpstreamException('down', UpstreamException::CONNECT)), $breaker);
        for ($i = 0; $i < 2; ++$i) {
            try {
                $kernel->handle(self::request());
            } catch (UpstreamException $exception) {
            }
        }
        self::assertSame(CircuitBreaker::OPEN, $breaker->state());
        try {
            $kernel->handle(self::request());
            self::fail('breaker let a request through');
        } catch (UpstreamException $e) {
            self::assertSame(UpstreamException::CIRCUIT_OPEN, $e->kind);
            self::assertSame(503, $e->statusCode());
        }
        $now += 61;
        self::assertSame(CircuitBreaker::HALF_OPEN, $breaker->state());
        self::assertTrue($breaker->allow());
        self::assertFalse($breaker->allow(), 'one trial request at a time');
        $breaker->success();
        self::assertSame(CircuitBreaker::CLOSED, $breaker->state());
    }

    public function testFailingTargetGivesBrandedPageAndLogLineWithSameId(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array<string, mixed>> */
            public array $records = [];

            /**
             * @param string|\Stringable $message
             */
            public function log($level, $message, array $context = []): void
            {
                $this->records[] = $context;
            }
        };
        $response = (new ErrorPageFactory(null, $logger))->create(504, 'abc123', 'blog', 'blog', 'timeout');
        self::assertSame(504, $response->getStatusCode());
        self::assertStringContainsString('abc123', (string) $response->getContent());
        self::assertSame('abc123', $response->headers->get('x-request-id'));
        self::assertSame('abc123', $logger->records[0]['correlation_id']);
        self::assertStringContainsString('no-store', (string) $response->headers->get('cache-control'));
    }

    public function testPublicBaseUrlIsTheResolvedValue(): void
    {
        // Conformance builds its redirect check from this, never from the
        // configuration file, which still holds %env(...)% placeholders.
        self::assertSame('https://www.example.com/blog', self::kernel(self::transport())->publicBaseUrl());
    }

    public function testRunInsideIsRefusedInProxyMode(): void
    {
        $this->expectException(\LogicException::class);
        self::kernel(self::transport())->runInside(static fn (): int => 1);
    }

    public function testMapperRewritesRefreshAndRelativeLocation(): void
    {
        $m = new ResponseMapper('blog', 'https://www.example.com/blog', ['http://wp.internal']);
        self::assertSame('https://www.example.com/blog/x?y=1', $m->rewriteUrl('http://wp.internal/x?y=1'));
        self::assertSame('/blog/wp-admin/', $m->rewriteUrl('/wp-admin/'));
        self::assertSame('/blog/x', $m->rewriteUrl('/blog/x'));
        self::assertSame('https://elsewhere.example/', $m->rewriteUrl('https://elsewhere.example/'));
        $r = $m->map(200, ['refresh' => ['5; url=http://wp.internal/next'], 'connection' => ['close'], 'x-powered-by' => ['PHP']], '');
        self::assertSame('5; url=https://www.example.com/blog/next', $r->headers->get('refresh'));
        self::assertFalse($r->headers->has('x-powered-by'));
        self::assertFalse($r->headers->has('connection'));
    }

    public function testPrefixedCookiesTravelBackUnprefixedAndAloneUpstream(): void
    {
        $t = self::transport(200, ['set-cookie' => ['eZSESSID=target-session; path=/']]);
        $kernel = new ProxyKernel('legacy', 'exponential', $t, new ForwardedHeaders(), new ResponseMapper('legacy', 'https://legacy.example.com', [], true), new CircuitBreaker());
        $response = $kernel->handle(Request::create('https://legacy.example.com/'));
        self::assertSame('legacy_eZSESSID', $response->headers->getCookies()[0]->getName(), 'the target\'s session cookie cannot clash with the platform\'s');

        $kernel->handle(Request::create('https://legacy.example.com/user', 'GET', [], ['legacy_eZSESSID' => 'target-session', 'eZSESSID' => 'platform-session', 'other_x' => '1']));
        self::assertSame('eZSESSID=target-session', $t->sent[1]['headers']['cookie'] ?? null, 'only the prefixed cookies go up, unprefixed; never the platform session');
    }
}
