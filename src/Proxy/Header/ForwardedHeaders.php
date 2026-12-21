<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Proxy\Header;

/**
 * Builds the headers an upstream may believe (decision 48, MKB-R12).
 *
 * - strip-set (default): every client X-Forwarded-*, Forwarded, X-Exp-*, X-Request-Id and
 *   X-Correlation-Id is dropped, then the canonical values are set from what the platform knows.
 * - append: like strip-set, except that when the hop that reached the platform is a trusted proxy
 *   the existing X-Forwarded-For chain is kept and the client is appended.
 * - rfc7239: strip, then send one `Forwarded` header plus the X-Exp-* headers.
 */
final class ForwardedHeaders
{
    /**
     * @readonly
     */
    private string $mode = self::MODE_STRIP_SET;
    /**
     * @var list<string>
     *
     * @readonly
     */
    private array $trustedProxies = [];
    /**
     * @var string
     */
    public const MODE_STRIP_SET = 'strip-set';
    /**
     * @var string
     */
    public const MODE_APPEND = 'append';
    /**
     * @var string
     */
    public const MODE_RFC7239 = 'rfc7239';

    /**
     * Prefixes and names a client may never set on its own.
     *
     * @var mixed[]
     */
    private const STRIPPED_PREFIXES = ['x-forwarded-', 'x-exp-'];
    /**
     * @var mixed[]
     */
    private const STRIPPED_NAMES = ['forwarded', 'x-request-id', 'x-correlation-id', 'x-real-ip', 'client-ip', 'true-client-ip'];

    /**
     * Hop-by-hop headers (RFC 9110 7.6.1) are never forwarded either way.
     *
     * @var mixed[]
     */
    public const HOP_BY_HOP = ['connection', 'keep-alive', 'proxy-connection', 'te', 'trailer', 'transfer-encoding', 'upgrade', 'proxy-authorization', 'proxy-authenticate'];

    /** @param list<string> $trustedProxies IPs or CIDR ranges (IPv4 and IPv6) */
    public function __construct(
        string $mode = self::MODE_STRIP_SET,
        array $trustedProxies = []
    ) {
        $this->mode = $mode;
        $this->trustedProxies = $trustedProxies;
        if (!\in_array($mode, [self::MODE_STRIP_SET, self::MODE_APPEND, self::MODE_RFC7239], true)) {
            throw new \InvalidArgumentException(sprintf('Forwarded mode must be strip-set, append or rfc7239, not "%s".', $mode));
        }
    }

    /**
     * @param array<array-key, list<string|null>|string> $clientHeaders the request headers as received
     * @param string                                     $remoteAddr    the address of the hop that reached the platform
     *
     * @return array<string, string> the headers to send upstream (lower-case names)
     */
    public function build(
        array $clientHeaders,
        string $remoteAddr,
        string $scheme,
        string $host,
        int $port,
        string $correlationId,
        ?string $siteaccess = null
    ): array {
        $out = [];
        $connectionTokens = [];
        foreach ($clientHeaders as $name => $values) {
            if ('connection' === strtolower((string) $name)) {
                foreach ((array) $values as $v) {
                    foreach (explode(',', (string) $v) as $token) {
                        $connectionTokens[] = strtolower(trim($token));
                    }
                }
            }
        }
        foreach ($clientHeaders as $name => $values) {
            $lower = strtolower((string) $name);
            if (self::isStripped($lower) || \in_array($lower, self::HOP_BY_HOP, true) || \in_array($lower, $connectionTokens, true)) {
                continue;
            }
            if ('host' === $lower || 'content-length' === $lower) {
                continue;
            }
            $out[$lower] = implode(', ', (array) $values);
        }

        $forwardedFor = $remoteAddr;
        if (self::MODE_APPEND === $this->mode && $this->isTrusted($remoteAddr)) {
            $existing = self::headerValue($clientHeaders, 'x-forwarded-for');
            if (null !== $existing && '' !== trim($existing)) {
                $forwardedFor = trim($existing) . ', ' . $remoteAddr;
            }
        }

        if (self::MODE_RFC7239 === $this->mode) {
            $out['forwarded'] = sprintf(
                'for=%s;proto=%s;host=%s',
                self::quoteNode($remoteAddr),
                $scheme,
                self::quoteValue($host . (self::isDefaultPort($scheme, $port) ? '' : ':' . $port)),
            );
        } else {
            $out['x-forwarded-for'] = $forwardedFor;
            $out['x-forwarded-proto'] = $scheme;
            $out['x-forwarded-host'] = $host;
            $out['x-forwarded-port'] = (string) $port;
        }

        $out['x-request-id'] = $correlationId;
        if (null !== $siteaccess) {
            $out['x-exp-siteaccess'] = $siteaccess;
        }

        return $out;
    }

    public function isTrusted(string $address): bool
    {
        foreach ($this->trustedProxies as $range) {
            if (IpRange::contains($range, $address)) {
                return true;
            }
        }

        return false;
    }

    public static function isStripped(string $lowerName): bool
    {
        if (\in_array($lowerName, self::STRIPPED_NAMES, true)) {
            return true;
        }
        foreach (self::STRIPPED_PREFIXES as $prefix) {
            if (0 === strncmp($lowerName, $prefix, strlen($prefix))) {
                return true;
            }
        }

        return false;
    }

    /** @param array<array-key, list<string|null>|string> $headers */
    private static function headerValue(array $headers, string $lowerName): ?string
    {
        foreach ($headers as $name => $values) {
            if (strtolower((string) $name) === $lowerName) {
                return implode(', ', (array) $values);
            }
        }

        return null;
    }

    /** RFC 7239 section 6: IPv6 nodes are bracketed and quoted. */
    private static function quoteNode(string $address): string
    {
        return false !== strpos($address, ':') ? '"[' . $address . ']"' : $address;
    }

    private static function quoteValue(string $value): string
    {
        return preg_match('/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/', $value) ? $value : '"' . addcslashes($value, '"\\') . '"';
    }

    private static function isDefaultPort(string $scheme, int $port): bool
    {
        return ('https' === $scheme && 443 === $port) || ('http' === $scheme && 80 === $port);
    }

    /**
     * Parses a `Forwarded` header (RFC 7239 section 4) into one array of parameters per hop.
     *
     * @return list<array<string, string>>
     */
    public static function parseForwarded(string $value): array
    {
        $hops = [];
        $length = \strlen($value);
        $i = 0;
        $current = [];
        while ($i < $length) {
            while ($i < $length && (' ' === $value[$i] || "\t" === $value[$i])) {
                ++$i;
            }
            $eq = strpos($value, '=', $i);
            if (false === $eq) {
                break;
            }
            $name = strtolower(trim((string) substr($value, $i, $eq - $i)));
            $i = $eq + 1;
            if ($i < $length && '"' === $value[$i]) {
                ++$i;
                $v = '';
                while ($i < $length && '"' !== $value[$i]) {
                    if ('\\' === $value[$i] && $i + 1 < $length) {
                        ++$i;
                    }
                    $v .= $value[$i];
                    ++$i;
                }
                ++$i;
            } else {
                $start = $i;
                while ($i < $length && !\in_array($value[$i], [';', ','], true)) {
                    ++$i;
                }
                $v = trim((string) substr($value, $start, $i - $start));
            }
            $current[$name] = $v;
            while ($i < $length && (' ' === $value[$i] || "\t" === $value[$i])) {
                ++$i;
            }
            if ($i < $length && ',' === $value[$i]) {
                $hops[] = $current;
                $current = [];
            }
            ++$i;
        }
        if ([] !== $current) {
            $hops[] = $current;
        }

        return $hops;
    }
}
