<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Tests\Unit\EventListener;

use Exponential\MultiKernel\EventListener\CacheTagListener;
use Exponential\MultiKernel\Proxy\ResponseMapper;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

/** MKB-R22: each upstream convention ends up as namespaced platform tags, within the limits. */
final class CacheTagListenerTest extends TestCase
{
    public function testEveryConventionBecomesNamespacedPlatformTags(): void
    {
        $mapper = new ResponseMapper('blog', 'https://www.example.com/blog');
        foreach (['cache-tag' => 'post-1,post-2', 'surrogate-key' => 'post-1 term-7', 'xkey' => 'page-9', 'x-cache-tags' => 'ez-all,c1,l2'] as $header => $value) {
            $response = $mapper->map(200, [$header => [$value]], 'x');
            self::assertFalse($response->headers->has($header), $header . ' does not reach the visitor raw');
            $response->headers->set('xkey', 'ez-all c42');
            (new CacheTagListener())->apply($response);
            self::assertFalse($response->headers->has(CacheTagListener::INTERNAL_HEADER));
            $tags = explode(' ', (string) $response->headers->get('xkey'));
            self::assertContains('ez-all', $tags, 'the platform\'s own tags stay');
            foreach (preg_split('/[\s,]+/', $value) ?: [] as $t) {
                self::assertContains('blog.' . $t, $tags, $header);
            }
        }
    }

    public function testLimitsAndCleaning(): void
    {
        $response = new Response();
        $response->headers->set(CacheTagListener::INTERNAL_HEADER, 'blog.a blog.a blog.b"<x> ' . implode(' ', array_map(static fn (int $i): string => 'blog.t' . $i, range(1, 20))));
        $result = (new CacheTagListener(null, 'cache-tag', 5, 4096))->apply($response);
        self::assertSame(['blog.a', 'blog.b__x_', 'blog.t1', 'blog.t2', 'blog.t3'], $result['kept']);
        self::assertSame(17, $result['dropped']);
        self::assertSame('17', $response->headers->get('x-exp-mkb-tags-dropped'));
        self::assertSame('blog.a blog.b__x_ blog.t1 blog.t2 blog.t3', $response->headers->get('cache-tag'));

        $response = new Response();
        $response->headers->set(CacheTagListener::INTERNAL_HEADER, str_repeat('blog.long-tag-name ', 1) . implode(' ', array_map(static fn (int $i): string => 'blog.' . str_repeat('x', 40) . $i, range(1, 10))));
        $result = (new CacheTagListener(null, 'xkey', 100, 100))->apply($response);
        self::assertLessThanOrEqual(100, \strlen((string) $response->headers->get('xkey')));
        self::assertGreaterThan(0, $result['dropped']);
    }

    public function testFosResponseTaggerIsUsedWhenThePlatformHasOne(): void
    {
        $tagger = new class {
            /** @var list<string> */
            public array $tags = [];

            /** @param list<string> $tags */
            public function addTags(array $tags): self
            {
                $this->tags = array_merge($this->tags, $tags);

                return $this;
            }
        };
        $response = new Response();
        $response->headers->set(CacheTagListener::INTERNAL_HEADER, 'shop.product-1 shop.product-2');
        (new CacheTagListener($tagger))->apply($response);
        self::assertSame(['shop.product-1', 'shop.product-2'], $tagger->tags);
        self::assertFalse($response->headers->has('xkey'), 'the tagger writes the header itself');
    }

    public function testTagsTheSymfonyCacheStoreAccepts(): void
    {
        // The platform's own HTTP cache (a PSR-6 tag-aware store) refuses {}()/\@: in a tag.
        self::assertSame('blog.blog_post-1', \Exponential\MultiKernel\Cache\TagNamespace::tag('blog', 'blog:post-1'));
        self::assertSame('blog.a_b_c_d', \Exponential\MultiKernel\Cache\TagNamespace::tag('blog', 'a/b@c{d'));
        self::assertDoesNotMatchRegularExpression('#[{}()/\\\\@:]#', \Exponential\MultiKernel\Cache\TagNamespace::tag('blog', 'x:(y)/z\\@'));
    }
}
