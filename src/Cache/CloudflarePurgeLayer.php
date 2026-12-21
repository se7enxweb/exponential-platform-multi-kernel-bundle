<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Cache;

/**
 * Cloudflare: purge by tag where the account plan has it, else by URL (at most 30 per call, the
 * API's limit). The API token is an environment or expSecrets reference, never a literal.
 * PHP 7.4 syntax: every branch.
 */
final class CloudflarePurgeLayer implements PurgeLayerInterface
{
    private const URLS_PER_CALL = 30;

    /** @var string */
    private $zone;

    /** @var string */
    private $token;

    /** @var HttpSenderInterface */
    private $http;

    /** @var bool */
    private $tagPurge;

    /** @var string */
    private $api;

    public function __construct(string $zone, string $token, HttpSenderInterface $http, bool $tagPurge = true, string $api = 'https://api.cloudflare.com/client/v4')
    {
        $this->zone = $zone;
        $this->token = $token;
        $this->http = $http;
        $this->tagPurge = $tagPurge;
        $this->api = rtrim($api, '/');
    }

    public function name(): string
    {
        return 'cloudflare';
    }

    public function purge(array $tags, array $urls, string $correlationId = ''): array
    {
        $bodies = [];
        if ($this->tagPurge) {
            $bodies[] = ['tags' => $tags];
        } else {
            foreach (array_chunk($urls, self::URLS_PER_CALL) as $chunk) {
                $bodies[] = ['files' => $chunk];
            }
        }
        $failed = [];
        foreach ($bodies as $body) {
            $r = $this->http->send('POST', sprintf('%s/zones/%s/purge_cache', $this->api, rawurlencode($this->zone)), ['authorization' => 'Bearer ' . $this->token, 'content-type' => 'application/json'] + ('' !== $correlationId ? ['x-request-id' => $correlationId] : []), (string) json_encode($body));
            $answer = json_decode($r['body'], true);
            if (200 !== $r['status'] || !\is_array($answer) || true !== ($answer['success'] ?? null)) {
                $failed[] = sprintf('%d %s', $r['status'], substr($r['body'], 0, 200));
            }
        }

        return [] === $failed ? ['ok' => true, 'detail' => $this->tagPurge ? sprintf('%d tags', \count($tags)) : sprintf('%d URLs', \count($urls))] : ['ok' => false, 'detail' => implode('; ', $failed)];
    }
}
