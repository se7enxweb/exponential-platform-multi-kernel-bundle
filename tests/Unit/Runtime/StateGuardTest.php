<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Tests\Unit\Runtime;

use Exponential\MultiKernel\Runtime\GlobalState;
use Exponential\MultiKernel\Runtime\RecursionException;
use Exponential\MultiKernel\Runtime\StateGuard;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/** MKB-R03: 1,000 alternating platform and foreign calls leave the process state identical. */
final class StateGuardTest extends TestCase
{
    /**
     * @runInSeparateProcess
     */
    public function testThousandAlternatingCallsLeaveNoTrace(): void
    {
        $_GET = ['platform' => '1'];
        $_SERVER['REQUEST_URI'] = '/platform';
        date_default_timezone_set('Europe/Berlin');
        $platformHandler = static fn (): bool => true;
        set_error_handler($platformHandler);
        $before = GlobalState::capture()->fingerprint();
        $tmp = sys_get_temp_dir();
        $guard = new StateGuard($tmp);
        for ($i = 0; $i < 1000; ++$i) {
            // Platform side: reads only.
            self::assertSame('/platform', $_SERVER['REQUEST_URI']);

            // Foreign side: changes everything it can.
            $result = $guard->run(static function () use ($i, $tmp): int {
                \assert(getcwd() === realpath($tmp) || getcwd() === $tmp);
                $_GET = ['p' => (string) $i];
                $_POST['x'] = 'y';
                $_COOKIE['wordpress_test_cookie'] = 'WP Cookie check';
                $_SERVER['REQUEST_URI'] = '/blog/?p=' . $i;
                $_REQUEST = ['p' => $i];
                $GLOBALS['_SESSION'] = ['foreign' => true];
                date_default_timezone_set('UTC');
                set_error_handler(static fn (): bool => false);
                set_exception_handler(static function (\Throwable $e): void {
                });
                ini_set('precision', '10');
                ini_set('arg_separator.output', '&amp;');
                setlocale(LC_NUMERIC, 'C');
                ob_start();
                echo 'leaked';

                return $i;
            });
            self::assertSame($i, $result);
            self::assertSame('leaked', $guard->lastLeakedOutput());
        }
        self::assertSame($before, GlobalState::capture()->fingerprint());
        restore_error_handler();
        // the platform handler this test pushed; the stack is balanced again
        self::assertSame('Europe/Berlin', date_default_timezone_get());
        self::assertSame(['platform' => '1'], $_GET);
        self::assertArrayNotHasKey('_SESSION', $GLOBALS);
    }

    public function testStateIsRestoredWhenTheCallbackThrows(): void
    {
        $tz = date_default_timezone_get();
        $guard = new StateGuard();
        try {
            $guard->run(static function (): void {
                date_default_timezone_set('Pacific/Auckland');
                throw new \RuntimeException('foreign failure');
            });
        } catch (\RuntimeException $exception) {
        }
        self::assertSame($tz, date_default_timezone_get());
        self::assertFalse($guard->isInside());
    }

    public function testASharedSessionIsLeftAsTheKernelWroteIt(): void
    {
        $GLOBALS['_SESSION'] = ['platform' => 1];
        $guard = new StateGuard(null, null, false);
        $guard->run(static function (): void {
            $_SESSION['legacy'] = 2;
            $_GET['x'] = 'y';
        });
        self::assertSame(['platform' => 1, 'legacy' => 2], $_SESSION);
        self::assertArrayNotHasKey('x', $_GET, 'everything else is restored');
        unset($GLOBALS['_SESSION']);
    }

    public function testRecursionIsRefused(): void
    {
        $guard = new StateGuard();
        $this->expectException(RecursionException::class);
        $guard->run(static fn () => $guard->run(static fn (): int => 1));
    }
}
