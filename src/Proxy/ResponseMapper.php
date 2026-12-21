<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Proxy;

use Exponential\MultiKernel\Proxy\Header\ForwardedHeaders;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * Turns an upstream answer into a platform response (decisions 50, 51 and 52):
 * - hop-by-hop headers are dropped
 * - Location, Content-Location and Refresh are rewritten from upstream URLs to public URLs
 * - Set-Cookie is scoped to the upstream's public path, the domain becomes the platform host, and
 *   names get the instance prefix when isolation is asked for
 * - Cache-Tag, Surrogate-Key, xkey and X-Cache-Tags (an Exponential platform behind its own Symfony proxy) are collected as `<instance>.<tag>` and removed from the
 *   response; the platform's cache layer decides what the visitor sees
 */
final class ResponseMapper
{
    public const string ATTR_CACHE_TAGS = '_exp_mkb_cache_tags';
    private const array TAG_HEADERS = ['cache-tag', 'surrogate-key', 'xkey', 'x-cache-tags'];
    private const int MAX_TAGS = 500;

    /**
     * @param string                $instance      instance name, used as tag namespace and cookie prefix
     * @param string                $publicBase    public base URL of the upstream, e.g. "https://www.example.com/blog"
     * @param list<string>          $upstreamBases base URLs the upstream believes it lives at
     * @param array<string, string> $assetPrefixes upstream path prefix => public URL prefix (MKB-R18),
     *                                             e.g. "/wp-content/uploads/" => "https://cdn.example.com/uploads/"
     */
    public function __construct(
        private readonly string $instance,
        private readonly string $publicBase,
        private readonly array $upstreamBases = [],
        private readonly bool $prefixCookieNames = false,
        private readonly array $assetPrefixes = [],
    ) {
    }

    /** The prefix upstream cookie names carry at the visitor (`<instance>_`), or null when they are not prefixed. */
    public function cookiePrefix(): ?string
    {
        return $this->prefixCookieNames ? $this->instance . '_' : null;
    }

    /** The resolved public base URL (environment placeholders already replaced). */
    public function publicBase(): string
    {
        return $this->publicBase;
    }

    /** @param array<string, list<string>> $headers lower-case names */
    public function map(int $status, array $headers, string $body): Response
    {
        $response = new Response($body, $status);
        $tags = [];
        $connectionTokens = [];
        foreach ($headers['connection'] ?? [] as $v) {
            foreach (explode(',', $v) as $token) {
                $connectionTokens[] = strtolower(trim($token));
            }
        }

        foreach ($headers as $name => $values) {
            if (\in_array($name, ForwardedHeaders::HOP_BY_HOP, true) || \in_array($name, $connectionTokens, true)) {
                continue;
            }
            if ('content-length' === $name || 'x-powered-by' === $name) {
                continue;
            }
            if (\in_array($name, self::TAG_HEADERS, true)) {
                foreach ($values as $v) {
                    foreach (preg_split('/[\s,]+/', $v, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $tag) {
                        $tags[\Exponential\MultiKernel\Cache\TagNamespace::tag($this->instance, $tag)] = true;
                    }
                }
                continue;
            }
            if ('set-cookie' === $name) {
                foreach ($values as $v) {
                    $cookie = $this->mapCookie($v);
                    if (null !== $cookie) {
                        $response->headers->setCookie($cookie);
                    }
                }
                continue;
            }
            if ('location' === $name || 'content-location' === $name) {
                $response->headers->set($name, $this->rewriteUrl($values[0]));
                continue;
            }
            if ('link' === $name) {
                // Preload and canonical links point at the public site (and at the asset host).
                $response->headers->set($name, array_map(fn (string $v): string => (string) preg_replace_callback('/<([^>]*)>/', fn (array $m): string => '<' . $this->rewriteUrl($m[1]) . '>', $v), $values));
                continue;
            }
            if ('refresh' === $name) {
                $response->headers->set($name, preg_replace_callback(
                    '/(url\s*=\s*)(\S+)/i',
                    fn (array $m): string => $m[1] . $this->rewriteUrl($m[2]),
                    $values[0],
                ));
                continue;
            }
            $response->headers->set($name, $values, true);
        }

        if ([] !== $tags) {
            $response->headers->set(\Exponential\MultiKernel\EventListener\CacheTagListener::INTERNAL_HEADER, implode(' ', \array_slice(array_keys($tags), 0, self::MAX_TAGS)));
        }

        return $response;
    }

    /** @return list<string> */
    public static function cacheTags(Response $response): array
    {
        $value = $response->headers->get('x-exp-mkb-cache-tags');

        return null === $value ? [] : explode(' ', $value);
    }

    public function rewriteUrl(string $url): string
    {
        $asset = $this->assetUrl($url);
        if (null !== $asset) {
            return $asset;
        }
        $public = rtrim($this->publicBase, '/');
        foreach ($this->upstreamBases as $base) {
            $base = rtrim($base, '/');
            if ($url === $base || str_starts_with($url, $base . '/') || str_starts_with($url, $base . '?')) {
                return $public . substr($url, \strlen($base));
            }
        }
        if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
            $publicPath = rtrim((string) parse_url($public, PHP_URL_PATH), '/');
            if ('' !== $publicPath && !RoutePath::under($publicPath, $url)) {
                return $publicPath . $url;
            }
        }

        return $url;
    }

    /** MKB-R19: a body worth rewriting: text, and not compressed by the upstream. */
    public static function isRewritableText(Response $response): bool
    {
        if ('' !== (string) $response->headers->get('content-encoding', '') && 'identity' !== strtolower((string) $response->headers->get('content-encoding'))) {
            return false;
        }
        $type = strtolower((string) $response->headers->get('content-type', ''));

        return 1 === preg_match('#^(text/(html|css|javascript|xml|plain)|application/(javascript|json|xml|xhtml\+xml|rss\+xml|atom\+xml|ld\+json))\b#', $type);
    }

    /**
     * MKB-R19, opt in per route: the upstream's own absolute URLs in a body (plain and JSON-escaped)
     * become public ones, asset prefixes included. Root-relative paths are left alone: under a path
     * mount they need the upstream to know its public base, which is what upstream_base_urls says.
     */
    public function rewriteBody(string $body): string
    {
        foreach ($this->upstreamBases as $base) {
            $base = rtrim($base, '/');
            if ('' === $base) {
                continue;
            }
            foreach ([$base, str_replace('/', '\\/', $base)] as $needle) {
                $escaped = $needle !== $base;
                $body = (string) preg_replace_callback('#' . preg_quote($needle, '#') . '((?:\\\\?/)[^\s"\'<>)]*)?#', function (array $m) use ($base, $escaped): string {
                    $rest = $m[1] ?? '';
                    $url = $base . ($escaped ? str_replace('\\/', '/', $rest) : $rest);
                    $mapped = $this->rewriteUrl($url);

                    return $escaped ? str_replace('/', '\\/', $mapped) : $mapped;
                }, $body);
            }
        }

        return $body;
    }

    /**
     * MKB-R18: an upstream URL under one of the profile's asset prefixes goes to the public asset
     * location: absolute on an upstream base, or root-relative. The longest prefix wins.
     */
    public function assetUrl(string $url): ?string
    {
        if ([] === $this->assetPrefixes) {
            return null;
        }
        $path = null;
        foreach ($this->upstreamBases as $base) {
            $base = rtrim($base, '/');
            if (str_starts_with($url, $base . '/')) {
                $path = substr($url, \strlen($base));
                break;
            }
        }
        if (null === $path && str_starts_with($url, '/') && !str_starts_with($url, '//')) {
            $path = $url;
        }
        if (null === $path) {
            return null;
        }
        $prefixes = $this->assetPrefixes;
        uksort($prefixes, static fn (string $a, string $b): int => \strlen($b) <=> \strlen($a));
        foreach ($prefixes as $from => $to) {
            if ('' !== $from && str_starts_with($path, $from)) {
                return $to . substr($path, \strlen($from));
            }
        }

        return null;
    }

    private function mapCookie(string $header): ?Cookie
    {
        try {
            $cookie = Cookie::fromString($header);
        } catch (\InvalidArgumentException) {
            return null;
        }
        $publicPath = rtrim((string) parse_url($this->publicBase, PHP_URL_PATH), '/');
        $path = $cookie->getPath();
        if ('' !== $publicPath && !RoutePath::under($publicPath, $path)) {
            $path = $publicPath . ('/' === $path ? '' : $path);
        }
        $name = $this->prefixCookieNames ? $this->instance . '_' . $cookie->getName() : $cookie->getName();

        return new Cookie(
            $name,
            $cookie->getValue(),
            $cookie->getExpiresTime(),
            '' === $path ? '/' : $path,
            null,
            $cookie->isSecure(),
            $cookie->isHttpOnly(),
            $cookie->isRaw(),
            $cookie->getSameSite(),
            $cookie->isPartitioned(),
        );
    }
}
