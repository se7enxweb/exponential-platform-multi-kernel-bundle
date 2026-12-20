<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Kernel;

/**
 * In-process or proxy. A string on this branch (PHP 7.4 has no enums); the 5.x and 6.x branches
 * use an enum with the same values.
 */
final class KernelMode
{
    public const InProcess = 'in-process';
    public const Proxy = 'proxy';

    public static function from(string $value): string
    {
        if (self::InProcess !== $value && self::Proxy !== $value) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a kernel mode (in-process, proxy).', $value));
        }

        return $value;
    }
}
