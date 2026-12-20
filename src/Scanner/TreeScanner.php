<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Scanner;

/**
 * Walks a code tree and collects its global symbols. Test, fixture and documentation folders are
 * skipped: they never load at runtime and would only add noise.
 */
final class TreeScanner
{
    public const array DEFAULT_EXCLUDES = [
        '.git', 'node_modules', 'tests', 'Tests', 'test', 'Test', 'fixtures', 'Fixtures',
        'docs', 'doc', 'stubs', 'examples', 'example', 'var', 'cache',
    ];

    private readonly SymbolExtractor $extractor;

    /**
     * @param list<string> $excludes       directory names skipped anywhere in the tree
     * @param list<string> $skipPatterns   files skipped by relative path, see {@see NonWebFiles}
     * @param list<string> $bundledPatterns autoload-only third-party copies, see {@see BundledLibraries}
     */
    public function __construct(
        private readonly array $excludes = self::DEFAULT_EXCLUDES,
        private readonly array $skipPatterns = [],
        private readonly array $bundledPatterns = [],
    ) {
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

    private function scanFile(SymbolSet $set, string $path, string $root): void
    {
        $code = @file_get_contents($path);
        if (false === $code || !str_contains($code, '<?')) {
            return;
        }
        $relative = ltrim(substr($path, \strlen(rtrim($root, '/'))), '/');
        if ([] !== $this->skipPatterns && NonWebFiles::matches($this->skipPatterns, $relative)) {
            $set->countSkipped();

            return;
        }
        $set->countFile();
        $bundled = [] !== $this->bundledPatterns && NonWebFiles::matches($this->bundledPatterns, $relative);
        foreach ($this->extractor->extract($code, $relative) as $symbol) {
            $set->add($bundled && Symbol::CLASS_LIKE === $symbol->kind ? $symbol->withBundled(true) : $symbol);
        }
    }
}
