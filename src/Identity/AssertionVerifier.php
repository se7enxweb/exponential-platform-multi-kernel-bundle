<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Identity;

/**
 * Verifies an identity assertion the way a companion must: algorithm, key id, signature,
 * audience, lifetime, request binding and nonce replay. Every failure is a refusal; there is no
 * "best effort" path that would let an unsigned or replayed identity through.
 */
final class AssertionVerifier
{
    /**
     * @readonly
     */
    private KeyRing $keys;
    /**
     * @readonly
     */
    private string $audience;
    /**
     * @readonly
     */
    private NonceStore $nonces;
    /**
     * @readonly
     */
    private int $leeway = 5;

    public function __construct(KeyRing $keys, string $audience, NonceStore $nonces, int $leeway = 5)
    {
        $this->keys = $keys;
        $this->audience = $audience;
        $this->nonces = $nonces;
        $this->leeway = $leeway;
    }

    /** @return array<string, mixed> the verified claims */
    public function verify(string $token, string $method, string $path, string $body, ?int $now = null): array
    {
        $now ??= time();
        $parts = explode('.', $token);
        if (3 !== \count($parts)) {
            throw new InvalidAssertionException('Malformed assertion.');
        }
        [$h, $c, $s] = $parts;
        $header = json_decode(Base64Url::decode($h), true);
        if (!\is_array($header) || ($header['alg'] ?? null) !== 'HS256' || ($header['typ'] ?? null) !== AssertionSigner::TYPE) {
            throw new InvalidAssertionException('Unsupported assertion header.');
        }
        $key = $this->keys->get((string) ($header['kid'] ?? ''));
        if (null === $key) {
            throw new InvalidAssertionException('Unknown key id.');
        }
        if (!hash_equals(hash_hmac('sha256', $h . '.' . $c, $key, true), Base64Url::decode($s))) {
            throw new InvalidAssertionException('Bad signature.');
        }
        $claims = json_decode(Base64Url::decode($c), true);
        if (!\is_array($claims)) {
            throw new InvalidAssertionException('Malformed claims.');
        }
        if (($claims['aud'] ?? null) !== $this->audience) {
            throw new InvalidAssertionException('Wrong audience.');
        }
        $iat = (int) ($claims['iat'] ?? 0);
        $exp = (int) ($claims['exp'] ?? 0);
        if ($exp - $iat > AssertionSigner::MAX_TTL || $iat > $now + $this->leeway) {
            throw new InvalidAssertionException('Lifetime out of bounds.');
        }
        if ($exp < $now - $this->leeway) {
            throw new InvalidAssertionException('Expired.');
        }
        $req = $claims['req'] ?? [];
        if (($req['m'] ?? null) !== strtoupper($method) || ($req['p'] ?? null) !== $path
            || !hash_equals((string) ($req['bh'] ?? ''), Base64Url::encode(hash('sha256', $body, true)))) {
            throw new InvalidAssertionException('The assertion is bound to a different request.');
        }
        $nonce = (string) ($claims['nonce'] ?? '');
        if ('' === $nonce || !$this->nonces->remember($nonce, $exp + $this->leeway)) {
            throw new InvalidAssertionException('Replayed assertion.');
        }

        return $claims;
    }
}
