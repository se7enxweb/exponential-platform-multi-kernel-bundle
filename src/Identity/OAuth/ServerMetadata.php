<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Identity\OAuth;

/**
 * An authorization server's metadata (RFC 8414), as Exponential serves it at
 * /.well-known/oauth-authorization-server: what an upstream's OAuth client needs (MKB-R16), and
 * whether the server also speaks OpenID Connect (userinfo, end-session, ID tokens).
 * PHP 7.4 syntax: every branch.
 */
final class ServerMetadata
{
    /** @var array<string, mixed> */
    private $document;

    /** @param array<string, mixed> $document */
    private function __construct(array $document)
    {
        $this->document = $document;
    }

    /**
     * @param array<string, mixed> $document
     *
     * @throws \InvalidArgumentException when the server cannot serve a public client with PKCE
     */
    public static function fromArray(array $document, ?string $expectedIssuer = null): self
    {
        $errors = [];
        foreach (['issuer', 'authorization_endpoint', 'token_endpoint'] as $key) {
            if (!\is_string($document[$key] ?? null) || '' === $document[$key]) {
                $errors[] = $key . ' is missing';
            }
        }
        if (null !== $expectedIssuer && ($document['issuer'] ?? null) !== $expectedIssuer) {
            $errors[] = sprintf('issuer is "%s", expected "%s" (RFC 8414, 3.3)', (string) ($document['issuer'] ?? ''), $expectedIssuer);
        }
        if (!\in_array('code', (array) ($document['response_types_supported'] ?? []), true)) {
            $errors[] = 'response type "code" is not supported';
        }
        if (!\in_array('S256', (array) ($document['code_challenge_methods_supported'] ?? []), true)) {
            $errors[] = 'PKCE with S256 is not supported';
        }
        if (!\in_array('authorization_code', (array) ($document['grant_types_supported'] ?? ['authorization_code']), true)) {
            $errors[] = 'the authorization_code grant is not supported';
        }
        if ([] !== $errors) {
            throw new \InvalidArgumentException('Authorization server metadata: ' . implode('; ', $errors) . '.');
        }

        return new self($document);
    }

    public function issuer(): string
    {
        return (string) $this->document['issuer'];
    }

    public function authorizationEndpoint(): string
    {
        return (string) $this->document['authorization_endpoint'];
    }

    public function tokenEndpoint(): string
    {
        return (string) $this->document['token_endpoint'];
    }

    public function refreshTokens(): bool
    {
        return \in_array('refresh_token', (array) ($this->document['grant_types_supported'] ?? []), true);
    }

    public function jwksUri(): ?string
    {
        return \is_string($this->document['jwks_uri'] ?? null) ? $this->document['jwks_uri'] : null;
    }

    public function userinfoEndpoint(): ?string
    {
        return \is_string($this->document['userinfo_endpoint'] ?? null) ? $this->document['userinfo_endpoint'] : null;
    }

    public function endSessionEndpoint(): ?string
    {
        return \is_string($this->document['end_session_endpoint'] ?? null) ? $this->document['end_session_endpoint'] : null;
    }

    /** @return list<string> the ID token signing algorithms the server announces */
    public function idTokenAlgorithms(): array
    {
        return array_values(array_map('strval', (array) ($this->document['id_token_signing_alg_values_supported'] ?? [])));
    }

    /** OpenID Connect: ID tokens, the userinfo endpoint and an end-session endpoint. */
    public function oidc(): bool
    {
        return isset($this->document['userinfo_endpoint'], $this->document['end_session_endpoint'])
            && \in_array('openid', (array) ($this->document['scopes_supported'] ?? []), true);
    }

    /** @return list<string> what an OIDC client library will miss, empty when oidc() */
    public function missingForOidc(): array
    {
        $missing = [];
        foreach (['userinfo_endpoint', 'end_session_endpoint', 'jwks_uri'] as $key) {
            if (!isset($this->document[$key])) {
                $missing[] = $key;
            }
        }
        if (!\in_array('openid', (array) ($this->document['scopes_supported'] ?? []), true)) {
            $missing[] = 'scope openid';
        }

        return $missing;
    }
}
