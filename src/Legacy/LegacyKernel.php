<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Legacy;

use Exponential\MultiKernel\Kernel\ForeignKernelInterface;
use Exponential\MultiKernel\Kernel\KernelMode;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The thin adapter that puts Exponential legacy, run by the existing legacy bridge, into the chain
 * (decision 15). Nothing in the legacy bridge changes:
 *
 * - legacy keeps answering through the legacy bridge's own fallback router (the last catch-all of
 *   the platform's chain), so handle() is never needed and refuses to run;
 * - runInside() hands the callback to the legacy kernel's own runCallback(), which already does for
 *   legacy what the state guard does for other kernels;
 * - matches() is true: legacy is the catch-all.
 *
 * Kept close to PHP 7.4 syntax so the 2.x to 4.x branches differ only in return types.
 */
final class LegacyKernel implements ForeignKernelInterface
{
    public const NAME = 'legacy';

    /** @var \Closure */
    private $kernel;

    /** @param \Closure $kernel the legacy bridge's lazy kernel (`ezpublish_legacy.kernel`) */
    public function __construct(\Closure $kernel)
    {
        $this->kernel = $kernel;
    }

    public function getName(): string
    {
        return self::NAME;
    }

    public function getKernelType(): string
    {
        return 'legacy';
    }

    public function getMode(): KernelMode
    {
        return KernelMode::InProcess;
    }

    public function runInside(callable $callback): mixed
    {
        $kernel = ($this->kernel)();
        if (!\is_object($kernel) || !method_exists($kernel, 'runCallback')) {
            throw new \LogicException('The legacy bridge\'s kernel has no runCallback().');
        }

        return $kernel->runCallback(\Closure::fromCallable($callback));
    }

    public function handle(Request $request): Response
    {
        throw new \LogicException('Legacy answers through the legacy bridge\'s fallback router; the multi-kernel bundle never dispatches to it.');
    }

    public function matches(Request $request): bool
    {
        return true;
    }

    public function reset(): void
    {
    }
}
