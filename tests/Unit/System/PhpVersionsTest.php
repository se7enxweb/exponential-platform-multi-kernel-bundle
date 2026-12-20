<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Tests\Unit\System;

use Exponential\MultiKernel\System\PhpVersions;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class PhpVersionsTest extends TestCase
{
    public function testChoosesTheLowestInstalledVersionTheKernelSupports(): void
    {
        $root = sys_get_temp_dir() . '/mkb-phpv-' . bin2hex(random_bytes(4));
        $fs = new Filesystem();
        foreach (['/opt/plesk/php/7.4/bin/php', '/opt/plesk/php/8.2/bin/php', '/opt/plesk/php/8.3/bin/php', '/usr/bin/php9.1'] as $f) {
            $fs->dumpFile($root . $f, '');
        }
        $installed = PhpVersions::installed($root);
        self::assertContains('8.2', $installed);
        self::assertContains('9.1', $installed);
        self::assertContains(PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, $installed);
        self::assertSame($installed, array_values(array_unique($installed)));
        self::assertSame('8.3', PhpVersions::choose('8.3', $root));
        self::assertSame(version_compare(PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, '8.2', '<') ? '8.2' : PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, PhpVersions::choose('8.2', $root) === '8.2' ? '8.2' : PhpVersions::choose('8.2', $root));
        self::assertSame('9.1', PhpVersions::choose('9.0', $root));
        self::assertSame(PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, PhpVersions::choose('99.0', $root), 'nothing fits: the running PHP');
        self::assertSame(PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, PhpVersions::choose(null, $root));
        $fs->remove($root);
    }
}
