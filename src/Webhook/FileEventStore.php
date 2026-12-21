<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Webhook;

/**
 * Event ids already delivered, across PHP processes: one empty file per event under
 * var/multi-kernel/events/, created exclusively (so two deliveries at once cannot both win), named
 * by hash and expiry; expired ones are swept on the way. PHP 7.4 syntax: every branch.
 */
final class FileEventStore
{
    /** @var string */
    private $dir;

    public function __construct(string $dir)
    {
        $this->dir = rtrim($dir, '/');
    }

    /** True the first time a key is claimed before it expires. */
    public function claim(string $key, int $expires, int $now): bool
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0770, true) && !is_dir($this->dir)) {
            throw new \RuntimeException('Cannot create ' . $this->dir);
        }
        foreach (glob($this->dir . '/*.seen') ?: [] as $file) {
            if ((int) explode('-', basename($file, '.seen'))[1] < $now) {
                @unlink($file);
            }
        }
        $hash = sha1($key);
        foreach (glob($this->dir . '/' . $hash . '-*.seen') ?: [] as $file) {
            return false;
        }
        $handle = @fopen($this->dir . '/' . $hash . '-' . $expires . '.seen', 'x');
        if (false === $handle) {
            return false;
        }
        fclose($handle);

        return true;
    }
}
