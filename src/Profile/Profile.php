<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Profile;

use Exponential\MultiKernel\Conformance\ConformanceRunner;

/**
 * One upstream kind, as its profile package describes it (decision 54): supported versions and
 * their lifecycle, how to reach it, and the conformance probes. PHP 7.4 syntax: every branch.
 */
final class Profile
{
    /** @var array<string, mixed> */
    private $data;

    /** @var string */
    private $source;

    /** @param array<string, mixed> $data validated by ProfileLoader */
    public function __construct(array $data, string $source)
    {
        $this->data = $data;
        $this->source = $source;
    }

    public function name(): string
    {
        return (string) $this->data['name'];
    }

    public function kernel(): string
    {
        return (string) $this->data['kernel'];
    }

    public function source(): string
    {
        return $this->source;
    }

    /** @return array<string, mixed> */
    public function data(): array
    {
        return $this->data;
    }

    /**
     * Lifecycle state of an upstream version: supported, deprecated, removed, or unknown when the
     * matrix does not list it. "11.2" and "^11.0" both read the "11" row; "6.2" is tried before "6".
     */
    public function lifecycle(string $version): string
    {
        $versions = (array) $this->data['versions'];
        if (preg_match('/(\d+)(?:\.(\d+))?/', $version, $m)) {
            foreach (isset($m[2]) ? [$m[1] . '.' . $m[2], $m[1]] : [$m[1]] as $key) {
                if (isset($versions[$key])) {
                    return (string) $versions[$key];
                }
            }
        }

        if (isset($versions[$version])) {
            return (string) $versions[$version];
        }

        // A profile for upstreams of any version (generic, non-PHP) lists "*".
        return isset($versions['*']) ? (string) $versions['*'] : 'unknown';
    }

    /** @return list<array{name: string, method: string, path: string, expect: array<string, mixed>}> */
    public function probes(): array
    {
        $out = [];
        foreach ((array) $this->data['conformance']['probes'] as $p) {
            $out[] = ['name' => (string) $p['name'], 'method' => (string) ($p['method'] ?? 'GET'), 'path' => (string) $p['path'], 'expect' => (array) $p['expect']];
        }

        return $out;
    }

    /**
     * The CSRF probe (MKB-R21), or null when the profile has none.
     *
     * @return array<string, mixed>|null
     */
    public function csrf(): ?array
    {
        $c = $this->data['conformance']['csrf'] ?? null;

        return \is_array($c) ? $c : null;
    }

    /** The path that must stay the upstream's 404 (MKB-R32). */
    public function missingPath(): string
    {
        $path = (string) ($this->data['conformance']['missing_path'] ?? '');

        return '' !== $path ? $path : ConformanceRunner::MISSING_PATH;
    }

    public function p95(): ?int
    {
        return isset($this->data['conformance']['p95_ms']) ? (int) $this->data['conformance']['p95_ms'] : null;
    }

    /** @return array{date?: string, upstream_version?: string, result?: string} */
    public function lastConformance(): array
    {
        return (array) ($this->data['last_conformance'] ?? []);
    }
}
