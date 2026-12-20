<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Compatibility;

/** A requested mode cannot work; the console maps it to exit code 2 (refused, nothing changed). */
final class ModeRefusedException extends \RuntimeException
{
}
