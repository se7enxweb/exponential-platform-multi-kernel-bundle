<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Tests\Unit\Proxy;

use Exponential\MultiKernel\Proxy\Header\ForwardedHeaders;
use Exponential\MultiKernel\Proxy\Header\IpRange;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** MKB-R12: spoofed client values never reach an upstream in the default mode. */
final class ForwardedHeadersTest extends TestCase
{
    /**
     * @var mixed[]
     */
    private const SPOOF = [
        'X-Forwarded-For' => ['6.6.6.6'],
        'X-Forwarded-Proto' => ['http'],
        'X-Forwarded-Host' => ['evil.example'],
        'X-Forwarded-Port' => ['81'],
        'Forwarded' => ['for=6.6.6.6;proto=http'],
        'X-Exp-Kernel-Identity' => ['forged'],
        'X-Exp-Siteaccess' => ['admin'],
        'X-Request-Id' => ['client-chosen'],
        'X-Correlation-Id' => ['client-chosen'],
        'X-Real-IP' => ['6.6.6.6'],
        'Connection' => ['keep-alive, X-Custom-Hop'],
        'X-Custom-Hop' => ['dropped'],
        'Transfer-Encoding' => ['chunked'],
        'Accept-Language' => ['de'],
        'Host' => ['evil.example'],
    ];

    public function testStripSetDropsEverySpoofedValue(): void
    {
        $h = (new ForwardedHeaders())->build(self::SPOOF, '203.0.113.9', 'https', 'www.example.com', 443, 'rid-1', 'eng');
        self::assertSame('203.0.113.9', $h['x-forwarded-for']);
        self::assertSame('https', $h['x-forwarded-proto']);
        self::assertSame('www.example.com', $h['x-forwarded-host']);
        self::assertSame('443', $h['x-forwarded-port']);
        self::assertSame('rid-1', $h['x-request-id']);
        self::assertSame('eng', $h['x-exp-siteaccess']);
        self::assertSame('de', $h['accept-language']);
        foreach (['forwarded', 'x-exp-kernel-identity', 'x-correlation-id', 'x-real-ip', 'connection', 'x-custom-hop', 'transfer-encoding', 'host'] as $gone) {
            self::assertArrayNotHasKey($gone, $h, $gone);
        }
        self::assertStringNotContainsString('6.6.6.6', implode(' ', $h));
        self::assertStringNotContainsString('evil.example', implode(' ', $h));
    }

    public function testAppendKeepsChainOnlyFromTrustedHop(): void
    {
        $headers = ['X-Forwarded-For' => ['198.51.100.7']];
        $trusted = new ForwardedHeaders(ForwardedHeaders::MODE_APPEND, ['192.0.2.0/24']);
        self::assertSame('198.51.100.7, 192.0.2.3', $trusted->build($headers, '192.0.2.3', 'https', 'h', 443, 'r')['x-forwarded-for']);
        self::assertSame('203.0.113.9', $trusted->build($headers, '203.0.113.9', 'https', 'h', 443, 'r')['x-forwarded-for']);
    }

    public function testRfc7239Mode(): void
    {
        $h = (new ForwardedHeaders(ForwardedHeaders::MODE_RFC7239))->build(self::SPOOF, '2001:db8:cafe::17', 'https', 'www.example.com', 8443, 'r');
        self::assertSame('for="[2001:db8:cafe::17]";proto=https;host="www.example.com:8443"', $h['forwarded']);
        self::assertArrayNotHasKey('x-forwarded-for', $h);
    }

    /** @return iterable<string, array{string, list<array<string, string>>}> */
    public static function rfcExamples(): iterable
    {
        // The examples of RFC 7239, sections 4 and 7.
        yield 'quoted ipv6' => ['for="_gazonk"', [['for' => '_gazonk']]];
        yield 'case' => ['For="[2001:db8:cafe::17]:4711"', [['for' => '[2001:db8:cafe::17]:4711']]];
        yield 'params' => ['for=192.0.2.60;proto=http;by=203.0.113.43', [['for' => '192.0.2.60', 'proto' => 'http', 'by' => '203.0.113.43']]];
        yield 'two hops' => ['for=192.0.2.43, for=198.51.100.17', [['for' => '192.0.2.43'], ['for' => '198.51.100.17']]];
        yield 'quoted comma' => ['for="a,b";proto=https, for=c', [['for' => 'a,b', 'proto' => 'https'], ['for' => 'c']]];
    }

    /**
     * @param list<array<string, string>> $expected
     *
     * @dataProvider rfcExamples
     */
    public function testParseForwarded(string $value, array $expected): void
    {
        self::assertSame($expected, ForwardedHeaders::parseForwarded($value));
    }

    public function testIpRanges(): void
    {
        self::assertTrue(IpRange::contains('192.0.2.0/24', '192.0.2.5'));
        self::assertFalse(IpRange::contains('192.0.2.0/24', '192.0.3.5'));
        self::assertTrue(IpRange::contains('127.0.0.1', '127.0.0.1'));
        self::assertTrue(IpRange::contains('2001:db8::/32', '2001:db8:cafe::17'));
        self::assertFalse(IpRange::contains('2001:db8::/32', '2001:db9::1'));
        self::assertFalse(IpRange::contains('10.0.0.0/8', '::1'));
        self::assertTrue(IpRange::contains('10.0.0.0/9', '10.127.0.1'));
        self::assertFalse(IpRange::contains('10.0.0.0/9', '10.128.0.1'));
        self::assertFalse(IpRange::contains('garbage', '10.0.0.1'));
    }
}
