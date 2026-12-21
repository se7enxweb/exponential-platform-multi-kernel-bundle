<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Tests\Unit\Compatibility;

use Exponential\MultiKernel\Compatibility\CompatibilityChecker;
use Exponential\MultiKernel\Compatibility\ModeDecision;
use Exponential\MultiKernel\Compatibility\ModeRefusedException;
use Exponential\MultiKernel\Compatibility\UnsupportedKernelException;
use Exponential\MultiKernel\Kernel\KernelMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * MKB-R01: the mode chosen for every cell equals the compatibility matrix (section 2 of the plan).
 */
final class CompatibilityCheckerTest extends TestCase
{
    /**
     * The matrix as written in the plan, for a site on its line's PHP floor and MySQL.
     * CodeIgniter's 2.5 and 4.6 cells read "IP if PHP >= 8.1": the floor there is 7.4, so PX.
     *
     * @var array<string, array<string, string>>
     */
    private const MATRIX = [
        'legacy/*' => ['2.5' => 'IP', '3.3' => 'IP', '4.6' => 'IP', '5.x' => 'IP', '6.x' => 'IP'],
        'wordpress/6' => ['2.5' => 'IP', '3.3' => 'IP', '4.6' => 'IP', '5.x' => 'IP', '6.x' => 'IP'],
        'laravel/11' => ['2.5' => 'PX', '3.3' => 'PX', '4.6' => 'PX', '5.x' => 'IP*', '6.x' => 'PX'],
        'laravel/12' => ['2.5' => 'PX', '3.3' => 'PX', '4.6' => 'PX', '5.x' => 'IP*', '6.x' => 'PX'],
        'laravel/13' => ['2.5' => 'PX', '3.3' => 'PX', '4.6' => 'PX', '5.x' => 'IP*', '6.x' => 'IP*'],
        'drupal/10' => ['2.5' => 'PX', '3.3' => 'PX', '4.6' => 'PX', '5.x' => 'PX', '6.x' => 'PX'],
        'drupal/11' => ['2.5' => 'PX', '3.3' => 'PX', '4.6' => 'PX', '5.x' => 'IP*', '6.x' => 'PX'],
        'symfony-app/6.4' => ['2.5' => 'PX', '3.3' => 'PX', '4.6' => 'PX', '5.x' => 'PX', '6.x' => 'PX'],
        'symfony-app/7' => ['2.5' => 'PX', '3.3' => 'PX', '4.6' => 'PX', '5.x' => 'IP*', '6.x' => 'PX'],
        'symfony-app/8' => ['2.5' => 'PX', '3.3' => 'PX', '4.6' => 'PX', '5.x' => 'PX', '6.x' => 'IP*'],
        'joomla/5' => ['2.5' => 'PX', '3.3' => 'PX', '4.6' => 'PX', '5.x' => 'PX', '6.x' => 'PX'],
        'joomla/6' => ['2.5' => 'PX', '3.3' => 'PX', '4.6' => 'PX', '5.x' => 'PX', '6.x' => 'PX'],
        'codeigniter/4' => ['2.5' => 'PX', '3.3' => 'PX', '4.6' => 'PX', '5.x' => 'IP', '6.x' => 'IP'],
        'exponential/*' => ['2.5' => 'PX', '3.3' => 'PX', '4.6' => 'PX', '5.x' => 'PX', '6.x' => 'PX'],
        'generic/*' => ['2.5' => 'PX', '3.3' => 'PX', '4.6' => 'PX', '5.x' => 'PX', '6.x' => 'PX'],
        'plone/*' => ['2.5' => 'PX', '3.3' => 'PX', '4.6' => 'PX', '5.x' => 'PX', '6.x' => 'PX'],
    ];

    /** @return iterable<string, array{string, string, string, string}> */
    public static function cells(): iterable
    {
        foreach (self::MATRIX as $kv => $lines) {
            [$kernel, $version] = explode('/', $kv);
            foreach ($lines as $line => $cell) {
                yield sprintf('%s %s on %s', $kernel, $version, $line) => [$kernel, $version, $line, $cell];
            }
        }
    }

    /**
     * @dataProvider cells
     */
    public function testMatrixCell(string $kernel, string $version, string $line, string $expected): void
    {
        $decision = (new CompatibilityChecker())->decide($line, $kernel, $version);
        self::assertSame($expected, $decision->cell(), $decision->label());
    }

    public function testCodeIgniterBefore47IsProxyEvenOnNewerPhp(): void
    {
        $d = (new CompatibilityChecker())->decide('4.6', 'codeigniter', '4', 'auto', 'mysql', '8.1.30');
        self::assertSame('PX', $d->cell());
        self::assertSame(ModeDecision::REASON_RESOLUTION, $d->reason);
        self::assertStringContainsString('worker mode', $d->label());
    }

    public function testCodeIgniterOn25IsProxyEvenOnNewerPhp(): void
    {
        $d = (new CompatibilityChecker())->decide('2.5', 'codeigniter', '4', 'auto', 'mysql', '8.1.30');
        self::assertSame('PX', $d->cell());
        self::assertSame(ModeDecision::REASON_RESOLUTION, $d->reason);
    }

    public function testDrupal10IsProxyOnly(): void
    {
        $d = (new CompatibilityChecker())->decide('5.x', 'drupal', '10');
        self::assertSame(ModeDecision::REASON_PROXY_ONLY, $d->reason);
        $this->expectException(ModeRefusedException::class);
        (new CompatibilityChecker())->decide('5.x', 'drupal', '10', 'in-process');
    }

    public function testWidenedVersionsAreSupported(): void
    {
        // Decision 11 widened (2026-12-21): WordPress 7 and Drupal 12 are in the matrix.
        $checker = new CompatibilityChecker();
        self::assertSame('IP', $checker->decide('6.x', 'wordpress', '7')->cell());
        self::assertSame('IP', $checker->decide('2.5', 'wordpress', '7.2')->cell(), 'no Symfony, PHP 7.4: every line');
        self::assertSame('IP*', $checker->decide('6.x', 'drupal', '12', 'auto', 'mysql', '8.5')->cell(), 'the Drupal 12 session gate is still open');
        self::assertSame('PX', $checker->decide('5.x', 'drupal', '12', 'auto', 'mysql', '8.5')->cell(), 'Symfony ^8.2 only on 6.x');
        self::assertSame('PX', $checker->decide('6.x', 'drupal', '12', 'auto', 'mysql', '8.4')->cell(), 'Drupal 12 needs PHP 8.5');
        self::assertSame('8.5', $checker->kernelFacts('drupal', '12.0.1')['php']);
        self::assertSame(['6', '7'], \Exponential\MultiKernel\Compatibility\CompatibilityMatrix::versions('wordpress'));
        self::assertSame('IP', (new CompatibilityChecker(['drupal-session-12' => true]))->decide('6.x', 'drupal', '12', 'auto', 'mysql', '8.5')->cell());
        self::assertSame('IP', (new CompatibilityChecker([], ['wordpress:7']))->decide('6.x', 'wordpress', '7')->cell(), 'an existing extended_versions entry still works');
        $this->expectException(UnsupportedKernelException::class);
        $this->expectExceptionMessageMatches('/outside the supported versions \(6, 7\)\.$/');
        $checker->decide('6.x', 'wordpress', '8');
    }

    public function testJoomlaIsProxiedOnEveryLine(): void
    {
        foreach (['2.5', '3.3', '4.6', '5.x', '6.x'] as $line) {
            self::assertSame(ModeDecision::REASON_PROXY_ONLY, (new CompatibilityChecker(['joomla-global-state' => true]))->decide($line, 'joomla', '6')->reason, $line);
        }
    }

    public function testPassedGateGoesInProcess(): void
    {
        $d = (new CompatibilityChecker(['laravel-shared-deps' => true]))->decide('6.x', 'laravel', '13');
        self::assertSame(KernelMode::InProcess, $d->mode);
        self::assertSame('IP', $d->cell());
    }

    public function testFailedGateIsProxy(): void
    {
        $d = (new CompatibilityChecker(['drupal-session' => false]))->decide('5.x', 'drupal', '11');
        self::assertSame('PX', $d->cell());
        self::assertSame(ModeDecision::REASON_GATE, $d->reason);
    }

    public function testWordPressOnPostgresqlIsProxyAndInProcessIsRefused(): void
    {
        $checker = new CompatibilityChecker();
        $d = $checker->decide('6.x', 'wordpress', '6', 'auto', 'postgresql');
        self::assertSame(KernelMode::Proxy, $d->mode);
        self::assertSame(ModeDecision::REASON_DATABASE, $d->reason);

        $this->expectException(ModeRefusedException::class);
        $checker->decide('6.x', 'wordpress', '6', 'in-process', 'postgresql');
    }

    public function testForcedInProcessOnSynergyMismatchIsRefused(): void
    {
        $this->expectException(ModeRefusedException::class);
        (new CompatibilityChecker())->decide('6.x', 'drupal', '11', 'in-process');
    }

    public function testSecondInstanceAndCollisionGoToProxy(): void
    {
        $checker = new CompatibilityChecker();
        self::assertSame(ModeDecision::REASON_SECOND_INSTANCE, $checker->decide('6.x', 'wordpress', '6', 'auto', 'mysql', null, true)->reason);
        self::assertSame(ModeDecision::REASON_COLLISION, $checker->decide('6.x', 'codeigniter', '4', 'auto', 'mysql', null, false, 'wordpress')->reason);
    }

    public function testForcedProxyIsAlwaysAllowed(): void
    {
        $d = (new CompatibilityChecker())->decide('6.x', 'wordpress', '6', 'proxy');
        self::assertSame(KernelMode::Proxy, $d->mode);
        self::assertSame(ModeDecision::REASON_FORCED, $d->reason);
    }

    public function testVersionOutsideScope(): void
    {
        $this->expectException(UnsupportedKernelException::class);
        (new CompatibilityChecker())->decide('6.x', 'laravel', '10');
    }

    public function testConstraintSelectsRow(): void
    {
        $d = (new CompatibilityChecker())->decide('5.x', 'symfony-app', '^7.4');
        self::assertSame('IP*', $d->cell());
    }
}
