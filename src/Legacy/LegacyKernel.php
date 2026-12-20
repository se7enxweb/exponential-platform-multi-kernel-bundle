<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Legacy;

use Exponential\MultiKernel\Kernel\ForeignKernelInterface;
use Exponential\MultiKernel\Kernel\KernelMode;
use Exponential\MultiKernel\Runtime\StateGuard;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The thin adapter that puts Exponential legacy, run by the existing legacy bridge, into the chain
 * (decision 15). Nothing in the legacy bridge changes:
 *
 * - legacy keeps answering through the legacy bridge's own fallback router (the last catch-all of
 *   the platform's chain), so handle() is never needed and refuses to run;
 * - runInside() hands the callback to the legacy kernel's own runCallback(), inside the bundle's
 *   state guard: the legacy bridge sets the working directory to the web root and installs legacy's
 *   handlers, which is right in a web request but not for the platform afterwards;
 * - matches() is true: legacy is the catch-all.
 *
 * Kept close to PHP 7.4 syntax so the 2.x to 4.x branches differ only in return types.
 */
final class LegacyKernel implements ForeignKernelInterface
{
    public const NAME = 'legacy';

    /** @var \Closure */
    private $kernel;

    /** @var StateGuard */
    private $guard;

    /** @param \Closure $kernel the legacy bridge's lazy kernel (`ezpublish_legacy.kernel`) */
    public function __construct(\Closure $kernel)
    {
        $this->kernel = $kernel;
        // The legacy bridge leaves the web root as working directory and installs its own handlers;
        // the guard puts the platform's back (MKB-R03). The session is shared with legacy by design
        // (MKB-R14 exception), so it is left as legacy wrote it.
        $this->guard = new StateGuard(null, null, false);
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
        $factory = $this->kernel;

        // Building the legacy kernel (first call) changes process state too: it runs inside the guard.
        return $this->guard->run(static function () use ($factory, $callback) {
            $kernel = $factory();
            if (!\is_object($kernel) || !method_exists($kernel, 'runCallback')) {
                throw new \LogicException('The legacy bridge\'s kernel has no runCallback().');
            }

            return $kernel->runCallback(\Closure::fromCallable($callback));
        });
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
