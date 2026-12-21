<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Console;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Yaml\Yaml;

/**
 * Every changing run writes its plan (decision 23): var/multi-kernel/plans/<time>-<cmd>-<name>.yaml.
 * Dry runs write nothing.
 */
final class PlanWriter
{
    /**
     * @readonly
     */
    private string $directory;
    /**
     * @var \Closure(): \DateTimeImmutable|null
     *
     * @readonly
     */
    private ?\Closure $clock = null;

    /** @param (\Closure(): \DateTimeImmutable)|null $clock */
    public function __construct(string $directory, ?\Closure $clock = null)
    {
        $this->directory = $directory;
        $this->clock = $clock;
    }

    /**
     * @param list<array<string, mixed>> $steps
     */
    public function write(string $command, string $name, array $steps, string $result, ?string $explicitPath = null): string
    {
        $now = null !== $this->clock ? ($this->clock)() : new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $path = $explicitPath ?? sprintf(
            '%s/%s-%s-%s.yaml',
            rtrim($this->directory, '/'),
            $now->format('Ymd\THis\Z'),
            preg_replace('/[^a-z0-9-]+/', '-', strtolower($command)),
            preg_replace('/[^a-z0-9_.-]+/i', '-', $name),
        );
        (new Filesystem())->dumpFile($path, Yaml::dump([
            'command' => $command,
            'name' => $name,
            'time' => $now->format(\DATE_ATOM),
            'result' => $result,
            'steps' => $steps,
        ], 6, 4));

        return $path;
    }
}
