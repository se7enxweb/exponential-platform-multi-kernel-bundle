<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Tests\Unit\Profile;

use Exponential\MultiKernel\Conformance\ConformanceRunner;
use Exponential\MultiKernel\Identity\AssertionSigner;
use Exponential\MultiKernel\Identity\KeyRing;
use Exponential\MultiKernel\Profile\InvalidProfileException;
use Exponential\MultiKernel\Profile\ProfileLoader;
use Exponential\MultiKernel\Proxy\CircuitBreaker;
use Exponential\MultiKernel\Proxy\Header\ForwardedHeaders;
use Exponential\MultiKernel\Proxy\ProxyKernel;
use Exponential\MultiKernel\Proxy\ProxyRequestInfo;
use Exponential\MultiKernel\Proxy\ResponseMapper;
use Exponential\MultiKernel\Proxy\TransportInterface;
use Exponential\MultiKernel\Proxy\UpstreamException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class ProfileTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../../Fixtures/profile/profile.yaml';

    public function testLoadAndLifecycle(): void
    {
        $p = (new ProfileLoader())->load(self::FIXTURE);
        self::assertSame('wordpress', $p->kernel());
        self::assertSame('supported', $p->lifecycle('6.9.12'));
        self::assertSame('supported', $p->lifecycle('^6.0'));
        self::assertSame('removed', $p->lifecycle('5'));
        self::assertSame('unknown', $p->lifecycle('7.0'));
        $any = new \Exponential\MultiKernel\Profile\Profile(['versions' => ['*' => 'supported']] + $p->data(), 'x');
        self::assertSame('supported', $any->lifecycle('3.1'), 'a "*" row covers any version');
        self::assertCount(2, $p->probes());
        self::assertSame(500, $p->p95());
        self::assertSame('pass', $p->lastConformance()['result']);
        self::assertSame(ConformanceRunner::MISSING_PATH, $p->missingPath());
    }

    public function testMissingPathCanBeNamedByTheProfile(): void
    {
        $p = (new ProfileLoader())->load(self::FIXTURE);
        $data = $p->data();
        $data['conformance']['missing_path'] = '/gone/';
        self::assertSame([], ProfileLoader::validate($data));
        $slashed = new \Exponential\MultiKernel\Profile\Profile($data, 'x');
        self::assertSame('/gone/', $slashed->missingPath());
        $seen = [];
        $kernel = self::kernel(static function (string $path) use (&$seen): array {
            $seen[] = $path;

            return '/blog/gone/' === $path ? ['status' => 404, 'headers' => [], 'body' => ''] : ['status' => 200, 'headers' => [], 'body' => '<html>'];
        });
        (new ConformanceRunner())->run($kernel, $slashed, 'https://www.example.com/blog', 1);
        self::assertContains('/blog/gone/', $seen);
        $data['conformance']['missing_path'] = 'gone';
        self::assertContains('conformance.missing_path must start with /', ProfileLoader::validate($data));
    }

    public function testTheSchemaFileAndTheValidatorAgree(): void
    {
        $schema = json_decode((string) file_get_contents(__DIR__ . '/../../../src/Resources/profile/profile.schema.json'), true);
        $validatorKeys = ['schema', 'name', 'kernel', 'description', 'upstream', 'versions', 'transport', 'identity', 'companion', 'cookies', 'cache_tag_header', 'asset_prefixes', 'conformance', 'last_conformance'];
        $schemaKeys = array_keys($schema['properties']);
        sort($validatorKeys);
        sort($schemaKeys);
        self::assertSame($schemaKeys, $validatorKeys);
    }

    public function testInvalidProfiles(): void
    {
        self::assertContains('schema must be 1', ProfileLoader::validate(['schema' => 2]));
        $errors = ProfileLoader::validate(['schema' => 1, 'name' => 'X', 'kernel' => 'x', 'versions' => ['6' => 'maybe'], 'transport' => ['type' => 'ftp'], 'conformance' => ['probes' => [['name' => 'a', 'path' => 'nope', 'expect' => []]]], 'colour' => 'red']);
        foreach (['unknown key "colour"', 'name must be a lower-case name', 'versions.6 must be supported, deprecated or removed', 'transport.type must be fastcgi or http', 'conformance.probes.0 needs name, a path starting with / and expect'] as $message) {
            self::assertContains($message, $errors);
        }
        $this->expectException(InvalidProfileException::class);
        (new ProfileLoader())->load(__DIR__ . '/nope.yaml');
    }

    public function testInstalledProfilePackages(): void
    {
        $dir = sys_get_temp_dir() . '/mkb-prof-' . bin2hex(random_bytes(4));
        $fs = new Filesystem();
        $fs->copy(self::FIXTURE, $dir . '/vendor/se7enxweb/exponential-platform-multi-kernel-profile-wordpress/profile.yaml');
        $fs->dumpFile($dir . '/vendor/composer/installed.json', (string) json_encode(['packages' => [
            ['name' => 'se7enxweb/exponential-platform-multi-kernel-profile-wordpress', 'type' => 'exponential-mkb-profile'],
            ['name' => 'some/library', 'type' => 'library'],
        ]]));
        self::assertSame(['wordpress'], array_keys((new ProfileLoader())->installed($dir)));
        $fs->remove($dir);
    }

    private static function kernel(callable $answer): ProxyKernel
    {
        $transport = new class($answer) implements TransportInterface {
            /** @var callable */
            private $answer;

            public function __construct(callable $answer)
            {
                $this->answer = $answer;
            }

            public function send(string $method, string $path, string $query, array $headers, string $body, ProxyRequestInfo $info): array
            {
                return ($this->answer)($path);
            }
        };

        return new ProxyKernel('blog', 'wordpress', $transport, new ForwardedHeaders(), new ResponseMapper('blog', 'https://www.example.com/blog', ['http://wp.internal']), new CircuitBreaker(), new AssertionSigner(new KeyRing(['k' => str_repeat('k', 32)])));
    }

    public function testConformancePassesForAWellBehavedUpstream(): void
    {
        $kernel = self::kernel(static function (string $path): array {
            if ('/blog/' === $path) {
                return ['status' => 200, 'headers' => ['set-cookie' => ['wp=1; path=/']], 'body' => '<html>blog</html>'];
            }
            if ('/blog/feed/' === $path) {
                return ['status' => 301, 'headers' => ['location' => ['http://wp.internal/feed']], 'body' => ''];
            }

            return ['status' => 404, 'headers' => [], 'body' => 'not found'];
        });
        $report = (new ConformanceRunner())->run($kernel, (new ProfileLoader())->load(self::FIXTURE), 'https://www.example.com/blog', 5);
        self::assertSame('pass', $report['result'], json_encode(array_filter($report['checks'], static function (array $c): bool {
            return !$c['ok'];
        })));
        self::assertNotNull($report['p95_ms']);
    }

    public function testConformanceFailsOnFiveHundredsAndDownUpstreams(): void
    {
        $broken = self::kernel(static function (string $path): array {
            return ['status' => '/blog/' === $path ? 200 : 500, 'headers' => [], 'body' => 'no html here'];
        });
        $report = (new ConformanceRunner())->run($broken, (new ProfileLoader())->load(self::FIXTURE), 'https://www.example.com/blog', 1);
        $failed = array_column(array_filter($report['checks'], static function (array $c): bool {
            return !$c['ok'];
        }), 'check');
        self::assertSame('fail', $report['result']);
        self::assertContains('front page', $failed, 'body lacks <html');
        self::assertContains('missing page stays a 404', $failed);

        $down = self::kernel(static function (): array {
            throw new UpstreamException('refused', UpstreamException::CONNECT);
        });
        $report = (new ConformanceRunner())->run($down, (new ProfileLoader())->load(self::FIXTURE), 'https://www.example.com/blog', 1);
        self::assertStringStartsWith('upstream failed: connect', $report['checks'][0]['detail']);
    }

    public function testCsrfProbeAcceptsTheTokenAndRefusesItsAbsence(): void
    {
        $upstream = new class implements \Exponential\MultiKernel\Kernel\ForeignKernelInterface {
            public bool $stripTokens = false;

            public function getName(): string
            {
                return 'portal';
            }

            public function getKernelType(): string
            {
                return 'joomla';
            }

            public function getMode(): string
            {
                return \Exponential\MultiKernel\Kernel\KernelMode::Proxy;
            }

            /**
             * @return mixed
             */
            public function runInside(callable $callback)
            {
                return $callback();
            }

            public function matches(\Symfony\Component\HttpFoundation\Request $request): bool
            {
                return true;
            }

            public function reset(): void
            {
            }

            public function handle(\Symfony\Component\HttpFoundation\Request $request): \Symfony\Component\HttpFoundation\Response
            {
                $path = $request->getPathInfo();
                if ('/login' === $path) {
                    $r = new \Symfony\Component\HttpFoundation\Response('<form><input type="hidden" name="0123456789abcdef0123456789abcdef" value="1"></form>');
                    $r->headers->setCookie(\Symfony\Component\HttpFoundation\Cookie::create('sess', 'abc'));

                    return $r;
                }
                if ('/task' === $path) {
                    $ok = 'abc' === $request->cookies->get('sess') && '1' === $request->request->get('0123456789abcdef0123456789abcdef') && !$this->stripTokens;

                    return new \Symfony\Component\HttpFoundation\Response('', 303, ['location' => $ok ? '/done?ok' : '/done?bad']);
                }

                return new \Symfony\Component\HttpFoundation\Response(false !== strpos((string) $request->server->get('QUERY_STRING'), 'ok') ? 'Wrong password' : 'invalid security token');
            }
        };
        $data = (new ProfileLoader())->load(self::FIXTURE)->data();
        $data['conformance']['csrf'] = [
            'form' => '/login', 'action' => '/task', 'token' => '<input type="hidden" name="([a-f0-9]{32})" value="1"', 'fields' => ['username' => 'x'], 'follow' => true,
            'with_token' => ['status' => [200], 'body_lacks' => 'invalid security token'],
            'without_token' => ['status' => [200], 'body_contains' => 'invalid security token'],
        ];
        self::assertSame([], ProfileLoader::validate($data));
        $profile = new \Exponential\MultiKernel\Profile\Profile($data, 'x');
        $checks = array_column((new ConformanceRunner())->run($upstream, $profile, 'https://www.example.com', 1)['checks'], 'ok', 'check');
        self::assertTrue($checks['csrf: form posted with its token is accepted']);
        self::assertTrue($checks['csrf: form posted without its token is refused']);

        $upstream->stripTokens = true;
        $checks = array_column((new ConformanceRunner())->run($upstream, $profile, 'https://www.example.com', 1)['checks'], 'ok', 'check');
        self::assertFalse($checks['csrf: form posted with its token is accepted'], 'a path that loses the token fails the check');
    }
}
