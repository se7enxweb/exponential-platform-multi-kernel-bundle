<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Console;

/** Exit codes shared by every `exponential:kernel:*` command. */
final class ExitCode
{
    public const int OK = 0;
    public const int ERROR = 1;
    public const int REFUSED = 2;
    public const int ROLLED_BACK = 3;
    public const int ROLLBACK_INCOMPLETE = 4;
    public const int WARNINGS = 5;
}
