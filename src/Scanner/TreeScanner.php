<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Scanner;

/**
 * Walks a code tree and collects its global symbols. Test, fixture and documentation folders are
 * skipped: they never load at runtime and would only add noise.
 */
final class TreeScanner
{
    /**
     * @var list<string>
     *
     * @readonly
     */
    private array $excludes = self::DEFAULT_EXCLUDES;
    /**
     * @var list<string>
     *
     * @readonly
     */
    private array $skipPatterns = [];
    /**
     * @var list<string>
     *
     * @readonly
     */
    private array $bundledPatterns = [];
    /**
     * @var mixed[]
     */
    public const DEFAULT_EXCLUDES = [
        '.git', 'node_modules', 'tests', 'Tests', 'test', 'Test', 'fixtures', 'Fixtures',
        'docs', 'doc', 'stubs', 'examples', 'example', 'var', 'cache',
    ];

    /**
     * @readonly
     */
    private SymbolExtractor $extractor;

    /**
     * @param list<string> $excludes        directory names skipped anywhere in the tree
     * @param list<string> $skipPatterns    files skipped by relative path, see {@see NonWebFiles}
     * @param list<string> $bundledPatterns autoload-only third-party copies, see {@see BundledLibraries}
     */
    public function __construct(
        array $excludes = self::DEFAULT_EXCLUDES,
        array $skipPatterns = [],
        array $bundledPatterns = []
    ) {
        $this->excludes = $excludes;
        $this->skipPatterns = $skipPatterns;
        $this->bundledPatterns = $bundledPatterns;
        $this->extractor = new SymbolExtractor();
    }

    /**
     * @param list<string> $roots files or directories
     */
    public function scan(string $label, array $roots): SymbolSet
    {
        $set = new SymbolSet($label);
        foreach ($roots as $root) {
            if (is_file($root)) {
                $this->scanFile($set, $root, \dirname($root));
                continue;
            }
            if (!is_dir($root)) {
                throw new \InvalidArgumentException(sprintf('"%s" is not a file or directory.', $root));
            }
            $excludes = $this->excludes;
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveCallbackFilterIterator(
                    new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                    static function (\SplFileInfo $f) use ($excludes): bool {
                        if ($f->isDir()) {
                            return !\in_array($f->getFilename(), $excludes, true) && !$f->isLink();
                        }

                        return 'php' === strtolower($f->getExtension()) || 'inc' === strtolower($f->getExtension());
                    },
                ),
            );
            $this->readEagerFiles($root);
            $files = [];
            foreach ($iterator as $file) {
                $files[] = $file->getPathname();
            }
            sort($files);
            foreach ($files as $path) {
                $this->scanFile($set, $path, $root);
            }
        }

        return $set;
    }

    /** @var array<string, true> relative paths a bundled Composer tree loads eagerly ("files") */
    private array $eager = [];

    /** @var array<string, true> bundled Composer trees that declare their eager files */
    private array $knowsEager = [];

    /**
     * A bundled library tree with its own Composer autoloader declares the files it loads eagerly in
     * composer/autoload_files.php. Every other file of that tree only loads through the class
     * autoloader, so its functions and constants are as "bundled" as its classes.
     */
    private function readEagerFiles(string $root): void
    {
        foreach ($this->bundledPatterns as $pattern) {
            if (0 !== substr_compare($pattern, '/*', -strlen('/*'))) {
                continue;
            }
            $dir = (string) substr($pattern, 0, -2);
            $file = rtrim($root, '/') . '/' . $dir . '/composer/autoload_files.php';
            if (!is_file($file)) {
                continue;
            }
            $this->knowsEager[$dir] = true;
            if (preg_match_all('#\$vendorDir\s*\.\s*\'([^\']+)\'#', (string) file_get_contents($file), $m)) {
                foreach ($m[1] as $relative) {
                    $this->eager[$dir . $relative] = true;
                }
            }
        }
    }

    private function bundledKind(string $relative, string $kind): bool
    {
        if (!NonWebFiles::matches($this->bundledPatterns, $relative)) {
            return false;
        }
        if (Symbol::CLASS_LIKE === $kind) {
            return true;
        }
        foreach (array_keys($this->knowsEager) as $dir) {
            if (0 === strncmp($relative, $dir . '/', strlen($dir . '/'))) {
                return !isset($this->eager[$relative]);
            }
        }

        return false;
    }

    private function scanFile(SymbolSet $set, string $path, string $root): void
    {
        $code = @file_get_contents($path);
        if (false === $code || false === strpos($code, '<?')) {
            return;
        }
        $relative = ltrim((string) substr($path, \strlen(rtrim($root, '/'))), '/');
        if ([] !== $this->skipPatterns && NonWebFiles::matches($this->skipPatterns, $relative)) {
            $set->countSkipped();

            return;
        }
        $set->countFile();
        foreach ($this->extractor->extract($code, $relative) as $symbol) {
            $set->add([] !== $this->bundledPatterns && $this->bundledKind($relative, $symbol->kind) ? $symbol->withBundled(true) : $symbol);
        }
    }
}
