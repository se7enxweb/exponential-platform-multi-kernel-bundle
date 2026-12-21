<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Cache;

/**
 * Velocity's response cache, which purges by URL: `POST /Q/api/cache/purge {"url": ...}` on its
 * control panel for every URL the tag index knows. The panel's API wants a session: with a panel
 * password configured the layer signs in (`POST /Q/api/auth/login`) and uses the session token it
 * gets, signing in again once when a session has expired; a token configured directly is used as
 * it is. PHP 7.4 syntax: every branch.
 */
final class VelocityPurgeLayer implements PurgeLayerInterface
{
    /** @var string */
    private $panel;

    /** @var HttpSenderInterface */
    private $http;

    /** @var string|null */
    private $token;

    /** @var string|null */
    private $password;

    public function __construct(string $panel, HttpSenderInterface $http, ?string $token = null, ?string $password = null)
    {
        $this->panel = rtrim($panel, '/');
        $this->http = $http;
        $this->token = '' === $token ? null : $token;
        $this->password = '' === $password ? null : $password;
    }

    public function name(): string
    {
        return 'velocity';
    }

    public function purge(array $tags, array $urls, string $correlationId = ''): array
    {
        if (null === $this->token && null !== $this->password && [] !== $urls && !$this->signIn()) {
            return ['ok' => false, 'detail' => 'the Velocity panel refused the password'];
        }
        $failed = [];
        foreach ($urls as $url) {
            $path = (string) parse_url($url, PHP_URL_PATH);
            $query = parse_url($url, PHP_URL_QUERY);
            $body = (string) json_encode(['url' => ('' === $path ? '/' : $path) . (null !== $query && false !== $query ? '?' . $query : '')]);
            $r = $this->http->send('POST', $this->panel . '/Q/api/cache/purge', $this->headers($correlationId), $body);
            if (401 === $r['status'] && null !== $this->password && $this->signIn()) {
                $r = $this->http->send('POST', $this->panel . '/Q/api/cache/purge', $this->headers($correlationId), $body);
            }
            if ($r['status'] < 200 || $r['status'] >= 300) {
                $failed[] = sprintf('%s: %d', $url, $r['status']);
            }
        }

        return [] === $failed ? ['ok' => true, 'detail' => sprintf('%d URLs', \count($urls))] : ['ok' => false, 'detail' => implode('; ', $failed)];
    }

    /** @return array<string, string> */
    private function headers(string $correlationId = ''): array
    {
        $headers = ['content-type' => 'application/json'];
        if ('' !== $correlationId) {
            $headers['x-request-id'] = $correlationId;
        }
        if (null !== $this->token) {
            $headers['authorization'] = 'Bearer ' . $this->token;
        }

        return $headers;
    }

    private function signIn(): bool
    {
        $r = $this->http->send('POST', $this->panel . '/Q/api/auth/login', ['content-type' => 'application/json'], (string) json_encode(['password' => $this->password]));
        $data = json_decode($r['body'], true);
        $token = \is_array($data) ? ($data['token'] ?? null) : null;
        if (200 !== $r['status'] || !\is_string($token) || '' === $token) {
            return false;
        }
        $this->token = $token;

        return true;
    }
}
