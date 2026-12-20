<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Identity;

/**
 * Issues the signed, short-lived identity assertion (decisions 27 and 49, MKB-R15): a compact JWS
 * with HS256, bound to the instance (audience), the request (method, path, body hash) and a nonce.
 *
 * It travels in `X-Exp-Kernel-Identity`. Companions verify it with {@see AssertionVerifier}, or
 * with the same few lines of PHP in the companion when the bundle is not on their side.
 */
final class AssertionSigner
{
    public const string TYPE = 'exp-mkb-identity+jwt';
    public const int MAX_TTL = 30;

    public function __construct(
        private readonly KeyRing $keys,
        private readonly int $ttl = 30,
        private readonly string $issuer = 'exponential',
    ) {
        if ($ttl < 1 || $ttl > self::MAX_TTL) {
            throw new \InvalidArgumentException(sprintf('The assertion lifetime must be 1 to %d seconds.', self::MAX_TTL));
        }
    }

    public function sign(
        Identity $identity,
        string $audience,
        string $method,
        string $path,
        string $body,
        string $correlationId,
        ?int $now = null,
    ): string {
        $now ??= time();
        $header = ['alg' => 'HS256', 'typ' => self::TYPE, 'kid' => $this->keys->currentId()];
        $claims = [
            'iss' => $this->issuer,
            'aud' => $audience,
            'sub' => $identity->userId,
            'login' => $identity->login,
            'roles' => $identity->roles,
            'sa' => $identity->siteaccess,
            'lang' => $identity->language,
            'rid' => $correlationId,
            'iat' => $now,
            'exp' => $now + $this->ttl,
            'nonce' => Base64Url::encode(random_bytes(16)),
            'req' => [
                'm' => strtoupper($method),
                'p' => $path,
                'bh' => Base64Url::encode(hash('sha256', $body, true)),
            ],
        ];
        $signingInput = Base64Url::encode(self::json($header)) . '.' . Base64Url::encode(self::json($claims));

        return $signingInput . '.' . Base64Url::encode(hash_hmac('sha256', $signingInput, $this->keys->current(), true));
    }

    /** @param array<string, mixed> $data */
    private static function json(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
