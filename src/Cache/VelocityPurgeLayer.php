<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Cache;

/**
 * Velocity's response cache, which purges by URL: `POST /Q/api/cache/purge {"url": ...}` on its
 * control panel for every URL the tag index knows, with the dashboard token when one is set.
 * PHP 7.4 syntax: every branch.
 */
final class VelocityPurgeLayer implements PurgeLayerInterface
{
    /** @var string */
    private $panel;

    /** @var HttpSenderInterface */
    private $http;

    /** @var string|null */
    private $token;

    public function __construct(string $panel, HttpSenderInterface $http, ?string $token = null)
    {
        $this->panel = rtrim($panel, '/');
        $this->http = $http;
        $this->token = $token;
    }

    public function name(): string
    {
        return 'velocity';
    }

    public function purge(array $tags, array $urls): array
    {
        $headers = ['content-type' => 'application/json'];
        if (null !== $this->token && '' !== $this->token) {
            $headers['authorization'] = 'Bearer ' . $this->token;
        }
        $failed = [];
        foreach ($urls as $url) {
            $path = (string) parse_url($url, PHP_URL_PATH);
            $query = parse_url($url, PHP_URL_QUERY);
            $r = $this->http->send('POST', $this->panel . '/Q/api/cache/purge', $headers, (string) json_encode(['url' => ('' === $path ? '/' : $path) . (null !== $query && false !== $query ? '?' . $query : '')]));
            if ($r['status'] < 200 || $r['status'] >= 300) {
                $failed[] = sprintf('%s: %d', $url, $r['status']);
            }
        }

        return [] === $failed ? ['ok' => true, 'detail' => sprintf('%d URLs', \count($urls))] : ['ok' => false, 'detail' => implode('; ', $failed)];
    }
}
