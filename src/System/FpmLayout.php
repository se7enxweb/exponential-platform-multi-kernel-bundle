<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\System;

/**
 * Where a PHP version's FPM master keeps its pools, how it is tested and reloaded. Detected in this
 * order: Plesk (/opt/plesk/php/<v>), Debian (/etc/php/<v>/fpm), RHEL (/etc/php-fpm.d). A `$root`
 * prefix lets tests use a fake file system.
 */
final class FpmLayout
{
    public function __construct(
        public readonly string $family,
        public readonly string $poolDir,
        public readonly string $binary,
        public readonly string $service,
        public readonly string $masterConfig,
    ) {
    }

    public static function detect(string $phpVersion, string $root = ''): ?self
    {
        $v = $phpVersion;
        $short = str_replace('.', '', $v);
        $candidates = [
            new self('plesk', "/opt/plesk/php/$v/etc/php-fpm.d", "/opt/plesk/php/$v/sbin/php-fpm", "plesk-php$short-fpm", "/opt/plesk/php/$v/etc/php-fpm.conf"),
            new self('debian', "/etc/php/$v/fpm/pool.d", "/usr/sbin/php-fpm$v", "php$v-fpm", "/etc/php/$v/fpm/php-fpm.conf"),
            new self('rhel', '/etc/php-fpm.d', '/usr/sbin/php-fpm', 'php-fpm', '/etc/php-fpm.conf'),
        ];
        foreach ($candidates as $c) {
            if (is_dir($root . $c->poolDir) && is_file($root . $c->binary)) {
                return $c;
            }
        }

        return null;
    }
}
