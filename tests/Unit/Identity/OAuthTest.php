<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Tests\Unit\Identity;

use Exponential\MultiKernel\Add\AddRefusedException;
use Exponential\MultiKernel\Add\StepRunner;
use Exponential\MultiKernel\Identity\OAuth\ClientRegistration;
use Exponential\MultiKernel\Identity\OAuth\Pkce;
use Exponential\MultiKernel\Identity\OAuth\ServerMetadata;
use Exponential\MultiKernel\System\CommandRunnerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/** MKB-R16: PKCE, the server's metadata and the client registration through exp:oauth:client. */
final class OAuthTest extends TestCase
{
    /** The metadata Exponential 6.0.15 serves (server_metadata.php), trimmed. */
    private const EXPONENTIAL = [
        'issuer' => 'https://www.example.com',
        'authorization_endpoint' => 'https://www.example.com/oauth/authorize',
        'token_endpoint' => 'https://www.example.com/api/ezp/auth/v1/oauth/token',
        'response_types_supported' => ['code'],
        'grant_types_supported' => ['authorization_code', 'refresh_token'],
        'token_endpoint_auth_methods_supported' => ['client_secret_post', 'none'],
        'code_challenge_methods_supported' => ['S256'],
    ];

    public function testPkceMatchesRfc7636AppendixB(): void
    {
        self::assertSame('E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM', Pkce::challenge('dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk'));
        self::assertMatchesRegularExpression('/^[A-Za-z0-9\-_]{43}$/', Pkce::verifier());
        self::assertNotSame(Pkce::verifier(), Pkce::verifier());
        $this->expectException(\InvalidArgumentException::class);
        Pkce::challenge('too-short');
    }

    public function testExponentialMetadataServesAPublicClientButNotOidcYet(): void
    {
        $m = ServerMetadata::fromArray(self::EXPONENTIAL, 'https://www.example.com');
        self::assertSame('https://www.example.com/api/ezp/auth/v1/oauth/token', $m->tokenEndpoint());
        self::assertTrue($m->refreshTokens());
        self::assertFalse($m->oidc());
        self::assertSame(['userinfo_endpoint', 'end_session_endpoint', 'jwks_uri', 'scope openid'], $m->missingForOidc());

        $oidc = ServerMetadata::fromArray(self::EXPONENTIAL + ['userinfo_endpoint' => 'u', 'end_session_endpoint' => 'e', 'jwks_uri' => 'j', 'scopes_supported' => ['openid']]);
        self::assertTrue($oidc->oidc());
        self::assertSame([], $oidc->missingForOidc());
    }

    public function testMetadataRefusals(): void
    {
        $cases = [
            [['code_challenge_methods_supported' => ['plain']] + self::EXPONENTIAL, 'PKCE with S256'],
            [['response_types_supported' => ['token']] + self::EXPONENTIAL, 'response type "code"'],
            [array_diff_key(self::EXPONENTIAL, ['token_endpoint' => 1]), 'token_endpoint is missing'],
            [self::EXPONENTIAL, 'expected "https://evil.example"'],
        ];
        foreach ($cases as $i => [$document, $message]) {
            try {
                ServerMetadata::fromArray($document, 3 === $i ? 'https://evil.example' : null);
                self::fail($message . ' was accepted');
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function testClientRegistrationCreatesOnceAndFindsItAgain(): void
    {
        $root = sys_get_temp_dir() . '/mkb-legacy-' . bin2hex(random_bytes(4));
        (new Filesystem())->dumpFile($root . '/' . ClientRegistration::SCRIPT, '<?php');
        $runner = new class implements CommandRunnerInterface {
            /** @var list<list<string>> */
            public array $ran = [];
            public bool $exists = false;

            public function run(array $command): array
            {
                $this->ran[] = $command;
                if (\in_array('show', $command, true)) {
                    return $this->exists ? ['code' => 0, 'output' => '{"client_id": "exp-mkb-site-shop", "type": "public"}'] : ['code' => 1, 'output' => 'FAIL no such client'];
                }
                $this->exists = true;

                return ['code' => 0, 'output' => "{\n    \"client_id\": \"exp-mkb-site-shop\",\n    \"type\": \"public\"\n}\n"];
            }
        };
        $registration = new ClientRegistration($runner, '/usr/bin/php');
        try {
            self::assertSame('exp-mkb-site-shop', ClientRegistration::clientId('site', 'shop'));
            $step = $registration->step($root, 'exp-mkb-site-shop', 'shop (laravel)', ['https://www.example.com/shop/oauth/callback'], $done);
            self::assertTrue((new StepRunner())->run([$step])->ok);
            self::assertSame('created', $done);
            $create = $runner->ran[1];
            self::assertSame(['env', '-C', $root, '/usr/bin/php', ClientRegistration::SCRIPT, 'create'], \array_slice($create, 0, 6));
            self::assertContains('--public', $create);
            self::assertContains('--redirect-uri=https://www.example.com/shop/oauth/callback', $create);

            $step = $registration->step($root, 'exp-mkb-site-shop', 'shop (laravel)', ['https://www.example.com/shop/oauth/callback'], $again);
            self::assertTrue((new StepRunner())->run([$step])->ok);
            self::assertSame('existing', $again, 'a second run finds the client');
            self::assertCount(3, $runner->ran);

            $this->expectException(AddRefusedException::class);
            $this->expectExceptionMessage('needs Exponential 6.0.15 or later');
            $registration->step($root . '/nope', 'x-y-z', 'x', ['https://x/cb']);
        } finally {
            (new Filesystem())->remove($root);
        }
    }

    public function testDiscoveryPrefersOpenIdConfigurationAndFallsBackToOAuth(): void
    {
        $oidcDocument = self::EXPONENTIAL + ['userinfo_endpoint' => 'https://www.example.com/oauth/userinfo', 'end_session_endpoint' => 'https://www.example.com/oauth/logout', 'jwks_uri' => 'https://www.example.com/oauth/jwks', 'scopes_supported' => ['openid', 'profile'], 'id_token_signing_alg_values_supported' => ['RS256']];
        $http = static function (array $served): \Exponential\MultiKernel\Cache\HttpSenderInterface {
            return new class($served) implements \Exponential\MultiKernel\Cache\HttpSenderInterface {
                /**
                 * @var array<string, array<string, mixed>>
                 */
                private array $served;

                /** @param array<string, array<string, mixed>> $served */
                public function __construct(array $served)
                {
                    $this->served = $served;
                }

                public function send(string $method, string $url, array $headers = [], string $body = ''): array
                {
                    $path = (string) parse_url($url, PHP_URL_PATH);

                    return isset($this->served[$path]) ? ['status' => 200, 'body' => (string) json_encode($this->served[$path])] : ['status' => 404, 'body' => ''];
                }
            };
        };
        $today = (new \Exponential\MultiKernel\Identity\OAuth\Discovery($http(['/.well-known/oauth-authorization-server' => self::EXPONENTIAL])))->fetch('https://www.example.com');
        self::assertSame('/.well-known/oauth-authorization-server', $today['source']);
        self::assertFalse($today['metadata']->oidc());

        $later = (new \Exponential\MultiKernel\Identity\OAuth\Discovery($http(['/.well-known/openid-configuration' => $oidcDocument, '/.well-known/oauth-authorization-server' => self::EXPONENTIAL])))->fetch('https://www.example.com/');
        self::assertSame('/.well-known/openid-configuration', $later['source']);
        self::assertTrue($later['metadata']->oidc());
        self::assertSame('https://www.example.com/oauth/jwks', $later['metadata']->jwksUri());
        self::assertSame('https://www.example.com/oauth/userinfo', $later['metadata']->userinfoEndpoint());
        self::assertSame('https://www.example.com/oauth/logout', $later['metadata']->endSessionEndpoint());
        self::assertSame(['RS256'], $later['metadata']->idTokenAlgorithms());

        $this->expectException(\InvalidArgumentException::class);
        (new \Exponential\MultiKernel\Identity\OAuth\Discovery($http([])))->fetch('https://www.example.com');
    }
}
