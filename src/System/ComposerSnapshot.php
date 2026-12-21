<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\System;

/**
 * composer.json and composer.lock as they were before a Composer step. Composer writes both before
 * it runs the project's scripts, so a failing script leaves the new requirement behind; the step
 * restores the snapshot and reinstalls, which makes it all or nothing.
 */
final class ComposerSnapshot
{
    /**
     * @readonly
     */
    private string $projectDir;
    /**
     * @var array<string, string|null>
     *
     * @readonly
     */
    private array $files;

    /** @param array<string, string|null> $files path => content (null: the file did not exist) */
    private function __construct(string $projectDir, array $files)
    {
        $this->projectDir = $projectDir;
        $this->files = $files;
    }

    public static function take(string $projectDir): self
    {
        $files = [];
        foreach (['composer.json', 'composer.lock'] as $f) {
            $path = rtrim($projectDir, '/') . '/' . $f;
            $files[$path] = is_file($path) ? (string) file_get_contents($path) : null;
        }

        return new self($projectDir, $files);
    }

    public function changed(): bool
    {
        foreach ($this->files as $path => $content) {
            if ((is_file($path) ? (string) file_get_contents($path) : null) !== $content) {
                return true;
            }
        }

        return false;
    }

    /** Puts both files back and, when they had changed, reinstalls the locked packages. */
    public function restore(ComposerRunnerInterface $composer): void
    {
        if (!$this->changed()) {
            return;
        }
        foreach ($this->files as $path => $content) {
            if (null === $content) {
                @unlink($path);
            } else {
                file_put_contents($path, $content);
            }
        }
        $composer->run($this->projectDir, ['install', '--no-scripts']);
    }
}
