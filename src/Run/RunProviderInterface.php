<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Run;

/**
 * A bridge's part of `exponential:kernel:run`: which CLI the kernel has (wp-cli, artisan, drush),
 * how to start it for an instance, and which of its commands are refused because they would change
 * code outside Composer (decisions 8 and 31). Tag: `exponential_multi_kernel.run_provider`.
 */
interface RunProviderInterface
{
    public function supports(string $kernel): bool;

    /**
     * The arguments a `--cron` run uses (WordPress: cron event run --due-now).
     *
     * @return list<string>
     */
    public function cronArguments(): array;

    /**
     * A reason when these arguments are refused, or null.
     *
     * @param list<string> $args
     */
    public function refuse(array $args): ?string;

    /** @throws \RuntimeException when the CLI is not installed (with the Composer command that adds it) */
    public function spec(RunContext $context): RunSpec;
}
