#!/usr/bin/env php
<?php

/**
 * WP0 resolution probe: can a foreign framework resolve inside a platform line's Composer project?
 *
 * For every line x foreign package cell it writes a throwaway composer.json that requires the line's
 * DXP metapackage (which pulls Synergy, the platform's single copy of symfony/*) plus the foreign
 * package, pins the PHP platform version, and runs `composer update --dry-run`. Nothing is installed.
 *
 * Usage: resolve-probe.php <work dir> [<line>[,<line>]] [<kernel id>[,<kernel id>]]
 * Output: one JSON object per cell on stdout, a summary table on stderr.
 */

$work = $argv[1] ?? null;
if ($work === null) {
    fwrite(STDERR, "usage: resolve-probe.php <work dir> [lines] [kernels]\n");
    exit(1);
}

$lines = [
    '2.5' => ['php' => '8.1.30', 'require' => ['se7enxweb/exponential-platform-dxp' => '~2.5.32']],
    '3.3' => ['php' => '8.2.28', 'require' => ['se7enxweb/exponential-platform-dxp' => '~3.3.44']],
    '4.6' => ['php' => '8.2.28', 'require' => ['se7enxweb/exponential-platform-dxp' => '~4.6.33']],
    '5.x' => ['php' => '8.3.20', 'require' => ['se7enxweb/exponential-platform-dxp' => '5.x-dev']],
    '6.x' => ['php' => '8.4.10', 'require' => ['se7enxweb/exponential-platform-dxp' => '~6.0.0.2', 'se7enxweb/synergy' => '~8.2.4']],
];

$kernels = [
    'wordpress-6' => ['johnpbloch/wordpress-core' => '^6.0'],
    'laravel-11' => ['laravel/framework' => '^11.0'],
    'laravel-12' => ['laravel/framework' => '^12.0'],
    'laravel-13' => ['laravel/framework' => '^13.0'],
    'drupal-10' => ['drupal/core' => '^10.0'],
    'drupal-11' => ['drupal/core' => '^11.0'],
    'symfony-app-6.4' => ['symfony/framework-bundle' => '6.4.*', 'symfony/http-kernel' => '6.4.*'],
    'symfony-app-7' => ['symfony/framework-bundle' => '^7.0', 'symfony/http-kernel' => '^7.0'],
    'symfony-app-8' => ['symfony/framework-bundle' => '^8.0', 'symfony/http-kernel' => '^8.0'],
    'codeigniter-4' => ['codeigniter4/framework' => '^4.0'],
];

$onlyLines = isset($argv[2]) && $argv[2] !== '' && $argv[2] !== 'all' ? explode(',', $argv[2]) : array_keys($lines);
$onlyKernels = isset($argv[3]) && $argv[3] !== '' && $argv[3] !== 'all' ? explode(',', $argv[3]) : array_keys($kernels);

$summary = [];
foreach ($onlyLines as $line) {
    foreach ($onlyKernels as $kernel) {
        $dir = rtrim($work, '/') . '/' . $line . '--' . $kernel;
        if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
            fwrite(STDERR, "cannot create $dir\n");
            exit(1);
        }
        $composer = [
            'name' => 'exponential/mkb-wp0-probe',
            'type' => 'project',
            'minimum-stability' => 'dev',
            'prefer-stable' => true,
            'require' => ['php' => '>=' . substr($lines[$line]['php'], 0, 3)] + $lines[$line]['require'] + $kernels[$kernel],
            'config' => [
                'platform' => ['php' => $lines[$line]['php']],
                'allow-plugins' => false,
                'audit' => ['abandoned' => 'ignore', 'block-insecure' => false],
            ],
        ];
        file_put_contents($dir . '/composer.json', json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        @unlink($dir . '/composer.lock');

        $start = microtime(true);
        $cmd = sprintf('cd %s && composer update --dry-run --no-interaction --no-plugins --no-scripts --ignore-platform-req=ext-* 2>&1', escapeshellarg($dir));
        $out = [];
        exec($cmd, $out, $code);
        $text = implode("\n", $out);
        file_put_contents($dir . '/probe.log', $text . "\n");

        $symfony = null;
        if (preg_match('/Locking se7enxweb\/synergy \(v?([0-9.]+)\)/', $text, $m)) {
            $symfony = 'synergy ' . $m[1];
        }
        $reason = '';
        if ($code !== 0) {
            foreach ($out as $l) {
                if (preg_match('/^\s+- (Root composer\.json requires|.* requires symfony|.*conflicts|.*cannot be installed)/', $l)) {
                    $reason = trim($l);
                    break;
                }
            }
        }
        $row = [
            'line' => $line,
            'kernel' => $kernel,
            'resolves' => $code === 0,
            'symfony' => $symfony,
            'reason' => $reason,
            'seconds' => round(microtime(true) - $start, 1),
        ];
        $summary[] = $row;
        echo json_encode($row, JSON_UNESCAPED_SLASHES), "\n";
    }
}

foreach ($summary as $r) {
    fprintf(STDERR, "%-4s %-16s %-4s %s\n", $r['line'], $r['kernel'], $r['resolves'] ? 'YES' : 'NO', $r['reason']);
}
