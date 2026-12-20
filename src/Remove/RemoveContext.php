<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Remove;

use Exponential\MultiKernel\System\TableStoreInterface;

/**
 * What a bridge gets for `exponential:kernel:remove`. PHP 7.4 syntax: every branch.
 */
final class RemoveContext
{
    /** @var string */
    public $name;

    /** @var string */
    public $kernel;

    /** @var array<string, mixed> */
    public $instance;

    /** @var string */
    public $projectDir;

    /** @var string where this purge backs up to */
    public $backupDir;

    /** @var string|null the platform's own database URL, never purged */
    public $platformDsn;

    /** @var TableStoreInterface|null */
    public $tables;

    /** @var bool set by a bridge that takes care of the instance's tables itself */
    public $tablesHandled = false;

    /** @var list<string> lines for the plan output: what stays and why */
    public $notes = [];

    /**
     * @param array<string, mixed> $instance
     */
    public function __construct(string $name, string $kernel, array $instance, string $projectDir, string $backupDir, ?string $platformDsn, ?TableStoreInterface $tables)
    {
        $this->name = $name;
        $this->kernel = $kernel;
        $this->instance = $instance;
        $this->projectDir = rtrim($projectDir, '/');
        $this->backupDir = rtrim($backupDir, '/');
        $this->platformDsn = $platformDsn;
        $this->tables = $tables;
    }

    /** The instance root, '' when none is recorded. */
    public function root(): string
    {
        return rtrim((string) ($this->instance['root'] ?? ''), '/');
    }

    /** Whether a path lies inside the project (and so moves with the instance's directories). */
    public function insideProject(string $path): bool
    {
        $real = realpath($path);
        $project = realpath($this->projectDir);

        return false !== $real && false !== $project && 0 === strpos($real . '/', $project . '/');
    }

    /** An environment value as the console sees it (Dotenv fills $_SERVER and $_ENV). */
    public static function env(string $name): ?string
    {
        $value = $_SERVER[$name] ?? $_ENV[$name] ?? getenv($name);

        return \is_string($value) && '' !== $value ? $value : null;
    }

    /**
     * Resolves a configuration value that may be `%env(NAME)%` (or `%env(...:NAME)%`).
     */
    public static function resolve(string $value): ?string
    {
        if (preg_match('/^%env\((?:[a-z_]+:)*([A-Za-z0-9_]+)\)%$/', $value, $m)) {
            return self::env($m[1]);
        }

        return '' === $value ? null : $value;
    }
}
