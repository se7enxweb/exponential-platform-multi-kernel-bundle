<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Tests\Unit\Doctor;

use Exponential\MultiKernel\Console\KernelDoctorCommand;
use Exponential\MultiKernel\Doctor\AdvisoryDrift;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class DoctorChecksTest extends TestCase
{
    /** @var string */
    private $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mkb-doctor-' . bin2hex(random_bytes(4));
        (new Filesystem())->mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    private function project(array $policy, array $audit): string
    {
        $file = $this->dir . '/composer.json';
        $config = [];
        if ([] !== $policy) {
            $config['policy'] = ['advisories' => ['ignore-id' => $policy]];
        }
        if ([] !== $audit) {
            $config['audit'] = ['ignore' => $audit];
        }
        file_put_contents($file, json_encode(['name' => 'x/y', 'config' => $config]));

        return $file;
    }

    public function testTheShippedEvidenceListIsClean(): void
    {
        $evidence = json_decode((string) file_get_contents(AdvisoryDrift::REFERENCE), true)['ignore-id'];
        self::assertGreaterThan(100, \count($evidence));
        foreach ($evidence as $id => $text) {
            self::assertMatchesRegularExpression('/^PKSA-/', $id);
            self::assertStringContainsString('se7enxweb/', $text, $id . ' names the 7x fork release');
        }
        self::assertSame([], AdvisoryDrift::check($this->project($evidence, $evidence)), 'the 2.5 projects\' list is in sync');
        self::assertSame([], AdvisoryDrift::check($this->dir . '/missing.json'));
        self::assertSame([], AdvisoryDrift::check($this->project([], [])), 'no ignores, nothing to compare');
    }

    public function testDrift(): void
    {
        $evidence = json_decode((string) file_get_contents(AdvisoryDrift::REFERENCE), true)['ignore-id'];
        $id = (string) array_key_first($evidence);
        $findings = AdvisoryDrift::check($this->project(
            [$id => 'something else', 'PKSA-made-up-0000' => 'trust me'],
            [$id => $evidence[$id]],
        ));
        $kinds = array_column($findings, 'kind');
        self::assertContains(['kind' => 'undocumented', 'id' => 'PKSA-made-up-0000', 'detail' => 'not in the fork-evidence list: trust me'], $findings);
        self::assertContains('differs', $kinds);
        self::assertContains('split', $kinds);
        self::assertSame([['kind' => 'undocumented', 'id' => 'PKSA-x', 'detail' => 'not in the fork-evidence list: ']], AdvisoryDrift::check($this->project([], ['PKSA-x'])), 'the list form of audit.ignore');
        $late = AdvisoryDrift::check($this->project([], ['PKSA-new' => 'CVE-1 on symfony/x: Fixed in se7enxweb/synergy 3.4.63, which backports the fix']));
        self::assertSame('not-in-reference', $late[0]['kind'], 'evidence present, reference lagging');
    }

    public function testPoolPhp(): void
    {
        $root = $this->dir . '/root';
        (new Filesystem())->dumpFile($root . '/opt/plesk/php/8.1/bin/php', '');
        self::assertSame('warning', KernelDoctorCommand::poolPhpFindings('laravel', '13', null, $root)[0][0]);
        $old = KernelDoctorCommand::poolPhpFindings('laravel', '13', '8.1', $root);
        self::assertCount(1, $old);
        self::assertStringContainsString('older than laravel 13 needs (8.3+)', $old[0][1]);
        $missing = KernelDoctorCommand::poolPhpFindings('laravel', '13', '8.9', $root);
        self::assertStringContainsString('not installed', $missing[0][1]);
        if (\PHP_VERSION_ID >= 80300) {
            self::assertSame([], KernelDoctorCommand::poolPhpFindings('laravel', '13', PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, $root), 'the running PHP is installed and new enough');
        }
    }
}
