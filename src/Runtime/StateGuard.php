<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Runtime;

/**
 * Runs a callback inside a foreign environment and puts the platform's process state back
 * afterwards, also when the callback throws (MKB-R03). Re-entering the same guard is refused,
 * which is the recursion guard of `runInside()`.
 */
final class StateGuard
{
    /**
     * @readonly
     */
    private ?string $workingDirectory = null;
    /**
     * @var (\Closure(): void)|null
     *
     * @readonly
     */
    private ?\Closure $enter = null;
    private bool $inside = false;

    /**
     * @readonly
     */
    private bool $restoreSession;

    private string $lastLeakedOutput = '';

    /**
     * @param (\Closure(): void)|null $enter called after the snapshot, before the callback: chdir,
     *                                       set the foreign superglobals, timezone, ...
     */
    public function __construct(?string $workingDirectory = null, ?\Closure $enter = null, bool $restoreSession = true)
    {
        $this->restoreSession = $restoreSession;
        $this->workingDirectory = $workingDirectory;
        $this->enter = $enter;
    }

    /**
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    public function run(callable $callback)
    {
        if ($this->inside) {
            throw new RecursionException('runInside() was re-entered for the same kernel instance.');
        }

        $state = GlobalState::capture();
        $this->inside = true;
        try {
            if (null !== $this->workingDirectory) {
                chdir($this->workingDirectory);
            }
            if (null !== $this->enter) {
                ($this->enter)();
            }

            return $callback();
        } finally {
            $this->lastLeakedOutput = $state->restore($this->restoreSession);
            $this->inside = false;
        }
    }

    public function isInside(): bool
    {
        return $this->inside;
    }

    /** Output the last callback left in buffers it opened and did not close. */
    public function lastLeakedOutput(): string
    {
        return $this->lastLeakedOutput;
    }
}
