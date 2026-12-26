<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Tests\Unit\Cache;

use Exponential\MultiKernel\Cache\CloudflarePurgeLayer;
use Exponential\MultiKernel\Cache\HttpSenderInterface;
use Exponential\MultiKernel\Cache\PlatformPurgeLayer;
use Exponential\MultiKernel\Cache\PurgeDispatcher;
use Exponential\MultiKernel\Cache\TagUrlIndex;
use Exponential\MultiKernel\Cache\VarnishPurgeLayer;
use Exponential\MultiKernel\Cache\VelocityPurgeLayer;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Filesystem\Filesystem;

/** MKB-R23: one purge reaches every configured layer, by tag or by the URLs the index knows. */
final class PurgeTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mkb-purge-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    private static function sender(int $status = 200, string $body = '{"success": true}'): HttpSenderInterface
    {
        return new class($status, $body) implements HttpSenderInterface {
            private int $status;
            private string $body;
            /** @var list<array{string, string, array<string, string>, string}> */
            public array $sent = [];

            public function __construct(int $status, string $body)
            {
                $this->status = $status;
                $this->body = $body;
            }

            public function send(string $method, string $url, array $headers = [], string $body = ''): array
            {
                $this->sent[] = [$method, $url, $headers, $body];

                return ['status' => $this->status, 'body' => $this->body];
            }
        };
    }

    public function testOnePurgeEveryLayer(): void
    {
        $index = new TagUrlIndex($this->dir);
        // Fixed timestamps: the index lists the newest URL first, so two records that fall into
        // different seconds would otherwise swap the expected order below.
        $now = time();
        $index->record(['blog.post-1'], 'https://www.example.com/blog/hello', $now);
        $index->record(['blog.post-1', 'blog.term-2'], 'https://www.example.com/blog/?page=2', $now - 1);
        $platform = new class {
            /** @var list<string> */
            public array $purged = [];

            /** @param list<string> $tags */
            public function purge(array $tags): void
            {
                $this->purged = $tags;
            }
        };
        $varnish = self::sender();
        $velocity = self::sender();
        $cloudflare = self::sender();
        $cloudflareByUrl = self::sender();
        $log = [];
        $logger = new class($log) extends AbstractLogger {
            /**
             * @var list<array<string, mixed>>
             */
            private array $log;

            /** @param list<array<string, mixed>> $log */
            public function __construct(array &$log)
            {
                $this->log = &$log;
            }

            /**
             * @param string|\Stringable $message
             */
            public function log($level, $message, array $context = []): void
            {
                $this->log[] = $context;
            }
        };
        $dispatcher = new PurgeDispatcher([
            new PlatformPurgeLayer($platform),
            new VarnishPurgeLayer(['http://127.0.0.1:6081', 'http://127.0.0.1:6082'], $varnish),
            new VelocityPurgeLayer('http://127.0.0.1:8080', $velocity, 'dash-token'),
            new CloudflarePurgeLayer('zone-1', 'cf-token', $cloudflare),
            new CloudflarePurgeLayer('zone-2', 'cf-token', $cloudflareByUrl, false),
        ], $index, $logger);

        $results = $dispatcher->purge(['blog.post-1', 'blog.post-1', ''], 'corr-1');
        self::assertSame(['platform', 'varnish', 'velocity', 'cloudflare'], array_keys($results));
        foreach ($results as $layer => $r) {
            self::assertTrue($r['ok'], $layer . ': ' . $r['detail']);
        }
        self::assertSame(['blog.post-1'], $platform->purged);
        self::assertSame(['PURGE', 'http://127.0.0.1:6081/', ['xkey-purge' => 'blog.post-1', 'x-request-id' => 'corr-1'], ''], $varnish->sent[0]);
        self::assertSame('corr-1', $velocity->sent[0][2]['x-request-id'], 'MKB-R13: every layer that calls out sends the id');
        self::assertSame('corr-1', $cloudflare->sent[0][2]['x-request-id']);
        self::assertCount(2, $varnish->sent);
        self::assertSame(['/blog/hello', '/blog/?page=2'], array_map(static fn (array $s): string => json_decode($s[3], true)['url'], $velocity->sent));
        self::assertSame('Bearer dash-token', $velocity->sent[0][2]['authorization']);
        self::assertSame('https://api.cloudflare.com/client/v4/zones/zone-1/purge_cache', $cloudflare->sent[0][1]);
        self::assertSame(['tags' => ['blog.post-1']], json_decode($cloudflare->sent[0][3], true));
        self::assertSame(['files' => ['https://www.example.com/blog/hello', 'https://www.example.com/blog/?page=2']], json_decode($cloudflareByUrl->sent[0][3], true));
        self::assertSame(['corr-1'], array_values(array_unique(array_column($log, 'correlation_id'))), 'one id across the layers');
        self::assertSame([], $index->urls(['blog.post-1']), 'a purged tag leaves the index');
        self::assertSame(['https://www.example.com/blog/?page=2'], $index->urls(['blog.term-2']));
    }

    public function testFailuresAreReportedPerLayerAndKeepTheIndex(): void
    {
        $index = new TagUrlIndex($this->dir);
        $index->record(['shop.p-1'], 'https://www.example.com/shop/p/1');
        $results = (new PurgeDispatcher([
            new VarnishPurgeLayer(['http://127.0.0.1:6081'], self::sender(405, 'Not allowed')),
            new CloudflarePurgeLayer('z', 't', self::sender(200, '{"success": false, "errors": [{"code": 1134}]}')),
            new PlatformPurgeLayer(new class {
                /** @param list<string> $tags */
                public function invalidateTags(array $tags): void
                {
                    throw new \RuntimeException('proxy down');
                }
            }),
        ], $index))->purge(['shop.p-1'], 'c');
        self::assertFalse($results['varnish']['ok']);
        self::assertStringContainsString('answered 405', $results['varnish']['detail']);
        self::assertFalse($results['cloudflare']['ok']);
        self::assertFalse($results['platform']['ok']);
        self::assertSame(['https://www.example.com/shop/p/1'], $index->urls(['shop.p-1']), 'kept for a retry');
    }

    public function testIndexLimitsAndExpiry(): void
    {
        $index = new TagUrlIndex($this->dir, 3600);
        $index->record(['a:t'], 'https://x/old', 1000);
        $index->record(['a:t'], 'https://x/new', 5000);
        self::assertSame(['https://x/new'], $index->urls(['a:t'], 5000));
    }

    public function testVelocitySignsInWithThePanelPasswordAndAgainWhenTheSessionExpired(): void
    {
        $panel = new class implements HttpSenderInterface {
            /** @var list<array{string, string, array<string, string>, string}> */
            public array $sent = [];
            private int $logins = 0;

            public function send(string $method, string $url, array $headers = [], string $body = ''): array
            {
                $this->sent[] = [$method, $url, $headers, $body];
                if (0 === substr_compare($url, '/Q/api/auth/login', -strlen('/Q/api/auth/login'))) {
                    ++$this->logins;

                    return 'secret' === (json_decode($body, true)['password'] ?? null)
                        ? ['status' => 200, 'body' => (string) json_encode(['token' => 'session-' . $this->logins])]
                        : ['status' => 401, 'body' => '{"error": "Wrong password"}'];
                }

                // The first session expires after one purge.
                return 'Bearer session-1' === ($headers['authorization'] ?? '') && \count($this->sent) > 2
                    ? ['status' => 401, 'body' => '{}']
                    : ['status' => 200, 'body' => '{"purged": true}'];
            }
        };
        $layer = new VelocityPurgeLayer('http://127.0.0.1:8080', $panel, null, 'secret');
        self::assertTrue($layer->purge(['blog.a'], ['https://www.example.com/a', 'https://www.example.com/b'])['ok']);
        self::assertSame(['/Q/api/auth/login', '/Q/api/cache/purge', '/Q/api/cache/purge', '/Q/api/auth/login', '/Q/api/cache/purge'], array_map(static fn (array $s): string => (string) parse_url($s[1], PHP_URL_PATH), $panel->sent));
        self::assertSame('Bearer session-2', $panel->sent[4][2]['authorization'], 'signed in again after the session expired');
        $refused = new VelocityPurgeLayer('http://127.0.0.1:8080', $panel, null, 'wrong');
        self::assertSame(['ok' => false, 'detail' => 'the Velocity panel refused the password'], $refused->purge(['blog.a'], ['https://www.example.com/a']));
    }
}
