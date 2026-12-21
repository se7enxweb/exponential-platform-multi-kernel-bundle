<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Compatibility;

use Exponential\MultiKernel\Kernel\KernelMode;

/**
 * Chooses in-process or proxy for an instance (decisions 1, 12, 19, 39, 44 and 46; MKB-R01).
 *
 * In-process only when every one of these holds, checked in this order (the first one that fails
 * is the recorded reason):
 *  1. the kernel is not a proxy-only kind (Exponential target, generic, non-PHP)
 *  2. it is the first in-process instance of its kernel type
 *  3. the kernel supports the platform's database engine
 *  4. the kernel's Symfony constraint accepts the line's Synergy version
 *  5. the site's PHP meets the kernel's floor
 *  6. the collision scanner found no clash with an in-process kernel already there
 *  7. the WP0 gate of the cell, if it has one, has passed
 */
final class CompatibilityChecker
{
    /**
     * @var array<string, bool|null>
     *
     * @readonly
     */
    private array $gates = [];
    /**
     * @var list<string>
     *
     * @readonly
     */
    private array $extendedVersions = [];

    /**
     * @param array<string, bool|null> $gates            gate id => true passed, false failed, null open
     * @param list<string>             $extendedVersions enabled CompatibilityMatrix::PENDING entries (off by default)
     */
    public function __construct(array $gates = [], array $extendedVersions = [])
    {
        $this->gates = $gates;
        $this->extendedVersions = $extendedVersions;
    }

    /** @return list<string> */
    public function extendedVersions(): array
    {
        return $this->extendedVersions;
    }

    /** @return array{symfony: list<array{int, int}>|null, php: string|null, gate: string|null, proxy_only?: bool, proxy_lines?: array<string, string>} */
    public function kernelFacts(string $kernel, string $version): array
    {
        return CompatibilityMatrix::kernelVersion($kernel, $version, $this->extendedVersions);
    }

    /**
     * @param string      $requestedMode auto, in-process or proxy
     * @param string|null $sitePhp       the PHP version the site runs; defaults to the line's floor
     * @param string|null $collidesWith  name of an in-process instance the scanner found a clash with
     */
    public function decide(
        string $line,
        string $kernel,
        string $version,
        string $requestedMode = 'auto',
        string $databaseEngine = 'mysql',
        ?string $sitePhp = null,
        bool $secondInstance = false,
        ?string $collidesWith = null
    ): ModeDecision {
        if (!isset(CompatibilityMatrix::LINES[$line])) {
            throw new UnsupportedKernelException(sprintf('Unknown platform line "%s". Known: %s.', $line, implode(', ', CompatibilityMatrix::lines())));
        }
        if (!\in_array($requestedMode, ['auto', 'in-process', 'proxy'], true)) {
            throw new \InvalidArgumentException(sprintf('Mode must be auto, in-process or proxy, not "%s".', $requestedMode));
        }

        $auto = $this->decideAuto($line, $kernel, $version, $databaseEngine, $sitePhp, $secondInstance, $collidesWith);

        if ('proxy' === $requestedMode) {
            return new ModeDecision(KernelMode::Proxy, ModeDecision::REASON_FORCED, '--mode=proxy', $auto->gate, $auto->gateState);
        }
        if ('in-process' === $requestedMode && KernelMode::Proxy === $auto->mode) {
            if (ModeDecision::REASON_GATE === $auto->reason && null === $auto->gateState) {
                return new ModeDecision(KernelMode::InProcess, ModeDecision::REASON_FORCED, sprintf('--mode=in-process before gate "%s" is proven', $auto->gate), $auto->gate, null);
            }

            throw new ModeRefusedException(sprintf('In-process mode is refused for %s %s on %s: %s.', $kernel, $version, $line, $auto->detail));
        }

        return $auto;
    }

    private function decideAuto(
        string $line,
        string $kernel,
        string $version,
        string $databaseEngine,
        ?string $sitePhp,
        bool $secondInstance,
        ?string $collidesWith
    ): ModeDecision {
        $facts = CompatibilityMatrix::kernelVersion($kernel, $version, $this->extendedVersions);
        $lineFacts = CompatibilityMatrix::LINES[$line];
        $sitePhp ??= $lineFacts['php'];

        if (!empty($facts['proxy_only'])) {
            return new ModeDecision(KernelMode::Proxy, ModeDecision::REASON_PROXY_ONLY, null === $facts['symfony']
                ? sprintf('%s targets always run in their own process', $kernel)
                : sprintf('%s %s is proxy-only: no line ships a Synergy it accepts', $kernel, $version));
        }
        if (isset($facts['proxy_lines'][$line])) {
            return new ModeDecision(KernelMode::Proxy, ModeDecision::REASON_RESOLUTION, $facts['proxy_lines'][$line]);
        }
        if ('legacy' === $kernel) {
            return new ModeDecision(KernelMode::InProcess, ModeDecision::REASON_FITS, 'the legacy bridge runs legacy in-process on every line');
        }
        if ($secondInstance) {
            return new ModeDecision(KernelMode::Proxy, ModeDecision::REASON_SECOND_INSTANCE, sprintf('a %s kernel is already loaded in-process; a second copy cannot share the process', $kernel));
        }
        $engines = CompatibilityMatrix::DATABASE_ENGINES[$kernel] ?? null;
        if (null !== $engines && !\in_array(self::normalizeEngine($databaseEngine), $engines, true)) {
            return new ModeDecision(KernelMode::Proxy, ModeDecision::REASON_DATABASE, sprintf('%s does not support %s; it gets its own %s database', $kernel, $databaseEngine, $engines[0]));
        }
        [$major, $minor] = $lineFacts['synergy'];
        if (null !== $facts['symfony'] && !CompatibilityMatrix::acceptsSymfony($facts['symfony'], $major, $minor)) {
            return new ModeDecision(KernelMode::Proxy, ModeDecision::REASON_SYNERGY, sprintf(
                '%s %s needs Symfony %s, line %s ships Synergy %d.%d',
                $kernel,
                $version,
                self::describeRanges($facts['symfony']),
                $line,
                $major,
                $minor,
            ));
        }
        if (null !== $facts['php'] && version_compare(self::majorMinor($sitePhp), $facts['php'], '<')) {
            return new ModeDecision(KernelMode::Proxy, ModeDecision::REASON_PHP, sprintf('%s %s needs PHP %s+, the site runs %s; the proxy pool runs its own PHP', $kernel, $version, $facts['php'], $sitePhp));
        }
        if (null !== $collidesWith) {
            return new ModeDecision(KernelMode::Proxy, ModeDecision::REASON_COLLISION, sprintf('global symbols clash with in-process instance "%s"; the newer instance moves to proxy', $collidesWith));
        }
        if (null !== $facts['gate']) {
            $state = $this->gates[$facts['gate']] ?? null;
            if (true !== $state) {
                return new ModeDecision(
                    KernelMode::Proxy,
                    ModeDecision::REASON_GATE,
                    null === $state ? sprintf('gate "%s" not proven yet', $facts['gate']) : sprintf('gate "%s" failed', $facts['gate']),
                    $facts['gate'],
                    $state,
                );
            }

            return new ModeDecision(KernelMode::InProcess, ModeDecision::REASON_FITS, sprintf('Synergy %d.%d fits and gate "%s" passed', $major, $minor, $facts['gate']), $facts['gate'], true);
        }

        return new ModeDecision(KernelMode::InProcess, ModeDecision::REASON_FITS, null === $facts['symfony'] ? sprintf('%s does not use Symfony', $kernel) : sprintf('Synergy %d.%d fits', $major, $minor));
    }

    public static function normalizeEngine(string $engine): string
    {
        switch (strtolower($engine)) {
            case 'mysql':
            case 'mariadb':
            case 'mysqli':
            case 'pdo_mysql':
                return 'mysql';
            case 'pgsql':
            case 'postgres':
            case 'postgresql':
            case 'pdo_pgsql':
                return 'postgresql';
            case 'sqlite':
            case 'sqlite3':
            case 'pdo_sqlite':
                return 'sqlite';
            case 'oci8':
            case 'oracle':
                return 'oracle';
            default:
                return strtolower($engine);
        }
    }

    private static function majorMinor(string $php): string
    {
        $parts = explode('.', $php);

        return $parts[0] . '.' . ($parts[1] ?? '0');
    }

    /** @param list<array{int, int}> $ranges */
    private static function describeRanges(array $ranges): string
    {
        return implode(' || ', array_map(static fn (array $r): string => sprintf('^%d.%d', $r[0], $r[1]), $ranges));
    }
}
