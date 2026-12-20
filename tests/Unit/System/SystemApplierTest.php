<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Tests\Unit\System;

use Exponential\MultiKernel\Add\StepRunner;
use Exponential\MultiKernel\System\CommandRunnerInterface;
use Exponential\MultiKernel\System\FpmLayout;
use Exponential\MultiKernel\System\FpmPoolGenerator;
use Exponential\MultiKernel\System\SystemApplier;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/** --apply-system on a fake file system: install, config test, graceful reload, undo. */
final class SystemApplierTest extends TestCase
{
    private string $root;
    private string $source;
    /** @var list<string> */
    private array $ran = [];
    private int $testCode = 0;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/mkb-sys-' . bin2hex(random_bytes(4));
        $fs = new Filesystem();
        $fs->mkdir([$this->root . '/opt/plesk/php/8.4/etc/php-fpm.d', $this->root . '/opt/plesk/php/8.4/sbin', $this->root . '/run/php-fpm']);
        $fs->touch($this->root . '/opt/plesk/php/8.4/sbin/php-fpm');
        $this->source = $this->root . '/project/var/multi-kernel/system/blog/php-fpm-pool.conf';
        $fs->dumpFile($this->source, (new FpmPoolGenerator())->generate('exp-mk-site-blog', '/run/php-fpm/exp-mk-site-blog.sock', 'site', 'site', 'apache', ['/srv']));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    private function applier(): SystemApplier
    {
        $ran = &$this->ran;
        $code = &$this->testCode;
        $runner = new class ($ran, $code) implements CommandRunnerInterface {
            private array $ran;
            private int $code;
            public function __construct(array &$ran, int &$code)
            {
                $this->ran = &$ran;
                $this->code = &$code;
            }

            public function run(array $command): array
            {
                $this->ran[] = implode(' ', $command);

                return ['code' => \in_array('-t', $command, true) ? $this->code : 0, 'output' => 'test output'];
            }
        };

        return new SystemApplier($runner, $this->root, 0);
    }

    private function target(): string
    {
        return $this->root . '/opt/plesk/php/8.4/etc/php-fpm.d/exp-mk-site-blog.conf';
    }

    public function testLayoutDetection(): void
    {
        $layout = FpmLayout::detect('8.4', $this->root);
        self::assertSame('plesk', ($nullsafeVariable1 = $layout) ? $nullsafeVariable1->family : null);
        self::assertSame('plesk-php84-fpm', $layout->service);
        self::assertNull(FpmLayout::detect('7.1', $this->root));
    }

    public function testPlanIsReadOnlyThenApplyTestsAndReloads(): void
    {
        $steps = $this->applier()->poolSteps($this->source, 'exp-mk-site-blog', '/run/php-fpm/exp-mk-site-blog.sock', '8.4');
        self::assertStringContainsString('systemctl reload plesk-php84-fpm', $steps[0]->summary);
        self::assertFileDoesNotExist($this->target(), 'planning changes nothing');
        self::assertSame([], $this->ran);

        touch($this->root . '/run/php-fpm/exp-mk-site-blog.sock'); // what PHP-FPM creates after the reload
        self::assertTrue((new StepRunner())->run($steps)->ok);
        self::assertFileEquals($this->source, $this->target());
        self::assertSame(['/opt/plesk/php/8.4/sbin/php-fpm -t -y /opt/plesk/php/8.4/etc/php-fpm.conf', 'systemctl reload plesk-php84-fpm', 'systemctl is-active --quiet plesk-php84-fpm'], $this->ran);
    }

    public function testNoPoolAfterReloadIsUndone(): void
    {
        // systemctl reload returns before PHP-FPM has read its configuration; no socket means it failed.
        $result = (new StepRunner())->run($this->applier()->poolSteps($this->source, 'exp-mk-site-blog', '/run/php-fpm/exp-mk-site-blog.sock', '8.4'));
        self::assertFalse($result->ok);
        self::assertStringContainsString('did not come back with the pool', (string) $result->error);
        self::assertFileDoesNotExist($this->target());
        self::assertSame('systemctl reload plesk-php84-fpm', end($this->ran), 'reloaded again with the previous configuration');
    }

    public function testFailingConfigTestRestoresAndNeverReloads(): void
    {
        $this->testCode = 78;
        $result = (new StepRunner())->run($this->applier()->poolSteps($this->source, 'exp-mk-site-blog', '/run/php-fpm/exp-mk-site-blog.sock', '8.4'));
        self::assertFalse($result->ok);
        self::assertStringContainsString('config test failed', (string) $result->error);
        self::assertFileDoesNotExist($this->target());
        self::assertNotContains('systemctl reload plesk-php84-fpm', $this->ran);
    }

    public function testRollbackOfALaterStepRemovesThePoolAndReloads(): void
    {
        touch($this->root . '/run/php-fpm/exp-mk-site-blog.sock');
        $steps = $this->applier()->poolSteps($this->source, 'exp-mk-site-blog', '/run/php-fpm/exp-mk-site-blog.sock', '8.4');
        $steps[] = new \Exponential\MultiKernel\Add\AddStep('config', 'fails', [], static function (): void {
            throw new \RuntimeException('later failure');
        });
        $result = (new StepRunner())->run($steps);
        self::assertTrue($result->rollbackComplete);
        self::assertFileDoesNotExist($this->target());
        self::assertSame('systemctl reload plesk-php84-fpm', end($this->ran));
    }

    public function testForeignFileAndMissingSocketDirAreRefused(): void
    {
        file_put_contents($this->target(), "[someone-else]\n");
        try {
            $this->applier()->poolSteps($this->source, 'exp-mk-site-blog', '/run/php-fpm/exp-mk-site-blog.sock', '8.4');
            self::fail('a foreign pool file was accepted');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('was not written by exponential:kernel:add', $e->getMessage());
        }
        $this->expectExceptionMessage('Socket directory /run/php/x does not exist');
        $this->applier()->poolSteps($this->source, 'exp-mk-site-other', '/run/php/x/s.sock', '8.4');
    }

    public function testPoolRemovalMovesTheFileToTheBackupAndUndoes(): void
    {
        copy($this->source, $this->target());
        $backup = $this->root . '/project/var/multi-kernel/backup/x';
        self::assertSame([], $this->applier()->poolRemoveSteps('exp-mk-site-none', '8.4', $backup), 'no pool file, no step');
        self::assertSame([], $this->applier()->poolRemoveSteps('exp-mk-site-blog', '7.1', $backup), 'no such PHP, no step');

        $steps = $this->applier()->poolRemoveSteps('exp-mk-site-blog', '8.4', $backup);
        $steps[] = new \Exponential\MultiKernel\Add\AddStep('tables', 'fails', [], static function (): void {
            throw new \RuntimeException('later failure');
        });
        $result = (new StepRunner())->run($steps);
        self::assertTrue($result->rollbackComplete);
        self::assertFileExists($this->target(), 'the pool is back after the rollback');
        self::assertContains('/opt/plesk/php/8.4/sbin/php-fpm -t -y /opt/plesk/php/8.4/etc/php-fpm.conf', $this->ran);

        $result = (new StepRunner())->run($this->applier()->poolRemoveSteps('exp-mk-site-blog', '8.4', $backup));
        self::assertTrue($result->ok);
        self::assertFileDoesNotExist($this->target());
        self::assertFileExists($backup . '/system/exp-mk-site-blog.conf');
        self::assertSame('systemctl reload plesk-php84-fpm', end($this->ran));
    }

    public function testPoolRemovalKeepsThePoolWhenTheConfigTestFails(): void
    {
        copy($this->source, $this->target());
        $this->testCode = 1;
        $result = (new StepRunner())->run($this->applier()->poolRemoveSteps('exp-mk-site-blog', '8.4', $this->root . '/b'));
        self::assertFalse($result->ok);
        self::assertFileExists($this->target());
        self::assertNotContains('systemctl reload plesk-php84-fpm', $this->ran);
    }

    public function testPoolRemovalLeavesForeignFilesAlone(): void
    {
        file_put_contents($this->target(), "[someone-else]\n");
        $this->expectExceptionMessage('was not written by exponential:kernel:add');
        $this->applier()->poolRemoveSteps('exp-mk-site-blog', '8.4', $this->root . '/b');
    }
}
