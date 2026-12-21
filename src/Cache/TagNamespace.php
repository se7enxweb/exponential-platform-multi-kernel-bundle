<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Cache;

/**
 * An upstream's cache tag as a platform tag: `<instance>.<tag>` (MKB-R22). The characters Symfony's
 * cache tags reserve (`{}()/\@:`), which the platform's own HTTP cache store refuses, become `_`,
 * so a proxied page can be stored and purged by the platform's cache too. PHP 7.4 syntax: every branch.
 */
final class TagNamespace
{
    public const SEPARATOR = '.';

    public static function tag(string $instance, string $tag): string
    {
        return $instance . self::SEPARATOR . self::clean($tag);
    }

    /** A tag any cache layer takes: no spaces, commas, control or reserved characters. */
    public static function clean(string $tag): string
    {
        return (string) preg_replace('/[^A-Za-z0-9._+=-]/', '_', $tag);
    }
}
