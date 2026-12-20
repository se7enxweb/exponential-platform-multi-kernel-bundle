<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Kernel;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The contract every kernel instance fulfils, in-process or proxied.
 *
 * It mirrors what the legacy bridge does for the legacy kernel: lazy boot, running code inside the
 * foreign environment with full state restore, a full request, a cheap match check and a reset.
 */
interface ForeignKernelInterface
{
    /** The instance name, unique per site (for example "wordpress" or "blog"). */
    public function getName(): string;

    /** The kernel type (wordpress, laravel, drupal, symfony-app, legacy, exponential, generic, ...). */
    public function getKernelType(): string;

    public function getMode(): KernelMode;

    /**
     * Runs $callback inside the foreign environment (cwd, globals, handlers, locale, timezone) and
     * restores the platform's state afterwards, also when the callback throws. Recursion is guarded.
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    public function runInside(callable $callback): mixed;

    /** A full foreign request: body, status, headers and cookies are captured into the response. */
    public function handle(Request $request): Response;

    /** A cheap check that the kernel would serve this request, without rendering it. */
    public function matches(Request $request): bool;

    /** Tears down per-request state, so the next request starts clean. */
    public function reset(): void;
}
