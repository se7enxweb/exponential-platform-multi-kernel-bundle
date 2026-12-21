<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Proxy\Header;

/** IPv4 and IPv6 address and CIDR matching. */
final class IpRange
{
    public static function contains(string $range, string $address): bool
    {
        $address = trim($address, '[]');
        $bits = null;
        if (false !== strpos($range, '/')) {
            [$range, $b] = explode('/', $range, 2);
            $bits = (int) $b;
        }
        $net = @inet_pton(trim($range, '[]'));
        $ip = @inet_pton($address);
        if (false === $net || false === $ip || \strlen($net) !== \strlen($ip)) {
            return false;
        }
        $bits ??= \strlen($net) * 8;
        if ($bits < 0 || $bits > \strlen($net) * 8) {
            return false;
        }
        $bytes = intdiv($bits, 8);
        if (0 !== strncmp($net, $ip, $bytes)) {
            return false;
        }
        $rest = $bits % 8;
        if (0 === $rest) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (\ord($net[$bytes]) & $mask) === (\ord($ip[$bytes]) & $mask);
    }
}
