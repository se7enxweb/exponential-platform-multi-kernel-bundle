<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Tests\Unit\Routing;

use Exponential\MultiKernel\Routing\InvalidRouteTableException;
use Exponential\MultiKernel\Routing\RequestContext;
use Exponential\MultiKernel\Routing\RouteMatcher;
use Exponential\MultiKernel\Routing\RouteTable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RouteMatcherTest extends TestCase
{
    /** @return array<string, array<string, mixed>> */
    private static function config(): array
    {
        return [
            'blog' => ['upstream' => 'wordpress', 'path' => '/blog'],
            'blog-admin' => ['upstream' => 'wordpress', 'path' => '/blog/wp-admin', 'priority' => 0],
            'shop-api' => ['upstream' => 'laravel', 'path_pattern' => '#^/shop/api/v\d+/#', 'methods' => ['GET', 'POST']],
            'shop' => ['upstream' => 'laravel', 'path' => '/shop'],
            'docs-host' => ['upstream' => 'generic', 'host' => 'docs.example.com'],
            'any-sub' => ['upstream' => 'generic', 'host' => '*.example.org', 'priority' => -10],
            'de-news' => ['upstream' => 'news', 'path' => '/news', 'siteaccess' => ['de']],
            'news' => ['upstream' => 'news2', 'path' => '/news'],
            'urgent' => ['upstream' => 'legacy', 'path' => '/shop/sale', 'priority' => 10],
        ];
    }

    /** @return iterable<string, array{string, string, string, ?string, ?string}> */
    public static function requests(): iterable
    {
        yield 'blog root' => ['/blog', 'GET', 'www.example.com', null, 'blog'];
        yield 'blog post' => ['/blog/hello-world/', 'GET', 'www.example.com', null, 'blog'];
        yield 'blogger is not blog' => ['/blogger', 'GET', 'www.example.com', null, null];
        yield 'longer prefix wins' => ['/blog/wp-admin/edit.php', 'GET', 'www.example.com', null, 'blog-admin'];
        yield 'pattern with method' => ['/shop/api/v2/cart', 'POST', 'www.example.com', null, 'shop-api'];
        yield 'pattern method mismatch' => ['/shop/api/v2/cart', 'DELETE', 'www.example.com', null, 'shop'];
        yield 'priority beats specificity' => ['/shop/sale/x', 'GET', 'www.example.com', null, 'urgent'];
        yield 'host route' => ['/anything', 'GET', 'docs.example.com', null, 'docs-host'];
        yield 'wildcard host' => ['/x', 'GET', 'a.example.org', null, 'any-sub'];
        yield 'wildcard does not match apex' => ['/x', 'GET', 'example.org', null, null];
        yield 'siteaccess restricted' => ['/news/1', 'GET', 'www.example.com', 'de', 'de-news'];
        yield 'other siteaccess' => ['/news/1', 'GET', 'www.example.com', 'en', 'news'];
        yield 'dot segments cannot dodge' => ['/x/../blog/a', 'GET', 'www.example.com', null, 'blog'];
        yield 'double slashes' => ['//blog//a', 'GET', 'www.example.com', null, 'blog'];
        yield 'nothing' => ['/', 'GET', 'www.example.com', null, null];
    }

    /**
     * @dataProvider requests
     */
    public function testMatch(string $path, string $method, string $host, ?string $siteaccess, ?string $expected): void
    {
        $matcher = new RouteMatcher(RouteTable::fromConfig(self::config()));
        $result = $matcher->match(new RequestContext(RequestContext::normalizePath($path), $host, $method, $siteaccess));
        self::assertSame($expected, ($nullsafeVariable1 = $result->winner) ? $nullsafeVariable1->name : null);
        self::assertCount(\count(self::config()) - ($expected ? 1 : 0), $result->losers, 'every other route is listed with a reason');
        foreach ($result->losers as $loser) {
            self::assertNotSame('', $loser->reason);
        }
    }

    public function testGoldenFile(): void
    {
        $matcher = new RouteMatcher(RouteTable::fromConfig(self::config()));
        $out = [];
        foreach (self::requests() as $label => [$path, $method, $host, $sa]) {
            $out[$label] = $matcher->match(new RequestContext(RequestContext::normalizePath($path), $host, $method, $sa))->toArray();
        }
        $json = json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        $golden = __DIR__ . '/../../Fixtures/golden/route-match.json';
        if (getenv('MKB_UPDATE_GOLDEN')) {
            file_put_contents($golden, $json);
        }
        self::assertFileExists($golden, 'Run once with MKB_UPDATE_GOLDEN=1 to create the golden file.');
        self::assertSame(file_get_contents($golden), $json);

        // Deterministic across runs.
        $again = [];
        foreach (self::requests() as $label => [$path, $method, $host, $sa]) {
            $again[$label] = $matcher->match(new RequestContext(RequestContext::normalizePath($path), $host, $method, $sa))->toArray();
        }
        self::assertSame($json, json_encode($again, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    }

    public function testFromUrl(): void
    {
        $c = RequestContext::fromUrl('https://Docs.Example.com/a/b?x=1', 'post');
        self::assertSame('docs.example.com', $c->host);
        self::assertSame('/a/b', $c->path);
        self::assertSame('POST', $c->method);
    }

    /** @return iterable<string, array{array<string, array<string, mixed>>, string}> */
    public static function invalid(): iterable
    {
        yield 'no criteria' => [['x' => ['upstream' => 'a']], 'needs a path'];
        yield 'both path kinds' => [['x' => ['upstream' => 'a', 'path' => '/a', 'path_pattern' => '#a#']], 'exclude each other'];
        yield 'relative path' => [['x' => ['upstream' => 'a', 'path' => 'a']], 'must start with'];
        yield 'bad regex' => [['x' => ['upstream' => 'a', 'path_pattern' => '#(#']], 'not a valid regular expression'];
        yield 'bad host' => [['x' => ['upstream' => 'a', 'host' => 'exa mple.com']], 'is not a host name'];
        yield 'bad name' => [['X Y' => ['upstream' => 'a', 'path' => '/a']], 'the name may only hold'];
        yield 'edge pattern' => [['x' => ['upstream' => 'a', 'path_pattern' => '#^/a#', 'routing' => 'edge']], 'edge routes take a path prefix'];
        yield 'unknown upstream' => [['x' => ['upstream' => 'nope', 'path' => '/a']], 'not a registered kernel instance'];
    }

    /**
     * @param array<string, array<string, mixed>> $config
     *
     * @dataProvider invalid
     */
    public function testInvalidTableNamesTheRoute(array $config, string $message): void
    {
        $this->expectException(InvalidRouteTableException::class);
        $this->expectExceptionMessageMatches('/^Route "[^"]+".*' . preg_quote($message, '/') . '/');
        RouteTable::fromConfig($config, ['a']);
    }
}
