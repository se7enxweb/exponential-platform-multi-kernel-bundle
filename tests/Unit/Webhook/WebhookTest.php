<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Tests\Unit\Webhook;

use Exponential\MultiKernel\Cache\PurgeDispatcher;
use Exponential\MultiKernel\Cache\PurgeLayerInterface;
use Exponential\MultiKernel\Webhook\CloudEventVerifier;
use Exponential\MultiKernel\Webhook\FileEventStore;
use Exponential\MultiKernel\Webhook\WebhookListener;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\GetResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/** MKB-R24: signed CloudEvents invalidate an upstream's own tags; unsigned and replayed ones are refused. */
final class WebhookTest extends TestCase
{
    private string $dir;
    /** @var list<list<string>> */
    private array $purged = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mkb-events-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    private function listener(): WebhookListener
    {
        $purged = &$this->purged;
        $layer = new class($purged) implements PurgeLayerInterface {
            /**
             * @var list<list<string>>
             */
            private array $purged;

            /** @param list<list<string>> $purged */
            public function __construct(array &$purged)
            {
                $this->purged = &$purged;
            }

            public function name(): string
            {
                return 'recorder';
            }

            public function purge(array $tags, array $urls, string $correlationId = ''): array
            {
                $this->purged[] = $tags;
                $GLOBALS['mkb_test_purge_correlation'] = $correlationId;

                return ['ok' => true, 'detail' => \count($tags) . ' tags'];
            }
        };

        return new WebhookListener(new CloudEventVerifier(new FileEventStore($this->dir), 300), new PurgeDispatcher([$layer]), ['blog' => 'blog-secret', 'docs' => null]);
    }

    private static function event(string $id = 'e-1', array $tags = ['post-42']): string
    {
        return (string) json_encode(['specversion' => '1.0', 'type' => CloudEventVerifier::TYPE, 'source' => 'https://blog.internal', 'id' => $id, 'time' => '2026-12-21T00:00:00Z', 'datacontenttype' => 'application/json', 'data' => ['tags' => $tags]]);
    }

    private function post(WebhookListener $listener, string $path, string $body, ?string $signature, string $method = 'POST', ?string $requestId = null): Response
    {
        $request = Request::create('https://www.example.com' . $path, $method, [], [], [], [], $body);
        if (null !== $requestId) {
            $request->headers->set('x-request-id', $requestId);
        }
        if (null !== $signature) {
            $request->headers->set('x-exp-mkb-signature', $signature);
        }
        $event = new GetResponseEvent($this->createMock(HttpKernelInterface::class), $request, HttpKernelInterface::MASTER_REQUEST);
        $listener->onKernelRequest($event);
        $response = $event->getResponse();
        self::assertNotNull($response);

        return $response;
    }

    public function testSignedEventPurgesTheInstancesOwnTagsAtOnce(): void
    {
        $listener = $this->listener();
        $body = self::event();
        $start = microtime(true);
        $response = $this->post($listener, '/_exp_mkb/events/blog', $body, CloudEventVerifier::sign('blog-secret', $body, time()));
        self::assertLessThan(5.0, microtime(true) - $start, 'purged within 5 s');
        self::assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame([['blog.post-42']], $this->purged, 'namespaced to the instance the event is for');

        $replay = $this->post($listener, '/_exp_mkb/events/blog', $body, CloudEventVerifier::sign('blog-secret', $body, time()));
        self::assertSame(409, $replay->getStatusCode(), 'the same id again is a replay');
        self::assertCount(1, $this->purged);
    }

    public function testRefusals(): void
    {
        $listener = $this->listener();
        $body = self::event('e-2');
        $cases = [
            [null, '/_exp_mkb/events/blog', 401, 'unsigned'],
            [CloudEventVerifier::sign('wrong', $body, time()), '/_exp_mkb/events/blog', 401, 'wrong key'],
            [CloudEventVerifier::sign('blog-secret', $body, time() - 3600), '/_exp_mkb/events/blog', 401, 'too old'],
            [CloudEventVerifier::sign('blog-secret', $body, time()), '/_exp_mkb/events/docs', 404, 'no secret for the instance'],
            [CloudEventVerifier::sign('blog-secret', $body, time()), '/_exp_mkb/events/unknown', 404, 'unknown instance'],
        ];
        foreach ($cases as [$signature, $path, $status, $why]) {
            self::assertSame($status, $this->post($listener, $path, $body, $signature)->getStatusCode(), $why);
        }
        $bad = (string) json_encode(['specversion' => '0.3', 'type' => 'x']);
        self::assertSame(400, $this->post($listener, '/_exp_mkb/events/blog', $bad, CloudEventVerifier::sign('blog-secret', $bad, time()))->getStatusCode());
        $noTags = self::event('e-3', []);
        self::assertSame(400, $this->post($listener, '/_exp_mkb/events/blog', $noTags, CloudEventVerifier::sign('blog-secret', $noTags, time()))->getStatusCode());
        self::assertSame(405, $this->post($listener, '/_exp_mkb/events/blog', '', null, 'GET')->getStatusCode());
        self::assertSame([], $this->purged, 'nothing refused was purged');

        $other = Request::create('https://www.example.com/blog/hello');
        $event = new GetResponseEvent($this->createMock(HttpKernelInterface::class), $other, HttpKernelInterface::MASTER_REQUEST);
        $listener->onKernelRequest($event);
        self::assertNull($event->getResponse(), 'other paths are not touched');
    }

    public function testTheSendersRequestIdReachesThePurgeAndTheAnswer(): void
    {
        $listener = $this->listener();
        $body = self::event('e-cid');
        $response = $this->post($listener, '/_exp_mkb/events/blog', $body, CloudEventVerifier::sign('blog-secret', $body, time()), 'POST', 'shop-req-0001');
        self::assertSame(202, $response->getStatusCode());
        self::assertSame('shop-req-0001', $response->headers->get('x-request-id'));
        self::assertSame('shop-req-0001', json_decode((string) $response->getContent(), true)['correlation_id']);
        self::assertSame('shop-req-0001', $GLOBALS['mkb_test_purge_correlation'], 'the purge layers get the same id');
        $odd = $this->post($listener, '/_exp_mkb/events/blog', self::event('e-cid2'), CloudEventVerifier::sign('blog-secret', self::event('e-cid2'), time()), 'POST', "bad id\n");
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (string) $odd->headers->get('x-request-id'), 'an unusable id is replaced');
    }
}
