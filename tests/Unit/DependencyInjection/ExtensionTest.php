<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Tests\Unit\DependencyInjection;

use Exponential\MultiKernel\DependencyInjection\ExponentialMultiKernelExtension;
use Exponential\MultiKernel\EventListener\MultiKernelRequestListener;
use Exponential\MultiKernel\Kernel\InstanceRegistry;
use Exponential\MultiKernel\Kernel\KernelMode;
use Exponential\MultiKernel\Proxy\ProxyKernel;
use Exponential\MultiKernel\Routing\InvalidRouteTableException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class ExtensionTest extends TestCase
{
    /** @param array<string, mixed> $config */
    private static function container(array $config): ContainerBuilder
    {
        $c = new ContainerBuilder();
        $c->setParameter('kernel.project_dir', sys_get_temp_dir());
        (new ExponentialMultiKernelExtension())->load([$config], $c);
        foreach ($c->getDefinitions() as $id => $definition) {
            $definition->setPublic(true);
        }
        $c->compile();

        return $c;
    }

    public function testCompilesAndBuildsProxyInstanceLazily(): void
    {
        $c = self::container([
            'instances' => [
                'blog' => [
                    'kernel' => 'wordpress',
                    'mode' => 'proxy',
                    'public_base_url' => 'https://www.example.com/blog',
                    'transport' => ['address' => 'unix:///run/php-fpm/exp-mk-blog.sock', 'script_filename' => '/srv/wp/index.php'],
                    'identity' => ['keys' => ['k1' => base64_encode(str_repeat('k', 32))]],
                ],
            ],
            'routes' => ['blog' => ['upstream' => 'blog', 'path' => '/blog']],
        ]);
        $registry = $c->get(InstanceRegistry::class);
        self::assertInstanceOf(InstanceRegistry::class, $registry);
        self::assertSame(['blog'], $registry->names());
        self::assertFalse($registry->isBooted('blog'), 'nothing boots on container boot');
        $blog = $registry->get('blog');
        self::assertInstanceOf(ProxyKernel::class, $blog);
        self::assertSame(KernelMode::Proxy, $blog->getMode());
        self::assertTrue($c->has(MultiKernelRequestListener::class));
        self::assertTrue($c->has('Exponential\\MultiKernel\\Console\\RouteMatchCommand'));
    }

    public function testDashedNamesAreKept(): void
    {
        $c = self::container([
            'instances' => ['blog-proxy' => ['kernel' => 'generic', 'mode' => 'proxy', 'identity' => ['mode' => 'none'], 'transport' => ['address' => 'tcp://127.0.0.1:9000', 'script_filename' => '/srv/x/index.php']]],
            'routes' => ['blog-proxy' => ['upstream' => 'blog-proxy', 'path' => '/p']],
        ]);
        self::assertSame(['blog-proxy'], $c->get(InstanceRegistry::class)->names());
    }

    public function testABrokenSecretFailsOnlyItsInstance(): void
    {
        $_SERVER['MKB_TEST_BROKEN_KEYS'] = '{not json';
        $_SERVER['MKB_TEST_GOOD_KEYS'] = json_encode(['k1' => base64_encode(str_repeat('g', 32))]);
        $proxy = static fn (string $env): array => [
            'kernel' => 'generic',
            'mode' => 'proxy',
            'transport' => ['address' => 'tcp://127.0.0.1:9000', 'script_filename' => '/srv/x/index.php'],
            'identity' => ['keys' => '%env(json:' . $env . ')%'],
        ];
        // A dumped container, as in production: env references resolve when a service is built.
        $builder = self::container(['instances' => ['broken' => $proxy('MKB_TEST_BROKEN_KEYS'), 'good' => $proxy('MKB_TEST_GOOD_KEYS')]]);
        $class = 'MkbDumpedContainer' . bin2hex(random_bytes(4));
        eval('?>' . (new \Symfony\Component\DependencyInjection\Dumper\PhpDumper($builder))->dump(['class' => $class]));
        $registry = (new $class())->get(InstanceRegistry::class);
        self::assertInstanceOf(ProxyKernel::class, $registry->get('good'));
        try {
            $registry->get('broken');
            self::fail('the broken instance booted');
        } catch (\Throwable $e) {
            self::assertStringContainsString('MKB_TEST_BROKEN_KEYS', $e->getMessage());
        }
        unset($_SERVER['MKB_TEST_BROKEN_KEYS'], $_SERVER['MKB_TEST_GOOD_KEYS']);
    }

    public function testInvalidRouteRefusesToLoadAndNamesIt(): void
    {
        $this->expectException(InvalidRouteTableException::class);
        $this->expectExceptionMessage('Route "broken"');
        self::container(['routes' => ['broken' => ['upstream' => 'nowhere', 'path' => '/x']]]);
    }

    public function testSchemaErrorNamesThePath(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('exponential_multi_kernel.routes.blog.routing');
        self::container(['routes' => ['blog' => ['upstream' => 'legacy', 'path' => '/x', 'routing' => 'sideways']]]);
    }

    public function testExtendedVersionsAreOffByDefaultAndOnlyPreparedOnesAreAccepted(): void
    {
        self::assertSame([], self::container([])->getParameter('exponential_multi_kernel.extended_versions'));
        self::assertSame(['wordpress:7'], self::container(['extended_versions' => ['wordpress:7']])->getParameter('exponential_multi_kernel.extended_versions'));
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('is not a prepared kernel version');
        self::container(['extended_versions' => ['wordpress:8']]);
    }
}
