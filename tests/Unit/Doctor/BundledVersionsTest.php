<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Tests\Unit\Doctor;

use Exponential\MultiKernel\Doctor\BundledVersions;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class BundledVersionsTest extends TestCase
{
    public function testComparesBundledCopiesWithThePlatform(): void
    {
        $root = sys_get_temp_dir() . '/mkb-bv-' . bin2hex(random_bytes(4));
        $fs = new Filesystem();
        $fs->dumpFile($root . '/platform/installed.json', json_encode(['packages' => [
            ['name' => 'se7enxweb/synergy', 'version' => 'v7.4.29', 'replace' => ['symfony/console' => 'self.version', 'symfony/string' => 'self.version']],
            ['name' => 'psr/log', 'version' => '3.0.2'],
            ['name' => 'guzzlehttp/guzzle', 'version' => '7.9.0'],
        ]]));
        $fs->dumpFile($root . '/joomla/libraries/vendor/composer/installed.json', json_encode(['packages' => [
            ['name' => 'symfony/console', 'version' => 'v7.4.13'],
            ['name' => 'guzzlehttp/guzzle', 'version' => '6.5.8'],
            ['name' => 'joomla/database', 'version' => '3.4.0'],
        ]]));
        $fs->mkdir($root . '/ci/ThirdParty/PSR/Log');

        $joomla = BundledVersions::compare('joomla', $root . '/joomla', $root . '/platform/installed.json');
        self::assertSame([
            ['package' => 'guzzlehttp/guzzle', 'platform' => '7.9.0', 'bundled' => '6.5.8', 'status' => 'different-major'],
            ['package' => 'symfony/console', 'platform' => 'v7.4.29', 'bundled' => 'v7.4.13', 'status' => 'same-major'],
        ], $joomla, 'replaced packages count at the replacing package\'s version; packages the platform lacks are not listed');

        $ci = BundledVersions::compare('codeigniter', $root . '/ci', $root . '/platform/installed.json');
        self::assertSame([['package' => 'psr/log', 'platform' => '3.0.2', 'bundled' => '?', 'status' => 'unknown']], $ci);
        self::assertSame([], BundledVersions::compare('wordpress', $root . '/joomla', $root . '/platform/installed.json'));
        $fs->remove($root);
    }
}
