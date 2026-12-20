<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Tests\Unit\Install;

use Exponential\MultiKernel\Install\NoFlexInstaller;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class NoFlexInstallerTest extends TestCase
{
    /** @var string */
    private $dir;

    private const KERNEL = <<<'PHP'
<?php

use Symfony\Component\HttpKernel\Kernel;

class AppKernel extends Kernel
{
    public function registerBundles()
    {
        $bundles = [
            new Symfony\Bundle\FrameworkBundle\FrameworkBundle(),
        ];

        return $bundles;
    }
}
PHP;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mkb-noflex-' . bin2hex(random_bytes(4));
        (new Filesystem())->dumpFile($this->dir . '/app/AppKernel.php', self::KERNEL);
        (new Filesystem())->dumpFile($this->dir . '/app/config/config.yml', "imports:\n    - { resource: parameters.yml }\n\nframework:\n    secret: x\n");
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    public function testRegisterIsIdempotentAndReversible(): void
    {
        $i = new NoFlexInstaller($this->dir);
        self::assertSame(['Exponential\\MultiKernel\\ExponentialMultiKernelBundle'], $i->register(['Exponential\\MultiKernel\\ExponentialMultiKernelBundle'], true));
        self::assertSame(self::KERNEL, file_get_contents($this->dir . '/app/AppKernel.php'), 'a dry run changes nothing');

        self::assertSame(['Exponential\\MultiKernel\\ExponentialMultiKernelBundle', 'Exponential\\MultiKernel\\WordPress\\ExponentialWordPressBridgeBundle'], $i->register(['Exponential\\MultiKernel\\ExponentialMultiKernelBundle', '\\Exponential\\MultiKernel\\WordPress\\ExponentialWordPressBridgeBundle']));
        $code = (string) file_get_contents($this->dir . '/app/AppKernel.php');
        self::assertStringContainsString("new \\Exponential\\MultiKernel\\ExponentialMultiKernelBundle(), // exponential-multi-kernel", $code);
        self::assertSame([], $i->register(['Exponential\\MultiKernel\\ExponentialMultiKernelBundle']), 'already there');
        self::assertCount(1, glob($this->dir . '/var/multi-kernel/backup/*/AppKernel.php') ?: []);

        self::assertSame(['Exponential\\MultiKernel\\WordPress\\ExponentialWordPressBridgeBundle'], $i->unregister(['Exponential\\MultiKernel\\WordPress\\ExponentialWordPressBridgeBundle']));
        self::assertSame(['Exponential\\MultiKernel\\ExponentialMultiKernelBundle'], $i->unregister());
        self::assertSame(self::KERNEL, file_get_contents($this->dir . '/app/AppKernel.php'), 'back to the original, byte for byte');
    }

    public function testArraySyntaxAndALintFailureRestores(): void
    {
        file_put_contents($this->dir . '/app/AppKernel.php', str_replace(['$bundles = [', '];'], ['$bundles = array(', ');'], self::KERNEL));
        $before = file_get_contents($this->dir . '/app/AppKernel.php');
        $failingLint = new NoFlexInstaller($this->dir, '/bin/false');
        try {
            $failingLint->register(['Exponential\\MultiKernel\\ExponentialMultiKernelBundle']);
            self::fail('a failing lint was accepted');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('would not parse', $e->getMessage());
        }
        self::assertSame($before, file_get_contents($this->dir . '/app/AppKernel.php'));
        self::assertSame(['Exponential\\MultiKernel\\ExponentialMultiKernelBundle'], (new NoFlexInstaller($this->dir))->register(['Exponential\\MultiKernel\\ExponentialMultiKernelBundle']));
    }

    public function testConfigCreatesAndImportsOnce(): void
    {
        $i = new NoFlexInstaller($this->dir);
        self::assertSame(['created app/config/exponential_multi_kernel.yml', 'imported it from app/config/config.yml'], $i->config());
        self::assertStringContainsString("imports:\n    - { resource: exponential_multi_kernel.yml }", (string) file_get_contents($this->dir . '/app/config/config.yml'));
        self::assertSame([], $i->config(), 'idempotent');
        file_put_contents($this->dir . '/app/config/config.yml', "framework:\n    secret: x\n");
        self::assertSame(['imported it from app/config/config.yml'], $i->config());
        self::assertStringStartsWith("imports:\n", (string) file_get_contents($this->dir . '/app/config/config.yml'));
    }

    public function testNotA25Project(): void
    {
        $this->expectException(\RuntimeException::class);
        (new NoFlexInstaller(sys_get_temp_dir() . '/mkb-none'))->register(['A\\B']);
    }
}
