<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Identity\OAuth;

use Exponential\MultiKernel\Cache\HttpSenderInterface;

/**
 * Reads an issuer's metadata: the OpenID Connect discovery document first
 * (`/.well-known/openid-configuration`), else the OAuth one (`/.well-known/oauth-authorization-server`,
 * RFC 8414), as Exponential serves it today. PHP 7.4 syntax: every branch.
 */
final class Discovery
{
    /** @var HttpSenderInterface */
    private $http;

    public function __construct(HttpSenderInterface $http)
    {
        $this->http = $http;
    }

    /**
     * @return array{metadata: ServerMetadata, source: string}
     *
     * @throws \InvalidArgumentException when neither document is served or valid
     */
    public function fetch(string $issuer): array
    {
        $issuer = rtrim($issuer, '/');
        $errors = [];
        foreach (['/.well-known/openid-configuration', '/.well-known/oauth-authorization-server'] as $path) {
            $r = $this->http->send('GET', $issuer . $path, ['accept' => 'application/json']);
            $doc = 200 === $r['status'] ? json_decode($r['body'], true) : null;
            if (!\is_array($doc)) {
                $errors[] = sprintf('%s: HTTP %d', $path, $r['status']);
                continue;
            }

            return ['metadata' => ServerMetadata::fromArray($doc, $issuer), 'source' => $path];
        }

        throw new \InvalidArgumentException(sprintf('No metadata at %s (%s).', $issuer, implode('; ', $errors)));
    }
}
