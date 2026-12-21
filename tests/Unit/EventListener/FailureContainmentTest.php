<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Tests\Unit\EventListener;

use Exponential\MultiKernel\EventListener\MultiKernelRequestListener;
use Exponential\MultiKernel\Kernel\ForeignKernelInterface;
use Exponential\MultiKernel\Kernel\InstanceRegistry;
use Exponential\MultiKernel\Kernel\KernelMode;
use Exponential\MultiKernel\Proxy\CircuitBreaker;
use Exponential\MultiKernel\Proxy\ErrorPageFactory;
use Exponential\MultiKernel\Proxy\Header\ForwardedHeaders;
use Exponential\MultiKernel\Proxy\ProxyKernel;
use Exponential\MultiKernel\Proxy\ProxyRequestInfo;
use Exponential\MultiKernel\Proxy\ResponseMapper;
use Exponential\MultiKernel\Proxy\TransportInterface;
use Exponential\MultiKernel\Routing\RouteMatcher;
use Exponential\MultiKernel\Routing\RouteTable;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\GetResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * MKB-R04: a target that fatals and one that exits each give the platform's branded page with the
 * correlation id, plus a log line carrying the same id; other routes keep serving.
 */
final class FailureContainmentTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $log = [];

    private function listener(InstanceRegistry $registry): MultiKernelRequestListener
    {
        $log = &$this->log;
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
        $table = RouteTable::fromConfig([
            'fatal' => ['upstream' => 'fatal', 'path' => '/fatal'],
            'exits' => ['upstream' => 'exits', 'path' => '/exits'],
            'own-page' => ['upstream' => 'own-page', 'path' => '/own-page'],
            'inside' => ['upstream' => 'inside', 'path' => '/inside'],
            'healthy' => ['upstream' => 'healthy', 'path' => '/healthy'],
        ]);

        return new MultiKernelRequestListener(new RouteMatcher($table), $registry, new ErrorPageFactory(null, $logger), null, false);
    }

    /** @param array{status: int, headers: array<string, list<string>>, body: string} $answer */
    private static function proxied(string $name, array $answer): ProxyKernel
    {
        $transport = new class($answer) implements TransportInterface {
            /**
             * @var array{status: int, headers: array<string, list<string>>, body: string}
             */
            private array $answer;

            /** @param array{status: int, headers: array<string, list<string>>, body: string} $answer */
            public function __construct(array $answer)
            {
                $this->answer = $answer;
            }

            public function send(string $method, string $path, string $query, array $headers, string $body, ProxyRequestInfo $info): array
            {
                return $this->answer;
            }
        };

        return new ProxyKernel($name, 'generic', $transport, new ForwardedHeaders(), new ResponseMapper($name, 'https://www.example.com/' . $name), new CircuitBreaker());
    }

    private static function inProcessThatThrows(): ForeignKernelInterface
    {
        return new class implements ForeignKernelInterface {
            public function getName(): string
            {
                return 'inside';
            }

            public function getKernelType(): string
            {
                return 'symfony-app';
            }

            public function getMode(): string
            {
                return KernelMode::InProcess;
            }

            /**
             * @return mixed
             */
            public function runInside(callable $callback)
            {
                return $callback();
            }

            public function handle(Request $request): Response
            {
                // What a fatal error inside an in-process kernel arrives as since PHP 7.
                throw new \Error('Call to undefined function foreign_helper()');
            }

            public function matches(Request $request): bool
            {
                return true;
            }

            public function reset(): void
            {
            }
        };
    }

    private function request(MultiKernelRequestListener $listener, string $path): Response
    {
        $request = Request::create('https://www.example.com' . $path);
        $request->attributes->set(ProxyKernel::ATTR_CORRELATION_ID, 'id-' . trim($path, '/'));
        $event = new GetResponseEvent($this->createMock(HttpKernelInterface::class), $request, HttpKernelInterface::MASTER_REQUEST);
        $listener->onKernelRequest($event);
        $response = $event->getResponse();
        self::assertNotNull($response, $path . ' was not answered');

        return $response;
    }

    public function testFatalExitAndThrowYieldTheBrandedPageWithTheSameIdInTheLog(): void
    {
        $registry = new InstanceRegistry();
        // PHP-FPM after a fatal error (display_errors off): 500, no body.
        $registry->register('fatal', static fn () => self::proxied('fatal', ['status' => 500, 'headers' => [], 'body' => '']));
        // exit() before any output under a 503 the script had set.
        $registry->register('exits', static fn () => self::proxied('exits', ['status' => 503, 'headers' => [], 'body' => "  \n"]));
        $registry->register('own-page', static fn () => self::proxied('own-page', ['status' => 500, 'headers' => [], 'body' => '<h1>Our own error page</h1>']));
        $registry->register('inside', static fn () => self::inProcessThatThrows());
        $registry->register('healthy', static fn () => self::proxied('healthy', ['status' => 200, 'headers' => [], 'body' => 'fine']));
        $listener = $this->listener($registry);

        foreach (['/fatal' => 500, '/exits' => 500, '/inside' => 500] as $path => $status) {
            $response = $this->request($listener, $path);
            $id = 'id-' . trim($path, '/');
            self::assertSame($status, $response->getStatusCode(), $path);
            self::assertStringContainsString($id, (string) $response->getContent(), $path . ': the page shows the id');
            self::assertSame($id, $response->headers->get('x-request-id'));
        }
        self::assertSame(['id-fatal', 'id-exits', 'id-inside'], array_column($this->log, 'correlation_id'), 'one log line per failure, same id');
        self::assertStringContainsString('Error: Call to undefined function', (string) $this->log[2]['reason']);

        $own = $this->request($listener, '/own-page');
        self::assertSame(500, $own->getStatusCode());
        self::assertStringContainsString('Our own error page', (string) $own->getContent(), 'an upstream error page with content is shown as it is');
        self::assertSame('fine', $this->request($listener, '/healthy')->getContent(), 'other routes keep serving');
        self::assertCount(3, $this->log);
    }
}
