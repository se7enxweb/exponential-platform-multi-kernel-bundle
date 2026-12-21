<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Install;

/**
 * Registration on the 2.5 line, which has no Symfony Flex: bundles are listed in
 * app/AppKernel.php and configuration is imported from app/config/config.yml. This does by hand,
 * reversibly, what a Flex recipe does on 3.3 and newer:
 *
 * - register: adds `new <Bundle>()` lines to AppKernel::registerBundles(), each marked with a
 *   comment so it can be found and removed again; the file must still pass `php -l`, else the
 *   previous file is put back;
 * - config: creates app/config/exponential_multi_kernel.yml and imports it from config.yml;
 * - unregister: removes exactly the marked lines.
 *
 * Every change backs the file up to var/multi-kernel/backup/ first. Nothing else in either file
 * is touched. It runs before the bundle is registered, so it has no dependency on the container.
 */
final class NoFlexInstaller
{
    public const MARKER = '// exponential-multi-kernel';
    public const CONFIG_IMPORT = "    - { resource: exponential_multi_kernel.yml } # exponential-multi-kernel\n";

    /** @var string */
    private $project;

    /** @var string */
    private $php;

    public function __construct(string $project, string $php = PHP_BINARY)
    {
        $this->project = rtrim($project, '/');
        $this->php = $php;
    }

    /**
     * @param list<string> $bundles fully qualified class names
     *
     * @return list<string> the classes added (already registered ones are skipped)
     */
    public function register(array $bundles, bool $dryRun = false): array
    {
        $file = $this->project . '/app/AppKernel.php';
        $code = $this->read($file);
        $added = [];
        $lines = '';
        foreach ($bundles as $class) {
            $class = ltrim($class, '\\');
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_\\\\]*$/', $class)) {
                throw new \InvalidArgumentException(sprintf('"%s" is not a class name.', $class));
            }
            if (false !== strpos($code, '\\' . $class . '()') || false !== strpos($code, ' ' . $class . '()')) {
                continue;
            }
            $added[] = $class;
            $lines .= sprintf("            new \\%s(), %s\n", $class, self::MARKER);
        }
        if ([] === $added) {
            return [];
        }
        if (!preg_match('/(\$bundles\s*=\s*(?:\[|array\())[^\n]*\n/', $code, $m, PREG_OFFSET_CAPTURE)) {
            throw new \RuntimeException('app/AppKernel.php has no "$bundles = [" (or array() ) list to add to.');
        }
        $at = $m[0][1] + \strlen($m[0][0]);
        $new = substr($code, 0, $at) . $lines . substr($code, $at);
        if (!$dryRun) {
            $this->write($file, $new, true);
        }

        return $added;
    }

    /**
     * @param list<string> $bundles
     *
     * @return list<string> the classes removed
     */
    public function unregister(array $bundles = [], bool $dryRun = false): array
    {
        $file = $this->project . '/app/AppKernel.php';
        $removed = [];
        $out = [];
        foreach (explode("\n", $this->read($file)) as $line) {
            if (false !== strpos($line, self::MARKER) && preg_match('/new \\\\?([A-Za-z0-9_\\\\]+)\(\)/', $line, $m)
                && ([] === $bundles || \in_array($m[1], array_map(static function (string $b): string {
                    return ltrim($b, '\\');
                }, $bundles), true))) {
                $removed[] = $m[1];
                continue;
            }
            $out[] = $line;
        }
        if ([] !== $removed && !$dryRun) {
            $this->write($file, implode("\n", $out), true);
        }

        return $removed;
    }

    /** @return list<string> what was changed: "created ..." / "imported ..." */
    public function config(string $line = '2.5', bool $dryRun = false): array
    {
        $changes = [];
        $own = $this->project . '/app/config/exponential_multi_kernel.yml';
        if (!is_file($own)) {
            $changes[] = 'created app/config/exponential_multi_kernel.yml';
            if (!$dryRun) {
                $this->write($own, "# Exponential Platform Multi-Kernel Bridge. Edited by the exponential:kernel:* commands.\nexponential_multi_kernel:\n    line: '" . $line . "'\n", false);
            }
        }
        $config = $this->project . '/app/config/config.yml';
        $yaml = $this->read($config);
        if (false === strpos($yaml, 'exponential_multi_kernel.yml')) {
            if (preg_match('/^imports:[ \t]*\n/m', $yaml, $m, PREG_OFFSET_CAPTURE)) {
                $at = $m[0][1] + \strlen($m[0][0]);
                $yaml = substr($yaml, 0, $at) . self::CONFIG_IMPORT . substr($yaml, $at);
            } else {
                $yaml = "imports:\n" . self::CONFIG_IMPORT . "\n" . $yaml;
            }
            $changes[] = 'imported it from app/config/config.yml';
            if (!$dryRun) {
                $this->write($config, $yaml, false);
            }
        }

        return $changes;
    }

    private function read(string $file): string
    {
        if (!is_file($file)) {
            throw new \RuntimeException(sprintf('%s is missing: is this a 2.5 (AppKernel) project?', $file));
        }

        return (string) file_get_contents($file);
    }

    private function write(string $file, string $content, bool $lint): void
    {
        $backupDir = $this->project . '/var/multi-kernel/backup/' . gmdate('Ymd\THis\Z');
        if (is_file($file)) {
            if (!is_dir($backupDir) && !mkdir($backupDir, 0775, true) && !is_dir($backupDir)) {
                throw new \RuntimeException('Cannot create ' . $backupDir);
            }
            copy($file, $backupDir . '/' . basename($file));
        }
        $previous = is_file($file) ? (string) file_get_contents($file) : null;
        if (!is_dir(\dirname($file))) {
            mkdir(\dirname($file), 0775, true);
        }
        file_put_contents($file, $content);
        if ($lint) {
            exec(escapeshellarg($this->php) . ' -l ' . escapeshellarg($file) . ' 2>&1', $out, $code);
            if (0 !== $code) {
                if (null !== $previous) {
                    file_put_contents($file, $previous);
                }
                throw new \RuntimeException(sprintf('%s would not parse after the change; it is back as it was: %s', $file, implode(' ', $out)));
            }
        }
    }
}
