<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Remove;

use Exponential\MultiKernel\Add\AddStep;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A purge step that moves files or directories into the backup and moves them back in the
 * rollback; paths that do not exist are left out. PHP 7.4 syntax: every branch.
 */
final class MoveIntoBackup
{
    /**
     * @param array<string, string> $moves source path => path relative to the backup directory
     */
    public static function step(RemoveContext $context, string $name, string $summary, array $moves): ?AddStep
    {
        $plan = [];
        foreach ($moves as $from => $rel) {
            if (file_exists($from) || is_link($from)) {
                $plan[$from] = $context->backupDir . '/' . ltrim($rel, '/');
            }
        }
        if ([] === $plan) {
            return null;
        }
        $fs = new Filesystem();

        return new AddStep(
            $name,
            $summary,
            ['move' => $plan],
            static function () use ($fs, $plan): void {
                foreach ($plan as $from => $to) {
                    if (file_exists($to)) {
                        throw new \RuntimeException($to . ' exists already.');
                    }
                    $fs->mkdir(\dirname($to), 0700);
                    $fs->rename($from, $to);
                }
            },
            static function () use ($fs, $plan): void {
                foreach ($plan as $from => $to) {
                    if (file_exists($to) && !file_exists($from)) {
                        $fs->rename($to, $from);
                    }
                }
            },
        );
    }
}
