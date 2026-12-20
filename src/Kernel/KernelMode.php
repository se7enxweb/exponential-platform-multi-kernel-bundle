<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Kernel;

enum KernelMode: string
{
    case InProcess = 'in-process';
    case Proxy = 'proxy';
}
