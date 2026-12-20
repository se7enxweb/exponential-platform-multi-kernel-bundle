<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Console;

/** Exit codes shared by every `exponential:kernel:*` command. */
final class ExitCode
{
    /**
     * @var int
     */
    public const OK = 0;
    /**
     * @var int
     */
    public const ERROR = 1;
    /**
     * @var int
     */
    public const REFUSED = 2;
    /**
     * @var int
     */
    public const ROLLED_BACK = 3;
    /**
     * @var int
     */
    public const ROLLBACK_INCOMPLETE = 4;
    /**
     * @var int
     */
    public const WARNINGS = 5;
}
