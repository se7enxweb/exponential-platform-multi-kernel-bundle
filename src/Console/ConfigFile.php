<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Console;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Yaml\Yaml;

/**
 * Reads and writes config/packages/exponential_multi_kernel.yaml, the source of truth the commands
 * own. Writes are atomic (temp file and rename) and always in the same canonical layout, so a
 * change followed by its inverse leaves the file byte-identical (MKB-R08).
 */
final class ConfigFile
{
    /**
     * @readonly
     */
    private string $path;
    /**
     * @var string
     */
    public const ROOT = 'exponential_multi_kernel';

    public function __construct(string $path)
    {
        $this->path = $path;
    }

    public function path(): string
    {
        return $this->path;
    }

    /** @return array<string, mixed> the `exponential_multi_kernel` section */
    public function read(): array
    {
        if (!is_file($this->path)) {
            return [];
        }
        $data = Yaml::parseFile($this->path);
        if (null === $data) {
            return [];
        }
        if (!\is_array($data) || (isset($data[self::ROOT]) && !\is_array($data[self::ROOT]))) {
            throw new \RuntimeException(sprintf('%s is not a valid multi-kernel configuration file.', $this->path));
        }

        return $data[self::ROOT] ?? [];
    }

    /** @param array<string, mixed> $section */
    public function render(array $section): string
    {
        foreach (['instances', 'routes'] as $key) {
            if (isset($section[$key]) && [] === $section[$key]) {
                unset($section[$key]);
            }
        }

        return "# Exponential Platform Multi-Kernel Bridge. Edited by the exponential:kernel:* commands;\n"
            . "# hand edits are kept, but the file is rewritten in this layout.\n"
            . Yaml::dump([self::ROOT => $section], 6, 4, Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE);
    }

    /** @param array<string, mixed> $section */
    public function write(array $section): void
    {
        (new Filesystem())->dumpFile($this->path, $this->render($section));
    }
}
