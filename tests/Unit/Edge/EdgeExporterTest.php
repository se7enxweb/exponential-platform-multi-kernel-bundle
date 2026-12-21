<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Tests\Unit\Edge;

use Exponential\MultiKernel\Console\RouteExportCommand;
use Exponential\MultiKernel\Edge\ConfigCheck;
use Exponential\MultiKernel\Edge\EdgeExporter;
use Exponential\MultiKernel\Edge\EdgeExportException;
use Exponential\MultiKernel\Edge\EdgeRoute;
use Exponential\MultiKernel\Routing\RequestContext;
use Exponential\MultiKernel\Routing\RouteMatcher;
use Exponential\MultiKernel\Routing\RouteTable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** MKB-R09: edge configuration per server, golden files, and the server's own config test. */
final class EdgeExporterTest extends TestCase
{
    /**
     * @var mixed[]
     */
    private const INSTANCES = [
        'docs' => [
            'kernel' => 'generic', 'mode' => 'proxy', 'identity' => ['mode' => 'none'],
            'transport' => ['type' => 'http', 'address' => 'http://192.0.2.5:8080'],
        ],
        'shop' => [
            'kernel' => 'laravel', 'mode' => 'proxy', 'identity' => ['mode' => 'none'], 'root' => '/srv/shop/public',
            'transport' => ['address' => 'unix:///run/php-fpm/exp-mk-site-shop.sock', 'script_filename' => '/srv/shop/public/index.php'],
        ],
        'blog' => [
            'kernel' => 'wordpress', 'mode' => 'proxy', 'identity' => ['mode' => 'assertion'],
            'transport' => ['address' => 'unix:///run/php-fpm/exp-mk-site-blog.sock', 'script_filename' => '/srv/wp/index.php'],
        ],
    ];

    /**
     * @var mixed[]
     */
    private const ROUTES = [
        'blog' => ['upstream' => 'blog', 'path' => '/blog'],
        'shop' => ['upstream' => 'shop', 'path' => '/shop', 'routing' => 'edge'],
        'shop-api' => ['upstream' => 'shop', 'path' => '/shop/api', 'methods' => ['GET', 'POST'], 'routing' => 'edge'],
        'docs-host' => ['upstream' => 'docs', 'host' => 'docs.example.com', 'routing' => 'edge'],
    ];

    /** @return list<EdgeRoute> */
    private static function routes(array $routes = self::ROUTES): array
    {
        return RouteExportCommand::edgeRoutes(RouteTable::fromConfig($routes), self::INSTANCES);
    }

    /** @return iterable<string, array{string}> */
    public static function servers(): iterable
    {
        foreach (['apache', 'nginx', 'caddy'] as $s) {
            yield $s => [$s];
        }
    }

    /**
     * @dataProvider servers
     */
    public function testGolden(string $server): void
    {
        $text = (new EdgeExporter())->export($server, self::routes());
        $golden = __DIR__ . '/../../Fixtures/golden/edge-' . $server . '.conf';
        if (getenv('MKB_UPDATE_GOLDEN')) {
            file_put_contents($golden, $text);
        }
        self::assertFileExists($golden, 'Run once with MKB_UPDATE_GOLDEN=1.');
        self::assertSame(file_get_contents($golden), $text);
        self::assertStringNotContainsString('/blog', $text, 'bundle routes never reach the edge config');
    }

    public function testVelocityGoldenAndLimits(): void
    {
        $text = (new EdgeExporter())->export('velocity', self::routes(['docs-host' => self::ROUTES['docs-host']]));
        $golden = __DIR__ . '/../../Fixtures/golden/edge-velocity.conf';
        if (getenv('MKB_UPDATE_GOLDEN')) {
            file_put_contents($golden, $text);
        }
        self::assertSame(file_get_contents($golden), $text);
        self::assertSame(['docs.example.com' => '192.0.2.5:8080'], json_decode($text, true)['Q']['webserver']['upstreams']);

        $this->expectException(EdgeExportException::class);
        $this->expectExceptionMessage('Velocity routes whole hosts only');
        (new EdgeExporter())->export('velocity', self::routes());
    }

    public function testOrderFollowsTheMatcher(): void
    {
        $names = array_map(static fn (EdgeRoute $r): string => $r->route->name, self::routes());
        self::assertSame(['docs-host', 'shop-api', 'shop'], $names);
        $matcher = new RouteMatcher(RouteTable::fromConfig(self::ROUTES));
        // For every request the first exported route that matches is the matcher's winner.
        foreach ([['/shop/api/cart', 'docs.example.com'], ['/shop/api/cart', 'www.example.com'], ['/shop/x', 'www.example.com']] as [$path, $host]) {
            $winner = ($nullsafeVariable1 = $matcher->match(new RequestContext($path, $host, 'GET'))->winner) ? $nullsafeVariable1->name : null;
            $first = null;
            foreach (self::routes() as $r) {
                $single = new RouteMatcher(new RouteTable([$r->route]));
                if ($single->match(new RequestContext($path, $host, 'GET'))->isMatch()) {
                    $first = $r->route->name;
                    break;
                }
            }
            self::assertSame($winner, $first, $host . $path);
        }
    }

    public function testRefusals(): void
    {
        $this->expectException(EdgeExportException::class);
        $this->expectExceptionMessage('needs identity');
        self::routes(['blog' => ['upstream' => 'blog', 'path' => '/blog', 'routing' => 'edge']]);
    }

    /**
     * @dataProvider servers
     */
    public function testServerConfigTest(string $server): void
    {
        $result = (new ConfigCheck())->check($server, self::routes());
        if ('SKIP' === $result['status']) {
            self::markTestSkipped($result['detail']);
        }
        self::assertSame('PASS', $result['status'], $result['detail']);
    }
}
