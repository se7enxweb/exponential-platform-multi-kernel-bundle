<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Tests\Unit\Console;

use Exponential\MultiKernel\Console\AdvisoriesRefreshCommand;
use Exponential\MultiKernel\Console\ExitCode;
use Exponential\MultiKernel\Doctor\AdvisoryDrift;
use Exponential\MultiKernel\Doctor\AdvisoryReference;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/** The reference refresh only ever takes documented entries and never touches composer.json. */
final class AdvisoriesRefreshCommandTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mkb-adv-' . bin2hex(random_bytes(4));
        (new Filesystem())->mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    /** @param array<int|string, mixed> $policy */
    private function source(array $policy, ?array $audit = null): string
    {
        $file = $this->dir . '/nexus-' . bin2hex(random_bytes(3)) . '.json';
        file_put_contents($file, (string) json_encode(['config' => ['policy' => ['advisories' => ['ignore-id' => $policy]], 'audit' => ['ignore' => $audit ?? $policy]]]));

        return $file;
    }

    /** @param array<string, mixed> $input */
    private function refresh(array $input): CommandTester
    {
        $app = new Application();
        $app->setAutoExit(false);
        $app->addCommand(new AdvisoriesRefreshCommand($this->dir));
        $tester = new CommandTester($app->find('exponential:kernel:advisories:refresh'));
        $tester->execute($input);

        return $tester;
    }

    public function testRefreshWritesOnlyDocumentedEntriesToTheProjectCopy(): void
    {
        $shipped = AdvisoryReference::entries(AdvisoryDrift::REFERENCE);
        $first = array_key_first($shipped);
        $policy = $shipped;
        unset($policy[$first]);
        $policy['PKSA-new1'] = 'CVE-2 on symfony/x: Fixed in se7enxweb/synergy 3.4.63, which backports the fix';
        $policy['PKSA-loose'] = 'we do not use this feature';
        file_put_contents($this->dir . '/composer.json', '{"config": {"audit": {"block-insecure": true}}}');
        $before = (string) file_get_contents($this->dir . '/composer.json');

        $t = $this->refresh(['--from' => $this->source($policy), '--dry-run' => true]);
        self::assertSame(ExitCode::OK, $t->getStatusCode(), $t->getDisplay());
        self::assertStringContainsString('1 added, 1 removed, 0 changed', $t->getDisplay());
        self::assertStringContainsString('left out PKSA-loose: does not name the 7x fork release with the fix', $t->getDisplay());
        self::assertFileDoesNotExist($this->dir . '/' . AdvisoryReference::PROJECT_FILE);
        self::assertSame(AdvisoryDrift::REFERENCE, AdvisoryReference::effective($this->dir));

        $t = $this->refresh(['--from' => $this->source($policy)]);
        self::assertSame(ExitCode::WARNINGS, $t->getStatusCode(), 'an entry was left out');
        $written = $this->dir . '/' . AdvisoryReference::PROJECT_FILE;
        self::assertSame($written, AdvisoryReference::effective($this->dir));
        $entries = AdvisoryReference::entries($written);
        self::assertArrayHasKey('PKSA-new1', $entries);
        self::assertArrayNotHasKey('PKSA-loose', $entries);
        self::assertArrayNotHasKey($first, $entries);
        self::assertStringContainsString('sha256 ', json_decode((string) file_get_contents($written), true)['_source']);
        self::assertSame($before, file_get_contents($this->dir . '/composer.json'), 'composer.json is never touched');

        $t = $this->refresh(['--from' => $this->source($shipped)]);
        self::assertSame(ExitCode::OK, $t->getStatusCode());
        ksort($shipped);
        self::assertSame($shipped, AdvisoryReference::entries($written), 'the shipped list refreshes to itself');
    }

    public function testRefusals(): void
    {
        $doc = 'CVE-3 on a/b: Fixed in se7enxweb/b 1.0.1';
        $t = $this->refresh(['--from' => $this->source(['PKSA-a' => $doc], ['PKSA-a' => $doc, 'PKSA-b' => $doc])]);
        self::assertSame(ExitCode::REFUSED, $t->getStatusCode(), 'the two lists disagree');
        self::assertStringContainsString('not the same list', $t->getDisplay());

        self::assertSame(ExitCode::REFUSED, $this->refresh(['--from' => $this->source(['PKSA-a'])])->getStatusCode(), 'nothing documented');
        self::assertSame(ExitCode::REFUSED, $this->refresh(['--from' => $this->dir . '/missing.json'])->getStatusCode());
        self::assertSame(ExitCode::REFUSED, $this->refresh(['--from' => 'http://example.com/composer.json'])->getStatusCode(), 'plain http is refused');
        file_put_contents($this->dir . '/plain.json', '{"name": "x/y"}');
        self::assertSame(ExitCode::REFUSED, $this->refresh(['--from' => $this->dir . '/plain.json'])->getStatusCode());
        self::assertFileDoesNotExist($this->dir . '/' . AdvisoryReference::PROJECT_FILE);
    }

    public function testEveryShippedEntryNamesItsForkRelease(): void
    {
        foreach (AdvisoryReference::entries(AdvisoryDrift::REFERENCE) as $id => $text) {
            self::assertMatchesRegularExpression(AdvisoryReference::EVIDENCE, $text, $id);
        }
    }

    public function testDiff(): void
    {
        self::assertSame(['added' => ['c'], 'removed' => ['a'], 'changed' => ['b']], AdvisoryReference::diff(['a' => '1', 'b' => '2'], ['b' => '3', 'c' => '4']));
    }
}
