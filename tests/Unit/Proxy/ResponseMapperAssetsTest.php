<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Tests\Unit\Proxy;

use Exponential\MultiKernel\Proxy\ResponseMapper;
use PHPUnit\Framework\TestCase;

/** MKB-R18: the profile's asset prefixes send asset URLs to their public location. */
final class ResponseMapperAssetsTest extends TestCase
{
    private function mapper(): ResponseMapper
    {
        return new ResponseMapper('blog', 'https://www.example.com/blog', ['http://127.0.0.1:8080'], false, [
            '/wp-content/' => 'https://www.example.com/blog/wp-content/',
            '/wp-content/uploads/' => 'https://cdn.example.com/uploads/',
        ]);
    }

    public function testLocationLinkAndContentLocation(): void
    {
        $r = $this->mapper()->map(302, [
            'location' => ['http://127.0.0.1:8080/wp-content/uploads/2026/12/a.jpg'],
            'content-location' => ['/wp-content/themes/t/style.css'],
            'link' => ['</wp-content/uploads/hero.webp>; rel=preload; as=image, <http://127.0.0.1:8080/hello/>; rel=canonical'],
        ], '');
        self::assertSame('https://cdn.example.com/uploads/2026/12/a.jpg', $r->headers->get('location'), 'the longest prefix wins');
        self::assertSame('https://www.example.com/blog/wp-content/themes/t/style.css', $r->headers->get('content-location'));
        self::assertSame('<https://cdn.example.com/uploads/hero.webp>; rel=preload; as=image, <https://www.example.com/blog/hello/>; rel=canonical', $r->headers->get('link'));
    }

    public function testOtherUrlsAreUntouchedByThePrefixes(): void
    {
        $m = $this->mapper();
        self::assertNull($m->assetUrl('https://elsewhere.example.org/wp-content/x.png'), 'not an upstream URL');
        self::assertSame('https://www.example.com/blog/hello/', $m->rewriteUrl('http://127.0.0.1:8080/hello/'));
        self::assertNull((new ResponseMapper('blog', 'https://www.example.com/blog'))->assetUrl('/wp-content/x.png'), 'no prefixes, no change');
    }
}
