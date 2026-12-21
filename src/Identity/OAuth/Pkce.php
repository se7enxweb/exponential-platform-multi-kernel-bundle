<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Identity\OAuth;

/**
 * RFC 7636 (PKCE) with S256 only, as Exponential's OAuth server requires for public clients
 * (MKB-R16). PHP 7.4 syntax: every branch.
 */
final class Pkce
{
    /** A code verifier: 32 random bytes, base64url without padding (43 characters). */
    public static function verifier(): string
    {
        return self::base64url(random_bytes(32));
    }

    public static function challenge(string $verifier): string
    {
        if (!preg_match('/^[A-Za-z0-9\-._~]{43,128}$/', $verifier)) {
            throw new \InvalidArgumentException('A code verifier has 43 to 128 characters of A-Z a-z 0-9 - . _ ~ (RFC 7636, 4.1).');
        }

        return self::base64url(hash('sha256', $verifier, true));
    }

    public static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
