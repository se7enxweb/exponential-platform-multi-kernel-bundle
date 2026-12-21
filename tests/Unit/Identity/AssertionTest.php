<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Tests\Unit\Identity;

use Exponential\MultiKernel\Identity\AssertionSigner;
use Exponential\MultiKernel\Identity\AssertionVerifier;
use Exponential\MultiKernel\Identity\Base64Url;
use Exponential\MultiKernel\Identity\Identity;
use Exponential\MultiKernel\Identity\InMemoryNonceStore;
use Exponential\MultiKernel\Identity\InvalidAssertionException;
use Exponential\MultiKernel\Identity\KeyRing;
use PHPUnit\Framework\TestCase;

final class AssertionTest extends TestCase
{
    /**
     * @var int
     */
    private const NOW = 1_800_000_000;

    private static function ring(string ...$ids): KeyRing
    {
        $keys = [];
        foreach ($ids as $id) {
            $keys[$id] = str_repeat($id, 32);
        }

        return new KeyRing($keys);
    }

    private static function token(KeyRing $ring, string $aud = 'blog', string $body = 'a=1'): string
    {
        return (new AssertionSigner($ring))->sign(
            new Identity('14', 'admin', ['administrator'], 'eng', 'eng-GB'),
            $aud,
            'post',
            '/blog/wp-admin/post.php',
            $body,
            'rid-1',
            self::NOW,
        );
    }

    private static function verifier(KeyRing $ring, string $aud = 'blog'): AssertionVerifier
    {
        return new AssertionVerifier($ring, $aud, new InMemoryNonceStore(static fn (): int => self::NOW));
    }

    public function testRoundTrip(): void
    {
        $claims = self::verifier(self::ring('k1'))->verify(self::token(self::ring('k1')), 'POST', '/blog/wp-admin/post.php', 'a=1', self::NOW + 3);
        self::assertSame('14', $claims['sub']);
        self::assertSame(['administrator'], $claims['roles']);
        self::assertSame('rid-1', $claims['rid']);
        self::assertSame(self::NOW + 30, $claims['exp']);
    }

    public function testRotationAcceptsPreviousKey(): void
    {
        $token = self::token(self::ring('k1'));
        $claims = self::verifier(self::ring('k2', 'k1'))->verify($token, 'POST', '/blog/wp-admin/post.php', 'a=1', self::NOW);
        self::assertSame('admin', $claims['login']);
    }

    /** @return iterable<string, array{\Closure(string): string, string, string, string, int, string}> */
    public static function attacks(): iterable
    {
        $same = static fn (string $t): string => $t;
        yield 'expired' => [$same, 'POST', '/blog/wp-admin/post.php', 'a=1', self::NOW + 60, 'Expired'];
        yield 'other path' => [$same, 'POST', '/blog/wp-admin/users.php', 'a=1', self::NOW, 'different request'];
        yield 'other method' => [$same, 'GET', '/blog/wp-admin/post.php', 'a=1', self::NOW, 'different request'];
        yield 'tampered body' => [$same, 'POST', '/blog/wp-admin/post.php', 'a=2', self::NOW, 'different request'];
        yield 'tampered claims' => [static function (string $t): string {
            [$h, $c, $s] = explode('.', $t);
            $claims = json_decode(Base64Url::decode($c), true);
            $claims['roles'] = ['administrator', 'super'];

            return $h . '.' . Base64Url::encode((string) json_encode($claims)) . '.' . $s;
        }, 'POST', '/blog/wp-admin/post.php', 'a=1', self::NOW, 'Bad signature'];
        yield 'alg none' => [static function (string $t): string {
            [, $c] = explode('.', $t);

            return Base64Url::encode('{"alg":"none","typ":"exp-mkb-identity+jwt","kid":"k1"}') . '.' . $c . '.';
        }, 'POST', '/blog/wp-admin/post.php', 'a=1', self::NOW, 'Unsupported'];
        yield 'garbage' => [static fn (): string => 'x.y', 'POST', '/', '', self::NOW, 'Malformed'];
    }

    /**
     * @param \Closure(string): string $mutate
     *
     * @dataProvider attacks
     */
    public function testRefusals(\Closure $mutate, string $method, string $path, string $body, int $now, string $message): void
    {
        $this->expectException(InvalidAssertionException::class);
        $this->expectExceptionMessage($message);
        self::verifier(self::ring('k1'))->verify($mutate(self::token(self::ring('k1'))), $method, $path, $body, $now);
    }

    public function testWrongKeyAndAudience(): void
    {
        $token = self::token(self::ring('k1'));
        try {
            self::verifier(self::ring('k9'))->verify($token, 'POST', '/blog/wp-admin/post.php', 'a=1', self::NOW);
            self::fail('unknown key accepted');
        } catch (InvalidAssertionException $e) {
            self::assertSame('Unknown key id.', $e->getMessage());
        }
        $other = new KeyRing(['k1' => str_repeat('z', 32)]);
        try {
            self::verifier($other)->verify($token, 'POST', '/blog/wp-admin/post.php', 'a=1', self::NOW);
            self::fail('wrong secret accepted');
        } catch (InvalidAssertionException $e) {
            self::assertSame('Bad signature.', $e->getMessage());
        }
        $this->expectExceptionMessage('Wrong audience');
        self::verifier(self::ring('k1'), 'shop')->verify($token, 'POST', '/blog/wp-admin/post.php', 'a=1', self::NOW);
    }

    public function testReplayIsRefused(): void
    {
        $token = self::token(self::ring('k1'));
        $verifier = self::verifier(self::ring('k1'));
        $verifier->verify($token, 'POST', '/blog/wp-admin/post.php', 'a=1', self::NOW);
        $this->expectExceptionMessage('Replayed');
        $verifier->verify($token, 'POST', '/blog/wp-admin/post.php', 'a=1', self::NOW);
    }

    public function testKeyRingRules(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new KeyRing(['k1' => 'short']);
    }

    public function testTtlLimit(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new AssertionSigner(self::ring('k1'), 120);
    }
}
