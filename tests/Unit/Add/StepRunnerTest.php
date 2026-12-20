<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Tests\Unit\Add;

use Exponential\MultiKernel\Add\AddStep;
use Exponential\MultiKernel\Add\StepRunner;
use Exponential\MultiKernel\System\FpmPoolGenerator;
use PHPUnit\Framework\TestCase;

final class StepRunnerTest extends TestCase
{
    public function testRollsBackCompletedStepsNewestFirst(): void
    {
        $trace = [];
        $step = static function (string $name, bool $fail = false, bool $rollbackFails = false) use (&$trace): AddStep {
            return new AddStep($name, $name, [], static function () use ($name, $fail, &$trace): void {
                $trace[] = 'apply ' . $name;
                if ($fail) {
                    throw new \RuntimeException($name . ' broke');
                }
            }, static function () use ($name, $rollbackFails, &$trace): void {
                $trace[] = 'undo ' . $name;
                if ($rollbackFails) {
                    throw new \RuntimeException('cannot undo ' . $name);
                }
            });
        };

        $result = (new StepRunner())->run([$step('a'), $step('b'), $step('c', true), $step('d')]);
        self::assertFalse($result->ok);
        self::assertTrue($result->rollbackComplete);
        self::assertSame('c', $result->failedStep);
        self::assertSame(['apply a', 'apply b', 'apply c', 'undo b', 'undo a'], $trace);

        $trace = [];
        $result = (new StepRunner())->run([$step('a', false, true), $step('b', true)]);
        self::assertFalse($result->rollbackComplete);

        self::assertTrue((new StepRunner())->run([$step('a')])->ok);
    }

    public function testPoolGenerator(): void
    {
        $conf = (new FpmPoolGenerator())->generate(
            FpmPoolGenerator::poolName('www.example.com', 'blog'),
            FpmPoolGenerator::socketPath('www.example.com', 'blog'),
            'example',
            'psacln',
            'apache',
            ['/srv/site/wordpress/blog', '/tmp'],
            ['EXP_MKB_INSTANCE' => 'blog', 'EXP_MKB_KEYS_FILE' => '/srv/site/var/multi-kernel/secrets/blog.json'],
        );
        self::assertStringContainsString('[exp-mk-www-example-com-blog]', $conf);
        self::assertStringContainsString('listen = /run/php-fpm/exp-mk-www-example-com-blog.sock', $conf);
        self::assertStringContainsString('pm = ondemand', $conf);
        self::assertStringContainsString('php_admin_value[open_basedir] = /srv/site/wordpress/blog:/tmp', $conf);
        self::assertStringContainsString('env[EXP_MKB_KEYS_FILE] = /srv/site/var/multi-kernel/secrets/blog.json', $conf);

        $this->expectException(\InvalidArgumentException::class);
        (new FpmPoolGenerator())->generate('ok', '/s', 'u', 'g', 'o', [], ['BAD' => "x\ninjected = 1"]);
    }
}
