<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Scanner;

/**
 * Files of a kernel that never load in a web request (command line scripts, installers, update
 * scripts). Symbols declared only there cannot clash in a shared web process, so the scanner skips
 * them by default (`scanner.skip_non_web_files: true`, or `mkb-scan --all-files` to include them).
 *
 * Patterns are fnmatch() patterns relative to the scanned root. Keep the lists short and proven:
 * a wrong entry hides a real clash.
 */
final class NonWebFiles
{
    /** @var array<string, list<string>> */
    public const PATTERNS = [
        // Exponential legacy: CLI scripts and the command classes only bin/php/*.php and ezpm.php include.
        'legacy' => [
            'bin/*',
            'update/*',
            'kernel/private/classes/commands/*',
            'ezpm.php',
            'runcronjobs.php',
        ],
        // WordPress: noop.php is loaded only by load-scripts.php and load-styles.php, which serve
        // concatenated admin assets without the rest of WordPress.
        'wordpress' => [
            'wp-admin/includes/noop.php',
            'wp-admin/load-scripts.php',
            'wp-admin/load-styles.php',
            'wp-cli.phar',
        ],
        'drupal' => [
            'scripts/*',
            'core/scripts/*',
        ],
        'laravel' => [],
        'codeigniter' => [
            'spark',
        ],
    ];

    /** @return list<string> */
    public static function patterns(?string $kernel): array
    {
        if (null === $kernel) {
            return [];
        }

        return self::PATTERNS[$kernel] ?? [];
    }

    /** @param list<string> $patterns */
    public static function matches(array $patterns, string $relativePath): bool
    {
        foreach ($patterns as $pattern) {
            if (fnmatch($pattern, $relativePath, FNM_PATHNAME) || (substr_compare($pattern, '/*', -strlen('/*')) === 0 && strncmp($relativePath, (string) substr($pattern, 0, -1), strlen((string) substr($pattern, 0, -1))) === 0)) {
                return true;
            }
        }

        return false;
    }
}
