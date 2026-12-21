<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Tests\Unit\Doctor;

use Exponential\MultiKernel\Doctor\VendorIsolation;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/** MKB-R02: the platform autoloader never reaches into a proxied target's own project. */
final class VendorIsolationTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mkb-iso-' . bin2hex(random_bytes(4));
        $fs = new Filesystem();
        $fs->mkdir([$this->dir . '/vendor/acme/lib/src', $this->dir . '/laravel/shop/vendor/laravel/framework/src', $this->dir . '/laravel/shop/app', $this->dir . '/laravel/shop/public', $this->dir . '/wordpress/news/wp-content']);
        $fs->dumpFile($this->dir . '/laravel/shop/composer.json', '{}');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    /** @param array<string, mixed> $psr4 */
    private function autoload(array $psr4, array $files = []): void
    {
        $fs = new Filesystem();
        $fs->dumpFile($this->dir . '/vendor/composer/autoload_psr4.php', '<?php return ' . var_export($psr4, true) . ';');
        $fs->dumpFile($this->dir . '/vendor/composer/autoload_files.php', '<?php return ' . var_export($files, true) . ';');
    }

    public function testCleanSetup(): void
    {
        $this->autoload(['Acme\\' => [$this->dir . '/vendor/acme/lib/src']]);
        self::assertSame([], VendorIsolation::check($this->dir, ['shop' => $this->dir . '/laravel/shop/public', 'news' => $this->dir . '/wordpress/news']));
    }

    public function testAProxiedProjectOnThePlatformAutoloaderIsFound(): void
    {
        $this->autoload(
            ['Acme\\' => [$this->dir . '/vendor/acme/lib/src'], 'Illuminate\\' => [$this->dir . '/laravel/shop/vendor/laravel/framework/src']],
            ['abc' => $this->dir . '/laravel/shop/app'],
        );
        $findings = VendorIsolation::check($this->dir, ['shop' => $this->dir . '/laravel/shop/public']);
        self::assertCount(2, $findings);
        self::assertSame('shop', $findings[0]['instance']);
        self::assertStringStartsWith('autoload_psr4.php: Illuminate\\', $findings[0]['entry']);
        self::assertSame([], VendorIsolation::check($this->dir, ['self' => $this->dir]), 'the platform project itself is never a proxied root');
    }
}
