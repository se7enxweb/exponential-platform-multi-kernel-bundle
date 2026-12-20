<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Tests\Unit\Runtime;

use Exponential\MultiKernel\Runtime\NativeSessionSwitch;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/** MKB-R14: the platform's native session and a foreign kernel's native session never mix. */
final class NativeSessionSwitchTest extends TestCase
{
    /**
     * @runInSeparateProcess
     */
    public function testForeignSessionRunsBesideThePlatformSession(): void
    {
        $dir = sys_get_temp_dir() . '/mkb-session-' . bin2hex(random_bytes(4));
        mkdir($dir);
        ini_set('session.save_handler', 'files');
        ini_set('session.save_path', $dir);
        ini_set('session.use_cookies', '0');
        ini_set('session.cache_limiter', '');
        session_name('eZSESSID');
        session_id('platformsession0001');
        session_start();
        $_SESSION['platform'] = 'yes';
        $switch = new NativeSessionSwitch();
        $foreignId = $switch->around(static function (): string {
            self::assertSame(\PHP_SESSION_NONE, session_status(), 'the platform session is closed while foreign code runs');
            self::assertArrayNotHasKey('_SESSION', $GLOBALS, 'foreign code cannot see platform session data');
            session_name('SESSdrupal');
            session_start();
            $_SESSION['drupal'] = 'data';

            return session_id();
        });
        self::assertSame(\PHP_SESSION_ACTIVE, session_status());
        self::assertSame('eZSESSID', session_name());
        self::assertSame('platformsession0001', session_id());
        self::assertSame(['platform' => 'yes'], $_SESSION);
        self::assertNotSame('platformsession0001', $foreignId);
        self::assertStringContainsString('drupal', (string) file_get_contents($dir . '/sess_' . $foreignId));
        self::assertStringContainsString('platform', (string) file_get_contents($dir . '/sess_platformsession0001'));
        session_write_close();
    }

    /**
     * @runInSeparateProcess
     */
    public function testNoPlatformSessionLeavesNoneOpen(): void
    {
        ini_set('session.use_cookies', '0');
        $switch = new NativeSessionSwitch();
        $switch->around(static function (): void {
            session_start();
        });
        self::assertSame(\PHP_SESSION_NONE, session_status());
    }
}
