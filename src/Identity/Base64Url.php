<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Identity;

final class Base64Url
{
    public static function encode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    public static function decode(string $data): string
    {
        if (!preg_match('/^[A-Za-z0-9_-]*$/', $data)) {
            throw new InvalidAssertionException('Not base64url.');
        }
        $decoded = base64_decode(strtr($data, '-_', '+/') . str_repeat('=', (4 - \strlen($data) % 4) % 4), true);
        if (false === $decoded) {
            throw new InvalidAssertionException('Not base64url.');
        }

        return $decoded;
    }
}
